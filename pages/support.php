<?php
/**
 * Contact Support.
 *
 * Staff: send a ticket, then follow its status and replies under "My tickets".
 * Boss:  a support inbox with every ticket (status tabs, category and search
 *        filters), replies and status changes; bosses can send tickets too.
 *
 * Tickets are saved in support_tickets / support_ticket_replies through
 * actions/process_support.php, which checks every permission again.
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
require_once __DIR__ . '/../includes/support.php';

if (!isset($conn) || !$conn) {
    abort(503, 'Database connection unavailable.');
}

$csrfToken = CsrfToken::generate();

/*
 Rate limiting: 100 requests per 60 seconds per user (same as the other pages;
 10 was too low for a page people reload while waiting for a reply).
*/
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
$isBoss      = support_is_boss($userData['role'] ?? null);
$profile_pic = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';
$homeLink    = 'Boss_dashboard.php';

// Tickets
$ready   = support_schema_ready($conn);
$initial = ['tickets' => [], 'counts' => []];
$loadError = false;
if ($ready) {
    try {
        $initial = support_list($conn, $username, $isBoss, support_inbox_filters([]));
    } catch (Throwable $e) {
        error_log('support.php: ' . $e->getMessage());
        $loadError = true;
    }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$pageConfig = [
    'isBoss'     => $isBoss,
    'username'   => $username,
    'ready'      => $ready,
    'endpoint'   => '../actions/process_support.php',
    'categories' => support_categories(),
    'priorities' => support_priorities(),
    'statuses'   => support_statuses(),
    'limits'     => [
        'subjectMin' => SUPPORT_SUBJECT_MIN, 'subjectMax' => SUPPORT_SUBJECT_MAX,
        'messageMin' => SUPPORT_MESSAGE_MIN, 'messageMax' => SUPPORT_MESSAGE_MAX,
        'replyMax'   => SUPPORT_REPLY_MAX,
    ],
    'initial'    => $initial,
];

/** The new-ticket form fields (inline card for staff, popup for bosses). */
function support_form_fields(string $prefix): void
{
    $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    ?>
    <div class="sp-field">
        <label for="<?= $prefix ?>Subject">Subject</label>
        <input type="text" id="<?= $prefix ?>Subject" name="subject" maxlength="<?= SUPPORT_SUBJECT_MAX ?>"
               placeholder="e.g. Can't open a contact's profile" autocomplete="off" required
               aria-describedby="<?= $prefix ?>SubjectError">
        <p class="sp-field__error" id="<?= $prefix ?>SubjectError" data-error-for="subject" hidden></p>
    </div>
    <div class="sp-field-row">
        <div class="sp-field">
            <label for="<?= $prefix ?>Category">Category</label>
            <select id="<?= $prefix ?>Category" name="category" required aria-describedby="<?= $prefix ?>CategoryError">
                <option value="" selected disabled>Choose a category…</option>
                <?php foreach (support_categories() as $k => $label): ?>
                    <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="sp-field__error" id="<?= $prefix ?>CategoryError" data-error-for="category" hidden></p>
        </div>
        <div class="sp-field">
            <label for="<?= $prefix ?>Priority">Priority</label>
            <select id="<?= $prefix ?>Priority" name="priority" aria-describedby="<?= $prefix ?>PriorityError">
                <?php foreach (support_priorities() as $k => $label): ?>
                    <option value="<?= $e($k) ?>"<?= $k === 'normal' ? ' selected' : '' ?>><?= $e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="sp-field__error" id="<?= $prefix ?>PriorityError" data-error-for="priority" hidden></p>
        </div>
    </div>
    <div class="sp-field">
        <label for="<?= $prefix ?>Message">What's happening?</label>
        <textarea id="<?= $prefix ?>Message" name="message" rows="6" maxlength="<?= SUPPORT_MESSAGE_MAX ?>" required
                  placeholder="What were you trying to do, what happened instead, and which page were you on?"
                  aria-describedby="<?= $prefix ?>MessageHint <?= $prefix ?>MessageError"></textarea>
        <div class="sp-field__meta">
            <span class="sp-field__hint" id="<?= $prefix ?>MessageHint">At least <?= SUPPORT_MESSAGE_MIN ?> characters.</span>
            <span class="sp-counter" data-counter-for="<?= $prefix ?>Message">0 / <?= SUPPORT_MESSAGE_MAX ?></span>
        </div>
        <p class="sp-field__error" id="<?= $prefix ?>MessageError" data-error-for="message" hidden></p>
    </div>
    <input type="hidden" name="page_url" value="">
    <?php
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= $e($csrfToken) ?>">
    <title>Support | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/support.css?v=<?= @filemtime(__DIR__ . '/../assets/css/support.css') ?: time() ?>">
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

<aside class="sidebar">
<?php
$nav = [
    ['Boss_dashboard.php', 'bi-speedometer2', 'Dashboard'],
    ['ATS_dashboard.php', 'bi-kanban', 'ATS System'],
    ['contacts.php', 'bi-person-rolodex', 'Contacts'],
    ['reports.php', 'bi-bar-chart-line', 'Reports'],
    ['settings.php', 'bi-gear', 'Settings'],
];
foreach ($nav as [$href, $icon, $label]):
    $active = (basename($_SERVER['PHP_SELF']) === $href) ? 'active' : '';
?>
    <a href="<?= $href ?>" class="<?= $active ?> sidebar-item">
        <i class="bi <?= $icon ?>"></i><span><?= $label ?></span>
    </a>
<?php endforeach; ?>
    <div class="sidebar-support">
        <h6>Need Help?</h6>
        <p>Contact support team</p>
        <a href="support.php" class="support-btn">Contact Support</a>
    </div>
</aside>

<main class="dashboard-container">
<div class="main-content sp-page<?= $isBoss ? ' sp-page--boss' : '' ?>">

    <div class="sp-header">
        <div>
            <h1 class="sp-header__title"><i class="bi bi-headset" aria-hidden="true"></i> Support</h1>
            <p class="sp-header__sub">
                <?= $isBoss
                    ? 'Every ticket from the team in one place. Reply, and mark tickets In progress or Resolved.'
                    : 'Tell us what went wrong or what you need. Replies from the team show up under My tickets.' ?>
            </p>
        </div>
        <?php if ($isBoss && $ready): ?>
            <button type="button" class="sp-btn sp-btn--primary" id="newTicketBtn">
                <i class="bi bi-plus-lg" aria-hidden="true"></i> New ticket
            </button>
        <?php endif; ?>
    </div>

    <?php if (!$ready): ?>
        <div class="sp-notice sp-notice--warn" role="status">
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
            <div>
                <strong><?= $e(SUPPORT_NOT_SET_UP) ?></strong>
                <p>Run <code>database/migrations/2026_12_22_departments_support_audit.sql</code>, then <code>database/migrations/2026_12_23_upgrade_old_support_tickets.sql</code>. Until then tickets can't be sent or saved.</p>
            </div>
        </div>
    <?php elseif ($loadError): ?>
        <div class="sp-notice sp-notice--error" role="alert">
            <i class="bi bi-exclamation-octagon" aria-hidden="true"></i>
            <div><strong>Tickets couldn't be loaded.</strong> <p>Refresh the page to try again.</p></div>
        </div>
    <?php endif; ?>

    <div class="sp-layout">
        <div class="sp-main">
        <?php if ($ready && !$isBoss): ?>
            <section class="sp-card" aria-labelledby="newTicketTitle">
                <div class="sp-card__head">
                    <div>
                        <h2 class="sp-card__title" id="newTicketTitle"><i class="bi bi-pencil-square" aria-hidden="true"></i> New ticket</h2>
                        <p class="sp-card__sub">The more detail you give, the quicker it can be sorted.</p>
                    </div>
                </div>
                <form id="ticketForm" class="sp-form" novalidate>
                    <?php support_form_fields('tf'); ?>
                    <div class="sp-form__actions">
                        <button type="submit" class="sp-btn sp-btn--primary" id="ticketSubmit">
                            <i class="bi bi-send" aria-hidden="true"></i> Send ticket
                        </button>
                        <p class="sp-form__status" id="ticketStatus" role="status" aria-live="polite" hidden></p>
                    </div>
                </form>
            </section>
        <?php endif; ?>

        <?php if ($ready): ?>
            <section class="sp-card" aria-labelledby="listTitle">
                <div class="sp-card__head">
                    <div>
                        <h2 class="sp-card__title" id="listTitle">
                            <?php if ($isBoss): ?>
                                <i class="bi bi-inbox" aria-hidden="true"></i> Support inbox
                            <?php else: ?>
                                <i class="bi bi-ticket-detailed" aria-hidden="true"></i> My tickets
                            <?php endif; ?>
                        </h2>
                        <p class="sp-card__sub"><?= $isBoss ? 'Urgent and open tickets first.' : 'Most recently updated first. Click a ticket to see replies.' ?></p>
                    </div>
                    <button type="button" class="sp-icon-btn" id="refreshBtn" aria-label="Refresh tickets" title="Refresh">
                        <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                    </button>
                </div>

                <?php if ($isBoss): ?>
                    <div class="sp-tabs" role="tablist" aria-label="Ticket status">
                        <?php foreach (['active' => 'Needs action', 'open' => 'Open', 'in_progress' => 'In progress', 'resolved' => 'Resolved', 'closed' => 'Closed', 'all' => 'All'] as $k => $label): ?>
                            <button type="button" role="tab" class="sp-tab<?= $k === 'active' ? ' is-active' : '' ?>"
                                    data-status="<?= $e($k) ?>" aria-selected="<?= $k === 'active' ? 'true' : 'false' ?>">
                                <?= $e($label) ?> <span class="sp-tab__count" data-count="<?= $e($k) ?>"><?= (int) ($initial['counts'][$k] ?? 0) ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <form class="sp-filters" id="inboxFilters" role="search" onsubmit="return false">
                        <div class="sp-search">
                            <i class="bi bi-search" aria-hidden="true"></i>
                            <input type="search" id="filterQ" placeholder="Search subject or username" aria-label="Search subject or username" maxlength="100">
                        </div>
                        <select id="filterCategory" aria-label="Category">
                            <option value="">All categories</option>
                            <?php foreach (support_categories() as $k => $label): ?>
                                <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                <?php endif; ?>

                <div class="sp-list" id="ticketList" aria-live="polite" data-role="<?= $isBoss ? 'boss' : 'staff' ?>"></div>
            </section>
        <?php endif; ?>
        </div>

        <aside class="sp-side">
            <section class="sp-card sp-card--help" aria-labelledby="quickHelpTitle">
                <h2 class="sp-card__title" id="quickHelpTitle"><i class="bi bi-lightbulb" aria-hidden="true"></i> Quick help</h2>
                <ul class="sp-help">
                    <li>
                        <span class="sp-help__icon"><i class="bi bi-windows" aria-hidden="true"></i></span>
                        <div>
                            <strong>Windows desktop app</strong>
                            <p>Use the CRM from your Windows desktop. <a href="/download/windows/app">Download the Windows app</a></p>
                        </div>
                    </li>
                    <li>
                        <span class="sp-help__icon"><i class="bi bi-key" aria-hidden="true"></i></span>
                        <div>
                            <strong>Forgotten your password?</strong>
                            <p>Ask a boss to reset it for you in Settings.</p>
                        </div>
                    </li>
                    <li>
                        <span class="sp-help__icon"><i class="bi bi-person-vcard" aria-hidden="true"></i></span>
                        <div>
                            <strong>Problem with a contact?</strong>
                            <p>Include the contact's Profile ID in your ticket so it can be found quickly.</p>
                        </div>
                    </li>
                    <li>
                        <span class="sp-help__icon"><i class="bi bi-chat-left-text" aria-hidden="true"></i></span>
                        <div>
                            <strong>Following up</strong>
                            <p>Reply on the ticket itself rather than opening a new one, so the whole conversation stays together.</p>
                        </div>
                    </li>
                </ul>
            </section>

            <?php if ($ready): ?>
            <section class="sp-card sp-card--status" aria-labelledby="statusGuideTitle">
                <h2 class="sp-card__title" id="statusGuideTitle"><i class="bi bi-info-circle" aria-hidden="true"></i> What the statuses mean</h2>
                <dl class="sp-status-guide">
                    <div><dt><span class="sp-badge sp-badge--open">Open</span></dt><dd>Received, waiting to be picked up.</dd></div>
                    <div><dt><span class="sp-badge sp-badge--in_progress">In progress</span></dt><dd>Someone is working on it.</dd></div>
                    <div><dt><span class="sp-badge sp-badge--resolved">Resolved</span></dt><dd>Sorted. Reply if it isn't, and it reopens.</dd></div>
                    <div><dt><span class="sp-badge sp-badge--closed">Closed</span></dt><dd>Finished with. Reply to reopen it.</dd></div>
                </dl>
            </section>
            <?php endif; ?>
        </aside>
    </div>

</div>
</main>

<?php if ($ready): ?>
<!-- Ticket detail -->
<div id="ticketModal" class="crm-modal sp-modal" hidden role="dialog" aria-modal="true" aria-labelledby="tmTitle">
    <div class="crm-modal__dialog sp-modal__dialog">
        <div class="crm-modal__header">
            <div class="sp-modal__headtext">
                <p class="sp-modal__ref" id="tmRef"></p>
                <h2 class="crm-modal__title" id="tmTitle">Ticket</h2>
                <div class="sp-modal__badges" id="tmBadges"></div>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="tmError" role="alert" hidden></p>
            <div class="sp-loading" id="tmLoading"><span class="sp-spinner" aria-hidden="true"></span> Loading ticket…</div>

            <?php if ($isBoss): ?>
            <div class="sp-status-bar" id="tmStatusBar" hidden>
                <label for="tmStatus">Status</label>
                <select id="tmStatus">
                    <?php foreach (support_statuses() as $k => $label): ?>
                        <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="sp-status-bar__note" id="tmStatusNote" role="status" aria-live="polite"></span>
            </div>
            <?php endif; ?>

            <ol class="sp-thread" id="tmThread" aria-label="Conversation"></ol>
        </div>
        <form class="crm-modal__footer sp-reply" id="tmReplyForm" novalidate hidden>
            <div class="crm-field sp-reply__field">
                <label for="tmReply">Reply</label>
                <textarea id="tmReply" name="message" rows="3" maxlength="<?= SUPPORT_REPLY_MAX ?>" placeholder="Write a reply…"></textarea>
                <div class="sp-field__meta">
                    <span class="sp-field__hint" id="tmReplyHint"></span>
                    <span class="sp-counter" data-counter-for="tmReply">0 / <?= SUPPORT_REPLY_MAX ?></span>
                </div>
            </div>
            <div class="sp-reply__actions">
                <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Close</button>
                <button type="submit" class="crm-btn crm-btn--primary" id="tmReplyBtn"><i class="bi bi-send" aria-hidden="true"></i> Send reply</button>
            </div>
        </form>
    </div>
</div>

<?php if ($isBoss): ?>
<!-- New ticket (boss) -->
<div id="newTicketModal" class="crm-modal sp-modal" hidden role="dialog" aria-modal="true" aria-labelledby="ntTitle">
    <form class="crm-modal__dialog sp-modal__dialog sp-form" id="ticketForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="ntTitle">New ticket</h2>
                <p class="crm-modal__subtitle">Log an issue so it's tracked with the others.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <?php support_form_fields('nt'); ?>
            <p class="sp-form__status" id="ticketStatus" role="status" aria-live="polite" hidden></p>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary" id="ticketSubmit"><i class="bi bi-send" aria-hidden="true"></i> Send ticket</button>
        </div>
    </form>
</div>
<?php endif; ?>

<script id="supportConfig" type="application/json"><?= json_encode($pageConfig, $jsonFlags) ?></script>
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
  var cfgEl = document.getElementById('supportConfig');
  if (!cfgEl) return;
  var CFG = JSON.parse(cfgEl.textContent);
  var csrfMeta = document.querySelector('meta[name="csrf-token"]');
  var CSRF = csrfMeta ? csrfMeta.content : '';
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

  /* ── helpers ───────────────────────────────────────── */
  // Build elements with text only (never innerHTML with ticket data).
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

  // "2026-12-21 14:05:00" (server time) → "21 Dec 2026, 14:05", no time-zone guessing.
  function fmtDate(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s || '');
    if (!m) return s || '';
    return (+m[3]) + ' ' + MONTHS[+m[2] - 1] + ' ' + m[1] + ', ' + m[4] + ':' + m[5];
  }
  function fmtShort(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s || '');
    if (!m) return s || '';
    var now = new Date();
    var sameDay = now.getFullYear() === +m[1] && now.getMonth() + 1 === +m[2] && now.getDate() === +m[3];
    if (sameDay) return 'Today, ' + m[4] + ':' + m[5];
    return (+m[3]) + ' ' + MONTHS[+m[2] - 1] + (now.getFullYear() === +m[1] ? '' : ' ' + m[1]);
  }

  function badge(kind, key, label) {
    return h('span', { class: 'sp-badge sp-badge--' + key, text: label });
  }
  function priorityBadge(t) {
    return h('span', { class: 'sp-prio sp-prio--' + t.priority }, [h('span', { class: 'sp-prio__dot', 'aria-hidden': 'true' }), t.priority_label]);
  }

  function api(data) {
    var fd = data instanceof FormData ? data : new FormData();
    if (!(data instanceof FormData)) Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    fd.set('csrf_token', CSRF);
    return fetch(CFG.endpoint, {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: { 'X-CSRF-Token': CSRF, 'Accept': 'application/json' }
    }).then(function (r) {
      return r.json().catch(function () {
        return { success: false, message: 'Unexpected answer from the server (' + r.status + '). Please try again.' };
      });
    }, function () {
      return { success: false, message: "Couldn't reach the server. Check your connection and try again." };
    });
  }

  function wireCounter(textarea, max) {
    var counter = document.querySelector('[data-counter-for="' + textarea.id + '"]');
    if (!counter) return function () {};
    function update() {
      var n = textarea.value.length;
      counter.textContent = n + ' / ' + max;
      counter.classList.toggle('is-near', n > max * 0.9);
    }
    textarea.addEventListener('input', update);
    update();
    return update;
  }

  /* ── list ──────────────────────────────────────────── */
  var listEl = document.getElementById('ticketList');
  var state = { status: 'active', category: '', q: '', tickets: CFG.initial.tickets || [] };

  function emptyState() {
    var text, sub;
    if (CFG.isBoss) {
      var filtered = state.q || state.category;
      text = filtered ? 'No tickets match these filters.' : (state.status === 'active' ? 'Nothing waiting. All caught up.' : 'No tickets here.');
      sub = filtered ? 'Try a different search or category.' : '';
    } else {
      text = "You haven't sent any tickets yet.";
      sub = 'When you do, they appear here with their status and replies.';
    }
    return h('div', { class: 'sp-empty' }, [
      h('span', { class: 'sp-empty__icon' }, [icon(CFG.isBoss ? 'bi-inbox' : 'bi-ticket-detailed')]),
      h('p', { class: 'sp-empty__title', text: text }),
      sub ? h('p', { class: 'sp-empty__sub', text: sub }) : null
    ]);
  }

  function renderList() {
    listEl.textContent = '';
    if (!state.tickets.length) { listEl.appendChild(emptyState()); return; }

    if (CFG.isBoss) {
      var table = h('table', { class: 'sp-table' }, [
        h('thead', null, [h('tr', null, [
          h('th', { scope: 'col', text: 'Ticket' }),
          h('th', { scope: 'col', text: 'From' }),
          h('th', { scope: 'col', text: 'Priority' }),
          h('th', { scope: 'col', text: 'Status' }),
          h('th', { scope: 'col', text: 'Updated' })
        ])])
      ]);
      var tbody = h('tbody');
      state.tickets.forEach(function (t) {
        var open = h('button', { type: 'button', class: 'sp-link', 'data-ticket': t.id }, [t.subject]);
        tbody.appendChild(h('tr', { class: 'sp-row', 'data-ticket': t.id }, [
          h('td', { class: 'sp-table__subject', 'data-label': 'Ticket' }, [
            open,
            h('span', { class: 'sp-meta' }, [
              '#' + t.id + ' · ' + t.category_label,
              t.reply_count ? h('span', { class: 'sp-meta__replies' }, [icon('bi-chat-left-text'), ' ' + t.reply_count]) : null
            ])
          ]),
          h('td', { 'data-label': 'From' }, [h('span', { class: 'sp-user', text: t.username })]),
          h('td', { 'data-label': 'Priority' }, [priorityBadge(t)]),
          h('td', { 'data-label': 'Status' }, [badge('status', t.status, t.status_label)]),
          h('td', { 'data-label': 'Updated', class: 'sp-table__date', title: fmtDate(t.updated_at), text: fmtShort(t.updated_at) })
        ]));
      });
      table.appendChild(tbody);
      listEl.appendChild(h('div', { class: 'sp-table-wrap' }, [table]));
    } else {
      var ul = h('ul', { class: 'sp-tickets' });
      state.tickets.forEach(function (t) {
        ul.appendChild(h('li', null, [
          h('button', { type: 'button', class: 'sp-ticket', 'data-ticket': t.id }, [
            h('span', { class: 'sp-ticket__main' }, [
              h('span', { class: 'sp-ticket__subject', text: t.subject }),
              h('span', { class: 'sp-meta' }, [
                '#' + t.id + ' · ' + t.category_label,
                t.reply_count ? h('span', { class: 'sp-meta__replies' }, [icon('bi-chat-left-text'), ' ' + t.reply_count + (t.reply_count === 1 ? ' reply' : ' replies')]) : null
              ])
            ]),
            h('span', { class: 'sp-ticket__side' }, [
              priorityBadge(t),
              badge('status', t.status, t.status_label),
              h('span', { class: 'sp-ticket__date', title: 'Last updated ' + fmtDate(t.updated_at), text: fmtShort(t.updated_at) })
            ]),
            h('span', { class: 'sp-ticket__chev', 'aria-hidden': 'true' }, [icon('bi-chevron-right')])
          ])
        ]));
      });
      listEl.appendChild(ul);
    }
  }

  function renderCounts(counts) {
    if (!counts) return;
    document.querySelectorAll('[data-count]').forEach(function (el) {
      el.textContent = counts[el.getAttribute('data-count')] || 0;
    });
  }

  var listSeq = 0;
  function loadList() {
    var seq = ++listSeq;
    listEl.setAttribute('aria-busy', 'true');
    return api({ action: 'list', status: state.status, category: state.category, q: state.q }).then(function (res) {
      if (seq !== listSeq) return;
      listEl.removeAttribute('aria-busy');
      if (!res.success) {
        listEl.textContent = '';
        listEl.appendChild(h('p', { class: 'sp-inline-error', role: 'alert' }, [icon('bi-exclamation-circle'), ' ' + (res.message || 'Tickets could not be loaded.')]));
        return;
      }
      state.tickets = res.tickets;
      renderCounts(res.counts);
      renderList();
    });
  }

  listEl.addEventListener('click', function (e) {
    var target = e.target.closest('[data-ticket]');
    if (target) openTicket(+target.getAttribute('data-ticket'));
  });
  document.getElementById('refreshBtn').addEventListener('click', loadList);

  if (CFG.isBoss) {
    document.querySelectorAll('.sp-tab').forEach(function (tab) {
      tab.addEventListener('click', function () {
        document.querySelectorAll('.sp-tab').forEach(function (t) {
          t.classList.toggle('is-active', t === tab);
          t.setAttribute('aria-selected', t === tab ? 'true' : 'false');
        });
        state.status = tab.getAttribute('data-status');
        loadList();
      });
    });
    var qTimer;
    document.getElementById('filterQ').addEventListener('input', function (e) {
      clearTimeout(qTimer);
      var v = e.target.value.trim();
      qTimer = setTimeout(function () { state.q = v; loadList(); }, 250);
    });
    document.getElementById('filterCategory').addEventListener('change', function (e) {
      state.category = e.target.value;
      loadList();
    });
  }

  renderList();
  renderCounts(CFG.initial.counts);

  /* ── new ticket ────────────────────────────────────── */
  var form = document.getElementById('ticketForm');
  if (form) {
    var submitBtn = document.getElementById('ticketSubmit');
    var statusEl = document.getElementById('ticketStatus');
    var msgArea = form.querySelector('textarea[name="message"]');
    var updateCounter = wireCounter(msgArea, CFG.limits.messageMax);

    // Which page they came from (only a path on this site).
    try {
      if (document.referrer) {
        var ref = new URL(document.referrer);
        if (ref.origin === location.origin && ref.pathname !== location.pathname) {
          form.elements.page_url.value = (ref.pathname + ref.search).slice(0, 255);
        }
      }
    } catch (err) { /* ignore */ }

    var setFieldError = function (name, msg) {
      var field = form.elements[name];
      var p = form.querySelector('[data-error-for="' + name + '"]');
      if (field) {
        field.classList.toggle('is-invalid', !!msg);
        if (msg) field.setAttribute('aria-invalid', 'true'); else field.removeAttribute('aria-invalid');
      }
      if (p) { p.textContent = msg || ''; p.hidden = !msg; }
    };
    var clearErrors = function () { ['subject', 'category', 'priority', 'message'].forEach(function (n) { setFieldError(n, ''); }); };
    var showStatus = function (kind, msg) {
      statusEl.hidden = !msg;
      statusEl.className = 'sp-form__status' + (kind ? ' is-' + kind : '');
      statusEl.textContent = '';
      if (msg) statusEl.append(icon(kind === 'success' ? 'bi-check-circle' : 'bi-exclamation-circle'), ' ' + msg);
    };

    ['subject', 'category', 'priority', 'message'].forEach(function (n) {
      var f = form.elements[n];
      f.addEventListener(f.tagName === 'SELECT' ? 'change' : 'input', function () { setFieldError(n, ''); });
    });

    // Same rules as includes/support.php (the server checks again).
    var validate = function () {
      var L = CFG.limits, errs = {};
      var subject = form.elements.subject.value.trim();
      var message = form.elements.message.value.trim();
      if (subject.length < L.subjectMin) errs.subject = 'Enter a subject of at least ' + L.subjectMin + ' characters.';
      else if (subject.length > L.subjectMax) errs.subject = 'Keep the subject to ' + L.subjectMax + ' characters or fewer.';
      if (!CFG.categories.hasOwnProperty(form.elements.category.value)) errs.category = 'Choose a category.';
      if (!CFG.priorities.hasOwnProperty(form.elements.priority.value)) errs.priority = 'Choose a priority.';
      if (message.length < L.messageMin) errs.message = 'Describe the problem in at least ' + L.messageMin + ' characters.';
      else if (message.length > L.messageMax) errs.message = 'Keep the message to ' + L.messageMax + ' characters or fewer.';
      return errs;
    };
    var showErrors = function (errs) {
      var first = null;
      Object.keys(errs).forEach(function (n) { setFieldError(n, errs[n]); if (!first) first = form.elements[n]; });
      if (first) first.focus();
    };

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      clearErrors();
      showStatus('', '');
      var errs = validate();
      if (Object.keys(errs).length) { showErrors(errs); showStatus('error', 'Please fix the highlighted fields.'); return; }

      submitBtn.disabled = true;
      submitBtn.classList.add('is-busy');
      var fd = new FormData(form);
      fd.append('action', 'create');
      api(fd).then(function (res) {
        if (res.success) {
          form.reset();
          updateCounter();
          if (CFG.isBoss) CrmModal.close('newTicketModal');
          showStatus('success', res.message || 'Ticket sent.');
          if (CFG.isBoss) flash(res.message || 'Ticket sent.');
          loadList().then(function () {
            var row = listEl.querySelector('[data-ticket="' + res.ticket_id + '"]');
            if (row) { row.classList.add('is-new'); setTimeout(function () { row.classList.remove('is-new'); }, 2400); }
          });
        } else {
          if (res.errors) showErrors(res.errors);
          showStatus('error', res.message || 'The ticket could not be sent.');
        }
      }).finally(function () {
        submitBtn.disabled = false;
        submitBtn.classList.remove('is-busy');
      });
    });

    var newBtn = document.getElementById('newTicketBtn');
    if (newBtn) newBtn.addEventListener('click', function () {
      clearErrors();
      showStatus('', '');
      CrmModal.open('newTicketModal');
    });
  }

  // Small confirmation at the bottom of the screen (boss, after the popup closes).
  function flash(msg) {
    var t = document.getElementById('spToast');
    if (!t) { t = h('div', { id: 'spToast', class: 'sp-toast', role: 'status', 'aria-live': 'polite' }); document.body.appendChild(t); }
    t.textContent = '';
    t.append(icon('bi-check-circle'), ' ' + msg);
    t.classList.add('show');
    clearTimeout(flash.timer);
    flash.timer = setTimeout(function () { t.classList.remove('show'); }, 3200);
  }

  /* ── ticket detail ─────────────────────────────────── */
  var modal = document.getElementById('ticketModal');
  var tm = {
    ref: document.getElementById('tmRef'),
    title: document.getElementById('tmTitle'),
    badges: document.getElementById('tmBadges'),
    error: document.getElementById('tmError'),
    loading: document.getElementById('tmLoading'),
    thread: document.getElementById('tmThread'),
    replyForm: document.getElementById('tmReplyForm'),
    reply: document.getElementById('tmReply'),
    replyBtn: document.getElementById('tmReplyBtn'),
    replyHint: document.getElementById('tmReplyHint'),
    statusBar: document.getElementById('tmStatusBar'),
    status: document.getElementById('tmStatus'),
    statusNote: document.getElementById('tmStatusNote')
  };
  var current = null;
  var changed = false;
  var updateReplyCounter = wireCounter(tm.reply, CFG.limits.replyMax);

  function tmError(msg) { tm.error.textContent = msg || ''; tm.error.hidden = !msg; }

  function message(author, isBoss, when, text, isOriginal) {
    var mine = author === CFG.username;
    return h('li', { class: 'sp-msg' + (isBoss ? ' sp-msg--team' : '') + (mine ? ' sp-msg--mine' : '') + (isOriginal ? ' sp-msg--original' : '') }, [
      h('div', { class: 'sp-msg__head' }, [
        h('span', { class: 'sp-msg__avatar', 'aria-hidden': 'true', text: (author || '?').charAt(0).toUpperCase() }),
        h('span', { class: 'sp-msg__author', text: mine ? author + ' (you)' : author }),
        isBoss ? h('span', { class: 'sp-msg__role', text: 'Boss' }) : null,
        isOriginal ? h('span', { class: 'sp-msg__role sp-msg__role--muted', text: 'Original request' }) : null,
        h('time', { class: 'sp-msg__time', datetime: (when || '').replace(' ', 'T'), text: fmtDate(when) })
      ]),
      h('p', { class: 'sp-msg__body', text: text })
    ]);
  }

  function renderTicket(data) {
    var t = data.ticket;
    current = t;
    tm.ref.textContent = 'Ticket #' + t.id + ' · from ' + t.username + ' · ' + fmtDate(t.created_at);
    tm.title.textContent = t.subject;
    tm.badges.textContent = '';
    tm.badges.append(badge('status', t.status, t.status_label), priorityBadge(t), h('span', { class: 'sp-chip', text: t.category_label }));
    if (t.page_url) tm.badges.append(h('span', { class: 'sp-chip sp-chip--muted', title: 'Page they were on', text: 'From ' + t.page_url }));

    tm.thread.textContent = '';
    tm.thread.appendChild(message(t.username, false, t.created_at, t.message, true));
    data.replies.forEach(function (r) { tm.thread.appendChild(message(r.username, r.is_boss, r.created_at, r.message, false)); });
    if (!data.replies.length) {
      tm.thread.appendChild(h('li', { class: 'sp-thread__empty', text: CFG.isBoss ? 'No replies yet.' : 'No replies yet. You will see the answer here.' }));
    }

    if (tm.status) { tm.status.value = t.status; tm.statusBar.hidden = false; }
    tm.replyForm.hidden = false;
    tm.replyHint.textContent = (!CFG.isBoss && (t.status === 'resolved' || t.status === 'closed'))
      ? 'Replying will reopen this ticket.' : '';
    tm.loading.hidden = true;
  }

  function openTicket(id) {
    current = null;
    tmError('');
    tm.ref.textContent = 'Ticket #' + id;
    tm.title.textContent = 'Loading…';
    tm.badges.textContent = '';
    tm.thread.textContent = '';
    tm.loading.hidden = false;
    tm.replyForm.hidden = true;
    if (tm.statusBar) { tm.statusBar.hidden = true; tm.statusNote.textContent = ''; }
    tm.reply.value = '';
    updateReplyCounter();
    tm.reply.classList.remove('is-invalid');
    CrmModal.open('ticketModal');
    api({ action: 'get', ticket_id: id }).then(function (res) {
      tm.loading.hidden = true;
      if (!res.success) { tm.title.textContent = 'Ticket #' + id; tmError(res.message || 'The ticket could not be loaded.'); return; }
      renderTicket(res);
      tm.thread.lastElementChild && tm.thread.lastElementChild.scrollIntoView({ block: 'nearest' });
    });
  }

  tm.reply.addEventListener('input', function () { tm.reply.classList.remove('is-invalid'); tmError(''); });

  tm.replyForm.addEventListener('submit', function (e) {
    e.preventDefault();
    if (!current) return;
    var text = tm.reply.value.trim();
    if (!text) { tm.reply.classList.add('is-invalid'); tmError('Write a reply first.'); tm.reply.focus(); return; }
    if (text.length > CFG.limits.replyMax) { tm.reply.classList.add('is-invalid'); tmError('Keep the reply to ' + CFG.limits.replyMax + ' characters or fewer.'); return; }
    tmError('');
    tm.replyBtn.disabled = true;
    api({ action: 'reply', ticket_id: current.id, message: text }).then(function (res) {
      if (!res.success) { tmError(res.message || 'The reply could not be sent.'); return; }
      tm.reply.value = '';
      updateReplyCounter();
      renderTicket(res);
      changed = true;
      var last = tm.thread.lastElementChild;
      if (last) { last.classList.add('is-new'); last.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
      if (tm.statusNote && res.message) tm.statusNote.textContent = res.message;
      else if (res.message) tm.replyHint.textContent = res.message;
    }).finally(function () { tm.replyBtn.disabled = false; });
  });

  if (tm.status) {
    tm.status.addEventListener('change', function () {
      if (!current) return;
      var wanted = tm.status.value, before = current.status;
      tm.status.disabled = true;
      tm.statusNote.textContent = 'Saving…';
      api({ action: 'status', ticket_id: current.id, status: wanted }).then(function (res) {
        if (!res.success) { tm.status.value = before; tm.statusNote.textContent = ''; tmError(res.message || 'The status could not be changed.'); return; }
        renderTicket(res);
        changed = true;
        tm.statusNote.textContent = res.message || 'Saved.';
      }).finally(function () { tm.status.disabled = false; });
    });
  }

  modal.addEventListener('crm-modal:close', function () {
    if (changed) { changed = false; loadList(); }
  });
})();
</script>
<?php endif; ?>
</body>
</html>
