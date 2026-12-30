<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';

$timeout = 7200; // Based in Seconds 7200 / 2 hours

// Check if user is logged in
if (!isset($_SESSION['username'])) {
    header("Location: Login.php");
    exit();
}

// Check session inactivity timeout
if (isset($_SESSION['LAST_ACTIVITY']) && // this does not pull from the database
    (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    
    session_unset();
    session_destroy(); // Session destroyed 
    header("Location: Login.php"); // redirect back to the login page
    exit(); 
}

// Update last activity time
$_SESSION['LAST_ACTIVITY'] = time();

// Logged-in user
$username = $_SESSION['username'];

/* 
 Rate Limiting to 10 per 60 seconds
*/

$limit = 100 ; // limiting to only 10 / 60 seconds
$timeWindow = 60;

// Check current signed in user
$userId = $username ?? session_id();

$key = 'rate_limit_' . $userId;
$currentTime = time();

// Starting the Request Counter for Rate Limit :)
if (!isset($_SESSION[$key])) {
    $_SESSION[$key] = [
        'count' => 0,
        'start_time' => $currentTime
    ];
}

$rateLimit = &$_SESSION[$key];

// RESETING the Counter after the time window expires
if (($currentTime - $rateLimit['start_time']) >= $timeWindow) {
    $rateLimit['count'] = 0;
    $rateLimit['start_time'] = $currentTime;
}

// Checking Whether the limit has been over 10 in the last 60 Seconds
if ($rateLimit['count'] >= $limit) {
    http_response_code(429);

    header('Content-type: application/json');
    header('Retry-After: ' . (
        $timeWindow - ($currentTime - $rateLimit['start_time'])
    ));
    header('Location: ../404.php');

    /*
    echo json_encode([
        'success' => false, 
        'message' => 'Too many requests have been sent Weirdo!!! What 2 minutes then try again!!! :)'
    ]);
    */  

    exit;
}

// Count this Request
$rateLimit['count']++;
/*
// Continue processing the request in json
header('Content-Type: application/json');

echo json_encode([
    'success' => true, 
    'message' => 'Request accepted Nerd!!', 
    'requests_remaining' => $limit - $rateLimit['count']
]);

/*
This is the end of the rate limiting Hopefully it works :) and does not crash the server.
 */

require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/departments.php';
require_once __DIR__ . '/../includes/reports_data.php';
require_once __DIR__ . '/../includes/note_types.php';
require_once __DIR__ . '/../includes/badges_ui.php';

// Fetch User Role & Profile Picture
$role_stmt = $conn->prepare("
    SELECT
        username,
        email,
        profile_pic,
        role
    FROM users
    WHERE username = ?
");
$role_stmt->bind_param("s", $username);
$role_stmt->execute();
$role_result = $role_stmt->get_result();
$userData = $role_result->fetch_assoc();

$current_role = $userData['role'] ?? 'staff';
$profile_pic = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';

// ============================
// DEADLINE STATUS UPDATE
// ============================

// Apply filtering: boss can see all users, staff only themselves
$userCondition = "";
$params = [];
$types = "";

if (strtolower($current_role) !== 'boss') {
    $userCondition = " AND assigned_user = ?";
    $params[] = $username;
    $types = "s";
}

// 1️⃣ Update Deadline Reached statuses
$queries = [
    "UPDATE contacts SET deadline_reached = 1, active = 0 WHERE end_date IS NOT NULL AND end_date <= CURDATE()" . $userCondition,
    "UPDATE contacts SET deadline_reached = 0 WHERE (end_date IS NULL OR end_date > CURDATE())" . $userCondition
];

foreach ($queries as $sql) {
    $stmt = $conn->prepare($sql);
    if (!empty($userCondition)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
}


// ============================
// FILTERS & REPORT DATA
// ============================
$isBoss        = rp_is_boss((string) $current_role);
$deptAvailable = crm_column_exists($conn, 'users', 'department');
$canExport     = crm_can_export((string) $current_role);
$f             = rp_parse_filters($_GET, (string) $current_role, $username, $deptAvailable);

$options  = rp_filter_options($conn, $f, $deptAvailable);
$kpis     = rp_kpis($conn, $f);
$monthly  = rp_monthly($conn, $f);
$pipeline = rp_pipeline($conn, $f);
$courses  = rp_courses($conn, $f);

// Targets & badges team view (Settings → Targets & badges). Only when turned on.
$bdSettings = badge_settings($conn);
$bdTeam = [];
if ($bdSettings['enabled']) {
    try {
        $bdSeeAll = $isBoss || strtolower((string) $current_role) === 'manager' || $bdSettings['team_visible'];
        foreach (badge_advisors($conn) as $adv) {
            if ($bdSeeAll || $adv['username'] === (string) $username) {
                $sum = badge_summary($conn, $adv['username'], $bdSettings);
                if ($sum) {
                    $bdTeam[] = $sum;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('reports: badges: ' . $e->getMessage());
    }
}
$staffRows = rp_staff($conn, $f, $deptAvailable);
$lists = [
    'deadlines' => rp_deadlines($conn, $f),
    'nocontact' => rp_nocontact($conn, $f),
    'stuck'     => rp_stuck($conn, $f),
];
$chips = rp_filter_chips($f);

// Notes by type (Settings → Lists & tags → Note types). Only shown once
// note types exist; the notes table itself is not changed.
$noteTypeRows = [];
try {
    if (note_types_all($conn, true)) {
        $noteTypeRows = note_types_report($conn, rp_where($f, 'c', 'none'), (string) ($f['from'] ?? ''), (string) ($f['to'] ?? ''));
    }
} catch (Throwable $e) {
    error_log('reports: notes by type: ' . $e->getMessage());
}

$e = static fn ($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$num = static fn ($v): string => number_format((int) $v);
$fmtDate = static function ($d): string {
    $d = substr((string) $d, 0, 10);
    return rp_valid_date($d) ? (new DateTimeImmutable($d))->format('j M Y') : '—';
};
$exportUrl = static fn (string $table): string => 'ReportsExport.php?' . rp_query_string($f, ['table' => $table]);
$withoutUrl = static function (string $key) use ($f): string {
    $g = $f;
    $g[$key] = '';
    $qs = rp_query_string($g);
    return 'reports.php' . ($qs !== '' ? '?' . $qs : '');
};
$periodLabel = ($f['from'] !== '' || $f['to'] !== '')
    ? (($f['from'] !== '' ? $fmtDate($f['from']) : 'Start') . ' – ' . ($f['to'] !== '' ? $fmtDate($f['to']) : 'today'))
    : 'All time';

$chartData = [
    'monthly' => $monthly,
    'courses' => array_slice($courses, 0, 10),
    'funnel'  => $pipeline['funnel'],
    'pipelineTotal' => $pipeline['total'],
];

$kpiCards = [
    ['Total contacts', $num($kpis['total']), 'teal', $periodLabel, null],
    ['Active', $num($kpis['active']), 'green', rp_pct($kpis['active'], $kpis['total']) . '% of total', null],
    ['Placed', $num($kpis['placed']), 'purple',
        $kpis['placed_in_period'] !== null ? $num($kpis['placed_in_period']) . ' placed in this period' : 'All placements', null],
    ['Placement rate', number_format($kpis['rate'], 1) . '%', 'teal', 'Placed ÷ total contacts', null],
    ['Opted out', $num($kpis['opted_out']), 'slate', rp_pct($kpis['opted_out'], $kpis['total']) . '% of total', null],
    ['No contact', $num($kpis['no_contact']), 'amber', 'Active, marked no contact', 'nocontact'],
    ['Deadlines ≤ ' . RP_DEADLINE_DAYS . 'd', $num($kpis['deadlines']), 'red', 'Active, not yet placed', 'deadlines'],
    ['Defaulters', $num($kpis['defaulters']), 'red', 'Payment defaulters', null],
];

$listMeta = [
    'deadlines' => ['Deadlines', 'Active contacts whose deadline is in the next ' . RP_DEADLINE_DAYS . ' days and who are not placed yet.'],
    'nocontact' => ['No contact', 'Active contacts marked as "No contact".'],
    'stuck'     => ['Stuck at a stage', 'Active contacts (not placed, not opted out) with no workflow update in ' . RP_STUCK_DAYS . ' days or more.'],
];
$listCounts = [
    'deadlines' => $kpis['deadlines'],
    'nocontact' => count($lists['nocontact']),
    'stuck'     => count($lists['stuck']),
];

$exportBtn = static function (string $table, string $label = 'Export') use ($canExport, $exportUrl, $e): string {
    if (!$canExport) return '';
    return '<a class="rp-btn rp-btn--ghost rp-btn--sm" href="' . $e($exportUrl($table)) . '" data-export="' . $e($table) . '">'
         . '<span>' . $e($label) . '</span></a>';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="<?= crm_asset_url('vendor/chartjs/chart.umd.min.js') ?>"></script>
    <link rel="stylesheet" href="../assets/css/reports.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/reports.css'); ?>">
    <?php if ($bdSettings['enabled']): ?><link rel="stylesheet" href="<?= crm_asset_url('css/badges.css') ?>"><?php endif; ?>
<?= crm_head_assets() ?>
</head>
<body>

<?= crm_top_nav(['username' => $username ?? '', 'profile_pic' => $profile_pic ?? '']) ?>
<?php render_profile_modal($userData ?? []); ?>
<?php crm_sidebar(); ?>

<main class="dashboard-container rp-page">

    <!-- Page header -->
    <div class="rp-header">
        <div>
            <h1 class="rp-title">Reports</h1>
            <p class="rp-subtitle">
                Enrolments, placements, workflow progress and the contacts that need attention.
            </p>
        </div>
        <div class="rp-header__meta">
            <span class="rp-scope">
                <?= $isBoss ? 'All staff' : 'Your contacts only' ?>
            </span>
            <span class="rp-updated">Updated <?= $e(date('j M Y, H:i')) ?></span>
        </div>
    </div>

    <!-- Filters -->
    <section class="rp-card rp-filters" aria-labelledby="rpFiltersTitle">
        <form method="get" action="reports.php" id="rpFilterForm">
            <div class="rp-filters__head">
                <h2 id="rpFiltersTitle" class="rp-card__title">Filters</h2>
                <div class="rp-quick" role="group" aria-label="Quick date ranges">
                    <button type="button" class="rp-chip-btn" data-range="30d">Last 30 days</button>
                    <button type="button" class="rp-chip-btn" data-range="90d">Last 90 days</button>
                    <button type="button" class="rp-chip-btn" data-range="ytd">This year</button>
                    <button type="button" class="rp-chip-btn" data-range="12m">Last 12 months</button>
                </div>
            </div>
            <div class="rp-filters__grid">
                <label class="rp-field">
                    <span>From (enrolled)</span>
                    <input type="date" name="from" id="rpFrom" value="<?= $e($f['from']) ?>">
                </label>
                <label class="rp-field">
                    <span>To (enrolled)</span>
                    <input type="date" name="to" id="rpTo" value="<?= $e($f['to']) ?>">
                </label>
                <?php if ($isBoss): ?>
                <label class="rp-field">
                    <span>Staff member</span>
                    <select name="staff">
                        <option value="">All staff</option>
                        <?php foreach ($options['staff'] as $s): ?>
                            <option value="<?= $e($s['username']) ?>" <?= $f['staff'] === $s['username'] ? 'selected' : '' ?>>
                                <?= $e($s['username']) ?><?= !empty($s['department']) ? ' · ' . $e($s['department']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php if ($deptAvailable): ?>
                <label class="rp-field">
                    <span>Department</span>
                    <select name="department">
                        <option value="">All departments</option>
                        <?php foreach ($options['departments'] as $d): ?>
                            <option value="<?= $e($d) ?>" <?= $f['department'] === $d ? 'selected' : '' ?>><?= $e($d) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>
                <?php endif; ?>
                <label class="rp-field">
                    <span>Course</span>
                    <select name="course">
                        <option value="">All courses</option>
                        <?php foreach ($options['courses'] as $c): ?>
                            <option value="<?= $e($c) ?>" <?= $f['course'] === $c ? 'selected' : '' ?>><?= $e($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="rp-field">
                    <span>Package</span>
                    <select name="package">
                        <option value="">All packages</option>
                        <?php foreach ($options['packages'] as $p): ?>
                            <option value="<?= $e($p) ?>" <?= $f['package'] === $p ? 'selected' : '' ?>><?= $e($p) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="rp-field">
                    <span>Guarantee</span>
                    <select name="guarantee">
                        <option value="">Any</option>
                        <option value="yes" <?= $f['guarantee'] === 'yes' ? 'selected' : '' ?>>Guaranteed</option>
                        <option value="no" <?= $f['guarantee'] === 'no' ? 'selected' : '' ?>>No guarantee</option>
                    </select>
                </label>
                <div class="rp-filters__actions">
                    <button type="submit" class="rp-btn rp-btn--primary"><span>Apply</span></button>
                    <a href="reports.php" class="rp-btn rp-btn--ghost"><span>Reset</span></a>
                </div>
            </div>
            <div class="rp-chips" aria-live="polite">
                <?php if ($chips): ?>
                    <span class="rp-chips__label">Active filters:</span>
                    <?php foreach ($chips as $key => $label): ?>
                        <a class="rp-chip" href="<?= $e($withoutUrl($key)) ?>" title="Remove this filter">
                            <?= $e($label) ?> <span class="rp-chip__x" aria-hidden="true">&times;</span><span class="rp-sr">Remove</span>
                        </a>
                    <?php endforeach; ?>
                <?php else: ?>
                    <span class="rp-chips__label">No filters applied — showing <?= $isBoss ? 'every contact' : 'all your contacts' ?>. Dates filter by enrolment date; the placement trend uses the placement date.</span>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <!-- KPIs -->
    <section class="rp-kpis" aria-label="Key figures">
        <?php foreach ($kpiCards as [$label, $value, $tone, $sub, $tab]): ?>
            <?php $tag = $tab ? 'a' : 'div'; ?>
            <<?= $tag ?> class="rp-kpi rp-kpi--<?= $e($tone) ?>"<?= $tab ? ' href="#attention" data-open-tab="' . $e($tab) . '"' : '' ?>>
                <span class="rp-kpi__body">
                    <span class="rp-kpi__label"><?= $e($label) ?></span>
                    <span class="rp-kpi__value"><?= $e($value) ?></span>
                    <span class="rp-kpi__sub"><?= $e($sub) ?></span>
                </span>
            </<?= $tag ?>>
        <?php endforeach; ?>
    </section>

    <!-- Charts -->
    <section class="rp-grid rp-grid--charts">
        <article class="rp-card rp-card--fill">
            <div class="rp-card__head">
                <div>
                    <h2 class="rp-card__title">Enrolments vs placements</h2>
                    <p class="rp-card__sub">Per month · <?= $e($monthly['labels'][0] ?? '') ?> – <?= $e(end($monthly['labels']) ?: '') ?>
                        · <?= $num(array_sum($monthly['enrolled'])) ?> enrolled, <?= $num(array_sum($monthly['placed'])) ?> placed</p>
                </div>
            </div>
            <div class="rp-chart rp-chart--tall"><canvas id="rpTrendChart" aria-label="Monthly enrolments and placements" role="img"></canvas></div>
        </article>

        <article class="rp-card">
            <div class="rp-card__head">
                <div>
                    <h2 class="rp-card__title">Courses</h2>
                    <p class="rp-card__sub">Contacts and placements by course</p>
                </div>
                <?= $exportBtn('courses') ?>
            </div>
            <?php if ($courses): ?>
                <div class="rp-chart"><canvas id="rpCourseChart" aria-label="Contacts and placements by course" role="img"></canvas></div>
                <div class="rp-table-wrap rp-table-wrap--compact">
                    <table class="rp-table">
                        <thead><tr><th>Course</th><th class="num">Contacts</th><th class="num">Placed</th><th class="num">Rate</th></tr></thead>
                        <tbody>
                        <?php foreach ($courses as $c): ?>
                            <tr>
                                <td><?= $e($c['course']) ?></td>
                                <td class="num"><?= $num($c['contacts']) ?></td>
                                <td class="num"><?= $num($c['placed']) ?></td>
                                <td class="num"><?= number_format($c['rate'], 1) ?>%</td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="rp-empty">No contacts match these filters.</div>
            <?php endif; ?>
        </article>
    </section>

    <!-- Funnel -->
    <section class="rp-card">
        <div class="rp-card__head">
            <div>
                <h2 class="rp-card__title">Workflow pipeline</h2>
                <p class="rp-card__sub"><?= $num($pipeline['total']) ?> contacts still in the programme (active, not opted out) · completed per stage and conversion from the previous stage</p>
            </div>
        </div>
        <div class="rp-funnel">
            <div class="rp-chart rp-chart--funnel"><canvas id="rpFunnelChart" aria-label="Workflow funnel" role="img"></canvas></div>
            <div class="rp-table-wrap">
                <table class="rp-table rp-table--funnel">
                    <thead><tr><th>Stage</th><th class="num">Done</th><th class="num">In progress</th><th class="num">Not started</th><th class="num">Conversion</th></tr></thead>
                    <tbody>
                    <?php foreach ($pipeline['funnel'] as $i => $row): $st = $pipeline['stages'][$row['stage']]; ?>
                        <tr>
                            <td><span class="rp-step"><?= $i + 1 ?></span><?= $e($row['stage']) ?></td>
                            <td class="num"><strong><?= $num($row['count']) ?></strong> <span class="rp-muted"><?= number_format($row['pct_of_total'], 0) ?>%</span></td>
                            <td class="num"><?= $num($st['inprogress']) ?></td>
                            <td class="num"><?= $num($st['incomplete']) ?></td>
                            <td class="num">
                                <?php if ($row['conversion'] === null): ?>
                                    <span class="rp-muted">—</span>
                                <?php else: $cv = $row['conversion']; ?>
                                    <span class="rp-pill <?= $cv >= 75 ? 'rp-pill--good' : ($cv >= 40 ? 'rp-pill--mid' : 'rp-pill--low') ?>"><?= number_format($cv, 0) ?>%</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- Staff performance -->
    <section class="rp-card" id="staff">
        <div class="rp-card__head">
            <div>
                <h2 class="rp-card__title"><?= $isBoss ? 'Staff performance' : 'Your performance' ?></h2>
                <p class="rp-card__sub">Contacts assigned to each person · click a column heading to sort</p>
            </div>
            <?= $exportBtn('staff') ?>
        </div>
        <?php if ($staffRows): ?>
        <div class="rp-table-wrap">
            <table class="rp-table rp-table--sortable" id="rpStaffTable">
                <thead>
                <tr>
                    <th data-sort="text" aria-sort="none"><button type="button">Staff member</button></th>
                    <?php if ($deptAvailable): ?>
                    <th data-sort="text" aria-sort="none"><button type="button">Department</button></th>
                    <?php endif; ?>
                    <th data-sort="num" class="num" aria-sort="descending"><button type="button">Contacts</button></th>
                    <th data-sort="num" class="num" aria-sort="none"><button type="button">Active</button></th>
                    <th data-sort="num" class="num" aria-sort="none"><button type="button">Placed</button></th>
                    <th data-sort="num" class="num" aria-sort="none"><button type="button">Placement rate</button></th>
                    <th data-sort="num" class="num" aria-sort="none"><button type="button">Opted out</button></th>
                    <th data-sort="num" aria-sort="none"><button type="button">Avg. progress</button></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($staffRows as $s): ?>
                    <tr>
                        <td data-value="<?= $e(strtolower($s['user'])) ?>">
                            <span class="rp-avatar" aria-hidden="true"><?= $e(strtoupper(mb_substr($s['user'], 0, 1))) ?></span><?= $e($s['user']) ?>
                        </td>
                        <?php if ($deptAvailable): ?>
                        <td data-value="<?= $e(strtolower($s['department'])) ?>">
                            <?= $s['department'] !== '' ? '<span class="rp-tag">' . $e($s['department']) . '</span>' : '<span class="rp-muted">—</span>' ?>
                        </td>
                        <?php endif; ?>
                        <td class="num" data-value="<?= (int) $s['contacts'] ?>"><?= $num($s['contacts']) ?></td>
                        <td class="num" data-value="<?= (int) $s['active'] ?>"><?= $num($s['active']) ?></td>
                        <td class="num" data-value="<?= (int) $s['placed'] ?>"><?= $num($s['placed']) ?></td>
                        <td class="num" data-value="<?= $e($s['rate']) ?>"><?= number_format($s['rate'], 1) ?>%</td>
                        <td class="num" data-value="<?= (int) $s['opted_out'] ?>"><?= $num($s['opted_out']) ?></td>
                        <td data-value="<?= $e($s['progress']) ?>">
                            <div class="rp-progress" title="<?= number_format($s['progress'], 1) ?>% of workflow stages complete">
                                <span class="rp-progress__bar"><span style="width: <?= min(100, max(0, (float) $s['progress'])) ?>%"></span></span>
                                <span class="rp-progress__val"><?= number_format($s['progress'], 0) ?>%</span>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="rp-empty">No contacts match these filters.</div>
        <?php endif; ?>
    </section>

    <?php if ($bdTeam): ?>
    <!-- Targets & badges -->
    <section class="rp-card" id="badges">
        <div class="rp-card__head">
            <div>
                <h2 class="rp-card__title"><?= count($bdTeam) > 1 ? 'Team targets and badges' : 'Your targets and badges' ?></h2>
                <p class="rp-card__sub">This month's placements against target, streaks in working days, and badges earned · set in Settings → Targets &amp; badges</p>
            </div>
        </div>
        <div class="rp-table-wrap">
            <table class="rp-table">
                <thead>
                <tr>
                    <th>Advisor</th>
                    <th class="num"><?= $e(date('F')) ?> placed</th>
                    <th class="num">Target</th>
                    <th class="num">Notes streak</th>
                    <th class="num">Follow-up streak</th>
                    <th>Badges</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($bdTeam as $bt): ?>
                <tr>
                    <td><strong><?= $e($bt['username']) ?></strong></td>
                    <td class="num"><?= (int) $bt['month']['placed'] ?></td>
                    <td class="num"><?= $bt['month']['target'] > 0 ? (int) $bt['month']['target'] . ($bt['month']['placed'] >= $bt['month']['target'] ? ' ✓' : '') : '–' ?></td>
                    <td class="num"><?= (int) $bt['notes']['current'] ?> <span class="bd-muted">(best <?= (int) $bt['notes']['best'] ?>)</span></td>
                    <td class="num"><?= (int) $bt['followup'] ?></td>
                    <td><span class="bd-team-badges"><?php foreach ($bt['badges'] as $b) { if ($b['earned']) { echo badge_icon($b, 'sm'); } } ?><?= $bt['earned_count'] ? '' : '<span class="bd-muted">None yet</span>' ?></span></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($noteTypeRows): $ntTotal = array_sum(array_column($noteTypeRows, 'total')); ?>
    <!-- Notes by type -->
    <section class="rp-card" id="note-types">
        <div class="rp-card__head">
            <div>
                <h2 class="rp-card__title">Notes by type</h2>
                <p class="rp-card__sub">Notes written <?= ($f['from'] ?? '') !== '' || ($f['to'] ?? '') !== '' ? 'in the chosen dates' : 'so far' ?> on the contacts these filters cover · types are set in Settings → Lists &amp; tags</p>
            </div>
        </div>
        <div class="rp-table-wrap">
            <table class="rp-table">
                <thead>
                <tr>
                    <th>Type</th>
                    <th class="num">Notes</th>
                    <th class="num">This month</th>
                    <th>Share</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($noteTypeRows as $nt): $share = $ntTotal > 0 ? 100 * $nt['total'] / $ntTotal : 0; ?>
                    <tr>
                        <td><?= $nt['id'] > 0 ? crm_chip($nt['name'], $nt['colour']) : '<span class="rp-muted">' . $e($nt['name']) . '</span>' ?></td>
                        <td class="num"><?= $num($nt['total']) ?></td>
                        <td class="num"><?= $num($nt['month']) ?></td>
                        <td>
                            <div class="rp-progress" title="<?= number_format($share, 1) ?>% of these notes">
                                <span class="rp-progress__bar"><span style="width: <?= min(100, max(0, $share)) ?>%"></span></span>
                                <span class="rp-progress__val"><?= number_format($share, 0) ?>%</span>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <!-- Needs attention -->
    <section class="rp-card" id="attention">
        <div class="rp-card__head">
            <div>
                <h2 class="rp-card__title">Needs attention</h2>
                <p class="rp-card__sub">Follow these contacts up first. Click a row to open the contact.</p>
            </div>
        </div>
        <div class="rp-tabs" role="tablist" aria-label="Needs attention lists">
            <?php $first = true; foreach ($listMeta as $key => [$label]): ?>
                <button type="button" role="tab" class="rp-tab<?= $first ? ' is-active' : '' ?>" id="tab-<?= $key ?>"
                        aria-controls="panel-<?= $key ?>" aria-selected="<?= $first ? 'true' : 'false' ?>" data-tab="<?= $key ?>">
                    <span><?= $e($label) ?></span>
                    <span class="rp-count<?= $listCounts[$key] > 0 ? ' rp-count--alert' : '' ?>"><?= $num($listCounts[$key]) ?><?= $listCounts[$key] >= RP_LIST_LIMIT ? '+' : '' ?></span>
                </button>
            <?php $first = false; endforeach; ?>
        </div>

        <?php $first = true; foreach ($listMeta as $key => [$label, $desc]): $rows = $lists[$key]; ?>
            <div class="rp-panel" role="tabpanel" id="panel-<?= $key ?>" aria-labelledby="tab-<?= $key ?>"<?= $first ? '' : ' hidden' ?>>
                <div class="rp-panel__bar">
                    <p class="rp-muted"><?= $e($desc) ?><?= count($rows) >= RP_LIST_LIMIT ? ' Showing the first ' . RP_LIST_LIMIT . ' — export for the full list.' : '' ?></p>
                    <?= $exportBtn($key) ?>
                </div>
                <?php if ($rows): ?>
                <div class="rp-table-wrap">
                    <table class="rp-table rp-table--list">
                        <thead>
                        <tr>
                            <th>Contact</th>
                            <th>Course</th>
                            <?php if ($isBoss): ?><th>Assigned to</th><?php endif; ?>
                            <?php if ($key === 'deadlines'): ?>
                                <th>Deadline</th><th class="num">Days left</th>
                            <?php elseif ($key === 'nocontact'): ?>
                                <th>Enrolled</th><th>Deadline</th>
                            <?php else: ?>
                                <th>Current stage</th><th>Last update</th><th class="num">Idle days</th>
                            <?php endif; ?>
                            <th class="rp-sr-col"><span class="rp-sr">Open</span></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $r): $href = 'contact_preview.php?id=' . (int) $r['id']; ?>
                            <tr class="rp-row-link" data-href="<?= $e($href) ?>">
                                <td>
                                    <a href="<?= $e($href) ?>" class="rp-contact">
                                        <strong><?= $e(trim(($r['name'] ?? '') . ' ' . ($r['surname'] ?? ''))) ?: 'Unnamed contact' ?></strong>
                                        <span class="rp-muted"><?= $e($r['profile_id'] ?: ($r['email'] ?? '')) ?></span>
                                    </a>
                                </td>
                                <td><?= $e($r['course'] ?: '—') ?></td>
                                <?php if ($isBoss): ?><td><?= $e($r['assigned_user'] ?: 'Unassigned') ?></td><?php endif; ?>
                                <?php if ($key === 'deadlines'): $d = (int) $r['days_left']; ?>
                                    <td><?= $e($fmtDate($r['end_date'])) ?></td>
                                    <td class="num"><span class="rp-pill <?= $d <= 3 ? 'rp-pill--low' : ($d <= 7 ? 'rp-pill--mid' : 'rp-pill--neutral') ?>"><?= $d === 0 ? 'Today' : $d . ' day' . ($d === 1 ? '' : 's') ?></span></td>
                                <?php elseif ($key === 'nocontact'): ?>
                                    <td><?= $e($fmtDate($r['enrolled_date'])) ?></td>
                                    <td><?= $e($fmtDate($r['end_date'])) ?></td>
                                <?php else: ?>
                                    <td><span class="rp-tag"><?= $e($r['stage']) ?></span></td>
                                    <td><?= $r['last_update'] ? $e($fmtDate($r['last_update'])) : '<span class="rp-muted">Never</span>' ?></td>
                                    <td class="num"><?= $r['idle_days'] !== null ? $num($r['idle_days']) : '—' ?></td>
                                <?php endif; ?>
                                <td class="rp-open"><a href="<?= $e($href) ?>" aria-label="Open contact"><i class="bi bi-chevron-right" aria-hidden="true"></i></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                    <div class="rp-empty rp-empty--good">Nothing here — all clear.</div>
                <?php endif; ?>
            </div>
        <?php $first = false; endforeach; ?>
    </section>

    <?php if (!$canExport): ?>
        <p class="rp-footnote">Excel export is turned off for your account. Ask a manager to enable staff exports in Settings.</p>
    <?php endif; ?>
</main>

<script id="rpData" type="application/json"><?= json_encode($chartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
(function () {
  'use strict';

  // ---------- Mobile menu ----------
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

  // ---------- Profile menu ----------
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

  // ---------- Quick date ranges ----------
  const form = document.getElementById('rpFilterForm');
  const fromEl = document.getElementById('rpFrom');
  const toEl = document.getElementById('rpTo');
  const iso = function (d) {
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  };
  document.querySelectorAll('[data-range]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      const today = new Date();
      const start = new Date(today);
      switch (btn.dataset.range) {
        case '30d': start.setDate(start.getDate() - 29); break;
        case '90d': start.setDate(start.getDate() - 89); break;
        case 'ytd': start.setMonth(0, 1); break;
        case '12m': start.setMonth(start.getMonth() - 11, 1); break;
      }
      fromEl.value = iso(start);
      toEl.value = iso(today);
      form.submit();
    });
  });
  // Don't send empty fields: keeps the address short and shareable.
  form.addEventListener('submit', function () {
    form.querySelectorAll('input, select').forEach(function (el) { el.disabled = el.value === ''; });
  });

  // ---------- Sortable staff table ----------
  const table = document.getElementById('rpStaffTable');
  if (table) {
    const ths = Array.from(table.tHead.rows[0].cells);
    ths.forEach(function (th, idx) {
      const btn = th.querySelector('button');
      if (!btn) return;
      btn.addEventListener('click', function () {
        const numeric = th.dataset.sort === 'num';
        const dir = th.getAttribute('aria-sort') === 'descending' ? 'ascending'
                  : th.getAttribute('aria-sort') === 'ascending' ? 'descending'
                  : (numeric ? 'descending' : 'ascending');
        ths.forEach(function (o) { o.setAttribute('aria-sort', 'none'); });
        th.setAttribute('aria-sort', dir);
        const body = table.tBodies[0];
        const rows = Array.from(body.rows);
        const mul = dir === 'ascending' ? 1 : -1;
        rows.sort(function (a, b) {
          const x = a.cells[idx].dataset.value || '';
          const y = b.cells[idx].dataset.value || '';
          const c = numeric ? (parseFloat(x) || 0) - (parseFloat(y) || 0) : x.localeCompare(y);
          return c * mul || a.cells[0].dataset.value.localeCompare(b.cells[0].dataset.value);
        });
        rows.forEach(function (r) { body.appendChild(r); });
      });
    });
  }

  // ---------- Needs-attention tabs ----------
  const tabs = Array.from(document.querySelectorAll('.rp-tab'));
  function showTab(name) {
    tabs.forEach(function (t) {
      const on = t.dataset.tab === name;
      t.classList.toggle('is-active', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
      document.getElementById('panel-' + t.dataset.tab).hidden = !on;
    });
  }
  tabs.forEach(function (t, i) {
    t.addEventListener('click', function () { showTab(t.dataset.tab); });
    t.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
      const next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
      showTab(next.dataset.tab);
      next.focus();
    });
  });
  document.querySelectorAll('[data-open-tab]').forEach(function (a) {
    a.addEventListener('click', function () { showTab(a.dataset.openTab); });
  });
  document.querySelectorAll('.rp-row-link').forEach(function (row) {
    row.addEventListener('click', function (e) {
      if (e.target.closest('a')) return;
      window.location.href = row.dataset.href;
    });
  });

  // ---------- Charts ----------
  const data = JSON.parse(document.getElementById('rpData').textContent);
  const charts = [];

  function palette() {
    const dark = document.documentElement.getAttribute('data-theme') === 'dark';
    return {
      dark: dark,
      text: dark ? '#cbd5e1' : '#475569',
      grid: dark ? 'rgba(255,255,255,0.07)' : 'rgba(15,23,42,0.06)',
      teal: '#00B2A9',
      tealSoft: dark ? 'rgba(0,178,169,0.55)' : 'rgba(0,178,169,0.75)',
      purple: dark ? '#b48af0' : '#8b5cf6',
      tooltipBg: dark ? '#0b1220' : '#1B1D21'
    };
  }

  function baseOptions(p, extra) {
    return Object.assign({
      responsive: true,
      maintainAspectRatio: false,
      animation: { duration: 400 },
      plugins: {
        legend: { labels: { color: p.text, usePointStyle: true, boxWidth: 8, font: { family: 'Inter', size: 12 } } },
        tooltip: { backgroundColor: p.tooltipBg, padding: 10, cornerRadius: 8, titleFont: { family: 'Inter' }, bodyFont: { family: 'Inter' } }
      },
      scales: {
        x: { ticks: { color: p.text, font: { family: 'Inter', size: 11 } }, grid: { display: false }, border: { display: false } },
        y: { beginAtZero: true, ticks: { color: p.text, precision: 0, font: { family: 'Inter', size: 11 } }, grid: { color: p.grid }, border: { display: false } }
      }
    }, extra || {});
  }

  function draw() {
    if (typeof Chart === 'undefined') {
      document.querySelectorAll('.rp-chart').forEach(function (el) {
        if (!el.querySelector('.rp-chart-missing')) {
          el.insertAdjacentHTML('beforeend', '<p class="rp-chart-missing">Charts could not load. Check your internet connection.</p>');
        }
      });
      return;
    }
    charts.splice(0).forEach(function (c) { c.destroy(); });
    const p = palette();

    const trend = document.getElementById('rpTrendChart');
    if (trend) {
      charts.push(new Chart(trend, {
        data: {
          labels: data.monthly.labels,
          datasets: [
            { type: 'bar', label: 'Enrolments', data: data.monthly.enrolled, backgroundColor: p.tealSoft, borderRadius: 6, maxBarThickness: 28, order: 2 },
            { type: 'line', label: 'Placements', data: data.monthly.placed, borderColor: p.purple, backgroundColor: p.purple,
              tension: 0.35, pointRadius: 3, pointHoverRadius: 5, borderWidth: 2.5, order: 1 }
          ]
        },
        options: (function () {
          const o = baseOptions(p, { interaction: { mode: 'index', intersect: false } });
          o.plugins.legend.labels.sort = function (a, b) { return a.datasetIndex - b.datasetIndex; };
          return o;
        })()
      }));
    }

    const course = document.getElementById('rpCourseChart');
    if (course && data.courses.length) {
      charts.push(new Chart(course, {
        type: 'bar',
        data: {
          labels: data.courses.map(function (c) { return c.course; }),
          datasets: [
            { label: 'Contacts', data: data.courses.map(function (c) { return c.contacts; }), backgroundColor: p.tealSoft, borderRadius: 5, maxBarThickness: 18 },
            { label: 'Placed', data: data.courses.map(function (c) { return c.placed; }), backgroundColor: p.purple, borderRadius: 5, maxBarThickness: 18 }
          ]
        },
        options: (function () {
          const o = baseOptions(p, { indexAxis: 'y' });
          o.scales = {
            x: { beginAtZero: true, ticks: { color: p.text, precision: 0 }, grid: { color: p.grid }, border: { display: false } },
            y: { ticks: { color: p.text, font: { family: 'Inter', size: 11 } }, grid: { display: false }, border: { display: false } }
          };
          return o;
        })()
      }));
    }

    const funnel = document.getElementById('rpFunnelChart');
    if (funnel) {
      const n = data.funnel.length;
      charts.push(new Chart(funnel, {
        type: 'bar',
        data: {
          labels: data.funnel.map(function (s) { return s.stage; }),
          datasets: [{
            label: 'Completed',
            data: data.funnel.map(function (s) { return s.count; }),
            backgroundColor: data.funnel.map(function (s, i) { return 'rgba(0,178,169,' + (1 - (i / n) * 0.6).toFixed(2) + ')'; }),
            borderRadius: 6,
            maxBarThickness: 22
          }]
        },
        options: (function () {
          const o = baseOptions(p, { indexAxis: 'y' });
          o.plugins.legend = { display: false };
          o.plugins.tooltip.callbacks = {
            label: function (ctx) {
              const s = data.funnel[ctx.dataIndex];
              const lines = [s.count + ' completed (' + s.pct_of_total + '% of ' + data.pipelineTotal + ')'];
              if (s.conversion !== null) lines.push(s.conversion + '% of the previous stage');
              return lines;
            }
          };
          o.scales = {
            x: { beginAtZero: true, suggestedMax: Math.max(1, data.pipelineTotal), ticks: { color: p.text, precision: 0 }, grid: { color: p.grid }, border: { display: false } },
            y: { ticks: { color: p.text, font: { family: 'Inter', size: 11 } }, grid: { display: false }, border: { display: false } }
          };
          return o;
        })()
      }));
    }
  }

  draw();
  document.addEventListener('crm-theme-change', draw);
})();

function checkCachePrompt() {
    const today = new Date().toDateString();
    const lastPrompt = localStorage.getItem('cache_prompt_date');

    if (lastPrompt !== today) {
        // Update the date immediately
        localStorage.setItem('cache_prompt_date', today);

        // Perform a forced reload
        location.reload(true);
    }
}

// Run on page load
window.addEventListener('load', checkCachePrompt);
</script>
</body>
</html>
