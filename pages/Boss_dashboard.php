<?php

declare(strict_types=1);

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();

header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");
header("Referrer-Policy: strict-origin-when-cross-origin");
header("Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), bluetooth=()");
header("Strict-Transport-Security: max-age=31536000; includeSubDomains; preload");
header("X-DNS-Prefetch-Control: off");
header("Cross-Origin-Resource-Policy: same-origin");
header("Cross-Origin-Opener-Policy: same-origin");
header("X-Download-Options: noopen");
header("X-Permitted-Cross-Domain-Policies: none");
header("Cache-Control: no-store, no-cache, must-revalidate, private");
header("Pragma: no-cache");
header("Expires: 0");

$timeout = 7200;

if (!isset($_SESSION['username'])) {
    header("Location: Login.php");
    exit();
}

if (
    isset($_SESSION['LAST_ACTIVITY']) &&
    (time() - $_SESSION['LAST_ACTIVITY']) > $timeout
) {
    session_unset();
    session_destroy();
    header("Location: Login.php");
    exit();
}

$_SESSION['LAST_ACTIVITY'] = time();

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


require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/custom_fields.php';
require_once __DIR__ . '/../includes/dashboard_cards.php';
require_once __DIR__ . '/../includes/badges_ui.php';

if (!isset($conn) || !$conn) {
    die('Database connection unavailable.');
}

$csrfToken = CsrfToken::generate();

$lastPage = basename($_SERVER['PHP_SELF']);

function getClientIP(): string
{
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        return $_SERVER['HTTP_CLIENT_IP'];
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
}

$clientIP = getClientIP();

$stmt = $conn->prepare(
    "UPDATE users
     SET last_login_time = NOW(),
         last_ip_address = ?,
         last_page_visited = ?
     WHERE username = ?"
);
$stmt->bind_param("sss", $clientIP, $lastPage, $username);
$stmt->execute();
$stmt->close();

$stmt = $conn->prepare(
    "SELECT username, email, profile_pic, role, id
     FROM users
     WHERE username = ?"
);
$stmt->bind_param("s", $username);
$stmt->execute();
$userData = $stmt->get_result()->fetch_assoc();
$stmt->close();

$current_role = $userData['role'] ?? 'staff';
$profile_pic  = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';
$user_id      = $userData['id'] ?? null;

// Login sends every role here (users.role is staff, manager, boss or developer).
$allowedRoles = ['boss', 'manager', 'developer', 'staff'];
if (!in_array(strtolower($current_role), $allowedRoles, true)) {
    die('Access denied.');
}
$isBoss = strtolower($current_role) === 'boss';

/*
 * Date 22/10/2026 - Updated By Darren van der Velde
 *
 * Flag contacts that do not meet the active requirements
 * and automatically mark them as inactive on page load.
 *
 * If a contact is Placed, a Defaulter, NoContact, Opted Out,
 * or Deadline Reached = 1, then active = 0.
 */

$updateSql = "
    UPDATE contacts
    SET active = 0
    WHERE active <> 0
      AND (
          placed_transitioned = 'Placed'
          OR opted_out = 1
          OR defaulter = 1
          OR NoContact = 1
          OR deadline_reached = 1
      )
";

if (!$conn->query($updateSql)) {
    error_log("Failed to update inactive contacts: " . $conn->error);
}

/* 
 * if the contact is active == 0 and placed, opted out defaulter and NoContact is == 0 then contact active == 1
 */
$updateContactIfZero = "
    UPDATE contacts
    set active = 1
    WHERE active <> 0
      AND (
        placed_transitioned = 'Not Placed'
        OR placed_transitioned IS NULL
        OR opted_out = 0
        OR defaulter = 0
        OR NoContact = 0
      )
";

if (!$conn->query($updateContactIfZero)) {
    error_log("Failed to update inactive contacts: " . $conn->error);
}



// ════════════════════════════════════════════════════════
//  WEEKLY NOTICE
// ════════════════════════════════════════════════════════
$message = "";
if ($isBoss && isset($_POST['update_quote'])) {
    CsrfToken::verify($_POST['csrf_token'] ?? null);
    $qt = $_POST['quote']  ?? '';
    $au = $_POST['author'] ?? 'Unknown';
    $chk = $conn->query("SELECT id FROM weekly_quotes LIMIT 1");
    if ($chk && $chk->num_rows > 0) {
        $s = $conn->prepare("UPDATE weekly_quotes SET quote=?,author=?,updated_at=NOW() WHERE id=1");
    } else {
        $s = $conn->prepare("INSERT INTO weekly_quotes (quote,author) VALUES (?,?)");
    }
    $s->bind_param("ss", $qt, $au);
    $s->execute();
    $s->close();
    $message   = "Notice updated!";
    $csrfToken = CsrfToken::rotate();
}
$qr   = $conn->query("SELECT quote,author FROM weekly_quotes ORDER BY updated_at DESC LIMIT 1");
$qrow = ($qr && $qr->num_rows > 0) ? $qr->fetch_assoc() : ['quote' => 'No notice this week.', 'author' => ''];
$quote  = $qrow['quote'];
$author = $qrow['author'];

// ════════════════════════════════════════════════════════
//  SCOPING CLAUSES
// ════════════════════════════════════════════════════════
$safeUser = $conn->real_escape_string($username);
$whereC   = $isBoss ? "1=1" : "assigned_user = '$safeUser'";
$whereJ   = $isBoss ? "1=1" : "c.assigned_user = '$safeUser'";

// Dashboard layout for this role and custom cards (Settings → Dashboard)
$dashSections = dash_sections_for($conn, (string) $current_role);

// Ivy: students needing attention (Settings → System → Ivy). Bosses see everyone, others their own.
$ivyOn = false;
$ivyList = [];
if (in_array('ivy', $dashSections, true)) {
    require_once __DIR__ . '/../includes/ivy.php';
    if (ivy_enabled()) {
        try {
            $ivyList = ivy_attention($conn, $isBoss ? '' : (string) $username);
            $ivyOn = true;
        } catch (Throwable $e) {
            error_log('dashboard: ivy: ' . $e->getMessage());
        }
    }
}
$dashCards = in_array('cards', $dashSections, true)
    ? dash_cards_for_user($conn, (string) $current_role, $isBoss, (string) $username, date('Y-m-d'))
    : [];

// Streaks and badges (Settings → Targets & badges). Off until the boss turns them on.
$bdSettings = badge_settings($conn);
$bdMine = null;
$bdUnseen = [];
if ($bdSettings['enabled']) {
    try {
        $bdIsAdvisor = !empty(badge_targets($conn)[$username])
            || (bool) badge_rows($conn, 'SELECT 1 FROM contacts WHERE assigned_user = ? LIMIT 1', 's', [(string) $username]);
        if ($bdIsAdvisor) {
            $bdMine = badge_summary($conn, (string) $username, $bdSettings);
            $bdUnseen = badge_unseen($conn, (string) $username, $bdSettings['off']);
        }
    } catch (Throwable $e) {
        error_log('dashboard: badges: ' . $e->getMessage());
    }
}

// Custom field counts the boss chose to show (Settings → Custom fields → Counts on the dashboard).
$cfDashboard = [];
try {
    $cfDashboard = cf_dashboard_counts($conn, cf_fields($conn), $isBoss ? null : (string) $username);
} catch (Throwable $e) {
    error_log('dashboard: custom field counts: ' . $e->getMessage());
}

// ════════════════════════════════════════════════════════
//  STATS BLOCK 1 — Headline numbers
// ════════════════════════════════════════════════════════
$stats = $conn->query("
    SELECT
        COUNT(*)                                           AS total,
        SUM(active = 1)                                    AS active,
        SUM(active = 0)                                    AS inactive,
        SUM(placed_transitioned = 'Placed')                AS placed,
        SUM(opted_out = 1)                                 AS opted_out,
        SUM(defaulter = 1)                                 AS defaulters,
        SUM(NoContact = 1)                                 AS no_contact,
        SUM(deadline_reached = 1)                          AS deadline_reached
    FROM contacts WHERE $whereC
")->fetch_assoc();

$placementRate = ($stats['total'] > 0)
    ? round(($stats['placed'] / $stats['total']) * 100, 1)
    : 0;

$thisMonth = $conn->query("
    SELECT COUNT(*) AS cnt FROM contacts
    WHERE $whereC AND MONTH(start_date)=MONTH(CURDATE()) AND YEAR(start_date)=YEAR(CURDATE())
")->fetch_assoc()['cnt'];

$stalled = $conn->query("
    SELECT COUNT(*) AS cnt FROM contacts c
    WHERE $whereC AND c.active=1
      AND (SELECT COUNT(*) FROM workflow w WHERE w.contact_id=c.id AND w.status='complete') = 0
")->fetch_assoc()['cnt'];

$noNotes = $conn->query("
    SELECT COUNT(*) AS cnt FROM contacts c
    WHERE $whereC AND c.active=1
      AND (SELECT COUNT(*) FROM notes n WHERE n.contact_id=c.id) = 0
")->fetch_assoc()['cnt'];

// ════════════════════════════════════════════════════════
//  STATS BLOCK 2 — Workflow
// ════════════════════════════════════════════════════════
$wf = $conn->query("
    SELECT COUNT(*) AS total_steps, SUM(status='complete') AS done_steps
    FROM workflow w JOIN contacts c ON c.id=w.contact_id WHERE $whereJ
")->fetch_assoc();
$wfPct = ($wf['total_steps'] > 0) ? round(($wf['done_steps'] / $wf['total_steps']) * 100) : 0;

$stepRows = [];
$stRes = $conn->query("
    SELECT w.step_name,
           SUM(w.status='complete')   AS done,
           SUM(w.status='incomplete') AS undone,
           COUNT(*)                   AS total
    FROM workflow w JOIN contacts c ON c.id=w.contact_id
    WHERE $whereJ
    GROUP BY w.step_name
    ORDER BY FIELD(w.step_name,
        'Welcome Email','R&R Received','Intro Call','CV Done','2nd Call',
        'CV Tailoring Call','3rd Call','LinkedIn','Job Links','Mock Interview')
");
while ($r = $stRes->fetch_assoc()) $stepRows[] = $r;

$notices = $conn->query("
    SELECT SUM(first_notice=1) AS first, SUM(second_notice=1) AS second, SUM(third_notice=1) AS third
    FROM contacts WHERE $whereC
")->fetch_assoc();

// ════════════════════════════════════════════════════════
//  STATS BLOCK 3 — Chart data
// ════════════════════════════════════════════════════════
$placementsRows = [];
$pmRes = $conn->query("
    SELECT DATE_FORMAT(placement_date,'%b %Y') AS lbl,
           MONTH(placement_date) AS mo, YEAR(placement_date) AS yr, COUNT(*) AS cnt
    FROM contacts
    WHERE $whereC AND placed_transitioned='Placed'
      AND placement_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
    GROUP BY yr, mo ORDER BY yr, mo
");
while ($r = $pmRes->fetch_assoc()) $placementsRows[] = $r;

$intakeRows = [];
$inRes = $conn->query("
    SELECT DATE_FORMAT(start_date,'%b %Y') AS lbl,
           MONTH(start_date) AS mo, YEAR(start_date) AS yr, COUNT(*) AS cnt
    FROM contacts
    WHERE $whereC AND start_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
    GROUP BY yr, mo ORDER BY yr, mo
");
while ($r = $inRes->fetch_assoc()) $intakeRows[] = $r;

$courseRows = [];
$crRes = $conn->query("
    SELECT course, COUNT(*) AS cnt FROM contacts
    WHERE $whereC AND course IS NOT NULL AND course <> ''
    GROUP BY course ORDER BY cnt DESC LIMIT 15
");
while ($r = $crRes->fetch_assoc()) $courseRows[] = $r;

$packageRows = [];
$pkRes = $conn->query("
    SELECT package, COUNT(*) AS cnt FROM contacts
    WHERE $whereC AND package IS NOT NULL AND package <> ''
    GROUP BY package ORDER BY cnt DESC
");
while ($r = $pkRes->fetch_assoc()) $packageRows[] = $r;

$statusChart = [
    'Active'    => (int)($stats['active']    ?? 0),
    'Opted Out' => (int)($stats['opted_out'] ?? 0),
    'Defaulter' => (int)($stats['defaulters']?? 0),
    'No Contact'=> (int)($stats['no_contact']?? 0),
    'Inactive'  => max(0, (int)($stats['inactive']??0) - (int)($stats['opted_out']??0) - (int)($stats['defaulters']??0) - (int)($stats['no_contact']??0)),
];

// ════════════════════════════════════════════════════════
//  STATS BLOCK 4 — Panels / Feeds
// ════════════════════════════════════════════════════════
$onlineUsers = [];
$ouRes = $conn->query("
    SELECT username, last_page_visited, last_login_time
    FROM users
    WHERE last_login_time >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
      AND LOWER(role) NOT IN ('developer')
    ORDER BY last_login_time DESC
");
while ($r = $ouRes->fetch_assoc()) $onlineUsers[] = $r;

$leaderboard = [];
if ($isBoss) {
    $lbRes = $conn->query("
        SELECT assigned_user,
               COUNT(*)                          AS total,
               SUM(active=1)                     AS active,
               SUM(placed_transitioned='Placed') AS placed,
               SUM(opted_out=1)                  AS opted_out
        FROM contacts
        GROUP BY assigned_user ORDER BY placed DESC, active DESC LIMIT 10
    ");
    while ($r = $lbRes->fetch_assoc()) $leaderboard[] = $r;
}

$recentNotes = [];
$rnRes = $conn->query("
    SELECT n.id, n.content, n.title, n.created_by, n.date, c.name, c.surname, c.id AS contact_id
    FROM notes n JOIN contacts c ON c.id=n.contact_id
    WHERE $whereJ ORDER BY n.date DESC LIMIT 6
");
while ($r = $rnRes->fetch_assoc()) $recentNotes[] = $r;

$deadlineSoon = [];
$dlRes = $conn->query("
    SELECT id, name, surname, end_date, assigned_user,
           DATEDIFF(end_date, CURDATE()) AS days_left
    FROM contacts
    WHERE $whereC AND active=1 AND deadline_reached=0
      AND end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 14 DAY)
    ORDER BY end_date ASC LIMIT 10
");
while ($r = $dlRes->fetch_assoc()) $deadlineSoon[] = $r;

$recentPlaced = [];
$rpRes = $conn->query("
    SELECT id, name, surname, placement_date, assigned_user, course
    FROM contacts
    WHERE $whereC AND placed_transitioned='Placed'
    ORDER BY placement_date DESC LIMIT 6
");
while ($r = $rpRes->fetch_assoc()) $recentPlaced[] = $r;

$recentContacts = [];
$rcRes = $conn->query("
    SELECT id, name, surname, course, assigned_user, start_date
    FROM contacts WHERE $whereC
    ORDER BY start_date DESC LIMIT 5
");
while ($r = $rcRes->fetch_assoc()) $recentContacts[] = $r;

// ════════════════════════════════════════════════════════
//  HOME WIDGETS: my tasks, the week ahead, headlines
// ════════════════════════════════════════════════════════
// Each helper is optional: if a file is missing on the server the widget it
// feeds is simply left empty instead of the whole dashboard failing.
foreach (['bank_holidays.php', 'news.php', 'departments.php'] as $dashInc) {
    if (is_file(__DIR__ . '/../includes/' . $dashInc)) {
        require_once __DIR__ . '/../includes/' . $dashInc;
    } else {
        error_log('Dashboard: includes/' . $dashInc . ' is missing on the server');
    }
}

$todayYmd   = date('Y-m-d');
$weekEndYmd = date('Y-m-d', strtotime('+7 days'));
$hour       = (int) date('G');
$greeting   = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
// Festive greeting on Christmas Eve/Day/Boxing Day, New Year's Eve/Day and Valentine's Day (Settings → Festive themes).
$festiveOn  = function_exists('crm_season') && crm_season() !== '';
if ($festiveOn && ($fg = crm_festive_greeting($todayYmd)) !== null) {
    $greeting = $fg;
}

// Safe defaults, so the page still renders if anything below fails
$tasksReady   = false;
$myTasks      = [];
$taskOverdue  = 0;
$taskToday    = 0;
$weekTasks    = [];
$myOpenTasks  = 0;
$weekAhead    = [];
$nextHoliday  = [];
$placedNoDate = 0;
$headlines    = [];

try {
// My open tasks (the Tasks page needs database/migrations/2026_12_24_tasks.sql)
$tasksReady   = function_exists('crm_tasks_ready') && crm_tasks_ready($conn);
if ($tasksReady) {
    $st = $conn->prepare("
        SELECT t.id, t.title, t.due_date, t.priority, t.status, t.contact_id,
               c.name AS c_name, c.surname AS c_surname
        FROM tasks t
        LEFT JOIN contacts c ON c.id = t.contact_id
        WHERE t.assigned_to = ? AND t.status <> 'done'
        ORDER BY (t.due_date IS NULL), t.due_date ASC,
                 FIELD(t.priority, 'urgent', 'high', 'normal', 'low'), t.id DESC
        LIMIT 50
    ");
    $st->bind_param('s', $username);
    $st->execute();
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) {
        $due = $r['due_date'];
        if ($due !== null && $due < $todayYmd) $taskOverdue++;
        if ($due === $todayYmd) $taskToday++;
        if ($due !== null && $due >= $todayYmd && $due <= $weekEndYmd) $weekTasks[] = $r;
        if (count($myTasks) < 6) $myTasks[] = $r;
    }
    $st->close();
}
$myOpenTasks = $tasksReady ? (int) $conn->query(
    "SELECT COUNT(*) AS n FROM tasks WHERE status <> 'done' AND assigned_to = '" . $conn->real_escape_string($username) . "'"
)->fetch_assoc()['n'] : 0;

// The week ahead: deadlines, tasks and bank holidays in the next 7 days
$weekAhead = [];
foreach ($deadlineSoon as $d) {
    if ($d['end_date'] <= $weekEndYmd) {
        $weekAhead[] = [
            'date' => $d['end_date'], 'type' => 'deadline',
            'title' => trim($d['name'] . ' ' . $d['surname']),
            'meta' => 'Deadline' . ($isBoss && $d['assigned_user'] ? ' · ' . $d['assigned_user'] : ''),
            'url' => 'contact_preview.php?id=' . (int) $d['id'],
        ];
    }
}
foreach ($weekTasks as $t) {
    $weekAhead[] = [
        'date' => $t['due_date'], 'type' => 'task', 'title' => $t['title'],
        'meta' => 'Task' . ($t['c_name'] ? ' · ' . trim($t['c_name'] . ' ' . $t['c_surname']) : ''),
        'url' => 'tasks.php',
    ];
}
foreach ((function_exists('crm_bank_holidays') ? crm_bank_holidays() : []) as $ymd => $hname) {
    if ($ymd >= $todayYmd && $ymd <= $weekEndYmd) {
        $weekAhead[] = ['date' => $ymd, 'type' => 'holiday', 'title' => $hname, 'meta' => 'Bank holiday', 'url' => 'calendar.php'];
    }
}
usort($weekAhead, fn($a, $b) => [$a['date'], $a['type']] <=> [$b['date'], $b['type']]);
$weekAhead = array_slice($weekAhead, 0, 8);
$nextHoliday = function_exists('crm_upcoming_bank_holidays') ? crm_upcoming_bank_holidays(1) : [];

// Placed students with no placement date (they are missing from the placement charts)
$placedNoDate = (int) $conn->query(
    "SELECT COUNT(*) AS n FROM contacts WHERE $whereC AND placed_transitioned = 'Placed' AND placement_date IS NULL"
)->fetch_assoc()['n'];

// Headlines from the News page's cache (never waits on the network here)
$headlines = function_exists('crm_job_news_cached') ? array_slice(crm_job_news_cached()['items'], 0, 3) : [];
} catch (Throwable $e) {
    // A database or helper problem only blanks the new widgets
    error_log('Dashboard widgets failed: ' . $e->getMessage());
    $tasksReady = false;
}

/** "Today", "Tomorrow", "Mon 4 Jan" or "3 days late" for a Y-m-d date. */
function dash_due_label(?string $ymd, string $today): array
{
    if ($ymd === null || $ymd === '') return ['No date', 'none'];
    $days = (int) round((strtotime($ymd) - strtotime($today)) / 86400);
    if ($days < 0)  return [abs($days) === 1 ? '1 day late' : abs($days) . ' days late', 'late'];
    if ($days === 0) return ['Today', 'today'];
    if ($days === 1) return ['Tomorrow', 'soon'];
    if ($days < 7)  return [date('D j M', strtotime($ymd)), 'soon'];
    return [date('j M', strtotime($ymd)), 'later'];
}

$job_sites = [
    ['https://uk.indeed.com',      'Indeed',     '#003A9B', 'In', 'Indeed'],
    ['https://linkedin.com',       'LinkedIn',   '#0077B5', 'Li', 'LinkedIn'],
    ['https://www.reed.co.uk',     'Reed',       '#CF04A9', 'R', 'Reed'],
    ['https://www.cv-library.co.uk', 'CV-Lib',     '#004FA3', 'CV', 'CV-Library'],
    ['https://www.totaljobs.com',  'Totaljobs',  '#162447', 'TJ', 'Totaljobs'],
    ['https://adzuna.co.uk',       'Adzuna',     '#239E27', 'Az', 'Adzuna'],
    ['https://www.glassdoor.co.uk', 'Glassdoor',  '#0CAA41', 'G', 'Glassdoor'],
    ['https://www.monster.co.uk',  'Monster',    '#6C49B8', 'M', 'Monster'],
    ['https://www.jobsite.co.uk',  'Jobsite',    '#004B93', 'JS', 'Jobsite'],
    ['https://www.jobserve.com',   'JobServe',   '#ED1C24', 'JS', 'JobServe'],
    ['https://weworkremotely.com', 'WWR',        '#EE2C3C', 'WR', 'We Work Remotely'],
    ['https://remoteok.com',       'RemoteOK',   '#FF4742', 'RO', 'RemoteOK'],
    ['https://wellfound.com',      'Wellfound',  '#000000', 'W', 'Wellfound'],
    ['https://findajob.dwp.gov.uk', 'Gov UK',     '#00703C', 'GOV', 'Find a job (GOV.UK)'],
    ['https://www.hays.co.uk',     'Hays',       '#002D62', 'H', 'Hays'],
    ['https://www.michaelpage.co.uk', 'M.Page',     '#002244', 'MP', 'Michael Page'],
    ['https://www.randstad.co.uk', 'Randstad',   '#002447', 'Rs', 'Randstad'],
];

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="<?= crm_asset_url('vendor/chartjs/chart.umd.min.js') ?>"></script>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/dashboard.css'); ?>">
    <link rel="stylesheet" href="../assets/css/home.css?v=<?php echo @filemtime(__DIR__ . '/../assets/css/home.css'); ?>">
    <?php if ($ivyOn): ?><link rel="stylesheet" href="<?= crm_asset_url('css/ivy.css') ?>"><?php endif; ?>
    <?php if ($bdSettings['enabled']): ?><link rel="stylesheet" href="<?= crm_asset_url('css/badges.css') ?>"><?php endif; ?>
    <style>
    .dash-panel {
        background: rgba(255,255,255,.68);
        backdrop-filter: blur(12px);
        border: 1px solid rgba(255,255,255,.45);
        border-radius: 20px;
        padding: 20px 22px;
        margin-bottom: 20px;
    }
    .dash-panel h3 {
        margin: 0 0 14px;
        font-size: .95rem;
        font-weight: 700;
        display: flex;
        align-items: center;
        gap: 8px;
        color: #222;
    }
    .dash-grid   { display:grid; grid-template-columns:1fr 1fr; gap:20px; }
    .dash-grid-3 { display:grid; grid-template-columns:1fr 1fr 1fr; gap:20px; margin-bottom:20px; }
    @media(max-width:1000px){.dash-grid,.dash-grid-3{grid-template-columns:1fr;}}

    .chart-wrap { position:relative; height:210px; }

    .heatmap-row {
        display:grid;
        grid-template-columns: 130px 1fr 80px;
        align-items:center;
        gap:10px;
        margin-bottom:7px;
        font-size:.8rem;
    }
    .heatmap-bar-bg  { background:rgba(0,0,0,.07); border-radius:20px; height:10px; }
    .heatmap-bar-fill{ height:10px; border-radius:20px; background:linear-gradient(90deg,#1a7f5a,#25b07d); transition:width .4s; }
    .heatmap-pct     { font-weight:700; font-size:.78rem; text-align:right; }

    .prog-bar-bg   { background:rgba(0,0,0,.08); border-radius:20px; height:10px; }
    .prog-bar-fill { height:10px; border-radius:20px; background:linear-gradient(90deg,#1a7f5a,#25b07d); }

    .deadline-row {
        display:flex; justify-content:space-between; align-items:center;
        padding:8px 0; border-bottom:1px solid rgba(0,0,0,.06); font-size:.84rem;
    }
    .deadline-row:last-child { border-bottom:none; }
    .days-badge { display:inline-block; padding:2px 10px; border-radius:20px; font-size:.72rem; font-weight:700; }
    .days-urgent  { background:#f8d7da; color:#721c24; }
    .days-warning { background:#fff3cd; color:#856404; }
    .days-ok      { background:#d4edda; color:#1a7f5a; }

    .placed-item {
        display:flex; align-items:center; gap:10px;
        padding:8px 0; border-bottom:1px solid rgba(0,0,0,.06); font-size:.84rem;
    }
    .placed-item:last-child { border-bottom:none; }
    .placed-avatar {
        width:36px; height:36px; border-radius:50%; flex-shrink:0;
        background:linear-gradient(135deg,#1a7f5a,#25b07d);
        display:flex; align-items:center; justify-content:center;
        color:#fff; font-weight:700; font-size:.78rem;
    }

    .note-item { padding:9px 0; border-bottom:1px solid rgba(0,0,0,.06); font-size:.83rem; }
    .note-item:last-child { border-bottom:none; }
    .note-meta { font-size:.72rem; color:#888; margin-bottom:2px; }

    .lb-row {
        display:grid; grid-template-columns:1.4rem 1fr 52px 52px 52px;
        gap:8px; align-items:center; padding:7px 0;
        border-bottom:1px solid rgba(0,0,0,.06); font-size:.83rem;
    }
    .lb-row:last-child { border-bottom:none; }
    .lb-placed { color:#1a7f5a; font-weight:800; }
    .lb-bar-bg  { width:100%; background:rgba(0,0,0,.07); border-radius:10px; height:5px; margin-top:2px; }
    .lb-bar-fill{ height:5px; border-radius:10px; background:#1a7f5a; }

    .online-dot { display:inline-block; width:8px; height:8px; border-radius:50%; background:#22c55e; margin-right:5px; animation:pulse 2s infinite; }
    @keyframes pulse { 0%,100%{opacity:1;} 50%{opacity:.4;} }
    .online-row { display:flex; align-items:center; justify-content:space-between; padding:6px 0; border-bottom:1px solid rgba(0,0,0,.05); font-size:.82rem; }
    .online-row:last-child { border-bottom:none; }
    .page-pill { background:rgba(0,0,0,.06); border-radius:20px; padding:1px 8px; font-size:.7rem; color:#555; }

    .feed-item { display:flex; align-items:center; gap:10px; padding:8px 0; border-bottom:1px solid rgba(0,0,0,.05); font-size:.82rem; }
    .feed-item:last-child { border-bottom:none; }
    .feed-dot  { width:8px; height:8px; border-radius:50%; background:#0d6efd; flex-shrink:0; }

    .job-strip-outer { display:flex; align-items:center; gap:8px; }
    .job-strip { display:flex; gap:8px; overflow-x:auto; scroll-behavior:smooth; scrollbar-width:none; padding-bottom:2px; flex:1; }
    .job-strip::-webkit-scrollbar { display:none; }
    .job-icon-card {
        display:inline-flex; align-items:center; gap:6px; padding:7px 13px;
        border-radius:10px; white-space:nowrap; text-decoration:none;
        font-size:.8rem; font-weight:700; background:rgba(255,255,255,.8);
        border:1px solid rgba(0,0,0,.08); flex-shrink:0; transition:.15s;
    }
    .job-icon-card:hover { background:#fff; box-shadow:0 4px 12px rgba(0,0,0,.1); }
    .job-icon-card { color:#1f2937; padding:6px 12px 6px 6px; gap:8px; }
    .job-mono {
        display:inline-flex; align-items:center; justify-content:center;
        min-width:26px; height:26px; padding:0 5px; border-radius:7px;
        color:#fff; font-size:.68rem; font-weight:800; letter-spacing:.02em;
    }
    .job-ext { font-size:.75rem; opacity:.4; transition:opacity .15s; }
    .job-icon-card:hover .job-ext { opacity:.8; }
    .strip-btn { background:rgba(255,255,255,.8); border:1px solid rgba(0,0,0,.1); border-radius:50%; width:30px; height:30px; display:flex; align-items:center; justify-content:center; cursor:pointer; flex-shrink:0; }

    .news-item {
        display: flex;
        gap: 12px;
        padding: 12px 0;
        border-bottom: 1px solid rgba(0,0,0,.06);
    }
    .news-item:last-child { border-bottom: none; }
    .news-date {
        flex-shrink: 0;
        width: 52px;
        text-align: center;
        font-size: .72rem;
        color: #888;
        line-height: 1.3;
    }
    .news-date .day {
        display: block;
        font-size: 1.15rem;
        font-weight: 800;
        color: #1a7f5a;
    }
    .news-body a {
        text-decoration: none;
        color: #222;
        font-weight: 600;
        font-size: .88rem;
        line-height: 1.35;
    }
    .news-body a:hover { color: #1a7f5a; }
    .news-meta { font-size: .72rem; color: #999; margin-top: 3px; }
    .news-snippet {
        font-size: .8rem;
        color: #555;
        margin-top: 4px;
        line-height: 1.4;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }

    /* Tabs */
    .dash-tabs {
        display: flex;
        gap: 6px;
        flex-wrap: wrap;
        margin-bottom: 18px;
        padding: 6px;
        background: rgba(255,255,255,.55);
        border: 1px solid rgba(255,255,255,.4);
        border-radius: 14px;
    }
    .dash-tab {
        border: none;
        background: transparent;
        padding: 9px 16px;
        border-radius: 10px;
        font-size: .82rem;
        font-weight: 600;
        color: #555;
        cursor: pointer;
        font-family: inherit;
        transition: .15s;
    }
    .dash-tab:hover { background: rgba(0,0,0,.05); color: #222; }
    .dash-tab.active {
        background: #1a7f5a;
        color: #fff;
        box-shadow: 0 2px 8px rgba(26,127,90,.25);
    }
    .tab-panel { display: none; }
    .tab-panel.active { display: block; }

    /* Calendar — compact */
    .cal-wrap {
        display: grid;
        grid-template-columns: minmax(0, 280px) 1fr;
        gap: 16px;
        align-items: start;
    }
    @media (max-width: 900px) { .cal-wrap { grid-template-columns: 1fr; } }
    .cal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 6px;
        max-width: 280px;
    }
    .cal-header h4 { margin: 0; font-size: .85rem; font-weight: 700; }
    .cal-nav-btn {
        width: 24px; height: 24px; border-radius: 50%;
        border: 1px solid rgba(0,0,0,.1); background: rgba(255,255,255,.8);
        cursor: pointer; display: flex; align-items: center; justify-content: center;
        font-size: .7rem;
    }
    .cal-grid {
        display: grid;
        grid-template-columns: repeat(7, 1fr);
        gap: 2px;
        max-width: 280px;
    }
    .cal-dow {
        text-align: center; font-size: .58rem; font-weight: 700;
        color: #888; padding: 1px 0; text-transform: uppercase;
    }
    .cal-day {
        height: 26px;
        display: flex; align-items: center; justify-content: center;
        border-radius: 5px; font-size: .7rem; font-weight: 600;
        color: #333; position: relative;
    }
    .cal-day.other { color: #bbb; font-weight: 400; }
    .cal-day.today { background: #1a7f5a; color: #fff; }
    .cal-day.holiday {
        background: #fff3cd; color: #856404;
        border: 1px solid #ffe08a;
    }
    .cal-day.today.holiday {
        background: linear-gradient(135deg, #1a7f5a, #25b07d);
        color: #fff; border: none;
    }
    .cal-day .dot {
        position: absolute; bottom: 1px; width: 3px; height: 3px;
        border-radius: 50%; background: #fd7e14;
    }
    .holiday-list-item {
        display: flex; justify-content: space-between; align-items: center;
        padding: 5px 0; border-bottom: 1px solid rgba(0,0,0,.06); font-size: .76rem;
    }
    .holiday-list-item:last-child { border-bottom: none; }
    .holiday-date {
        font-weight: 700; color: #1a7f5a; font-size: .7rem; min-width: 60px;
    }
    .resource-link {
        display: flex; align-items: center; gap: 10px;
        padding: 10px 12px; border-radius: 12px;
        background: rgba(255,255,255,.6); border: 1px solid rgba(0,0,0,.06);
        text-decoration: none; color: #333; font-size: .84rem; font-weight: 600;
        margin-bottom: 8px; transition: .15s;
    }
    .resource-link:hover { background: #fff; box-shadow: 0 4px 12px rgba(0,0,0,.08); }
    .resource-link i { font-size: 1.1rem; color: #1a7f5a; }
    .snap-grid {
        display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 16px;
    }
    @media (max-width: 700px) { .snap-grid { grid-template-columns: 1fr 1fr; } }
    .snap-card {
        display: flex; align-items: center; gap: 14px;
        background: rgba(255,255,255,.94); border-radius: 16px;
        border: 1px solid rgba(15,23,42,.06); padding: 14px 16px;
        box-shadow: 0 4px 14px rgba(15,23,42,.06);
    }
    .snap-card .s-icon {
        flex: none; width: 42px; height: 42px; border-radius: 12px;
        display: inline-flex; align-items: center; justify-content: center;
        font-size: 1.25rem; color: var(--snap, #00B2A9);
        background: color-mix(in srgb, var(--snap, #00B2A9) 12%, transparent);
    }
    .snap-card .s-val { font-size: 1.6rem; font-weight: 800; line-height: 1; color: var(--snap, #0f172a); }
    .snap-card .s-lbl { font-size: .68rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .03em; margin-top: 5px; }
    </style>
<?= crm_head_assets() ?>
</head>
<body>

<?= crm_top_nav(['username' => $username ?? '', 'profile_pic' => $profile_pic ?? '']) ?>
<?php render_profile_modal($userData ?? []); ?>

<?php crm_sidebar(); ?>

<main class="dashboard-container">
<div class="main-content">

    <!-- TAB BAR (tabs on the left, greeting on the right) -->
    <?php

                    $bits = [];

                    if ($tasksReady) {

                        $bits[] = $taskToday . ' task' . ($taskToday === 1 ? '' : 's') . ' due today';

                        if ($taskOverdue) $bits[] = $taskOverdue . ' overdue';

                    }

                    $dl7 = count(array_filter($deadlineSoon, fn($d) => $d['end_date'] <= $weekEndYmd));

                    $bits[] = $dl7 . ' deadline' . ($dl7 === 1 ? '' : 's') . ' this week';

                    if ($nextHoliday) {

                        $hk = array_key_first($nextHoliday);

                        $bits[] = 'next bank holiday ' . date('j M', strtotime($hk));

                    }

                    if ($festiveOn && ($countdown = crm_festive_countdown($todayYmd)) !== null) {
                        $bits[] = $countdown;
                    }
                    $dashSummary = ucfirst(implode(' · ', $bits));

                    ?>
    <div class="dash-bar">
    <div class="dash-tabs" role="tablist">
        <button type="button" class="dash-tab active" data-tab="dashboard">Dashboard</button>
        <button type="button" class="dash-tab" data-tab="overview">Overview</button>
        <button type="button" class="dash-tab" data-tab="pipeline">Pipeline</button>
        <button type="button" class="dash-tab" data-tab="activity">Activity</button>
        <?php if ($isBoss): ?>
        <button type="button" class="dash-tab" data-tab="team">Team</button>
        <?php endif; ?>
    </div>
    <div class="dash-greet">
        <p class="dash-greet__line"><span class="dash-greet__date"><?= date('l j F') ?></span> <strong><?= htmlspecialchars($greeting) ?>, <?= htmlspecialchars($username) ?></strong></p>
        <p class="dash-greet__summary"><?= htmlspecialchars($dashSummary) ?></p>
    </div>
    </div>

    <!-- ══════════ TAB: DASHBOARD ══════════ -->
    <div class="tab-panel active" id="tab-dashboard">


        <?php
        // Each block is captured, then shown in the order set for this role in
        // Settings → Dashboard (includes/dashboard_cards.php). With nothing set,
        // that is the standard order below.
        $dashBlocks = [];
        ob_start();
        ?>
        <!-- Key numbers -->
        <div class="snap-grid">
            <a href="contacts.php?status_filter=active" class="snap-card" style="--snap:#1a7f5a">
                <div>
                    <div class="s-val"><?= (int)($stats['active'] ?? 0) ?></div>
                    <div class="s-lbl">Active students</div>
                    <div class="s-go">See students</div>
                </div>
            </a>
            <a href="reports.php" class="snap-card" style="--snap:#0d6efd">
                <div>
                    <div class="s-val"><?= (int)($stats['placed'] ?? 0) ?></div>
                    <div class="s-lbl">Placed</div>
                    <div class="s-go">See reports</div>
                </div>
            </a>
            <a href="calendar.php" class="snap-card" style="--snap:#dc3545">
                <div>
                    <div class="s-val"><?= count($deadlineSoon) ?></div>
                    <div class="s-lbl">Deadlines in 14 days</div>
                    <div class="s-go">Open calendar</div>
                </div>
            </a>
            <a href="tasks.php" class="snap-card" style="--snap:#6f42c1">
                <div>
                    <div class="s-val"><?= $tasksReady ? $myOpenTasks : (int)$thisMonth ?></div>
                    <div class="s-lbl"><?= $tasksReady ? 'My open tasks' : 'Added this month' ?></div>
                    <div class="s-go"><?= $tasksReady ? 'Open tasks' : 'See students' ?></div>
                </div>
            </a>
        </div>
        <?php $dashBlocks['numbers'] = ob_get_clean(); ob_start(); ?>
        <?php if ($ivyOn): $ivyShow = array_slice($ivyList, 0, 8); ?>
            <!-- Ivy: needs attention -->
            <section class="dash-panel home-card ivy-card" aria-labelledby="ivy-dash-title">
                <header class="home-card__head">
                    <h3 id="ivy-dash-title" class="ivy-title"><img src="../assets/img/ivy/ivy-icon.svg" alt="" width="22" height="22"> Ivy: needs attention</h3>
                    <span class="home-card__hint"><?= count($ivyList) ? count($ivyList) . ' ' . (count($ivyList) === 1 ? 'student' : 'students') . ($isBoss ? '' : ' of yours') : '' ?></span>
                </header>
                <?php if (!$ivyList): ?>
                    <div class="home-empty"><p>Nothing needs your attention right now. Nice work.</p></div>
                <?php else: ?>
                    <ul class="ivy-list">
                        <?php foreach ($ivyShow as $iv): ?>
                        <li class="ivy-row">
                            <div class="ivy-row__who">
                                <a href="contact_preview.php?id=<?= (int) $iv['id'] ?>#ivy" class="ivy-row__name"><?= htmlspecialchars($iv['name'] !== '' ? $iv['name'] : 'Student #' . $iv['id']) ?></a>
                                <?php if ($isBoss && $iv['advisor'] !== ''): ?><span class="ivy-row__advisor"><?= htmlspecialchars($iv['advisor']) ?></span><?php endif; ?>
                            </div>
                            <div class="ivy-row__flags"><?php foreach ($iv['flags'] as $f) { echo ivy_chip($f); } ?></div>
                            <?php if ($iv['next']): ?><p class="ivy-row__next"><?= htmlspecialchars($iv['next']) ?></p><?php endif; ?>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (count($ivyList) > count($ivyShow)): ?>
                        <p class="ivy-more"><?= count($ivyList) - count($ivyShow) ?> more. Ivy lists the most pressing first.</p>
                    <?php endif; ?>
                <?php endif; ?>
                <p class="ivy-foot">Learned from your own CRM history only. Hover a label to see why.</p>
            </section>
        <?php endif; ?>
        <?php $dashBlocks['ivy'] = ob_get_clean(); ob_start(); ?>
            <!-- My tasks -->
            <section class="dash-panel home-card">
                <header class="home-card__head">
                    <h3>My tasks</h3>
                    <a href="tasks.php" class="home-card__link">All tasks</a>
                </header>
                <?php if (!$tasksReady): ?>
                    <div class="home-empty">
                        <p>Tasks need a quick database update before they can be used.</p>
                    </div>
                <?php elseif (!$myTasks): ?>
                    <div class="home-empty">
                        <p>You're all caught up. Nothing on your list.</p>
                        <a href="tasks.php?new=1" class="home-action home-action--small">Add a task</a>
                    </div>
                <?php else: ?>
                    <ul class="home-tasks">
                        <?php foreach ($myTasks as $t):
                            [$dueLbl, $dueTone] = dash_due_label($t['due_date'], $todayYmd);
                            $prio = in_array($t['priority'], ['urgent', 'high', 'normal', 'low'], true) ? $t['priority'] : 'normal';
                        ?>
                        <li class="home-task">
                            <span class="home-task__prio prio-<?= $prio ?>" title="<?= ucfirst($prio) ?> priority"></span>
                            <a href="tasks.php" class="home-task__title"><?= htmlspecialchars($t['title']) ?></a>
                            <?php if ($t['contact_id'] && $t['c_name']): ?>
                                <a href="contact_preview.php?id=<?= (int)$t['contact_id'] ?>" class="home-chip" title="Open student"><?= htmlspecialchars(trim($t['c_name'] . ' ' . $t['c_surname'])) ?></a>
                            <?php endif; ?>
                            <span class="home-due due-<?= $dueTone ?>"><?= htmlspecialchars($dueLbl) ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php $dashBlocks['tasks'] = ob_get_clean(); ob_start(); ?>
            <!-- The week ahead -->
            <section class="dash-panel home-card">
                <header class="home-card__head">
                    <h3>Coming up this week</h3>
                    <a href="calendar.php" class="home-card__link">Calendar</a>
                </header>
                <?php if (!$weekAhead): ?>
                    <div class="home-empty">
                        <p>Nothing due in the next 7 days.</p>
                    </div>
                <?php else: ?>
                    <ul class="home-agenda">
                        <?php foreach ($weekAhead as $ev):
                            $ts = strtotime($ev['date']);
                            $isToday = $ev['date'] === $todayYmd;
                        ?>
                        <li>
                            <a href="<?= htmlspecialchars($ev['url']) ?>" class="home-agenda__row">
                                <span class="home-agenda__date<?= $isToday ? ' is-today' : '' ?>">
                                    <strong><?= date('j', $ts) ?></strong><span><?= $isToday ? 'Today' : date('D', $ts) ?></span>
                                </span>
                                <span class="home-agenda__dot type-<?= $ev['type'] ?>" aria-hidden="true"></span>
                                <span class="home-agenda__text">
                                    <strong><?= htmlspecialchars($ev['title']) ?></strong>
                                    <span><?= htmlspecialchars($ev['meta']) ?></span>
                                </span>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
            <!-- Needs attention -->
            <section class="dash-panel home-card dh-attention">
                <header class="home-card__head">
                    <h3>Needs attention</h3>
                    <a href="reports.php#attention" class="home-card__link">Reports</a>
                </header>
                <ul class="dh-attn-list">
                    <li><a href="reports.php#attention"><strong class="<?= $stalled ? 'is-warn' : '' ?>"><?= (int)$stalled ?></strong><span>with no workflow steps yet</span></a></li>
                    <li><a href="contacts.php?status_filter=active"><strong class="<?= $noNotes ? 'is-warn' : '' ?>"><?= (int)$noNotes ?></strong><span>active with no notes</span></a></li>
                    <?php if ($placedNoDate): ?>
                    <li><a href="contacts.php?placed_filter=placed_no_date"><strong class="is-warn"><?= $placedNoDate ?></strong><span>placed with no date</span></a></li>
                    <?php endif; ?>
                </ul>
            </section>
        <?php $dashBlocks['week'] = ob_get_clean(); ob_start(); ?>
        <?php if ($dashCards): ?>
        <!-- Custom cards (Settings → Dashboard) -->
        <section class="dash-panel home-card dc-wrap">
            <header class="home-card__head">
                <h3><?= $isBoss ? 'Cards' : 'Your cards' ?></h3>
                <?php if ($isBoss): ?><a href="settings.php?tab=dashboard" class="home-card__link">Manage</a><?php endif; ?>
            </header>
            <div class="dc-grid">
                <?php foreach ($dashCards as $dc): $card = $dc['card']; $d = $dc['data']; ?>
                <article class="dc-card dc-card--<?= htmlspecialchars($card['colour']) ?>">
                    <div class="dc-card__top">
                        <h4><?= htmlspecialchars($card['title']) ?></h4>
                        <strong class="dc-card__n"><?= (int) $d['count'] ?></strong>
                    </div>
                    <p class="dc-card__sub"><?= htmlspecialchars($dc['summary']) ?></p>
                    <?php if ($d['rows']): ?>
                    <ul class="dc-list">
                        <?php foreach ($d['rows'] as $r): ?>
                        <li><a href="contact_preview.php?id=<?= (int) $r['id'] ?>"><span><?= htmlspecialchars($r['name']) ?></span><?php if ($r['value'] !== '' && $card['rule'] !== 'is'): ?><em><?= htmlspecialchars($r['value']) ?></em><?php endif; ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($d['count'] > count($d['rows'])): ?>
                        <?php if ($d['link']): ?><a class="dc-more" href="<?= htmlspecialchars($d['link']) ?>">See all <?= (int) $d['count'] ?> in Contacts</a>
                        <?php else: ?><p class="dc-more">and <?= $d['count'] - count($d['rows']) ?> more</p><?php endif; ?>
                    <?php endif; ?>
                    <?php else: ?>
                    <p class="dc-empty">No students right now.</p>
                    <?php endif; ?>
                </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>
        <?php $dashBlocks['cards'] = ob_get_clean(); ob_start(); ?>
        <?php if ($cfDashboard): ?>
        <!-- Custom field counts -->
        <section class="dash-panel home-card">
            <header class="home-card__head">
                <h3><?= $isBoss ? 'Students by detail' : 'Your students by detail' ?></h3>
                <?php if ($isBoss): ?><a href="settings.php?tab=fields" class="home-card__link">Manage</a><?php endif; ?>
            </header>
            <div class="cfd-grid">
                <?php foreach ($cfDashboard as $cfd): $cf = $cfd['field']; $max = max(1, max($cfd['counts'] ?: [0])); ?>
                <div class="cfd-field">
                    <h4><?= htmlspecialchars($cf['label']) ?></h4>
                    <?php if (!$cfd['total']): ?>
                        <p class="cfd-empty">Not filled in for any student yet.</p>
                    <?php else: ?>
                    <ul class="cfd-list">
                        <?php foreach ($cfd['counts'] as $choice => $n): $choice = (string) $choice; ?>
                        <li>
                            <a href="contacts.php?<?= htmlspecialchars(http_build_query(['cf_field' => $cf['id'], 'cf_value' => $choice])) ?>" class="cfd-row<?= $n ? '' : ' cfd-row--zero' ?>">
                                <span class="cfd-label"><?= htmlspecialchars(cf_display($cf, $cf['type'] === 'multi' ? json_encode([$choice], JSON_UNESCAPED_UNICODE) : $choice)) ?></span>
                                <span class="cfd-bar" aria-hidden="true"><span style="width:<?= round($n / $max * 100) ?>%"></span></span>
                                <strong class="cfd-n"><?= (int) $n ?></strong>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>
        <?php $dashBlocks['details'] = ob_get_clean(); ob_start(); ?>
        <!-- Job boards -->
        <div class="dash-panel home-card">
            <header class="home-card__head">
                <h3>UK job boards</h3>
                <span class="home-card__hint">Opens in a new tab</span>
            </header>
            <div class="job-strip-outer">
                <button class="strip-btn" type="button" onclick="document.getElementById('js').scrollBy({left:-320,behavior:'smooth'})" aria-label="Scroll left"><i class="bi bi-chevron-left"></i></button>
                <div class="job-strip" id="js">
                    <?php foreach ($job_sites as [$url, $lbl, $col, $mono, $title]): ?>
                    <a href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener" class="job-icon-card" title="Open <?= htmlspecialchars($title) ?> in a new tab">
                        <span class="job-mono" style="background:<?= $col ?>" aria-hidden="true"><?= htmlspecialchars($mono) ?></span>
                        <span class="job-name"><?= htmlspecialchars($lbl) ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
                <button class="strip-btn" type="button" onclick="document.getElementById('js').scrollBy({left:320,behavior:'smooth'})" aria-label="Scroll right"><i class="bi bi-chevron-right"></i></button>
            </div>
        </div>
        <?php $dashBlocks['jobs'] = ob_get_clean(); ob_start(); ?>

        <!-- Headlines -->
        <section class="dash-panel home-card">
            <header class="home-card__head">
                <h3>Job market headlines</h3>
                <a href="news.php" class="home-card__link">All news</a>
            </header>
            <?php if (!$headlines): ?>
                <div class="home-empty home-empty--row">
                    <p>Open <a href="news.php">News</a> to load this week's UK job-market stories.</p>
                </div>
            <?php else: ?>
                <div class="home-news">
                    <?php foreach ($headlines as $n):
                        $nUrl = (string) ($n['url'] ?? '');
                        if (!preg_match('#^https?://#i', $nUrl)) $nUrl = 'news.php';
                        $nTs = !empty($n['published_at']) ? strtotime($n['published_at']) : false;
                    ?>
                    <a href="<?= htmlspecialchars($nUrl) ?>" target="_blank" rel="noopener noreferrer" class="home-news__item">
                        <span class="home-news__meta"><?= htmlspecialchars($n['source'] ?? 'News') ?><?= $nTs ? ' · ' . date('j M', $nTs) : '' ?></span>
                        <strong><?= htmlspecialchars($n['title'] ?? '') ?></strong>
                    </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php
        $dashBlocks['news'] = ob_get_clean();
        $dashShown = array_values(array_filter($dashSections, static fn($k) => trim($dashBlocks[$k] ?? '') !== ''));
        $dashCols  = dash_columns($dashShown);
        $dashMain  = $dashCols['main'];
        $dashSide  = $dashCols['rail'];
        $dashBadge = $bdMine ? badge_progress_card($bdMine, $isBoss || $bdSettings['team_visible'] || strtolower((string) $current_role) === 'manager') : '';
        foreach ($dashCols['top'] as $k) {
            echo $dashBlocks[$k];
        }
        $dashHasMain = $dashMain || $dashBadge !== '';
        if ($dashHasMain || $dashSide) {
            echo "\n        <div class=\"dh-layout", ($dashHasMain && $dashSide) ? '' : ' dh-layout--single', "\">\n";
            if ($dashHasMain) {
                echo "            <div class=\"dh-main\">", $dashBadge;
                foreach ($dashMain as $k) {
                    echo $dashBlocks[$k];
                }
                echo "            </div>\n";
            }
            if ($dashSide) {
                echo "            <aside class=\"dh-rail\" aria-label=\"This week and links\">";
                foreach ($dashSide as $k) {
                    echo $dashBlocks[$k];
                }
                echo "            </aside>\n";
            }
            echo "        </div>\n";
        }
        ?>
    </div>

    <!-- ══════════ TAB: OVERVIEW ══════════ -->
    <div class="tab-panel" id="tab-overview">
        <?php
        $ovTotal = (int) ($stats['total'] ?? 0);
        $ovRate  = $ovTotal ? round(((int) ($stats['placed'] ?? 0)) / $ovTotal * 100) : 0;
        $ovGroups = [
            ['Students', 'Everyone you look after', [
                ['Total', (int) ($stats['total'] ?? 0), 'contacts.php', 'ink'],
                ['Active', (int) ($stats['active'] ?? 0), 'contacts.php?status_filter=active', 'green'],
                ['Inactive', (int) ($stats['inactive'] ?? 0), 'contacts.php?status_filter=inactive', 'grey'],
                ['Added this month', (int) $thisMonth, '', 'purple'],
            ]],
            ['Outcomes', 'Placements and deadlines', [
                ['Placed', (int) ($stats['placed'] ?? 0), 'contacts.php?placed_filter=placed', 'blue'],
                ['Placement rate', $ovRate . '%', '', 'blue'],
                ['Deadlines hit', (int) ($stats['deadline_reached'] ?? 0), '', 'red'],
            ]],
            ['Watch list', 'Students who may need a follow-up', [
                ['Opted out', (int) ($stats['opted_out'] ?? 0), 'contacts.php?status_filter=opted_out', 'orange'],
                ['Defaulters', (int) ($stats['defaulters'] ?? 0), 'contacts.php?status_filter=defaulter', 'red'],
                ['No contact', (int) ($stats['no_contact'] ?? 0), 'contacts.php?status_filter=no_contact', 'grey'],
            ]],
        ];
        ?>
        <div class="dt-groups">
            <?php foreach ($ovGroups as [$gTitle, $gHint, $gItems]): ?>
            <section class="dash-panel dt-group">
                <header class="dt-group__head"><h3><?= $gTitle ?></h3><span><?= $gHint ?></span></header>
                <div class="dt-stats" style="--n:<?= count($gItems) ?>">
                    <?php foreach ($gItems as [$sLbl, $sVal, $sUrl, $sTone]): ?>
                    <?php if ($sUrl !== ''): ?><a href="<?= htmlspecialchars($sUrl) ?>" class="dt-stat dt-tone-<?= $sTone ?>"><?php else: ?><div class="dt-stat dt-tone-<?= $sTone ?>"><?php endif; ?>
                        <strong><?= htmlspecialchars((string) $sVal) ?></strong>
                        <span><?= $sLbl ?></span>
                    <?= $sUrl !== '' ? '</a>' : '</div>' ?>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endforeach; ?>
        </div>

        <div class="dt-grid dt-grid--2">
            <section class="dash-panel dt-chart">
                <header class="home-card__head"><h3>Placements, last 6 months</h3><a href="reports.php" class="home-card__link">Reports</a></header>
                <div class="chart-wrap"><canvas id="placementsChart" aria-label="Placements per month"></canvas></div>
            </section>
            <section class="dash-panel dt-chart">
                <header class="home-card__head"><h3>New students, last 6 months</h3><a href="contacts.php" class="home-card__link">Contacts</a></header>
                <div class="chart-wrap"><canvas id="intakeChart" aria-label="New students per month"></canvas></div>
            </section>
        </div>
        <div class="dt-grid dt-grid--3">
            <section class="dash-panel dt-chart">
                <header class="home-card__head"><h3>By status</h3></header>
                <div class="chart-wrap"><canvas id="statusChart" aria-label="Students by status"></canvas></div>
            </section>
            <section class="dash-panel dt-chart">
                <header class="home-card__head"><h3>By course</h3></header>
                <div class="chart-wrap"><canvas id="courseChart" aria-label="Students by course"></canvas></div>
            </section>
            <section class="dash-panel dt-chart">
                <header class="home-card__head"><h3>By package</h3></header>
                <div class="chart-wrap"><canvas id="packageChart" aria-label="Students by package"></canvas></div>
            </section>
        </div>
    </div>

    <!-- ══════════ TAB: PIPELINE ══════════ -->
    <div class="tab-panel" id="tab-pipeline">
        <div class="dt-split">
            <section class="dash-panel">
                <header class="home-card__head"><h3>Workflow progress</h3><a href="reports.php#attention" class="home-card__link">Reports</a></header>
                <div class="dt-overall">
                    <div class="dt-overall__num"><strong><?= (int) $wfPct ?>%</strong><span>of all workflow steps done</span></div>
                    <div class="dt-bar dt-bar--lg"><span style="width:<?= (int) $wfPct ?>%"></span></div>
                </div>
                <?php if (!$stepRows): ?>
                    <div class="home-empty"><p>No workflow steps set up yet.</p></div>
                <?php else: ?>
                <ul class="dt-steps">
                    <?php foreach ($stepRows as $step):
                        $sTotal = (int) ($step['total'] ?? 0);
                        $sDone  = (int) ($step['done'] ?? 0);
                        $pct    = $sTotal > 0 ? (int) round($sDone / $sTotal * 100) : 0;
                        $tone   = $pct >= 75 ? 'good' : ($pct >= 40 ? 'mid' : 'low');
                    ?>
                    <li class="dt-step dt-step--<?= $tone ?>">
                        <span class="dt-step__name"><?= htmlspecialchars($step['step_name'] ?? '') ?></span>
                        <span class="dt-bar"><span style="width:<?= $pct ?>%"></span></span>
                        <span class="dt-step__n"><?= $sDone ?> of <?= $sTotal ?></span>
                        <strong class="dt-step__pct"><?= $pct ?>%</strong>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
                <div class="dt-notices">
                    <span>Notices sent</span>
                    <span class="dt-pill">1st <strong><?= (int) $notices['first'] ?></strong></span>
                    <span class="dt-pill">2nd <strong><?= (int) $notices['second'] ?></strong></span>
                    <span class="dt-pill">3rd <strong><?= (int) $notices['third'] ?></strong></span>
                </div>
            </section>

            <div class="dt-side">
                <section class="dash-panel">
                    <header class="home-card__head"><h3>Deadlines, next 14 days</h3><a href="calendar.php" class="home-card__link">Calendar</a></header>
                    <?php if (empty($deadlineSoon)): ?>
                        <div class="home-empty"><p>No deadlines in the next 14 days.</p></div>
                    <?php else: ?>
                    <ul class="dt-list">
                        <?php foreach ($deadlineSoon as $d):
                            $days = (int) $d['days_left'];
                            $cls = $days <= 3 ? 'due-late' : ($days <= 7 ? 'due-today' : 'due-soon');
                        ?>
                        <li>
                            <a href="contact_preview.php?id=<?= (int) $d['id'] ?>" class="dt-row">
                                <span class="dt-row__main"><strong><?= htmlspecialchars($d['name'] . ' ' . $d['surname']) ?></strong>
                                <span><?= date('D j M', strtotime($d['end_date'])) ?><?= $isBoss && !empty($d['assigned_user']) ? ' · ' . htmlspecialchars($d['assigned_user']) : '' ?></span></span>
                                <span class="home-due <?= $cls ?>"><?= $days === 0 ? 'Today' : ($days . ' day' . ($days !== 1 ? 's' : '')) ?></span>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </section>

                <section class="dash-panel">
                    <header class="home-card__head"><h3>Recently placed</h3><a href="contacts.php?placed_filter=placed" class="home-card__link">All placed</a></header>
                    <?php if (empty($recentPlaced)): ?>
                        <div class="home-empty"><p>No placements recorded yet.</p></div>
                    <?php else: ?>
                    <ul class="dt-list">
                        <?php foreach ($recentPlaced as $p): ?>
                        <li>
                            <a href="contact_preview.php?id=<?= (int) $p['id'] ?>" class="dt-row">
                                <span class="dt-avatar"><?= htmlspecialchars(strtoupper(mb_substr($p['name'] ?? '', 0, 1) . mb_substr($p['surname'] ?? '', 0, 1))) ?></span>
                                <span class="dt-row__main"><strong><?= htmlspecialchars($p['name'] . ' ' . $p['surname']) ?></strong>
                                <span><?= htmlspecialchars(implode(' · ', array_filter([(string) ($p['course'] ?? ''), $isBoss ? (string) ($p['assigned_user'] ?? '') : '']))) ?></span></span>
                                <span class="dt-row__date"><?= !empty($p['placement_date']) ? date('j M Y', strtotime($p['placement_date'])) : 'No date' ?></span>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>

    <!-- ══════════ TAB: ACTIVITY ══════════ -->
    <div class="tab-panel" id="tab-activity">
        <div class="dt-split">
            <section class="dash-panel">
                <header class="home-card__head"><h3>Latest notes</h3><a href="contacts.php" class="home-card__link">Contacts</a></header>
                <?php if (empty($recentNotes)): ?>
                    <div class="home-empty"><p>No notes yet.</p></div>
                <?php else: ?>
                <ul class="dt-feed">
                    <?php foreach ($recentNotes as $n):
                        $nMeta = array_filter([(string) ($n['created_by'] ?? ''), !empty($n['date']) ? date('j M, H:i', strtotime($n['date'])) : '']);
                    ?>
                    <li class="dt-feed__item" data-note-id="<?= (int) $n['id'] ?>">
                        <span class="dt-avatar"><?= htmlspecialchars(strtoupper(mb_substr($n['name'] ?? '', 0, 1) . mb_substr($n['surname'] ?? '', 0, 1))) ?></span>
                        <div class="dt-feed__body">
                            <div class="dt-feed__top">
                                <a href="contact_preview.php?id=<?= (int) $n['contact_id'] ?>"><?= htmlspecialchars($n['name'] . ' ' . $n['surname']) ?></a>
                                <?php if (!empty($n['title'])): ?><span class="dt-tag"><?= htmlspecialchars($n['title']) ?></span><?php endif; ?>
                                <span class="dt-feed__meta"><?= htmlspecialchars(implode(' · ', $nMeta)) ?></span>
                                <button type="button" class="dt-note-del" data-note-del="<?= (int) $n['id'] ?>" aria-label="Delete this note about <?= htmlspecialchars($n['name'] . ' ' . $n['surname']) ?>">Delete</button>
                            </div>
                            <p><?= htmlspecialchars(mb_substr($n['content'] ?? '', 0, 160)) ?><?= mb_strlen($n['content'] ?? '') > 160 ? '…' : '' ?></p>
                        </div>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </section>

            <div class="dt-side">
                <?php if (crm_setting('show_online_status')): ?>
                <section class="dash-panel">
                    <header class="home-card__head"><h3>Online now</h3><span class="home-card__hint"><?= count($onlineUsers) ?> active</span></header>
                    <?php if (empty($onlineUsers)): ?>
                        <div class="home-empty"><p>Nobody active in the last 15 minutes.</p></div>
                    <?php else: ?>
                    <ul class="dt-list">
                        <?php foreach ($onlineUsers as $ou): ?>
                        <li class="dt-row">
                            <span class="dt-avatar dt-avatar--online"><?= htmlspecialchars(strtoupper(mb_substr((string) $ou['username'], 0, 2))) ?></span>
                            <span class="dt-row__main"><strong><?= htmlspecialchars($ou['username']) ?></strong>
                            <span><?= htmlspecialchars(ucfirst(str_replace(['_', '.php'], [' ', ''], basename((string) ($ou['last_page_visited'] ?? ''))))) ?></span></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </section>
                <?php endif; ?>

                <section class="dash-panel">
                    <header class="home-card__head"><h3>New students</h3><a href="contacts.php" class="home-card__link">Contacts</a></header>
                    <?php if (empty($recentContacts)): ?>
                        <div class="home-empty"><p>No students yet.</p></div>
                    <?php else: ?>
                    <ul class="dt-list">
                        <?php foreach ($recentContacts as $rc): ?>
                        <li>
                            <a href="contact_preview.php?id=<?= (int) $rc['id'] ?>" class="dt-row">
                                <span class="dt-avatar"><?= htmlspecialchars(strtoupper(mb_substr($rc['name'] ?? '', 0, 1) . mb_substr($rc['surname'] ?? '', 0, 1))) ?></span>
                                <span class="dt-row__main"><strong><?= htmlspecialchars($rc['name'] . ' ' . $rc['surname']) ?></strong>
                                <span><?= htmlspecialchars(implode(' · ', array_filter([(string) ($rc['course'] ?? ''), $isBoss ? (string) ($rc['assigned_user'] ?? '') : '']))) ?></span></span>
                                <span class="dt-row__date"><?= !empty($rc['start_date']) ? date('j M Y', strtotime($rc['start_date'])) : '' ?></span>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </div>

    <!-- ══════════ TAB: TEAM (boss) ══════════ -->
    <?php if ($isBoss): ?>
    <div class="tab-panel" id="tab-team">
        <?php if (!empty($leaderboard)):
            $tmStudents = array_sum(array_map('intval', array_column($leaderboard, 'total')));
            $tmActive   = array_sum(array_map('intval', array_column($leaderboard, 'active')));
            $tmPlaced   = array_sum(array_map('intval', array_column($leaderboard, 'placed')));
            $tmRate     = $tmStudents ? round($tmPlaced / $tmStudents * 100) : 0;
        ?>
        <div class="dash-panel dt-group">
            <div class="dt-stats">
                <div class="dt-stat dt-tone-ink"><strong><?= count($leaderboard) ?></strong><span>Advisors</span></div>
                <div class="dt-stat dt-tone-ink"><strong><?= $tmStudents ?></strong><span>Students</span></div>
                <div class="dt-stat dt-tone-green"><strong><?= $tmActive ?></strong><span>Active</span></div>
                <div class="dt-stat dt-tone-blue"><strong><?= $tmPlaced ?></strong><span>Placed</span></div>
                <div class="dt-stat dt-tone-blue"><strong><?= $tmRate ?>%</strong><span>Placement rate</span></div>
            </div>
        </div>
        <section class="dash-panel">
            <header class="home-card__head"><h3>Advisor leaderboard</h3><a href="reports.php" class="home-card__link">Reports</a></header>
            <div class="dt-table-wrap">
                <table class="dt-table">
                    <thead><tr><th>#</th><th>Advisor</th><th class="num">Students</th><th class="num">Active</th><th class="num">Placed</th><th>Placement rate</th></tr></thead>
                    <tbody>
                    <?php foreach ($leaderboard as $i => $lb):
                        $lbTotal = (int) $lb['total'];
                        $lbRate  = $lbTotal ? (int) round(((int) $lb['placed']) / $lbTotal * 100) : 0;
                        $lbName  = (string) ($lb['assigned_user'] ?? '');
                    ?>
                    <tr>
                        <td><span class="dt-rank<?= $i < 3 ? ' dt-rank--' . ($i + 1) : '' ?>"><?= $i + 1 ?></span></td>
                        <td><a href="contacts.php?assigned_user=<?= urlencode($lbName) ?>" class="dt-person"><span class="dt-avatar"><?= htmlspecialchars(strtoupper(mb_substr($lbName !== '' ? $lbName : '?', 0, 2))) ?></span><?= htmlspecialchars($lbName !== '' ? $lbName : 'Unassigned') ?></a></td>
                        <td class="num"><?= $lbTotal ?></td>
                        <td class="num"><?= (int) $lb['active'] ?></td>
                        <td class="num"><strong><?= (int) $lb['placed'] ?></strong></td>
                        <td><span class="dt-rate"><span class="dt-bar"><span style="width:<?= $lbRate ?>%"></span></span><strong><?= $lbRate ?>%</strong></span></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php else: ?>
        <div class="dash-panel"><div class="home-empty"><p>No advisors with students yet.</p></div></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

</div>
</main>

<script>
const userProfileData = <?= json_encode($userData) ?>;
const csrfToken       = <?= json_encode($csrfToken) ?>;

// ── Tabs ─────────────────────────────────────────────────
document.querySelectorAll('.dash-tab').forEach(btn => {
    btn.addEventListener('click', () => {
        document.querySelectorAll('.dash-tab').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
        btn.classList.add('active');
        const panel = document.getElementById('tab-' + btn.dataset.tab);
        if (panel) panel.classList.add('active');
        // Resize charts when Overview becomes visible
        if (btn.dataset.tab === 'overview' && window.Chart) {
            setTimeout(() => {
                Object.values(Chart.instances || {}).forEach(c => c.resize());
            }, 50);
        }
    });
});

// ── Delete a note (Activity → Latest notes) ─────────────
document.querySelectorAll('[data-note-del]').forEach(btn => {
    btn.addEventListener('click', async () => {
        if (!confirm('Delete this note? This cannot be undone.')) return;
        btn.disabled = true;
        btn.textContent = 'Deleting…';
        try {
            const body = new URLSearchParams({ note_id: btn.dataset.noteDel, csrf_token: csrfToken });
            const res = await fetch('../actions/delete_note.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrfToken },
                body
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) throw new Error(data.error || 'The note could not be deleted.');
            const item = btn.closest('.dt-feed__item');
            const list = item.parentElement;
            item.remove();
            if (!list.querySelector('.dt-feed__item')) {
                const empty = document.createElement('div');
                empty.className = 'home-empty';
                const p = document.createElement('p');
                p.textContent = 'No notes yet.';
                empty.appendChild(p);
                list.replaceWith(empty);
            }
        } catch (e) {
            alert(e.message || 'The note could not be deleted. Please try again.');
            btn.disabled = false;
            btn.textContent = 'Delete';
        }
    });
});

// ── Profile ──────────────────────────────────────────────
function toggleProfileMenu() { document.getElementById('profileDropdown').classList.toggle('show'); }
window.onclick = e => {
    if(!e.target.closest('.profile-menu-container'))
        document.getElementById('profileDropdown').classList.remove('show');
};

// ══ CHARTS ══════════════════════════════════════════════
if (window.Chart) {
Chart.defaults.font.family = 'Inter, system-ui, sans-serif';
const dtDark = document.documentElement.dataset.theme === 'dark';
Chart.defaults.color = dtDark ? '#cbd5e1' : '#475569';
Chart.defaults.borderColor = dtDark ? 'rgba(255,255,255,.08)' : 'rgba(15,23,42,.08)';
const palette10 = ['#4dc9f6','#f67019','#f53794','#537bc4','#acc236','#166a8f','#00a950','#58595b','#8549ba','#1a7f5a'];

new Chart(document.getElementById('placementsChart'),{
    type:'bar',
    data:{
        labels: <?= json_encode(array_column($placementsRows, 'lbl')) ?>.length
              ? <?= json_encode(array_column($placementsRows, 'lbl')) ?>
              : ['No data'],
        datasets:[{
            label:'Placements',
            data: <?= json_encode(array_column($placementsRows, 'cnt')) ?>.length
                ? <?= json_encode(array_column($placementsRows, 'cnt')) ?>
                : [0],
            backgroundColor:'rgba(13,148,136,.8)',borderRadius:8,maxBarThickness:56
        }]
    },
    options:{ responsive:true,maintainAspectRatio:false,
              plugins:{legend:{display:false}},
              scales:{y:{beginAtZero:true,ticks:{stepSize:1}}} }
});

new Chart(document.getElementById('intakeChart'),{
    type:'bar',
    data:{
        labels: <?= json_encode(array_column($intakeRows, 'lbl')) ?>.length
              ? <?= json_encode(array_column($intakeRows, 'lbl')) ?>
              : ['No data'],
        datasets:[{
            label:'New Contacts',
            data: <?= json_encode(array_column($intakeRows, 'cnt')) ?>.length
                ? <?= json_encode(array_column($intakeRows, 'cnt')) ?>
                : [0],
            backgroundColor:'rgba(59,130,246,.75)',borderRadius:8,maxBarThickness:56
        }]
    },
    options:{ responsive:true,maintainAspectRatio:false,
              plugins:{legend:{display:false}},
              scales:{y:{beginAtZero:true,ticks:{stepSize:1}}} }
});

new Chart(document.getElementById('statusChart'),{
    type:'doughnut',
    data:{
        labels:<?= json_encode(array_keys($statusChart)) ?>,
        datasets:[{
            data:<?= json_encode(array_values($statusChart)) ?>,
            backgroundColor:['#1a7f5a','#fd7e14','#dc3545','#6c757d','#adb5bd'],
            borderWidth:2, borderColor: dtDark ? '#111827' : '#ffffff'
        }]
    },
    options:{ responsive:true,maintainAspectRatio:false,
              plugins:{legend:{position:'right',labels:{boxWidth:11,font:{size:11}}}} }
});

new Chart(document.getElementById('courseChart'),{
    type:'doughnut',
    data:{
        labels: <?= json_encode(array_column($courseRows, 'course')) ?>.length
              ? <?= json_encode(array_column($courseRows, 'course')) ?>
              : ['No data'],
        datasets:[{
            data: <?= json_encode(array_column($courseRows, 'cnt')) ?>.length
                ? <?= json_encode(array_column($courseRows, 'cnt')) ?>
                : [1],
            backgroundColor:palette10, borderWidth:2, borderColor: dtDark ? '#111827' : '#ffffff'
        }]
    },
    options:{ responsive:true,maintainAspectRatio:false,
              plugins:{legend:{position:'right',labels:{boxWidth:11,font:{size:11}}}} }
});

new Chart(document.getElementById('packageChart'),{
    type:'bar',
    data:{
        labels: <?= json_encode(array_column($packageRows, 'package')) ?>.length
              ? <?= json_encode(array_column($packageRows, 'package')) ?>
              : ['No data'],
        datasets:[{
            label:'Contacts',
            data: <?= json_encode(array_column($packageRows, 'cnt')) ?>.length
                ? <?= json_encode(array_column($packageRows, 'cnt')) ?>
                : [0],
            backgroundColor:palette10, borderRadius:8, maxBarThickness:56
        }]
    },
    options:{ responsive:true,maintainAspectRatio:false,
              plugins:{legend:{display:false}},
              scales:{y:{beginAtZero:true,ticks:{stepSize:1}}} }
});

}

// Sidebar mobile
(function(){
  const toggle = document.getElementById('menuToggle');
  const sidebar = document.querySelector('.sidebar');
  if (!toggle || !sidebar) return;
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
  toggle.addEventListener('click', function() {
    sidebar.classList.contains('open') ? closeMenu() : openMenu();
  });
  overlay.addEventListener('click', closeMenu);
  sidebar.querySelectorAll('a').forEach(function(a) {
    a.addEventListener('click', closeMenu);
  });
  window.addEventListener('resize', function() {
    if (window.innerWidth > 1200) closeMenu();
  });
})();
</script>
<?php if ($bdSettings['enabled']): ?>
<?= badge_celebration($bdUnseen, $csrfToken) ?>
<script src="<?= crm_asset_url('js/badges.js') ?>" defer></script>
<?php endif; ?>
</body>
</html>