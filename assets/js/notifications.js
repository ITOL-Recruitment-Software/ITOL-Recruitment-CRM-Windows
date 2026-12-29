/**
 * Notifications bell in the top bar (see crm_notification_bell() in
 * includes/notifications.php; loaded on every page by crm_head_assets()).
 *
 *  - shows the unread count on the bell and on the sidebar's Notifications item;
 *  - the dropdown lists the latest notifications; clicking one marks it read
 *    and opens its link; "Mark all read"; "View all" opens the full page;
 *  - checks for new ones every 60 seconds while the tab is visible;
 *  - new unread ones pop up (Open, Snooze 1 hour, Mark as read), styled like
 *    the dropdown: in the page while you're looking at it, otherwise, in the
 *    Windows app, outside the window (see announce() below);
 *  - in the Windows app, sends the tray icon the unread count and latest
 *    alerts (itolDesktop.tray), and marks an alert read when the tray or the
 *    app's pop-up asks. With the tray, checking goes on while the window is
 *    hidden in the tray.
 *
 * Other scripts can use window.CrmNotify.refresh() after changing
 * notifications, and listen for 'crm-notify-unread' (e.detail.unread).
 */
(function () {
  'use strict';

  var root = document.querySelector('[data-notify-bell]');
  if (!root) return;

  var POLL_MS = 60000;
  var STALE_MS = 15000;
  var LIMIT = 8;
  var MAX_DESKTOP = 3;

  var endpoint = root.getAttribute('data-endpoint');
  var csrf = root.getAttribute('data-csrf') || '';
  var user = root.getAttribute('data-user') || '';
  var pageUrl = root.getAttribute('data-page') || 'notifications.php';

  var btn = document.getElementById('nbButton');
  var badge = document.getElementById('nbBadge');
  var panel = document.getElementById('nbPanel');
  var list = document.getElementById('nbList');
  var markAll = document.getElementById('nbMarkAll');
  if (!btn || !panel || !list) return;

  var state = { items: [], unread: 0, loaded: false, notSetUp: false, error: '', lastFetch: 0, stopped: false };
  var timer = null;

  /* ── helpers ─────────────────────────────────────── */
  function h(tag, attrs, children) {
    var el = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        var v = attrs[k];
        if (v === null || v === undefined || v === false) return;
        if (k === 'class') el.className = v;
        else if (k === 'text') el.textContent = v;
        else el.setAttribute(k, v === true ? '' : v);
      });
    }
    (children || []).forEach(function (c) {
      if (c === null || c === undefined || c === false) return;
      el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
    });
    return el;
  }

  function api(data, opts) {
    var fd = new FormData();
    Object.keys(data).forEach(function (k) { fd.append(k, data[k] === null || data[k] === undefined ? '' : data[k]); });
    fd.append('csrf_token', csrf);
    return fetch(endpoint, {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      keepalive: !!(opts && opts.keepalive),
      headers: { 'X-CSRF-Token': csrf, 'Accept': 'application/json' }
    }).then(function (r) {
      return r.json().then(function (j) { j.status = r.status; return j; }, function () {
        return { success: false, status: r.status, message: 'Unexpected answer from the server.' };
      });
    }, function () {
      return { success: false, status: 0, message: "Couldn't reach the server." };
    });
  }

  /* ── unread count ────────────────────────────────── */
  function setUnread(n) {
    n = Math.max(0, parseInt(n, 10) || 0);
    state.unread = n;
    var text = n > 99 ? '99+' : String(n);
    if (badge) {
      badge.textContent = text;
      badge.hidden = n === 0;
    }
    btn.setAttribute('aria-label', n ? 'Alerts, ' + n + ' unread' : 'Alerts');
    btn.title = n ? n + ' unread alert' + (n === 1 ? '' : 's') : 'Alerts';
    btn.classList.toggle('has-unread', n > 0);
    document.querySelectorAll('[data-notify-count]').forEach(function (el) {
      el.textContent = text;
      el.hidden = n === 0;
    });
    if (markAll) markAll.disabled = n === 0 || state.notSetUp;
    document.dispatchEvent(new CustomEvent('crm-notify-unread', { detail: { unread: n } }));
  }

  /* ── dropdown list ───────────────────────────────── */
  function render() {
    list.textContent = '';
    if (state.notSetUp) {
      list.appendChild(h('div', { class: 'nb-empty' }, [
        h('p', { class: 'nb-empty__title', text: "Notifications aren't set up yet" }),
        h('p', { class: 'nb-empty__sub', text: 'Ask an admin to run the database update.' })
      ]));
      return;
    }
    if (!state.loaded) {
      list.appendChild(h('p', { class: 'nb-state', text: state.error || 'Loading…' }));
      return;
    }
    if (state.error) {
      list.appendChild(h('p', { class: 'nb-state nb-state--error', role: 'alert' }, [state.error]));
    }
    if (!state.items.length) {
      list.appendChild(h('div', { class: 'nb-empty' }, [
        h('p', { class: 'nb-empty__title', text: "You're all caught up" }),
        h('p', { class: 'nb-empty__sub', text: 'New tasks, student reminders and support replies show up here.' })
      ]));
      return;
    }
    var ul = h('ul', { class: 'nb-list' });
    state.items.forEach(function (n) {
      var a = h('a', {
        class: 'nb-item nb-item--' + n.category + (n.unread ? ' is-unread' : ''),
        href: n.url || pageUrl,
        'data-id': n.id
      }, [
        h('span', { class: 'nb-item__main' }, [
          h('span', { class: 'nb-item__title', text: n.title }),
          n.body ? h('span', { class: 'nb-item__body', text: n.body }) : null,
          h('span', { class: 'nb-item__time', title: n.created_at, text: n.time + (n.type_label ? ' · ' + n.type_label : '') })
        ]),
        n.unread ? h('span', { class: 'nb-dot' }, [h('span', { class: 'nb-sr', text: 'Unread' })]) : null
      ]);
      ul.appendChild(h('li', null, [a]));
    });
    list.appendChild(ul);
  }

  /* ── New-alert pop-ups ───────────────────────────── */
  // New unread alerts pop up once (the last one announced is remembered per
  // user, so old ones aren't replayed):
  //  - in the CRM page, top right, while you're looking at it;
  //  - in the Windows app when it isn't in front (minimised, behind other
  //    windows or in the tray): the app's own pop-up in the corner of the
  //    screen (itolDesktop.alerts), or a Windows notification in older apps.
  // Both look like the Alerts list and offer Open, Snooze 1 hour and Mark as read.
  var POP_MS = 12000;
  var SNOOZE_MS = 3600000;
  var lastKey = 'crm-notify-last-id:' + user;
  var snoozeKey = 'crm-notify-snooze:' + user;

  function meta(n) { return (n.time || 'Just now') + (n.type_label ? ' · ' + n.type_label : ''); }
  function absUrl(n) { return new URL(n.url || pageUrl, window.location.href).href; }
  function isStudent(n) { return /(^|\/)contact_preview\.php(\?|$)/.test(n.url || ''); }
  function theme() { return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'; }
  function store(key, value) { try { localStorage.setItem(key, value); } catch (e) { /* private mode */ } }
  function read(key) { try { return localStorage.getItem(key); } catch (e) { return null; } }

  function snoozed() {
    var map = {};
    try { map = JSON.parse(read(snoozeKey) || '{}') || {}; } catch (e) { map = {}; }
    return map;
  }

  function announce(items) {
    var maxId = 0;
    items.forEach(function (n) { if (n.id > maxId) maxId = n.id; });
    var last = parseInt(read(lastKey), 10);
    if (isNaN(last)) {
      // First time on this device: don't replay old notifications.
      store(lastKey, String(maxId));
      return;
    }
    var fresh = items.filter(function (n) { return n.unread && n.id > last; });
    if (maxId > last) store(lastKey, String(maxId));

    // Snoozed alerts come back after an hour if they're still unread.
    var snooze = snoozed();
    var now = Date.now();
    var changed = false;
    Object.keys(snooze).forEach(function (id) {
      if (snooze[id] > now) return;
      var n = items.filter(function (x) { return String(x.id) === id && x.unread; })[0];
      if (n && fresh.indexOf(n) < 0) fresh.push(n);
      delete snooze[id];
      changed = true;
    });
    if (changed) store(snoozeKey, JSON.stringify(snooze));

    fresh = fresh.sort(function (a, b) { return a.id - b.id; }).slice(-MAX_DESKTOP);
    if (!fresh.length) return;

    var desk = window.itolDesktop;
    if (desk && desk.alerts && typeof desk.alerts.show === 'function') {
      // The app decides: its own pop-up outside the window, or "page" when
      // the CRM window is in front (a hidden window still looks visible here).
      try {
        Promise.resolve(desk.alerts.show(fresh.map(function (n) {
          return { id: n.id, title: n.title, body: n.body || '', url: absUrl(n), meta: meta(n) };
        }), { theme: theme() })).then(function (where) {
          if (where === 'page') popShow(fresh);
        }, function () { /* ignore */ });
      } catch (e) { /* ignore */ }
      return;
    }
    if (desk && (document.hidden || !document.hasFocus())) {
      if (typeof desk.notify === 'function') {
        fresh.forEach(function (n) {
          try {
            var p = desk.notify(n.title, n.body || '', absUrl(n));
            if (p && typeof p.catch === 'function') p.catch(function () { /* ignore */ });
          } catch (e) { /* ignore */ }
        });
        return;
      }
    }
    if (!document.hidden) popShow(fresh);
  }

  /* In-page pop-up (top right), same look as the Alerts list. */
  var pop = null;
  var popItems = [];
  var popTimer = null;
  var popHover = false;

  function popHide() {
    clearTimeout(popTimer);
    popItems = [];
    if (pop) pop.hidden = true;
  }

  function popTimerStart() {
    clearTimeout(popTimer);
    if (!popHover) popTimer = setTimeout(popHide, POP_MS);
  }

  function popAction(op, id) {
    var n = popItems.filter(function (x) { return x.id === id; })[0];
    if (!n) return;
    popItems = popItems.filter(function (x) { return x !== n; });
    if (op === 'snooze') {
      var map = snoozed();
      map[String(id)] = Date.now() + SNOOZE_MS;
      store(snoozeKey, JSON.stringify(map));
    } else if (op === 'read' || op === 'open') {
      state.items.forEach(function (x) { if (x.id === id && x.unread) { x.unread = false; setUnread(state.unread - 1); } });
      render();
      trayUpdate();
      var done = api({ action: 'mark_read', ids: id }, { keepalive: true });
      if (op === 'open') {
        var go = function () { window.location.href = n.url || pageUrl; };
        var t = setTimeout(go, 800);
        done.then(function () { clearTimeout(t); go(); });
      }
    }
    popRender();
  }

  function popRender() {
    if (!popItems.length) { popHide(); return; }
    if (!pop) {
      pop = h('section', { class: 'nb-pop', 'aria-label': 'New alerts', hidden: true });
      pop.addEventListener('mouseenter', function () { popHover = true; clearTimeout(popTimer); });
      pop.addEventListener('mouseleave', function () { popHover = false; popTimerStart(); });
      pop.addEventListener('focusin', function () { popHover = true; clearTimeout(popTimer); });
      pop.addEventListener('focusout', function (e) { if (!pop.contains(e.relatedTarget)) { popHover = false; popTimerStart(); } });
      document.body.appendChild(pop);
    }
    var close = h('button', { type: 'button', class: 'nb-pop__close', 'aria-label': 'Close', text: '×' });
    close.addEventListener('click', popHide);
    var head = h('header', { class: 'nb-pop__head' }, [
      h('p', { class: 'nb-panel__title', text: 'Notifications' }),
      popItems.length > 1 ? h('span', { class: 'nb-pop__count', text: popItems.length + ' new' }) : null,
      close
    ]);
    var ul = h('ul', { class: 'nb-list', 'aria-live': 'polite' });
    popItems.forEach(function (n) {
      var btn = function (label, op, cls) {
        var b = h('button', { type: 'button', class: cls, text: label });
        b.addEventListener('click', function () { popAction(op, n.id); });
        return b;
      };
      ul.appendChild(h('li', { class: 'nb-item nb-item--pop is-unread' }, [
        h('span', { class: 'nb-item__main' }, [
          h('span', { class: 'nb-item__title', text: n.title }),
          n.body ? h('span', { class: 'nb-item__body', text: n.body }) : null,
          h('span', { class: 'nb-item__time', title: n.created_at, text: meta(n) }),
          h('span', { class: 'nb-pop__actions' }, [
            btn(isStudent(n) ? 'Open student' : 'Open', 'open', 'nb-pop__open'),
            btn('Snooze 1 hour', 'snooze', 'nb-link'),
            btn('Mark as read', 'read', 'nb-link')
          ])
        ]),
        h('span', { class: 'nb-dot' }, [h('span', { class: 'nb-sr', text: 'Unread' })])
      ]));
    });
    pop.replaceChildren(head, ul);
    pop.hidden = false;
    popTimerStart();
  }

  function popShow(list) {
    var ids = list.map(function (n) { return n.id; });
    popItems = popItems.filter(function (n) { return ids.indexOf(n.id) < 0; }).concat(list).slice(-MAX_DESKTOP);
    popRender();
  }

  /* ── Windows app tray icon ───────────────────────── */
  var deskTray = window.itolDesktop && window.itolDesktop.tray && typeof window.itolDesktop.tray.update === 'function'
    ? window.itolDesktop.tray : null;

  function trayUpdate() {
    if (!deskTray || !state.loaded) return;
    try {
      deskTray.update({
        unread: state.unread,
        items: state.items.slice(0, 5).map(function (n) {
          return { id: n.id, title: n.title, body: n.body || '', url: absUrl(n), meta: meta(n), unread: !!n.unread };
        })
      });
    } catch (e) { /* ignore */ }
  }

  if (deskTray && typeof deskTray.onAction === 'function') {
    deskTray.onAction(function (action) {
      var id = action ? +action.id : 0;
      if (action && action.op === 'read' && id > 0) {
        state.items.forEach(function (n) { if (n.id === id && n.unread) { n.unread = false; setUnread(state.unread - 1); } });
        popItems = popItems.filter(function (n) { return n.id !== id; });
        popRender();
        render();
        trayUpdate();
        api({ action: 'mark_read', ids: id }, { keepalive: true }).then(function () { refresh(); });
      } else if (action && action.op === 'refresh') {
        refresh();
      }
    });
  }

  /* ── loading and polling ─────────────────────────── */
  var seq = 0;
  function refresh() {
    if (state.stopped) return Promise.resolve();
    var mine = ++seq;
    state.lastFetch = Date.now();
    return api({ action: 'list', tab: 'all', limit: LIMIT }).then(function (res) {
      if (mine !== seq) return;
      if (res.status === 401) { state.stopped = true; return; } // signed out: stop asking
      if (res.not_set_up) {
        state.notSetUp = true;
        state.stopped = true;
        setUnread(0);
        render();
        return;
      }
      if (!res.success) {
        state.error = res.message || 'Notifications could not be loaded.';
        render();
        return;
      }
      state.error = '';
      state.loaded = true;
      state.items = res.items || [];
      setUnread(res.unread);
      render();
      trayUpdate();
      announce(state.items);
    });
  }

  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(function () {
      // In the app with a tray icon, keep checking while the window is hidden in the tray.
      if (!document.hidden || deskTray) refresh();
      schedule();
    }, POLL_MS);
  }

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden && Date.now() - state.lastFetch > POLL_MS) {
      refresh();
      schedule();
    }
  });

  /* ── open / close ────────────────────────────────── */
  function isOpen() { return !panel.hidden; }

  function open() {
    panel.hidden = false;
    btn.setAttribute('aria-expanded', 'true');
    root.classList.add('is-open');
    render();
    var focusFirst = function () {
      var first = panel.querySelector('.nb-item') || markAll || panel;
      if (first && typeof first.focus === 'function') first.focus();
    };
    focusFirst();
    if (Date.now() - state.lastFetch > STALE_MS) {
      refresh().then(function () {
        var active = document.activeElement;
        if (isOpen() && (active === panel || active === markAll || !panel.contains(active))) focusFirst();
      });
    }
  }

  function close(returnFocus) {
    if (!isOpen()) return;
    panel.hidden = true;
    btn.setAttribute('aria-expanded', 'false');
    root.classList.remove('is-open');
    if (returnFocus) btn.focus();
  }

  btn.addEventListener('click', function (e) {
    e.stopPropagation();
    if (isOpen()) close(false); else open();
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && isOpen()) {
      e.preventDefault();
      close(true);
    }
  });
  document.addEventListener('click', function (e) {
    if (isOpen() && !root.contains(e.target)) close(false);
  });
  root.addEventListener('focusout', function (e) {
    if (isOpen() && e.relatedTarget && !root.contains(e.relatedTarget)) close(false);
  });

  // Arrow keys move between items
  panel.addEventListener('keydown', function (e) {
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    var items = Array.prototype.slice.call(panel.querySelectorAll('.nb-item'));
    if (!items.length) return;
    var i = items.indexOf(document.activeElement);
    i = e.key === 'ArrowDown' ? Math.min(items.length - 1, i + 1) : Math.max(0, i - 1);
    items[i].focus();
    e.preventDefault();
  });

  /* ── actions ─────────────────────────────────────── */
  list.addEventListener('click', function (e) {
    var a = e.target.closest('.nb-item');
    if (!a) return;
    var id = +a.getAttribute('data-id');
    var item = state.items.filter(function (n) { return n.id === id; })[0];
    if (!item || !item.unread) return; // just follow the link
    var href = a.getAttribute('href');
    var newTab = e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1;
    item.unread = false;
    setUnread(state.unread - 1);
    var done = api({ action: 'mark_read', ids: id }, { keepalive: true });
    if (newTab) { render(); return; }
    e.preventDefault();
    var go = function () { window.location.href = href; };
    var t = setTimeout(go, 800);
    done.then(function () { clearTimeout(t); go(); });
  });

  if (markAll) {
    markAll.addEventListener('click', function () {
      markAll.disabled = true;
      api({ action: 'mark_all_read' }).then(function (res) {
        if (!res.success) {
          state.error = res.message || 'Could not mark them as read.';
          render();
          markAll.disabled = false;
          return;
        }
        state.items.forEach(function (n) { n.unread = false; });
        setUnread(res.unread);
        render();
        trayUpdate();
        document.dispatchEvent(new CustomEvent('crm-notify-changed', { detail: { source: 'bell' } }));
        var first = panel.querySelector('.nb-item') || panel;
        if (first.focus) first.focus();
      });
    });
  }

  window.CrmNotify = {
    refresh: refresh,
    setUnread: setUnread,
    get unread() { return state.unread; }
  };

  refresh();
  schedule();
})();
