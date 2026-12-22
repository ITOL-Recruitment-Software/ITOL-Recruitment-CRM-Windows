<?php
/**
 * Notifications: everything that needs the user's attention, in one place.
 *
 * The same notifications as the bell in the top bar, grouped by Today,
 * Yesterday and Earlier, with filter tabs (All, Unread, Students, Tasks,
 * Support, Messages), mark read, remove, and preferences (switch each kind
 * on or off). Messages is a placeholder until team messaging arrives (2027).
 *
 * Links: notifications.php?tab=unread|students|tasks|support|messages
 *
 * Data comes from actions/process_notifications.php, which only ever shows a
 * user their own notifications. See includes/notifications.php.
 */
declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_secure'   => isset($_SERVER['HTTPS']),
    'cookie_samesite' => 'Strict',
]);

$timeout = 7200;
if (!isset($_SESSION['username'])) {
    header('Location: Login.php');
    exit;
}
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    header('Location: Login.php');
    exit;
}
$_SESSION['LAST_ACTIVITY'] = time();

$username = (string) $_SESSION['username'];
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/abort.php';
require_once __DIR__ . '/../includes/departments.php';
require_once __DIR__ . '/../includes/notifications.php';

if (!isset($conn) || !$conn) {
    abort(503, 'Database connection unavailable.');
}

$csrfToken = CsrfToken::generate();

// Rate limiting: 100 requests per 60 seconds per user (same as the other pages).
$limit = 100;
$timeWindow = 60;
$key = 'rate_limit_' . $username;
$currentTime = time();
if (!isset($_SESSION[$key]) || !is_array($_SESSION[$key])) {
    $_SESSION[$key] = ['count' => 0, 'start_time' => $currentTime];
}
$rateLimit = &$_SESSION[$key];
if (($currentTime - $rateLimit['start_time']) >= $timeWindow) {
    $rateLimit['count'] = 0;
    $rateLimit['start_time'] = $currentTime;
}
if ($rateLimit['count'] >= $limit) {
    http_response_code(429);
    header('Retry-After: ' . ($timeWindow - ($currentTime - $rateLimit['start_time'])));
    header('Location: ../404.php');
    exit;
}
$rateLimit['count']++;
unset($rateLimit);

// Activity logging
$lastPage = basename($_SERVER['PHP_SELF']);
$clientIP = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
if (str_contains((string) $clientIP, ',')) {
    $clientIP = trim(explode(',', (string) $clientIP)[0]);
}
$s = $conn->prepare('UPDATE users SET last_login_time=NOW(), last_ip_address=?, last_page_visited=? WHERE username=?');
if ($s) {
    $s->bind_param('sss', $clientIP, $lastPage, $username);
    $s->execute();
    $s->close();
}

// Profile and role (from the database)
$userData = [];
$s = $conn->prepare('SELECT username, email, profile_pic, role FROM users WHERE username=?');
if ($s) {
    $s->bind_param('s', $username);
    $s->execute();
    $userData = $s->get_result()->fetch_assoc() ?: [];
    $s->close();
}
$role        = isset($userData['role']) ? (string) $userData['role'] : '';
$profile_pic = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';
$homeLink    = 'Boss_dashboard.php';

// Notifications
$ready     = notify_ready($conn);
$tabs      = notify_tabs();
$tab       = notify_filters(['tab' => $_GET['tab'] ?? 'all'])['tab'];
if (!array_key_exists($tab, $tabs)) {
    $tab = 'all';
}
$initial   = ['items' => [], 'unread' => 0, 'counts' => [], 'page' => 1, 'has_more' => false];
$prefs     = [];
$loadError = false;
if ($ready) {
    try {
        notify_maybe_sweep($conn, $username, $role);
        if ($tab !== 'messages') {
            $initial = notify_list($conn, $username, notify_filters(['tab' => $tab]));
        } else {
            $initial['counts'] = notify_counts($conn, $username);
            $initial['unread'] = $initial['counts']['unread'];
        }
        $prefs = notify_prefs_get($conn, $username);
    } catch (Throwable $ex) {
        error_log('notifications.php: ' . $ex->getMessage());
        $loadError = true;
    }
}
$counts = ($initial['counts'] ?: []) + array_fill_keys(array_keys($tabs), 0);
$prefsReady = $ready && notify_prefs_ready($conn);

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$pageConfig = [
    'endpoint'   => '../actions/process_notifications.php',
    'tab'        => $tab,
    'tabs'       => $tabs,
    'groups'     => notify_day_groups(),
    'categories' => notify_categories(),
    'initial'    => $initial,
    'prefs'      => $prefs,
    'pageSize'   => NOTIFY_PAGE_SIZE,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= $e($csrfToken) ?>">
    <title>Notifications | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/notifications.css?v=<?= @filemtime(__DIR__ . '/../assets/css/notifications.css') ?: time() ?>">
<?= crm_head_assets() ?>
</head>
<body>

<header class="top-nav">
    <div class="nav-content">
        <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open navigation menu" aria-expanded="false">
            <i class="bi bi-list"></i>
        </button>
        <a href="<?= $e($homeLink) ?>" class="brand-logo">
            <img src="../assets/img/ITOL_logo.png" alt="ABS Logo" onerror="this.style.display='none'">
        </a>
        <div class="user-actions">
            <span class="welcome-text">Welcome back, <strong><?= $e($username) ?></strong></span>
            <?= crm_notification_bell() ?>
            <div class="profile-menu-container">
                <img src="<?= $e($profile_pic) ?>" alt="Profile" class="nav-profile-pic" onclick="toggleProfileMenu()">
                <div id="profileDropdown" class="profile-dropdown">
                    <a href="javascript:void(0)" onclick="openProfilePopup()"><i class="bi bi-person"></i> My Profile</a>
                    <a href="logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a>
                </div>
            </div>
        </div>
    </div>
</header>
<?php render_profile_modal($userData ?? []); ?>

<?php crm_sidebar(); ?>

<main class="dashboard-container">
<div class="main-content nt-page">

    <div class="nt-header">
        <div class="nt-header__text">
            <h1 class="nt-header__title"><i class="bi bi-bell" aria-hidden="true"></i> Notifications</h1>
            <p class="nt-header__sub">
                Student reminders, tasks and support replies in one place. New ones also show on the bell at the top of every page.
            </p>
        </div>
        <?php if ($ready): ?>
            <div class="nt-header__actions">
                <?php if ($prefsReady): ?>
                    <button type="button" class="nt-btn nt-btn--ghost" id="prefsBtn">
                        <i class="bi bi-sliders" aria-hidden="true"></i> Preferences
                    </button>
                <?php endif; ?>
                <button type="button" class="nt-btn nt-btn--primary" id="markAllBtn"<?= (int) $counts['unread'] === 0 ? ' disabled' : '' ?>>
                    <i class="bi bi-check2-all" aria-hidden="true"></i> Mark all read
                </button>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!$ready): ?>
        <section class="nt-card nt-setup" role="status">
            <span class="nt-setup__icon"><i class="bi bi-bell" aria-hidden="true"></i></span>
            <div>
                <h2 class="nt-setup__title">Notifications aren't set up yet</h2>
                <p>An admin needs to run the database update once:
                   <code>database/migrations/2026_12_25_notifications.sql</code>.
                   After that, everyone gets reminders about their students and tasks, and hears about support replies, here and on the bell.</p>
            </div>
        </section>
    <?php else: ?>
        <?php if ($loadError): ?>
            <div class="nt-notice nt-notice--error" role="alert">
                <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                <div><strong>Notifications couldn't be loaded.</strong> Refresh the page to try again.</div>
            </div>
        <?php endif; ?>

        <section class="nt-card nt-board" aria-labelledby="ntListTitle">
            <h2 class="nt-visually-hidden" id="ntListTitle">Your notifications</h2>
            <div class="nt-toolbar">
                <div class="nt-tabs" role="tablist" aria-label="Show">
                    <?php foreach ($tabs as $k => $label): ?>
                        <button type="button" role="tab" class="nt-tab<?= $k === $tab ? ' is-active' : '' ?>" id="ntab-<?= $e($k) ?>"
                                data-tab="<?= $e($k) ?>" aria-selected="<?= $k === $tab ? 'true' : 'false' ?>" aria-controls="ntPanel"
                                tabindex="<?= $k === $tab ? '0' : '-1' ?>">
                            <?= $e($label) ?>
                            <?php if ($k !== 'all' && $k !== 'messages'): ?>
                                <span class="nt-tab__count" data-count="<?= $e($k) ?>"<?= (int) $counts[$k] === 0 ? ' hidden' : '' ?>><?= (int) $counts[$k] ?></span>
                            <?php endif; ?>
                        </button>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="nt-icon-btn" id="refreshBtn" aria-label="Refresh notifications" title="Refresh">
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                </button>
            </div>

            <div id="ntPanel" role="tabpanel" aria-labelledby="ntab-<?= $e($tab) ?>">
                <div class="nt-list" id="ntList" aria-live="polite"></div>
                <div class="nt-foot" id="ntFoot">
                    <button type="button" class="nt-btn nt-btn--ghost" id="moreBtn" hidden>Show older</button>
                    <button type="button" class="nt-link-btn" id="clearReadBtn">
                        <i class="bi bi-trash3" aria-hidden="true"></i> Clear read notifications
                    </button>
                </div>
            </div>
        </section>
    <?php endif; ?>

</div>
</main>

<?php if ($ready && $prefsReady): ?>
<!-- Preferences -->
<div id="prefsModal" class="crm-modal nt-modal" hidden role="dialog" aria-modal="true" aria-labelledby="pmTitle">
    <form class="crm-modal__dialog nt-modal__dialog" id="prefsForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="pmTitle">Notification preferences</h2>
                <p class="crm-modal__subtitle">Choose what you want to hear about. Switching one off stops new ones; it doesn't remove the ones you have.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="pmError" role="alert" hidden></p>
            <div id="pmList"></div>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary" id="pmSave">Save preferences</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($ready): ?>
<script id="notificationsConfig" type="application/json"><?= json_encode($pageConfig, $jsonFlags) ?></script>
<?php endif; ?>

<script>
(function () {
  // Mobile menu
  const toggle = document.getElementById('menuToggle');
  const sidebar = document.querySelector('.sidebar');
  if (toggle && sidebar) {
    let overlay = document.getElementById('sidebarOverlay');
    if (!overlay) {
      overlay = document.createElement('div');
      overlay.id = 'sidebarOverlay';
      overlay.className = 'sidebar-overlay';
      document.body.appendChild(overlay);
    }
    function closeMenu() {
      sidebar.classList.remove('open');
      overlay.classList.remove('show');
      toggle.setAttribute('aria-expanded', 'false');
      document.body.classList.remove('menu-open');
    }
    function openMenu() {
      sidebar.classList.add('open');
      overlay.classList.add('show');
      toggle.setAttribute('aria-expanded', 'true');
      document.body.classList.add('menu-open');
    }
    toggle.addEventListener('click', function () {
      sidebar.classList.contains('open') ? closeMenu() : openMenu();
    });
    overlay.addEventListener('click', closeMenu);
    sidebar.querySelectorAll('a').forEach(function (a) { a.addEventListener('click', closeMenu); });
    window.addEventListener('resize', function () { if (window.innerWidth > 1200) closeMenu(); });
  }

  // Profile menu
  window.toggleProfileMenu = function () {
    var d = document.getElementById('profileDropdown');
    if (d) d.classList.toggle('show');
  };
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.profile-menu-container')) {
      var d = document.getElementById('profileDropdown');
      if (d) d.classList.remove('show');
    }
  });
})();
</script>
<?php if ($ready): ?>
<script>
(function () {
  'use strict';
  var cfgEl = document.getElementById('notificationsConfig');
  if (!cfgEl) return;
  var CFG = JSON.parse(cfgEl.textContent);
  var csrfMeta = document.querySelector('meta[name="csrf-token"]');
  var CSRF = csrfMeta ? csrfMeta.content : '';

  /* ── helpers ───────────────────────────────────────── */
  // Build elements with text only (never innerHTML with notification data).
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
  function icon(name) { return h('i', { class: 'bi ' + name, 'aria-hidden': 'true' }); }

  function api(data, opts) {
    var fd = data instanceof FormData ? data : new FormData();
    if (!(data instanceof FormData)) Object.keys(data).forEach(function (k) { fd.append(k, data[k] === null || data[k] === undefined ? '' : data[k]); });
    fd.set('csrf_token', CSRF);
    return fetch(CFG.endpoint, {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      keepalive: !!(opts && opts.keepalive),
      headers: { 'X-CSRF-Token': CSRF, 'Accept': 'application/json' }
    }).then(function (r) {
      return r.json().catch(function () {
        return { success: false, message: 'Unexpected answer from the server (' + r.status + '). Please try again.' };
      });
    }, function () {
      return { success: false, message: "Couldn't reach the server. Check your connection and try again." };
    });
  }

  function toast(msg, isError) {
    var t = document.getElementById('ntToast');
    if (!t) { t = h('div', { id: 'ntToast', class: 'nt-toast', role: 'status', 'aria-live': 'polite' }); document.body.appendChild(t); }
    t.textContent = '';
    t.classList.toggle('is-error', !!isError);
    t.append(icon(isError ? 'bi-exclamation-circle' : 'bi-check-circle'), h('span', { text: msg }));
    t.classList.add('show');
    clearTimeout(toast.timer);
    toast.timer = setTimeout(function () { t.classList.remove('show'); }, 3200);
  }

  /* ── state ─────────────────────────────────────────── */
  var listEl = document.getElementById('ntList');
  var panelEl = document.getElementById('ntPanel');
  var moreBtn = document.getElementById('moreBtn');
  var clearBtn = document.getElementById('clearReadBtn');
  var markAllBtn = document.getElementById('markAllBtn');
  var state = {
    tab: CFG.tab,
    items: CFG.initial.items || [],
    page: CFG.initial.page || 1,
    hasMore: !!CFG.initial.has_more,
    counts: CFG.initial.counts || {}
  };

  function applyCounts(counts, unread) {
    if (counts) state.counts = counts;
    document.querySelectorAll('[data-count]').forEach(function (el) {
      var n = state.counts[el.getAttribute('data-count')] || 0;
      el.textContent = n;
      el.hidden = n === 0;
    });
    var total = unread !== undefined ? unread : (state.counts.unread || 0);
    if (markAllBtn) markAllBtn.disabled = total === 0;
    if (window.CrmNotify) window.CrmNotify.setUnread(total);
  }

  /* ── rendering ─────────────────────────────────────── */
  function messagesCard() {
    return h('div', { class: 'nt-soon' }, [
      h('span', { class: 'nt-soon__icon' }, [icon('bi-chat-dots')]),
      h('div', null, [
        h('span', { class: 'nt-soon__chip', text: 'Coming in 2027' }),
        h('h3', { class: 'nt-soon__title', text: 'Team messaging is coming in 2027' }),
        h('p', { class: 'nt-soon__text', text: 'Soon you will be able to message colleagues and the team right here in the CRM. Messages will arrive in this tab and on the bell, alongside your other notifications.' }),
        h('p', { class: 'nt-soon__text nt-soon__text--muted', text: 'Until then, use support tickets for questions to the CRM team.' })
      ])
    ]);
  }

  function emptyState() {
    var texts = {
      all: ["You're all caught up", 'Reminders about your students and tasks, and replies to your support tickets, will show up here.'],
      unread: ['Nothing unread', 'Everything has been read. Nice work.'],
      students: ['No student notifications', 'Deadline reminders, placements and students with no progress show up here.'],
      tasks: ['No task notifications', 'Tasks given to you, tasks due today and overdue tasks show up here.'],
      support: ['No support notifications', 'Replies and status changes on support tickets show up here.']
    };
    var t = texts[state.tab] || texts.all;
    return h('div', { class: 'nt-empty' }, [
      h('span', { class: 'nt-empty__icon' }, [icon(state.tab === 'unread' ? 'bi-check2-all' : 'bi-bell')]),
      h('p', { class: 'nt-empty__title', text: t[0] }),
      h('p', { class: 'nt-empty__sub', text: t[1] })
    ]);
  }

  function itemEl(n) {
    var titleEl = n.url
      ? h('a', { class: 'nt-item__title', href: n.url, 'data-open': n.id, text: n.title })
      : h('span', { class: 'nt-item__title', text: n.title });
    var meta = [n.time, n.type_label];
    if (n.actor) meta.push('by ' + n.actor);
    return h('li', { class: 'nt-item nt-item--' + n.category + (n.unread ? ' is-unread' : ''), 'data-id': n.id }, [
      h('span', { class: 'nt-item__icon' }, [icon(n.icon || 'bi-bell')]),
      h('div', { class: 'nt-item__main' }, [
        titleEl,
        n.body ? h('p', { class: 'nt-item__body', text: n.body }) : null,
        h('p', { class: 'nt-item__meta', title: n.created_at }, [
          n.unread ? h('span', { class: 'nt-item__new', text: 'New' }) : null,
          meta.filter(Boolean).join(' · ')
        ])
      ]),
      h('div', { class: 'nt-item__actions' }, [
        n.unread ? h('button', { type: 'button', class: 'nt-icon-btn nt-icon-btn--sm', 'data-act': 'read', 'aria-label': 'Mark as read: ' + n.title, title: 'Mark as read' }, [icon('bi-check2')]) : null,
        h('button', { type: 'button', class: 'nt-icon-btn nt-icon-btn--sm nt-icon-btn--danger', 'data-act': 'delete', 'aria-label': 'Remove: ' + n.title, title: 'Remove' }, [icon('bi-trash3')])
      ])
    ]);
  }

  function render() {
    listEl.textContent = '';
    if (state.tab === 'messages') {
      listEl.appendChild(messagesCard());
    }
    var items = state.items;
    if (!items.length) {
      if (state.tab !== 'messages') listEl.appendChild(emptyState());
    } else {
      var groups = {};
      items.forEach(function (n) { (groups[n.group] = groups[n.group] || []).push(n); });
      Object.keys(CFG.groups).forEach(function (g) {
        if (!groups[g]) return;
        var ul = h('ul', { class: 'nt-items' });
        groups[g].forEach(function (n) { ul.appendChild(itemEl(n)); });
        listEl.appendChild(h('section', { class: 'nt-group', 'aria-label': CFG.groups[g] }, [
          h('h3', { class: 'nt-group__title', text: CFG.groups[g] }),
          ul
        ]));
      });
    }
    moreBtn.hidden = !state.hasMore;
    clearBtn.hidden = state.tab === 'messages' || !state.items.length;
    document.getElementById('ntFoot').hidden = moreBtn.hidden && clearBtn.hidden;
  }

  var seq = 0;
  function load(append) {
    var mine = ++seq;
    if (state.tab === 'messages') {
      // Nothing to fetch yet (2027); keep the counts fresh.
      state.items = []; state.hasMore = false; render();
      return api({ action: 'list', tab: 'messages', limit: 50 }).then(function (res) {
        if (mine !== seq || !res.success) return;
        state.items = res.items || [];
        applyCounts(res.counts, res.unread);
        render();
      });
    }
    var page = append ? state.page + 1 : 1;
    listEl.setAttribute('aria-busy', 'true');
    return api({ action: 'list', tab: state.tab, page: page, limit: CFG.pageSize }).then(function (res) {
      if (mine !== seq) return;
      listEl.removeAttribute('aria-busy');
      if (!res.success) {
        if (!append) listEl.textContent = '';
        listEl.appendChild(h('p', { class: 'nt-inline-error', role: 'alert' }, [icon('bi-exclamation-circle'), ' ' + (res.message || 'Notifications could not be loaded.')]));
        return;
      }
      state.items = append ? state.items.concat(res.items) : res.items;
      state.page = res.page;
      state.hasMore = res.has_more;
      applyCounts(res.counts, res.unread);
      render();
    });
  }

  /* ── tabs ──────────────────────────────────────────── */
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.nt-tab'));
  function selectTab(tab, focus) {
    tabs.forEach(function (t) {
      var on = t === tab;
      t.classList.toggle('is-active', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
    });
    if (focus) tab.focus();
    panelEl.setAttribute('aria-labelledby', tab.id);
    state.tab = tab.getAttribute('data-tab');
    try {
      var u = new URL(window.location.href);
      if (state.tab === 'all') u.searchParams.delete('tab'); else u.searchParams.set('tab', state.tab);
      history.replaceState(null, '', u.pathname + u.search);
    } catch (e) { /* ignore */ }
    load(false);
  }
  tabs.forEach(function (tab, i) {
    tab.addEventListener('click', function () { if (!tab.classList.contains('is-active')) selectTab(tab, false); });
    tab.addEventListener('keydown', function (e) {
      var j = null;
      if (e.key === 'ArrowRight') j = (i + 1) % tabs.length;
      else if (e.key === 'ArrowLeft') j = (i - 1 + tabs.length) % tabs.length;
      else if (e.key === 'Home') j = 0;
      else if (e.key === 'End') j = tabs.length - 1;
      if (j !== null) { e.preventDefault(); selectTab(tabs[j], true); }
    });
  });

  /* ── item actions ──────────────────────────────────── */
  function findItem(id) { return state.items.filter(function (n) { return n.id === id; })[0]; }

  listEl.addEventListener('click', function (e) {
    var li = e.target.closest('.nt-item');
    if (!li) return;
    var id = +li.getAttribute('data-id');
    var item = findItem(id);
    if (!item) return;

    var link = e.target.closest('[data-open]');
    if (link) {
      if (!item.unread) return;
      var newTab = e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1;
      var done = api({ action: 'mark_read', ids: id }, { keepalive: true });
      item.unread = false;
      if (newTab) { done.then(function (res) { if (res.success) applyCounts(res.counts, res.unread); }); render(); return; }
      e.preventDefault();
      var href = link.getAttribute('href');
      var t = setTimeout(function () { window.location.href = href; }, 800);
      done.then(function () { clearTimeout(t); window.location.href = href; });
      return;
    }

    var btn = e.target.closest('[data-act]');
    if (!btn) return;
    btn.disabled = true;
    var act = btn.getAttribute('data-act');
    if (act === 'read') {
      api({ action: 'mark_read', ids: id }).then(function (res) {
        if (!res.success) { btn.disabled = false; toast(res.message || 'Could not mark it as read.', true); return; }
        item.unread = false;
        if (state.tab === 'unread') state.items = state.items.filter(function (n) { return n.id !== id; });
        applyCounts(res.counts, res.unread);
        render();
        var next = listEl.querySelector('[data-id="' + id + '"] [data-act="delete"]') || listEl.querySelector('.nt-item [data-act]');
        if (next) next.focus();
      });
    } else if (act === 'delete') {
      api({ action: 'delete', ids: id }).then(function (res) {
        if (!res.success) { btn.disabled = false; toast(res.message || 'Could not remove it.', true); return; }
        var idx = state.items.indexOf(item);
        state.items = state.items.filter(function (n) { return n.id !== id; });
        applyCounts(res.counts, res.unread);
        render();
        toast('Notification removed.');
        var rows = listEl.querySelectorAll('.nt-item');
        var focusRow = rows[Math.min(idx, rows.length - 1)];
        var f = focusRow ? focusRow.querySelector('[data-act]') : document.getElementById('refreshBtn');
        if (f) f.focus();
      });
    }
  });

  if (markAllBtn) {
    markAllBtn.addEventListener('click', function () {
      markAllBtn.disabled = true;
      api({ action: 'mark_all_read' }).then(function (res) {
        if (!res.success) { markAllBtn.disabled = false; toast(res.message || 'Could not mark them as read.', true); return; }
        toast(res.message || 'All marked as read.');
        applyCounts(res.counts, res.unread);
        load(false);
      });
    });
  }

  clearBtn.addEventListener('click', function () {
    clearBtn.disabled = true;
    api({ action: 'clear_read' }).then(function (res) {
      clearBtn.disabled = false;
      if (!res.success) { toast(res.message || 'Could not clear them.', true); return; }
      toast(res.message || 'Cleared.');
      applyCounts(res.counts, res.unread);
      load(false);
    });
  });

  moreBtn.addEventListener('click', function () {
    moreBtn.disabled = true;
    load(true).then(function () { moreBtn.disabled = false; });
  });
  document.getElementById('refreshBtn').addEventListener('click', function () {
    load(false);
    if (window.CrmNotify) window.CrmNotify.refresh();
  });

  // The bell's "Mark all read" changes this list too.
  document.addEventListener('crm-notify-changed', function () { load(false); });

  /* ── preferences ───────────────────────────────────── */
  var prefsBtn = document.getElementById('prefsBtn');
  var prefsForm = document.getElementById('prefsForm');
  if (prefsBtn && prefsForm) {
    var pmList = document.getElementById('pmList');
    var pmError = document.getElementById('pmError');
    var pmSave = document.getElementById('pmSave');

    var renderPrefs = function (prefs) {
      pmList.textContent = '';
      Object.keys(CFG.categories).forEach(function (cat) {
        var rows = prefs.filter(function (p) { return p.category === cat; });
        if (!rows.length) return;
        var fs = h('fieldset', { class: 'nt-prefs__group' }, [h('legend', { text: CFG.categories[cat].label })]);
        rows.forEach(function (p) {
          var id = 'pref-' + p.type;
          var input = h('input', {
            type: 'checkbox', role: 'switch', id: id, name: 'prefs[' + p.type + ']', value: '1',
            class: 'nt-switch__input', 'aria-describedby': id + '-desc', disabled: !p.available
          });
          input.checked = !!p.enabled;
          fs.appendChild(h('div', { class: 'nt-pref' + (p.available ? '' : ' is-soon') }, [
            h('span', { class: 'nt-pref__icon' }, [icon(p.icon)]),
            h('label', { class: 'nt-pref__text', for: id }, [
              h('span', { class: 'nt-pref__label' }, [p.label, p.available ? null : h('span', { class: 'nt-soon__chip nt-soon__chip--sm', text: '2027' })]),
              h('span', { class: 'nt-pref__desc', id: id + '-desc', text: p.description })
            ]),
            h('span', { class: 'nt-switch' }, [input, h('span', { class: 'nt-switch__track', 'aria-hidden': 'true' })])
          ]));
        });
        pmList.appendChild(fs);
      });
    };

    prefsBtn.addEventListener('click', function () {
      pmError.hidden = true;
      renderPrefs(CFG.prefs || []);
      CrmModal.open('prefsModal');
      api({ action: 'prefs_get' }).then(function (res) {
        if (res.success) { CFG.prefs = res.prefs; renderPrefs(res.prefs); }
      });
    });

    prefsForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var fd = new FormData();
      fd.append('action', 'prefs_save');
      (CFG.prefs || []).forEach(function (p) {
        if (!p.available) return;
        var input = document.getElementById('pref-' + p.type);
        fd.append('prefs[' + p.type + ']', input && input.checked ? '1' : '0');
      });
      pmSave.disabled = true;
      api(fd).then(function (res) {
        pmSave.disabled = false;
        if (!res.success) { pmError.textContent = res.message || 'Preferences could not be saved.'; pmError.hidden = false; return; }
        CFG.prefs = res.prefs;
        CrmModal.close('prefsModal');
        toast(res.message || 'Preferences saved.');
      });
    });
  }

  render();
  applyCounts(state.counts, state.counts.unread || 0);
})();
</script>
<?php endif; ?>
</body>
</html>
