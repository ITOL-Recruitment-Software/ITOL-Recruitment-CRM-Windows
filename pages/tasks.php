<?php
/**
 * Tasks: team to-do lists.
 *
 * Everyone has their own list. Bosses also see everyone's tasks and can give
 * tasks to anyone. A task can be linked to a student, and has a due date,
 * priority and status. Open tasks are grouped by when they are due
 * (Overdue, Today, This week, Later, No due date).
 *
 * Links from other pages:
 *   tasks.php?new=1            opens the New task popup
 *   tasks.php?contact_id=N     opens it with that student filled in
 *   tasks.php?due=YYYY-MM-DD   opens it with that due date (combines with the others)
 *
 * Tasks are saved in the tasks table through actions/process_tasks.php,
 * which checks every permission again.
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
require_once __DIR__ . '/../includes/tasks.php';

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
$isBoss      = tasks_is_boss($role);
$profile_pic = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';
$homeLink    = 'Boss_dashboard.php';

// Tasks
$ready     = tasks_ready($conn);
// An older tasks table with a different layout blocks the feature; say so clearly.
$oldTable  = !$ready && crm_table_exists($conn, 'tasks');
$missingCols = $oldTable ? crm_tasks_missing_columns($conn) : [];
if ($oldTable) {
    error_log('tasks.php: tasks table is missing columns: ' . implode(', ', $missingCols));
}
$today     = tasks_today();
$initial   = ['tasks' => [], 'summary' => [], 'counts' => [], 'today' => $today];
$users     = [];
$prefill   = ['open' => false, 'contact' => null, 'notice' => '', 'due' => null];
$loadError = false;
$loadErrorDetail = '';
if ($ready) {
    try {
        // The assignee list is loaded on its own so a problem with the task
        // list never leaves the "Assigned to" drop-down empty (and vice versa).
        if ($isBoss) {
            try {
                $users = tasks_assignable_users($conn);
            } catch (Throwable $ex) {
                error_log('tasks.php (users): ' . $ex->getMessage());
            }
        }
        $initial = tasks_list($conn, $username, $isBoss, tasks_filters([], $isBoss), $today);
        $prefillId = tasks_id($_GET['contact_id'] ?? null);
        if ($prefillId > 0) {
            $prefill['open'] = true;
            $prefill['contact'] = tasks_linkable_contact($conn, $prefillId, $username, $role);
            if ($prefill['contact'] === null) {
                $prefill['notice'] = "That student isn't one of yours, so the task isn't linked to them.";
            }
        } elseif (($_GET['new'] ?? '') === '1') {
            $prefill['open'] = true;
        }
        // ?due=YYYY-MM-DD (e.g. from a Calendar day) pre-fills the due date.
        $prefill['due'] = tasks_parse_date($_GET['due'] ?? null);
        if ($prefill['due'] !== null) {
            $prefill['open'] = true;
        }
    } catch (Throwable $ex) {
        error_log('tasks.php: ' . $ex->getMessage());
        $loadError = true;
        $loadErrorDetail = mb_substr($ex->getMessage(), 0, 300);
    }
}
$summary = $initial['summary'] + ['overdue' => 0, 'today' => 0, 'week' => 0, 'done_week' => 0];
$counts  = $initial['counts'] + ['mine' => 0, 'all' => 0, 'done' => 0];

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$pageConfig = [
    'isBoss'      => $isBoss,
    'username'    => $username,
    'endpoint'    => '../actions/process_tasks.php',
    'priorities'  => tasks_priorities(),
    'statuses'    => tasks_statuses(),
    'buckets'     => tasks_buckets(),
    'doneBuckets' => tasks_done_buckets(),
    'users'       => $users,
    'today'       => $today,
    'limits'      => ['titleMax' => TASKS_TITLE_MAX, 'notesMax' => TASKS_NOTES_MAX],
    'initial'     => $initial,
    'prefill'     => $prefill,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= $e($csrfToken) ?>">
    <title>Tasks | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/tasks.css?v=<?= @filemtime(__DIR__ . '/../assets/css/tasks.css') ?: time() ?>">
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
                    <a href="javascript:void(0)" onclick="openProfilePopup()">My Profile</a>
                    <a href="logout.php">Logout</a>
                </div>
            </div>
        </div>
    </div>
</header>
<?php render_profile_modal($userData ?? []); ?>

<?php crm_sidebar(); ?>

<main class="dashboard-container">
<div class="main-content tk-page<?= $isBoss ? ' tk-page--boss' : '' ?>">

    <div class="tk-header">
        <div class="tk-header__text">
            <h1 class="tk-header__title">Tasks</h1>
            <p class="tk-header__sub">
                <?= $isBoss
                    ? 'Your to-do list and the whole team’s. Give tasks to anyone, link them to a student and keep an eye on what’s overdue.'
                    : 'Your to-do list. Add tasks, link them to a student and tick them off as you go.' ?>
            </p>
        </div>
        <?php if ($ready): ?>
            <button type="button" class="tk-btn tk-btn--primary" id="newTaskBtn">
                <i class="bi bi-plus-lg" aria-hidden="true"></i> New task
            </button>
        <?php endif; ?>
    </div>

    <?php if (!$ready): ?>
        <section class="tk-card tk-setup" role="status">
            <span class="tk-setup__icon"><i class="bi bi-list-check" aria-hidden="true"></i></span>
            <div>
                <?php if ($oldTable): ?>
                <h2 class="tk-setup__title">The tasks table needs updating</h2>
                <p>The database has an older <code>tasks</code> table with a different layout, so the new Tasks page can't use it.
                   An admin needs to run <code>database/migrations/2026_12_27_tasks_repair.sql</code> once.
                   It keeps the old table as a dated backup (<code>tasks_legacy_…</code>) and creates the new one.</p>
                <?php if ($isBoss && $missingCols): ?>
                <p class="tk-setup__detail">Missing columns: <code><?= htmlspecialchars(implode(', ', $missingCols), ENT_QUOTES, 'UTF-8') ?></code></p>
                <?php endif; ?>
                <?php else: ?>
                <h2 class="tk-setup__title">Tasks aren't set up yet</h2>
                <p>An admin needs to run the database update once:
                   <code>database/migrations/2026_12_24_tasks.sql</code>.
                   After that, everyone gets their own to-do list here, and bosses can give tasks to the team.</p>
                <?php endif; ?>
            </div>
        </section>
    <?php else: ?>
        <?php if ($loadError): ?>
            <div class="tk-notice tk-notice--error" role="alert">
                <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                <div><strong>Tasks couldn't be loaded.</strong> Refresh the page to try again.
                    <?php if ($isBoss && $loadErrorDetail !== ''): ?>
                        <br><small>Details for an admin: <code><?= htmlspecialchars($loadErrorDetail, ENT_QUOTES, 'UTF-8') ?></code></small>
                    <?php endif; ?></div>
            </div>
        <?php endif; ?>

        <section class="tk-stats" aria-label="Summary">
            <?php
            $cards = [
                'overdue'   => ['Overdue', 'bi-exclamation-triangle', 'Past their due date'],
                'today'     => ['Due today', 'bi-alarm', 'Due by the end of today'],
                'week'      => ['This week', 'bi-calendar3', 'Due later this week'],
                'done_week' => ['Done this week', 'bi-check-circle', 'Completed since Monday'],
            ];
            foreach ($cards as $k => [$label, $icon, $hint]): ?>
                <div class="tk-stat tk-stat--<?= $e($k) ?>" title="<?= $e($hint) ?>">
                    <span class="tk-stat__icon"><i class="bi <?= $e($icon) ?>" aria-hidden="true"></i></span>
                    <span class="tk-stat__body">
                        <span class="tk-stat__value" data-summary="<?= $e($k) ?>"><?= (int) $summary[$k] ?></span>
                        <span class="tk-stat__label"><?= $e($label) ?></span>
                    </span>
                </div>
            <?php endforeach; ?>
        </section>

        <section class="tk-card tk-board" aria-labelledby="tkListTitle">
            <h2 class="tk-visually-hidden" id="tkListTitle">Task list</h2>
            <div class="tk-toolbar">
                <div class="tk-tabs" role="tablist" aria-label="Which tasks">
                    <?php foreach (tasks_views($isBoss) as $k => $label): ?>
                        <button type="button" role="tab" class="tk-tab<?= $k === 'mine' ? ' is-active' : '' ?>" id="tab-<?= $e($k) ?>"
                                data-view="<?= $e($k) ?>" aria-selected="<?= $k === 'mine' ? 'true' : 'false' ?>" aria-controls="taskList"
                                tabindex="<?= $k === 'mine' ? '0' : '-1' ?>">
                            <?= $e($label) ?> <span class="tk-tab__count" data-count="<?= $e($k) ?>"><?= (int) $counts[$k] ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="tk-icon-btn" id="refreshBtn" aria-label="Refresh tasks" title="Refresh">
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                </button>
            </div>

            <form class="tk-filters" id="taskFilters" role="search" onsubmit="return false">
                <div class="tk-search">
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input type="search" id="filterQ" maxlength="<?= TASKS_SEARCH_MAX ?>"
                           placeholder="<?= $isBoss ? 'Search tasks, students or people' : 'Search tasks or students' ?>"
                           aria-label="<?= $isBoss ? 'Search tasks, students or people' : 'Search tasks or students' ?>">
                </div>
                <?php if ($isBoss): ?>
                    <select id="filterAssignee" aria-label="Assigned to" hidden>
                        <option value="">Everyone</option>
                        <?php foreach ($users as $u): ?>
                            <option value="<?= $e($u['username']) ?>"><?= $e($u['username']) ?><?= $u['username'] === $username ? ' (you)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <select id="filterPriority" aria-label="Priority">
                    <option value="">Any priority</option>
                    <?php foreach (array_reverse(tasks_priorities(), true) as $k => $label): ?>
                        <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="filterSort" aria-label="Sort by">
                    <?php foreach (tasks_sorts() as $k => $label): ?>
                        <option value="<?= $e($k) ?>">Sort: <?= $e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>

            <div class="tk-list" id="taskList" role="tabpanel" aria-labelledby="tab-mine" aria-live="polite"></div>
        </section>
    <?php endif; ?>

</div>
</main>

<?php if ($ready): ?>
<!-- New / edit task -->
<div id="taskModal" class="crm-modal tk-modal" hidden role="dialog" aria-modal="true" aria-labelledby="tmTitle">
    <form class="crm-modal__dialog tk-modal__dialog" id="taskForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="tmTitle">New task</h2>
                <p class="crm-modal__subtitle" id="tmSubtitle">Add something to your to-do list.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="tmError" role="alert" hidden></p>
            <p class="tk-form-note" id="tmNote" role="status" hidden></p>

            <div class="tk-field">
                <label for="tfTitle">Title</label>
                <input type="text" id="tfTitle" name="title" maxlength="<?= TASKS_TITLE_MAX ?>" required autocomplete="off"
                       placeholder="e.g. Call Amira about her exam date" aria-describedby="tfTitleError">
                <p class="tk-field__error" id="tfTitleError" data-error-for="title" hidden></p>
            </div>

            <div class="tk-field">
                <label for="tfNotes">Notes <span class="tk-optional">optional</span></label>
                <textarea id="tfNotes" name="notes" rows="3" maxlength="<?= TASKS_NOTES_MAX ?>"
                          placeholder="Anything that helps get it done" aria-describedby="tfNotesError"></textarea>
                <p class="tk-field__error" id="tfNotesError" data-error-for="notes" hidden></p>
            </div>

            <div class="tk-field-row">
                <?php if ($isBoss): ?>
                <div class="tk-field">
                    <label for="tfAssignee">Assign to</label>
                    <select id="tfAssignee" name="assigned_to" aria-describedby="tfAssigneeError">
                        <?php foreach ($users as $u): ?>
                            <option value="<?= $e($u['username']) ?>"<?= $u['username'] === $username ? ' selected' : '' ?>><?= $e($u['username']) ?><?= $u['username'] === $username ? ' (me)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="tk-field__error" id="tfAssigneeError" data-error-for="assigned_to" hidden></p>
                </div>
                <?php endif; ?>
                <div class="tk-field">
                    <label for="tfDue">Due date <span class="tk-optional">optional</span></label>
                    <input type="date" id="tfDue" name="due_date" min="2000-01-01" max="2100-12-31" aria-describedby="tfDueError">
                    <div class="tk-quick" role="group" aria-label="Quick due dates">
                        <button type="button" class="tk-quick__btn" data-due="0">Today</button>
                        <button type="button" class="tk-quick__btn" data-due="1">Tomorrow</button>
                        <button type="button" class="tk-quick__btn" data-due="7">Next week</button>
                        <button type="button" class="tk-quick__btn" data-due="">Clear</button>
                    </div>
                    <p class="tk-field__error" id="tfDueError" data-error-for="due_date" hidden></p>
                </div>
            </div>

            <div class="tk-field tk-student" id="tfStudentField">
                <label for="tfStudentSearch">Student <span class="tk-optional">optional</span></label>
                <input type="hidden" name="contact_id" id="tfContactId" value="">
                <div class="tk-student__picked" id="tfStudentPicked" hidden>
                    <span class="tk-student__avatar" aria-hidden="true"><i class="bi bi-person"></i></span>
                    <span class="tk-student__name" id="tfStudentName"></span>
                    <button type="button" class="tk-student__remove" id="tfStudentRemove" aria-label="Remove student"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                </div>
                <div class="tk-student__search" id="tfStudentSearchWrap">
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input type="text" id="tfStudentSearch" autocomplete="off" role="combobox" aria-expanded="false"
                           aria-controls="tfStudentResults" aria-autocomplete="list" aria-describedby="tfStudentHint tfContactError"
                           placeholder="<?= $isBoss ? 'Search by name or profile ID' : 'Search your students by name or profile ID' ?>">
                </div>
                <ul class="tk-student__results" id="tfStudentResults" role="listbox" aria-label="Matching students" hidden></ul>
                <p class="tk-field__hint" id="tfStudentHint"><?= $isBoss ? 'Link the task to any student.' : 'You can link students assigned to you.' ?></p>
                <p class="tk-field__error" id="tfContactError" data-error-for="contact_id" hidden></p>
            </div>

            <fieldset class="tk-field tk-prio-pick">
                <legend>Priority</legend>
                <div class="tk-prio-pick__options">
                    <?php foreach (tasks_priorities() as $k => $label): ?>
                        <label class="tk-prio-pick__opt tk-prio-pick__opt--<?= $e($k) ?>">
                            <input type="radio" name="priority" value="<?= $e($k) ?>"<?= $k === 'normal' ? ' checked' : '' ?>>
                            <span><i class="bi bi-flag-fill" aria-hidden="true"></i> <?= $e($label) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <p class="tk-field__error" data-error-for="priority" hidden></p>
            </fieldset>

            <div class="tk-field" id="tfStatusField" hidden>
                <label for="tfStatus">Status</label>
                <select id="tfStatus" name="status_choice">
                    <?php foreach (tasks_statuses() as $k => $label): ?>
                        <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary" id="tfSubmit"><i class="bi bi-check2" aria-hidden="true"></i> <span>Add task</span></button>
        </div>
    </form>
</div>

<!-- Delete confirmation -->
<div id="deleteModal" class="crm-modal tk-modal tk-modal--confirm" hidden role="alertdialog" aria-modal="true" aria-labelledby="dmTitle" aria-describedby="dmText">
    <div class="crm-modal__dialog tk-modal__dialog">
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="dmTitle">Delete this task?</h2>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="tk-confirm__text" id="dmText"></p>
            <p class="crm-modal__error" id="dmError" role="alert" hidden></p>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Keep it</button>
            <button type="button" class="crm-btn tk-btn-danger" id="dmConfirm">Delete</button>
        </div>
    </div>
</div>

<script id="tasksConfig" type="application/json"><?= json_encode($pageConfig, $jsonFlags) ?></script>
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
  var cfgEl = document.getElementById('tasksConfig');
  if (!cfgEl) return;
  var CFG = JSON.parse(cfgEl.textContent);
  var csrfMeta = document.querySelector('meta[name="csrf-token"]');
  var CSRF = csrfMeta ? csrfMeta.content : '';
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var FIELDS = ['title', 'notes', 'assigned_to', 'contact_id', 'due_date', 'priority'];

  /* ── helpers ───────────────────────────────────────── */
  // Build elements with text only (never innerHTML with task data).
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

  function api(data) {
    var fd = data instanceof FormData ? data : new FormData();
    if (!(data instanceof FormData)) Object.keys(data).forEach(function (k) { fd.append(k, data[k] === null || data[k] === undefined ? '' : data[k]); });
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

  // "2026-12-24" → Date at local midnight, and back.
  function parseDay(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
    return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null;
  }
  function dayStr(d) {
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function addDays(s, n) { var d = parseDay(s); d.setDate(d.getDate() + n); return dayStr(d); }
  function fmtDay(s) {
    var d = parseDay(s);
    return d ? d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear() : '';
  }
  function fmtDateTime(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s || '');
    if (!m) return s || '';
    return (+m[3]) + ' ' + MONTHS[+m[2] - 1] + ' ' + m[1] + ', ' + m[4] + ':' + m[5];
  }

  // A steady colour per person for their initial.
  function avatar(name) {
    var n = 0;
    for (var i = 0; i < name.length; i++) n = (n * 31 + name.charCodeAt(i)) >>> 0;
    return h('span', { class: 'tk-avatar tk-avatar--c' + (n % 6), title: 'Assigned to ' + name, 'aria-label': 'Assigned to ' + name, role: 'img' }, [
      (name.charAt(0) || '?').toUpperCase()
    ]);
  }

  function toast(msg, undo) {
    var t = document.getElementById('tkToast');
    if (!t) { t = h('div', { id: 'tkToast', class: 'tk-toast', role: 'status', 'aria-live': 'polite' }); document.body.appendChild(t); }
    t.textContent = '';
    t.append(icon('bi-check-circle'), h('span', { text: msg }));
    if (undo) {
      var b = h('button', { type: 'button', class: 'tk-toast__undo', text: 'Undo' });
      b.addEventListener('click', function () { t.classList.remove('show'); undo(); });
      t.appendChild(b);
    }
    t.classList.add('show');
    clearTimeout(toast.timer);
    toast.timer = setTimeout(function () { t.classList.remove('show'); }, undo ? 6000 : 3200);
  }

  /* ── list ──────────────────────────────────────────── */
  var listEl = document.getElementById('taskList');
  var state = { view: 'mine', assignee: '', priority: '', q: '', sort: 'due', tasks: CFG.initial.tasks || [], today: CFG.initial.today || CFG.today };
  var byId = {};

  function emptyState() {
    var filtered = state.q || state.priority || state.assignee;
    var title, sub, ic = 'bi-check2-circle';
    if (filtered) {
      title = 'No tasks match these filters.';
      sub = 'Try a different search or clear the filters.';
      ic = 'bi-search';
    } else if (state.view === 'done') {
      title = 'Nothing completed yet.';
      sub = 'Tick a task off and it moves here.';
      ic = 'bi-check-circle';
    } else if (state.view === 'all') {
      title = 'The team is all caught up.';
      sub = 'No open tasks for anyone. Add one with New task.';
      ic = 'bi-people';
    } else {
      title = 'You’re all caught up.';
      sub = 'Nothing on your list. Add a task to plan your day.';
      ic = 'bi-check2-square';
    }
    var box = h('div', { class: 'tk-empty' }, [
      h('span', { class: 'tk-empty__icon' }, [icon(ic)]),
      h('p', { class: 'tk-empty__title', text: title }),
      h('p', { class: 'tk-empty__sub', text: sub })
    ]);
    if (filtered) {
      var clear = h('button', { type: 'button', class: 'tk-btn tk-btn--ghost', text: 'Clear filters' });
      clear.addEventListener('click', clearFilters);
      box.appendChild(clear);
    } else if (state.view !== 'done') {
      var add = h('button', { type: 'button', class: 'tk-btn tk-btn--primary' }, [icon('bi-plus-lg'), ' New task']);
      add.addEventListener('click', function () { openTaskModal(null); });
      box.appendChild(add);
    }
    return box;
  }

  function taskRow(t) {
    var done = t.status === 'done';
    var showAssignee = CFG.isBoss && state.view !== 'mine';
    var overdue = !done && t.bucket === 'overdue';

    var check = h('button', {
      type: 'button', class: 'tk-check', role: 'checkbox', 'aria-checked': done ? 'true' : 'false',
      'data-action': 'toggle', 'aria-label': (done ? 'Mark as not done: ' : 'Mark as done: ') + t.title,
      title: done ? 'Mark as not done' : 'Mark as done'
    });
    check.innerHTML = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

    var meta = [];
    if (t.contact) {
      meta.push(h('a', {
        class: 'tk-chip tk-chip--student', href: 'contact_preview.php?id=' + encodeURIComponent(t.contact.id),
        title: 'Open ' + t.contact.name + (t.contact.profile_id ? ' (' + t.contact.profile_id + ')' : '')
      }, [icon('bi-person'), h('span', { text: t.contact.name })]));
    }
    if (t.status === 'in_progress') {
      meta.push(h('span', { class: 'tk-chip tk-chip--progress' }, [icon('bi-clock'), 'In progress']));
    }
    if (t.created_by && t.created_by !== t.assigned_to) {
      meta.push(h('span', { class: 'tk-meta', text: (t.created_by === CFG.username ? 'Given by you' : 'From ' + t.created_by) }));
    }
    if (done && t.completed_at) {
      meta.push(h('span', { class: 'tk-meta', text: 'Completed ' + fmtDateTime(t.completed_at) }));
    }
    if (t.notes) {
      var firstLine = t.notes.split('\n')[0];
      meta.push(h('span', { class: 'tk-meta tk-meta--notes', title: t.notes, text: firstLine }));
    }

    var due = h('span', {
      class: 'tk-due' + (overdue ? ' is-overdue' : '') + (t.bucket === 'today' && !done ? ' is-today' : '') + (!t.due_date ? ' is-none' : ''),
      title: t.due_date ? 'Due ' + fmtDay(t.due_date) : 'No due date'
    }, [icon(overdue ? 'bi-exclamation-circle' : 'bi-calendar-event'), h('span', { text: t.due_label })]);

    var prio = h('span', { class: 'tk-prio tk-prio--' + t.priority, title: t.priority_label + ' priority' }, [
      icon(t.priority === 'low' || t.priority === 'normal' ? 'bi-flag' : 'bi-flag-fill'),
      h('span', { class: 'tk-prio__text', text: t.priority_label })
    ]);

    return h('li', { class: 'tk-row tk-row--' + t.priority + (done ? ' is-done' : '') + (overdue ? ' is-overdue' : ''), 'data-id': t.id }, [
      check,
      h('div', { class: 'tk-row__main' }, [
        h('button', { type: 'button', class: 'tk-row__title', 'data-action': 'edit', text: t.title, title: 'Edit task' }),
        meta.length ? h('div', { class: 'tk-row__meta' }, meta) : null
      ]),
      h('div', { class: 'tk-row__side' }, [
        prio,
        due,
        showAssignee ? avatar(t.assigned_to) : null
      ]),
      h('div', { class: 'tk-row__actions' }, [
        h('button', { type: 'button', class: 'tk-icon-btn tk-icon-btn--sm', 'data-action': 'edit', 'aria-label': 'Edit: ' + t.title, title: 'Edit' }, [icon('bi-pencil')]),
        h('button', { type: 'button', class: 'tk-icon-btn tk-icon-btn--sm tk-icon-btn--danger', 'data-action': 'delete', 'aria-label': 'Delete: ' + t.title, title: 'Delete' }, [icon('bi-trash3')])
      ])
    ]);
  }

  function renderList() {
    listEl.textContent = '';
    byId = {};
    state.tasks.forEach(function (t) { byId[t.id] = t; });
    if (!state.tasks.length) { listEl.appendChild(emptyState()); return; }
    var order = state.view === 'done' ? CFG.doneBuckets : CFG.buckets;
    Object.keys(order).forEach(function (key) {
      var items = state.tasks.filter(function (t) { return t.bucket === key; });
      if (!items.length) return;
      var headId = 'grp-' + key;
      var ul = h('ul', { class: 'tk-rows', 'aria-labelledby': headId });
      items.forEach(function (t) { ul.appendChild(taskRow(t)); });
      listEl.appendChild(h('section', { class: 'tk-group tk-group--' + key }, [
        h('h3', { class: 'tk-group__title', id: headId }, [
          h('span', { class: 'tk-group__dot', 'aria-hidden': 'true' }),
          order[key],
          h('span', { class: 'tk-group__count', text: String(items.length) })
        ]),
        ul
      ]));
    });
  }

  function renderCounts(res) {
    if (res.summary) document.querySelectorAll('[data-summary]').forEach(function (el) {
      el.textContent = res.summary[el.getAttribute('data-summary')] || 0;
    });
    if (res.counts) document.querySelectorAll('[data-count]').forEach(function (el) {
      el.textContent = res.counts[el.getAttribute('data-count')] || 0;
    });
    var od = document.querySelector('.tk-stat--overdue');
    if (od && res.summary) od.classList.toggle('is-zero', !res.summary.overdue);
  }

  var listSeq = 0;
  function loadList() {
    var seq = ++listSeq;
    listEl.setAttribute('aria-busy', 'true');
    return api({ action: 'list', view: state.view, assignee: state.assignee, priority: state.priority, q: state.q, sort: state.sort }).then(function (res) {
      if (seq !== listSeq) return;
      listEl.removeAttribute('aria-busy');
      if (!res.success) {
        listEl.textContent = '';
        listEl.appendChild(h('p', { class: 'tk-inline-error', role: 'alert' }, [icon('bi-exclamation-circle'), ' ' + (res.message || 'Tasks could not be loaded.')]));
        return;
      }
      state.tasks = res.tasks;
      state.today = res.today || state.today;
      renderCounts(res);
      renderList();
    });
  }

  function setStatus(t, status, opts) {
    opts = opts || {};
    var before = t.status;
    return api({ action: 'status', task_id: t.id, status: status }).then(function (res) {
      if (!res.success) { toast(res.message || 'The task could not be updated.'); loadList(); return res; }
      if (!opts.quiet) {
        toast(res.message || 'Saved.', status === 'done' || before === 'done' ? function () {
          setStatus(t, before, { quiet: true }).then(function () { toast('Undone.'); });
        } : null);
      }
      return loadList().then(function () { return res; });
    });
  }

  listEl.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-action]');
    if (!btn) return;
    var row = btn.closest('.tk-row');
    var t = row && byId[row.getAttribute('data-id')];
    if (!t) return;
    var action = btn.getAttribute('data-action');
    if (action === 'toggle') {
      var nowDone = t.status !== 'done';
      btn.setAttribute('aria-checked', nowDone ? 'true' : 'false');
      row.classList.toggle('is-done', nowDone);
      row.classList.add('is-leaving');
      btn.disabled = true;
      setStatus(t, nowDone ? 'done' : 'todo');
    } else if (action === 'edit') {
      openTaskModal(t);
    } else if (action === 'delete') {
      openDelete(t);
    }
  });

  document.getElementById('refreshBtn').addEventListener('click', loadList);

  /* ── tabs and filters ──────────────────────────────── */
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.tk-tab'));
  var assigneeSel = document.getElementById('filterAssignee');
  var prioritySel = document.getElementById('filterPriority');
  var sortSel = document.getElementById('filterSort');
  var qInput = document.getElementById('filterQ');

  function selectTab(tab, focus) {
    tabs.forEach(function (t) {
      var on = t === tab;
      t.classList.toggle('is-active', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
    });
    if (focus) tab.focus();
    listEl.setAttribute('aria-labelledby', tab.id);
    state.view = tab.getAttribute('data-view');
    if (assigneeSel) {
      assigneeSel.hidden = state.view === 'mine';
      if (assigneeSel.hidden) { assigneeSel.value = ''; state.assignee = ''; }
    }
    sortSel.hidden = state.view === 'done';
    document.querySelector('.tk-page').setAttribute('data-view', state.view);
    loadList();
  }
  tabs.forEach(function (tab, i) {
    tab.addEventListener('click', function () { selectTab(tab, false); });
    tab.addEventListener('keydown', function (e) {
      var j = null;
      if (e.key === 'ArrowRight') j = (i + 1) % tabs.length;
      else if (e.key === 'ArrowLeft') j = (i - 1 + tabs.length) % tabs.length;
      else if (e.key === 'Home') j = 0;
      else if (e.key === 'End') j = tabs.length - 1;
      if (j !== null) { e.preventDefault(); selectTab(tabs[j], true); }
    });
  });

  var qTimer;
  qInput.addEventListener('input', function () {
    clearTimeout(qTimer);
    qTimer = setTimeout(function () { state.q = qInput.value.trim(); loadList(); }, 250);
  });
  prioritySel.addEventListener('change', function () { state.priority = prioritySel.value; loadList(); });
  sortSel.addEventListener('change', function () { state.sort = sortSel.value; loadList(); });
  if (assigneeSel) assigneeSel.addEventListener('change', function () { state.assignee = assigneeSel.value; loadList(); });

  function clearFilters() {
    qInput.value = ''; state.q = '';
    prioritySel.value = ''; state.priority = '';
    if (assigneeSel) { assigneeSel.value = ''; state.assignee = ''; }
    loadList();
  }

  renderList();
  renderCounts(CFG.initial);

  /* ── new / edit popup ──────────────────────────────── */
  var form = document.getElementById('taskForm');
  var tm = {
    title: document.getElementById('tmTitle'),
    subtitle: document.getElementById('tmSubtitle'),
    error: document.getElementById('tmError'),
    note: document.getElementById('tmNote'),
    submit: document.getElementById('tfSubmit'),
    statusField: document.getElementById('tfStatusField'),
    status: document.getElementById('tfStatus'),
    due: document.getElementById('tfDue'),
    assignee: document.getElementById('tfAssignee')
  };
  var editing = null;

  function fieldEl(name) {
    if (name === 'contact_id') return document.getElementById('tfStudentSearch');
    if (name === 'priority') return form.querySelector('input[name="priority"]:checked') || form.querySelector('input[name="priority"]');
    return form.elements[name];
  }
  function setFieldError(name, msg) {
    var f = fieldEl(name);
    var p = form.querySelector('[data-error-for="' + name + '"]');
    if (f && f.classList) {
      f.classList.toggle('is-invalid', !!msg);
      if (msg) f.setAttribute('aria-invalid', 'true'); else f.removeAttribute('aria-invalid');
    }
    if (name === 'contact_id') document.getElementById('tfStudentSearchWrap').classList.toggle('is-invalid', !!msg);
    if (p) { p.textContent = msg || ''; p.hidden = !msg; }
  }
  function clearErrors() { FIELDS.forEach(function (n) { setFieldError(n, ''); }); tmError(''); }
  function tmError(msg) { tm.error.textContent = msg || ''; tm.error.hidden = !msg; }
  function tmNote(msg) { tm.note.textContent = msg || ''; tm.note.hidden = !msg; }
  function showErrors(errs) {
    var first = null;
    Object.keys(errs).forEach(function (n) {
      if (FIELDS.indexOf(n) === -1) return;
      setFieldError(n, errs[n]);
      if (!first) first = fieldEl(n);
    });
    if (first && first.focus) first.focus();
  }
  FIELDS.forEach(function (n) {
    var f = n === 'priority' ? null : fieldEl(n);
    if (f) f.addEventListener(f.tagName === 'SELECT' ? 'change' : 'input', function () { setFieldError(n, ''); });
  });

  form.querySelectorAll('.tk-quick__btn').forEach(function (b) {
    b.addEventListener('click', function () {
      var n = b.getAttribute('data-due');
      tm.due.value = n === '' ? '' : addDays(state.today, +n);
      setFieldError('due_date', '');
    });
  });

  function openTaskModal(t, opts) {
    opts = opts || {};
    editing = t;
    form.reset();
    clearErrors();
    tmNote(opts.notice || '');
    setStudent(null);
    if (t) {
      tm.title.textContent = 'Edit task';
      tm.subtitle.textContent = 'Added by ' + (t.created_by === CFG.username ? 'you' : t.created_by) + ' · ' + fmtDateTime(t.created_at);
      tm.submit.querySelector('span').textContent = 'Save changes';
      form.elements.title.value = t.title;
      form.elements.notes.value = t.notes || '';
      tm.due.value = t.due_date || '';
      var radio = form.querySelector('input[name="priority"][value="' + t.priority + '"]');
      if (radio) radio.checked = true;
      if (tm.assignee) {
        if (!tm.assignee.querySelector('option[value="' + CSS.escape(t.assigned_to) + '"]')) {
          tm.assignee.appendChild(h('option', { value: t.assigned_to, text: t.assigned_to + ' (inactive)' }));
        }
        tm.assignee.value = t.assigned_to;
      }
      if (t.contact) setStudent(t.contact);
      tm.statusField.hidden = false;
      tm.status.value = t.status;
    } else {
      tm.title.textContent = 'New task';
      tm.subtitle.textContent = CFG.isBoss ? 'Add it to your list or give it to someone in the team.' : 'Add something to your to-do list.';
      tm.submit.querySelector('span').textContent = 'Add task';
      if (tm.assignee) tm.assignee.value = (opts.assignee || (state.view !== 'mine' && state.assignee) || CFG.username);
      if (opts.contact) setStudent(opts.contact);
      if (opts.due) tm.due.value = opts.due;
      tm.statusField.hidden = true;
    }
    CrmModal.open('taskModal');
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    clearErrors();
    var title = form.elements.title.value.trim();
    var errs = {};
    if (!title) errs.title = 'Give the task a title.';
    else if (title.length > CFG.limits.titleMax) errs.title = 'Keep the title to ' + CFG.limits.titleMax + ' characters or fewer.';
    if (form.elements.notes.value.trim().length > CFG.limits.notesMax) errs.notes = 'Keep the notes to ' + CFG.limits.notesMax + ' characters or fewer.';
    if (tm.due.validity && tm.due.validity.badInput) errs.due_date = 'Enter a valid date.';
    if (Object.keys(errs).length) { showErrors(errs); tmError('Please fix the highlighted fields.'); return; }

    var fd = new FormData(form);
    fd.delete('status_choice');
    fd.append('action', editing ? 'update' : 'create');
    if (editing) fd.append('task_id', editing.id);
    var wasEditing = editing;
    var wantStatus = editing ? tm.status.value : null;
    tm.submit.disabled = true;
    api(fd).then(function (res) {
      if (!res.success) {
        if (res.errors) showErrors(res.errors);
        tmError(res.message || 'The task could not be saved.');
        return;
      }
      var next = Promise.resolve(res);
      if (wasEditing && wantStatus && wantStatus !== wasEditing.status) {
        next = api({ action: 'status', task_id: wasEditing.id, status: wantStatus }).then(function (r2) {
          return r2.success ? res : r2;
        });
      }
      return next.then(function (final) {
        if (!final.success) { tmError(final.message || 'The status could not be changed.'); return; }
        CrmModal.close('taskModal');
        toast(final.message || 'Saved.');
        return loadList().then(function () {
          var id = final.task && final.task.id;
          var row = id && listEl.querySelector('.tk-row[data-id="' + id + '"]');
          if (row) { row.classList.add('is-new'); setTimeout(function () { row.classList.remove('is-new'); }, 2400); }
        });
      });
    }).finally(function () { tm.submit.disabled = false; });
  });

  document.getElementById('newTaskBtn').addEventListener('click', function () { openTaskModal(null); });

  /* ── student picker ────────────────────────────────── */
  var sp = {
    id: document.getElementById('tfContactId'),
    picked: document.getElementById('tfStudentPicked'),
    name: document.getElementById('tfStudentName'),
    remove: document.getElementById('tfStudentRemove'),
    wrap: document.getElementById('tfStudentSearchWrap'),
    input: document.getElementById('tfStudentSearch'),
    results: document.getElementById('tfStudentResults')
  };
  var spItems = [], spActive = -1, spSeq = 0, spTimer;

  function setStudent(c) {
    sp.id.value = c ? c.id : '';
    sp.name.textContent = '';
    if (c) {
      sp.name.append(h('strong', { text: c.name }), c.profile_id ? h('span', { class: 'tk-student__pid', text: 'ID ' + c.profile_id }) : null);
    }
    sp.picked.hidden = !c;
    sp.wrap.hidden = !!c;
    sp.input.value = '';
    closeResults();
  }
  function closeResults() {
    sp.results.hidden = true;
    sp.results.textContent = '';
    sp.input.setAttribute('aria-expanded', 'false');
    sp.input.removeAttribute('aria-activedescendant');
    spItems = []; spActive = -1;
  }
  function highlight(i) {
    spActive = i;
    Array.prototype.forEach.call(sp.results.children, function (li, j) {
      var on = j === i;
      li.classList.toggle('is-active', on);
      li.setAttribute('aria-selected', on ? 'true' : 'false');
      if (on) { sp.input.setAttribute('aria-activedescendant', li.id); li.scrollIntoView({ block: 'nearest' }); }
    });
  }
  function pick(i) {
    var c = spItems[i];
    if (!c) return;
    setStudent(c);
    setFieldError('contact_id', '');
    sp.remove.focus();
  }
  function search() {
    var seq = ++spSeq;
    api({ action: 'contacts_search', q: sp.input.value.trim() }).then(function (res) {
      if (seq !== spSeq || document.activeElement !== sp.input) return;
      sp.results.textContent = '';
      spItems = res.success ? res.contacts : [];
      if (!res.success) {
        sp.results.appendChild(h('li', { class: 'tk-student__empty', role: 'option', 'aria-disabled': 'true', text: res.message || 'Search failed.' }));
      } else if (!spItems.length) {
        sp.results.appendChild(h('li', { class: 'tk-student__empty', role: 'option', 'aria-disabled': 'true', text: 'No matching students.' }));
      }
      spItems.forEach(function (c, i) {
        var li = h('li', { id: 'tfStudentOpt' + i, role: 'option', class: 'tk-student__opt', 'aria-selected': 'false' }, [
          h('span', { class: 'tk-student__avatar', 'aria-hidden': 'true' }, [icon('bi-person')]),
          h('span', { class: 'tk-student__optname', text: c.name }),
          c.profile_id ? h('span', { class: 'tk-student__pid', text: 'ID ' + c.profile_id }) : null
        ]);
        li.addEventListener('mousedown', function (e) { e.preventDefault(); pick(i); });
        sp.results.appendChild(li);
      });
      sp.results.hidden = false;
      sp.input.setAttribute('aria-expanded', 'true');
      spActive = -1;
    });
  }
  sp.input.addEventListener('input', function () {
    clearTimeout(spTimer);
    spTimer = setTimeout(search, 200);
  });
  sp.input.addEventListener('focus', function () { if (sp.results.hidden) search(); });
  sp.input.addEventListener('blur', function () { setTimeout(closeResults, 120); });
  sp.input.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowDown' && spItems.length) { e.preventDefault(); highlight(Math.min(spActive + 1, spItems.length - 1)); }
    else if (e.key === 'ArrowUp' && spItems.length) { e.preventDefault(); highlight(Math.max(spActive - 1, 0)); }
    else if (e.key === 'Enter') { e.preventDefault(); if (spActive >= 0) pick(spActive); else if (spItems.length === 1) pick(0); }
    else if (e.key === 'Escape' && !sp.results.hidden) { e.preventDefault(); e.stopPropagation(); closeResults(); }
  });
  sp.remove.addEventListener('click', function () { setStudent(null); sp.input.focus(); });

  /* ── delete ────────────────────────────────────────── */
  var deleting = null;
  var dm = { text: document.getElementById('dmText'), error: document.getElementById('dmError'), confirm: document.getElementById('dmConfirm') };
  function openDelete(t) {
    deleting = t;
    dm.text.textContent = '“' + t.title + '” will be removed' + (t.assigned_to !== CFG.username ? ' from ' + t.assigned_to + '’s list' : '') + '. This can’t be undone.';
    dm.error.hidden = true;
    CrmModal.open('deleteModal');
    setTimeout(function () { dm.confirm.focus(); }, 40);
  }
  dm.confirm.addEventListener('click', function () {
    if (!deleting) return;
    dm.confirm.disabled = true;
    api({ action: 'delete', task_id: deleting.id }).then(function (res) {
      if (!res.success) { dm.error.textContent = res.message || 'The task could not be deleted.'; dm.error.hidden = false; return; }
      CrmModal.close('deleteModal');
      deleting = null;
      toast(res.message || 'Task deleted.');
      loadList();
    }).finally(function () { dm.confirm.disabled = false; });
  });

  /* ── links from other pages ────────────────────────── */
  if (CFG.prefill && CFG.prefill.open) {
    // crm-modal.js loads with defer, so wait until it has run.
    var openPrefilled = function () {
      openTaskModal(null, { contact: CFG.prefill.contact, notice: CFG.prefill.notice, due: CFG.prefill.due });
      // Drop ?new / ?contact_id so a refresh doesn't reopen the popup.
      try { history.replaceState(null, '', location.pathname); } catch (err) { /* ignore */ }
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', openPrefilled);
    else openPrefilled();
  }
})();
</script>
<?php endif; ?>
</body>
</html>
