<?php
/**
 * Calendar.
 *
 * One place for every date that matters: bank holidays, student deadlines,
 * course starts, placements and task due dates.
 *
 *   ?month=YYYY-MM       the month to show (default: this month)
 *   ?view=month|agenda   month grid or a dated list of the next 60 days
 *   ?staff=username      bosses only: one advisor's students and tasks
 *
 * Staff only ever see their own students (contacts.assigned_user) and their
 * own tasks (tasks.assigned_to); bosses see everyone's. The role is read from
 * the users table, never from the session.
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
require_once __DIR__ . '/../includes/abort.php';
require_once __DIR__ . '/../includes/departments.php';
require_once __DIR__ . '/../includes/bank_holidays.php';
require_once __DIR__ . '/../includes/calendar.php';

if (!isset($conn) || !$conn) {
    abort(503, 'Database connection unavailable.');
}

// Rate limiting: 100 requests per 60 seconds per user (same as the other pages)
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
$isBoss      = strtolower(trim((string) ($userData['role'] ?? ''))) === 'boss';
$profile_pic = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';
$homeLink    = 'Boss_dashboard.php';

/* ── What to show ─────────────────────────────────────── */
$today      = date('Y-m-d');
$month      = cal_parse_month($_GET['month'] ?? null, $today);
$viewParam  = cal_parse_view($_GET['view'] ?? null);
$view       = $viewParam ?? 'month';
$thisMonth  = substr($today, 0, 7);

// Whose events: staff always their own; bosses everyone or one chosen user.
$staffList = [];
$staff = '';
if ($isBoss) {
    $r = $conn->query('SELECT username FROM users ORDER BY username');
    if ($r) {
        while ($row = $r->fetch_assoc()) {
            $staffList[] = (string) $row['username'];
        }
    }
    $wanted = cal_parse_staff($_GET['staff'] ?? null);
    $staff = in_array($wanted, $staffList, true) ? $wanted : '';
    $filterUser = $staff === '' ? null : $staff;
} else {
    $filterUser = $username;
}

$weeks = cal_month_grid($month, $today);
[$gridFrom, $gridTo] = cal_grid_range($weeks);
$monthFrom = $month . '-01';
$monthTo   = (new DateTimeImmutable($monthFrom))->modify('last day of this month')->format('Y-m-d');

// Agenda: the next 60 days from today in this month, else from the 1st of the month shown
$agendaFrom = $month === $thisMonth ? $today : $monthFrom;
$agendaTo   = (new DateTimeImmutable($agendaFrom))->modify('+59 day')->format('Y-m-d');
$soonTo     = (new DateTimeImmutable($today))->modify('+13 day')->format('Y-m-d');

$holidays = crm_bank_holidays();
$events = cal_merge_events(
    cal_load_events($conn, $gridFrom, $gridTo, $filterUser, $today, $holidays),
    cal_load_events($conn, $agendaFrom, $agendaTo, $filterUser, $today, $holidays),
    ($today >= $agendaFrom && $soonTo <= $agendaTo) ? [] : cal_load_events($conn, $today, $soonTo, $filterUser, $today, $holidays)
);
$byDate      = cal_group_by_date($events);
$types       = cal_event_types();
$monthCounts = cal_count_by_type($events, $monthFrom, $monthTo);
$soonCounts  = cal_count_by_type($events, $today, $soonTo);
$upcomingHolidays = crm_upcoming_bank_holidays(5, $today);

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$link = static function (array $changes) use ($month, $view, $staff, $isBoss): string {
    $q = array_merge(['month' => $month, 'view' => $view], $isBoss && $staff !== '' ? ['staff' => $staff] : [], $changes);
    return 'calendar.php?' . http_build_query(array_filter($q, static fn($v) => $v !== null && $v !== ''));
};
$fmt = static fn(string $ymd, string $f): string => (new DateTimeImmutable($ymd))->format($f);

// Day data for the popup (only what the page shows)
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$pageConfig = [
    'today'  => $today,
    'view'   => $view,
    'viewGiven' => $viewParam !== null,
    'types'  => array_map(static fn($t) => ['label' => $t['label'], 'icon' => $t['icon']], $types),
    'days'   => $byDate,
    'addTaskUrl' => 'tasks.php?new=1',
];
$personLabel = $filterUser === null ? 'Everyone' : ($filterUser === $username ? 'Your students and tasks' : $filterUser);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Calendar | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/calendar.css?v=<?= @filemtime(__DIR__ . '/../assets/css/calendar.css') ?: time() ?>">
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
<div class="main-content cal-page" id="calPage" data-view="<?= $e($view) ?>">

    <!-- Header -->
    <section class="cal-header" aria-labelledby="calTitle">
        <div class="cal-header__top">
            <div>
                <h1 class="cal-header__title" id="calTitle"><i class="bi bi-calendar3" aria-hidden="true"></i> Calendar</h1>
                <p class="cal-header__sub">Deadlines, starts, placements, task due dates and bank holidays in one place.</p>
            </div>
            <div class="cal-header__actions">
                <?php if ($isBoss): ?>
                    <form class="cal-staff" method="get" action="calendar.php">
                        <input type="hidden" name="month" value="<?= $e($month) ?>">
                        <input type="hidden" name="view" value="<?= $e($view) ?>" data-view-input>
                        <label for="calStaff"><i class="bi bi-people" aria-hidden="true"></i><span class="cal-sr">Show events for</span></label>
                        <select id="calStaff" name="staff" onchange="this.form.submit()">
                            <option value="">Everyone</option>
                            <?php foreach ($staffList as $u): ?>
                                <option value="<?= $e($u) ?>"<?= $u === $staff ? ' selected' : '' ?>><?= $e($u) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <noscript><button type="submit" class="cal-btn">Show</button></noscript>
                    </form>
                <?php endif; ?>
                <div class="cal-seg" role="group" aria-label="View">
                    <a href="<?= $e($link(['view' => 'month'])) ?>" class="cal-seg__btn<?= $view === 'month' ? ' is-active' : '' ?>" data-view-btn="month" aria-pressed="<?= $view === 'month' ? 'true' : 'false' ?>">
                        <i class="bi bi-grid" aria-hidden="true"></i> Month
                    </a>
                    <a href="<?= $e($link(['view' => 'agenda'])) ?>" class="cal-seg__btn<?= $view === 'agenda' ? ' is-active' : '' ?>" data-view-btn="agenda" aria-pressed="<?= $view === 'agenda' ? 'true' : 'false' ?>">
                        <i class="bi bi-list-ul" aria-hidden="true"></i> Agenda
                    </a>
                </div>
            </div>
        </div>

        <div class="cal-toolbar">
            <div class="cal-nav">
                <a class="cal-icon-btn" href="<?= $e($link(['month' => cal_shift_month($month, -1)])) ?>" data-keep-view aria-label="Previous month" title="Previous month"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
                <a class="cal-btn cal-btn--soft<?= $month === $thisMonth ? ' is-current' : '' ?>" href="<?= $e($link(['month' => $thisMonth])) ?>" data-keep-view>Today</a>
                <a class="cal-icon-btn" href="<?= $e($link(['month' => cal_shift_month($month, 1)])) ?>" data-keep-view aria-label="Next month" title="Next month"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                <h2 class="cal-month" id="calMonth"><?= $e(cal_month_label($month)) ?></h2>
                <?php if ($isBoss && $staff !== ''): ?>
                    <span class="cal-person"><i class="bi bi-person" aria-hidden="true"></i> <?= $e($staff) ?>
                        <a href="<?= $e($link(['staff' => null])) ?>" data-keep-view aria-label="Show everyone"><i class="bi bi-x" aria-hidden="true"></i></a></span>
                <?php elseif (!$isBoss): ?>
                    <span class="cal-person cal-person--muted"><i class="bi bi-person" aria-hidden="true"></i> Your students and tasks</span>
                <?php endif; ?>
            </div>
            <div class="cal-filters" role="group" aria-label="Show or hide event types">
                <?php foreach ($types as $t => $info): ?>
                    <button type="button" class="cal-chip cal-chip--<?= $e($t) ?>" data-filter="<?= $e($t) ?>" aria-pressed="true"
                            title="Show or hide <?= $e(strtolower($info['plural'])) ?>">
                        <span class="cal-chip__dot" aria-hidden="true"></span>
                        <?= $e($info['plural']) ?>
                        <span class="cal-chip__count"><?= (int) $monthCounts[$t] ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <div class="cal-layout">
        <div class="cal-main">

            <!-- Month view -->
            <section class="cal-card cal-month-view" id="monthView" aria-label="<?= $e(cal_month_label($month)) ?>"<?= $view === 'month' ? '' : ' hidden' ?>>
                <div class="cal-grid" role="grid" aria-labelledby="calMonth">
                    <div class="cal-grid__head" role="row">
                        <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $i => $wd): ?>
                            <div class="cal-grid__wd<?= $i >= 5 ? ' is-weekend' : '' ?>" role="columnheader"><?= $wd ?></div>
                        <?php endforeach; ?>
                    </div>
                    <?php foreach ($weeks as $week): ?>
                        <div class="cal-grid__week" role="row">
                            <?php foreach ($week as $day):
                                $dayEvents = $byDate[$day['date']] ?? [];
                                $holidayName = $holidays[$day['date']] ?? '';
                                $cls = 'cal-day'
                                    . ($day['in_month'] ? '' : ' is-out')
                                    . ($day['is_today'] ? ' is-today' : '')
                                    . ($day['is_weekend'] ? ' is-weekend' : '')
                                    . ($day['date'] < $today ? ' is-past' : '')
                                    . ($holidayName !== '' ? ' is-holiday' : '');
                                $label = $fmt($day['date'], 'l j F Y') . ($day['is_today'] ? ', today' : '')
                                    . ', ' . count($dayEvents) . ' event' . (count($dayEvents) === 1 ? '' : 's');
                            ?>
                                <div class="<?= $cls ?>" role="gridcell" tabindex="0" data-date="<?= $e($day['date']) ?>" aria-label="<?= $e($label) ?>">
                                    <div class="cal-day__head">
                                        <span class="cal-day__num"><?= (int) $day['day'] ?></span>
                                        <?php if ($day['is_today']): ?><span class="cal-day__today">Today</span><?php endif; ?>
                                    </div>
                                    <div class="cal-day__events">
                                        <?php foreach ($dayEvents as $ev): ?>
                                            <span class="cal-pill cal-pill--<?= $e($ev['type']) ?> tone-<?= $e($ev['tone']) ?>" data-type="<?= $e($ev['type']) ?>" title="<?= $e($types[$ev['type']]['label'] . ': ' . $ev['title']) ?>">
                                                <span class="cal-pill__text"><?= $e($ev['title']) ?></span>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                    <span class="cal-day__more" hidden></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <!-- Agenda view -->
            <section class="cal-card cal-agenda" id="agendaView" aria-labelledby="agendaTitle"<?= $view === 'agenda' ? '' : ' hidden' ?>>
                <div class="cal-card__head">
                    <div>
                        <h2 class="cal-card__title" id="agendaTitle"><i class="bi bi-calendar-week" aria-hidden="true"></i> Next 60 days</h2>
                        <p class="cal-card__sub"><?= $e($fmt($agendaFrom, 'j M Y')) ?> to <?= $e($fmt($agendaTo, 'j M Y')) ?></p>
                    </div>
                    <a class="cal-btn cal-btn--primary" href="tasks.php?new=1"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add task</a>
                </div>
                <div class="cal-agenda__list">
                    <?php $anyAgenda = false;
                    foreach ($byDate as $ymd => $dayEvents):
                        if ($ymd < $agendaFrom || $ymd > $agendaTo) {
                            continue;
                        }
                        $anyAgenda = true;
                        $diff = cal_days_between($today, $ymd);
                        $rel = $diff === 0 ? 'Today' : ($diff === 1 ? 'Tomorrow' : ($diff > 1 ? 'In ' . $diff . ' days' : ''));
                    ?>
                        <section class="cal-agenda__day<?= $ymd === $today ? ' is-today' : '' ?>" data-date="<?= $e($ymd) ?>">
                            <div class="cal-agenda__date">
                                <span class="cal-agenda__dow"><?= $e($fmt($ymd, 'D')) ?></span>
                                <span class="cal-agenda__dnum"><?= $e($fmt($ymd, 'j')) ?></span>
                                <span class="cal-agenda__mon"><?= $e($fmt($ymd, 'M')) ?></span>
                            </div>
                            <div class="cal-agenda__body">
                                <h3 class="cal-agenda__heading"><?= $e($fmt($ymd, 'l j F')) ?><?php if ($rel !== ''): ?> <span class="cal-agenda__rel"><?= $e($rel) ?></span><?php endif; ?></h3>
                                <ul class="cal-agenda__items">
                                    <?php foreach ($dayEvents as $ev): ?>
                                        <li class="cal-item cal-item--<?= $e($ev['type']) ?> tone-<?= $e($ev['tone']) ?>" data-type="<?= $e($ev['type']) ?>">
                                            <span class="cal-item__icon" aria-hidden="true"><i class="bi <?= $e($types[$ev['type']]['icon']) ?>"></i></span>
                                            <div class="cal-item__main">
                                                <?php if ($ev['url'] !== ''): ?>
                                                    <a class="cal-item__title" href="<?= $e($ev['url']) ?>"><?= $e($ev['title']) ?></a>
                                                <?php else: ?>
                                                    <span class="cal-item__title"><?= $e($ev['title']) ?></span>
                                                <?php endif; ?>
                                                <?php if ($ev['meta'] !== ''): ?><span class="cal-item__meta"><?= $e($ev['meta']) ?></span><?php endif; ?>
                                            </div>
                                            <span class="cal-item__type"><?= $e($types[$ev['type']]['label']) ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </section>
                    <?php endforeach; ?>
                    <div class="cal-empty" id="agendaEmpty"<?= $anyAgenda ? ' hidden' : '' ?>>
                        <i class="bi bi-calendar-check" aria-hidden="true"></i>
                        <strong>Nothing coming up</strong>
                        <p>No events in these 60 days<?= $anyAgenda ? ' for the types you have switched on' : '' ?>.</p>
                    </div>
                </div>
            </section>
        </div>

        <aside class="cal-side">
            <section class="cal-card" aria-labelledby="soonTitle">
                <h2 class="cal-card__title" id="soonTitle"><i class="bi bi-alarm" aria-hidden="true"></i> Coming up</h2>
                <p class="cal-card__sub">The next 14 days<?= $isBoss && $staff === '' ? ', whole team' : '' ?></p>
                <ul class="cal-soon">
                    <?php foreach ($types as $t => $info): ?>
                        <li class="cal-soon__row cal-soon__row--<?= $e($t) ?><?= $soonCounts[$t] ? '' : ' is-zero' ?>">
                            <span class="cal-soon__icon" aria-hidden="true"><i class="bi <?= $e($info['icon']) ?>"></i></span>
                            <span class="cal-soon__label"><?= $e($info['plural']) ?></span>
                            <span class="cal-soon__count"><?= (int) $soonCounts[$t] ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <a class="cal-link" href="<?= $e($link(['month' => $thisMonth, 'view' => 'agenda'])) ?>">See the agenda <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
            </section>

            <section class="cal-card" aria-labelledby="holTitle">
                <h2 class="cal-card__title" id="holTitle"><i class="bi bi-flag" aria-hidden="true"></i> Upcoming bank holidays</h2>
                <p class="cal-card__sub">England &amp; Wales</p>
                <?php if (!$upcomingHolidays): ?>
                    <p class="cal-muted">No upcoming bank holidays listed.</p>
                <?php else: ?>
                    <ul class="cal-hols">
                        <?php foreach ($upcomingHolidays as $ymd => $name):
                            $diff = cal_days_between($today, (string) $ymd); ?>
                            <li>
                                <a class="cal-hols__item" href="<?= $e($link(['month' => substr((string) $ymd, 0, 7), 'view' => 'month'])) ?>">
                                    <span class="cal-hols__tile" aria-hidden="true">
                                        <span class="cal-hols__mon"><?= $e($fmt((string) $ymd, 'M')) ?></span>
                                        <span class="cal-hols__day"><?= $e($fmt((string) $ymd, 'j')) ?></span>
                                    </span>
                                    <span class="cal-hols__text">
                                        <strong><?= $e($name) ?></strong>
                                        <span><?= $e($fmt((string) $ymd, 'l')) ?> · <?= $diff === 0 ? 'today' : ($diff === 1 ? 'tomorrow' : 'in ' . $diff . ' days') ?></span>
                                    </span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <p class="cal-source">Source: GOV.UK</p>
            </section>
        </aside>
    </div>

</div>
</main>

<!-- Day popup -->
<div id="calDayModal" class="crm-modal cal-modal" hidden role="dialog" aria-modal="true" aria-labelledby="cdTitle">
    <div class="crm-modal__dialog cal-modal__dialog">
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="cdTitle">Day</h2>
                <p class="crm-modal__subtitle" id="cdSub"></p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <ul class="cal-modal__list" id="cdList"></ul>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Close</button>
            <a class="crm-btn crm-btn--primary cal-modal__add" id="cdAdd" href="tasks.php?new=1"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add task</a>
        </div>
    </div>
</div>

<script id="calConfig" type="application/json"><?= json_encode($pageConfig, $jsonFlags) ?></script>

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
<script>
(function () {
  'use strict';
  var CFG = JSON.parse(document.getElementById('calConfig').textContent);
  var page = document.getElementById('calPage');
  var TYPES = Object.keys(CFG.types);
  var STORE = 'crm-cal-hidden';
  var MAX_PILLS = 3;

  function h(tag, attrs, children) {
    var el = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      var v = attrs[k];
      if (v === null || v === undefined || v === false) return;
      if (k === 'class') el.className = v;
      else if (k === 'text') el.textContent = v;
      else el.setAttribute(k, v);
    });
    (children || []).forEach(function (c) { if (c) el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return el;
  }

  /* ── Type filters (remembered on this device) ───────── */
  var hidden = {};
  try {
    (JSON.parse(localStorage.getItem(STORE) || '[]') || []).forEach(function (t) { if (TYPES.indexOf(t) >= 0) hidden[t] = true; });
  } catch (e) { hidden = {}; }

  function isShown(type) { return !hidden[type]; }

  function applyFilters() {
    TYPES.forEach(function (t) { page.classList.toggle('hide-' + t, !!hidden[t]); });
    document.querySelectorAll('[data-filter]').forEach(function (b) {
      b.setAttribute('aria-pressed', hidden[b.dataset.filter] ? 'false' : 'true');
    });
    // Month cells: at most MAX_PILLS visible pills, then "+N more"
    document.querySelectorAll('.cal-day').forEach(function (cell) {
      var shown = 0;
      cell.querySelectorAll('.cal-pill').forEach(function (p) {
        var on = isShown(p.dataset.type);
        p.classList.toggle('is-overflow', on && shown >= MAX_PILLS);
        if (on) shown++;
      });
      var more = cell.querySelector('.cal-day__more');
      var extra = shown - MAX_PILLS;
      more.hidden = extra <= 0;
      more.textContent = extra > 0 ? '+' + extra + ' more' : '';
      cell.classList.toggle('has-events', shown > 0);
      cell.dataset.count = shown;
    });
    // Agenda: hide days with nothing left to show
    var any = false;
    document.querySelectorAll('.cal-agenda__day').forEach(function (day) {
      var visible = Array.prototype.some.call(day.querySelectorAll('.cal-item'), function (i) { return isShown(i.dataset.type); });
      day.hidden = !visible;
      if (visible) any = true;
    });
    var empty = document.getElementById('agendaEmpty');
    if (empty) empty.hidden = any;
  }

  document.querySelectorAll('[data-filter]').forEach(function (b) {
    b.addEventListener('click', function () {
      var t = b.dataset.filter;
      if (hidden[t]) delete hidden[t]; else hidden[t] = true;
      try { localStorage.setItem(STORE, JSON.stringify(Object.keys(hidden))); } catch (e) {}
      applyFilters();
    });
  });

  /* ── Month / Agenda switch without a reload ─────────── */
  function setView(view, push) {
    page.dataset.view = view;
    document.getElementById('monthView').hidden = view !== 'month';
    document.getElementById('agendaView').hidden = view !== 'agenda';
    document.querySelectorAll('[data-view-btn]').forEach(function (b) {
      var on = b.dataset.viewBtn === view;
      b.classList.toggle('is-active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    document.querySelectorAll('[data-keep-view]').forEach(function (a) {
      var u = new URL(a.href, location.href);
      u.searchParams.set('view', view);
      a.href = u.pathname.split('/').pop() + u.search;
    });
    var vi = document.querySelector('[data-view-input]');
    if (vi) vi.value = view;
    if (push) {
      var u = new URL(location.href);
      u.searchParams.set('view', view);
      history.replaceState(null, '', u.pathname.split('/').pop() + u.search);
    }
  }
  document.querySelectorAll('[data-view-btn]').forEach(function (b) {
    b.addEventListener('click', function (e) {
      e.preventDefault();
      setView(b.dataset.viewBtn, true);
    });
  });
  // Phones open on the agenda unless a view was asked for
  if (!CFG.viewGiven && window.matchMedia && matchMedia('(max-width: 640px)').matches) setView('agenda', false);

  /* ── Day popup ──────────────────────────────────────── */
  var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  var DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  function longDate(ymd) {
    var p = ymd.split('-');
    var d = new Date(+p[0], +p[1] - 1, +p[2]);
    return DAYS[d.getDay()] + ' ' + d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear();
  }

  function openDay(ymd) {
    var list = document.getElementById('cdList');
    var events = (CFG.days[ymd] || []).filter(function (ev) { return isShown(ev.type); });
    var all = (CFG.days[ymd] || []).length;
    document.getElementById('cdTitle').textContent = longDate(ymd) + (ymd === CFG.today ? ' (today)' : '');
    var sub = events.length ? events.length + ' event' + (events.length === 1 ? '' : 's') : 'Nothing on this day';
    if (all > events.length) sub += ' · ' + (all - events.length) + ' hidden by filters';
    document.getElementById('cdSub').textContent = sub;
    list.textContent = '';
    events.forEach(function (ev) {
      var t = CFG.types[ev.type];
      var title = ev.url
        ? h('a', { class: 'cal-item__title', href: ev.url, text: ev.title })
        : h('span', { class: 'cal-item__title', text: ev.title });
      list.appendChild(h('li', { class: 'cal-item cal-item--' + ev.type + ' tone-' + ev.tone }, [
        h('span', { class: 'cal-item__icon', 'aria-hidden': 'true' }, [h('i', { class: 'bi ' + t.icon })]),
        h('div', { class: 'cal-item__main' }, [title, ev.meta ? h('span', { class: 'cal-item__meta', text: ev.meta }) : null]),
        h('span', { class: 'cal-item__type', text: t.label })
      ]));
    });
    if (!events.length) {
      list.appendChild(h('li', { class: 'cal-modal__empty' }, [
        h('i', { class: 'bi bi-calendar-x', 'aria-hidden': 'true' }),
        h('span', { text: ymd < CFG.today ? 'No events on this day.' : 'A free day. Add a task if something is due.' })
      ]));
    }
    document.getElementById('cdAdd').href = CFG.addTaskUrl + '&due=' + encodeURIComponent(ymd);
    CrmModal.open('calDayModal');
  }

  document.querySelectorAll('.cal-day').forEach(function (cell) {
    cell.addEventListener('click', function () { openDay(cell.dataset.date); });
    cell.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openDay(cell.dataset.date); }
    });
  });

  applyFilters();
  page.classList.add('is-ready');
})();
</script>
</body>
</html>
