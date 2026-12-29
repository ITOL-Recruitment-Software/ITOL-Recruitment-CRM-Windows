/**
 * Notifications bell in the top bar (see crm_notification_bell() in
 * includes/notifications.php; loaded on every page by crm_head_assets()).
 *
 *  - shows the unread count on the bell and on the sidebar's Notifications item;
 *  - the dropdown lists the latest notifications; clicking one marks it read
 *    and opens its link; "Mark all read"; "View all" opens the full page;
 *  - checks for new ones every 60 seconds while the tab is visible;
 *  - in the Windows app, shows a Windows notification for each new unread
 *    one (window.itolDesktop.notify, when the app provides it). Newer apps
 *    have a tray icon instead: they get the unread count and latest alerts
 *    (itolDesktop.tray), show their own pop-up (itolDesktop.alerts), and ask
 *    the page to mark an alert as read. With the tray, checking goes on while
 *    the window is hidden in the tray.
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

  /* ── Windows app notifications ───────────────────── */
  function desktopNotify(items) {
    var desk = window.itolDesktop;
    if (!desk || typeof desk.notify !== 'function') return;
    var key = 'crm-notify-last-id:' + user;
    var maxId = 0;
    items.forEach(function (n) { if (n.id > maxId) maxId = n.id; });
    var last = NaN;
    try { last = parseInt(localStorage.getItem(key), 10); } catch (e) { /* private mode */ }
    if (isNaN(last)) {
      // First time on this device: don't replay old notifications.
      try { localStorage.setItem(key, String(maxId)); } catch (e) { /* ignore */ }
      return;
    }
    var fresh = items.filter(function (n) { return n.unread && n.id > last; })
      .sort(function (a, b) { return a.id - b.id; })
      .slice(-MAX_DESKTOP);
    if (fresh.length && desk.alerts && typeof desk.alerts.show === 'function') {
      // The app's own pop-up, with Open, Snooze 1 hour and Mark as read.
      try {
        var shown = desk.alerts.show(fresh.map(function (n) {
          return { id: n.id, title: n.title, body: n.body || '', url: new URL(n.url || pageUrl, window.location.href).href };
        }));
        if (shown && typeof shown.catch === 'function') shown.catch(function () { /* ignore */ });
      } catch (e) { /* ignore */ }
      fresh = [];
    }
    fresh.forEach(function (n) {
      var url = new URL(n.url || pageUrl, window.location.href).href;
      try {
        var p = desk.notify(n.title, n.body || '', url);
        if (p && typeof p.catch === 'function') p.catch(function () { /* ignore */ });
      } catch (e) { /* ignore */ }
    });
    if (maxId > last) {
      try { localStorage.setItem(key, String(maxId)); } catch (e) { /* ignore */ }
    }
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
          return { id: n.id, title: n.title, body: n.body || '', url: new URL(n.url || pageUrl, window.location.href).href, unread: !!n.unread };
        })
      });
    } catch (e) { /* ignore */ }
  }

  if (deskTray && typeof deskTray.onAction === 'function') {
    deskTray.onAction(function (action) {
      var id = action ? +action.id : 0;
      if (action && action.op === 'read' && id > 0) {
        state.items.forEach(function (n) { if (n.id === id && n.unread) { n.unread = false; setUnread(state.unread - 1); } });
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
      desktopNotify(state.items);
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
