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
$profile_pic  = $userData['profile_pic'] ?? '../assets/img/ProfileLogo.jpg';
$user_id      = $userData['id'] ?? null;

$allowedRoles = ['boss', 'staff'];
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
if (isset($_POST['update_quote'])) {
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
    SELECT n.content, n.title, n.created_by, n.date, c.name, c.surname, c.id AS contact_id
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
//  UK BANK HOLIDAYS (England & Wales)
// ════════════════════════════════════════════════════════
$ukBankHolidays = [
    '2026-01-01' => "New Year's Day",
    '2026-04-03' => 'Good Friday',
    '2026-04-06' => 'Easter Monday',
    '2026-05-04' => 'Early May bank holiday',
    '2026-05-25' => 'Spring bank holiday',
    '2026-08-31' => 'Summer bank holiday',
    '2026-12-25' => 'Christmas Day',
    '2026-12-28' => 'Boxing Day (substitute)',
    '2027-01-01' => "New Year's Day",
    '2027-03-26' => 'Good Friday',
    '2027-03-29' => 'Easter Monday',
    '2027-05-03' => 'Early May bank holiday',
    '2027-05-31' => 'Spring bank holiday',
    '2027-08-30' => 'Summer bank holiday',
    '2027-12-27' => 'Christmas Day (substitute)',
    '2027-12-28' => 'Boxing Day (substitute)',
];

$upcomingHolidays = [];
$todayYmd = date('Y-m-d');
foreach ($ukBankHolidays as $ymd => $name) {
    if ($ymd >= $todayYmd) {
        $upcomingHolidays[$ymd] = $name;
        if (count($upcomingHolidays) >= 5) break;
    }
}

// ════════════════════════════════════════════════════════
//  JOB MARKET NEWS — cached 30 min, parallel fetch, max 5
// ════════════════════════════════════════════════════════
$newsItems = [];
$newsError = null;

$newsCacheDir  = sys_get_temp_dir() . '/abs_dash_cache';
$newsCacheFile = $newsCacheDir . '/job_news.json';
$newsCacheTtl  = 1800; // 30 minutes

if (!is_dir($newsCacheDir)) {
    @mkdir($newsCacheDir, 0755, true);
}

$useCache = false;
if (is_file($newsCacheFile) && (time() - filemtime($newsCacheFile)) < $newsCacheTtl) {
    $cached = json_decode((string)@file_get_contents($newsCacheFile), true);
    if (is_array($cached) && isset($cached['items'])) {
        $newsItems = $cached['items'];
        $newsError = $cached['error'] ?? null;
        $useCache  = true;
    }
}

if (!$useCache) {
    try {
        $weekStart = strtotime('today -6 days');
        $collected = [];

        $q = urlencode('UK employment OR "labour market" OR "job market" OR "job vacancies" OR unemployment');
        $urls = [
            'api' => "https://freenewsapi.ai/v1/search?q={$q}&lang=en&date=7d&size=12&sort=date",
            'gnews' => 'https://news.google.com/rss/search?q='
                . urlencode('UK job market OR UK employment OR "labour market" OR unemployment when:7d')
                . '&hl=en-GB&gl=GB&ceid=GB:en',
            'fe' => 'https://www.fenews.co.uk/feed/',
        ];

        // Parallel fetch — total wait ≈ slowest source (max 3s), not 3× sequential
        $mh = curl_multi_init();
        $handles = [];
        foreach ($urls as $key => $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT      => 'ABS-Recruitment-Dashboard/1.0',
                CURLOPT_HTTPHEADER     => ['Accept: application/json, application/rss+xml, application/xml, text/xml, */*'],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }

        $running = null;
        do {
            curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.2);
            }
        } while ($running > 0);

        $bodies = [];
        foreach ($handles as $key => $ch) {
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $raw  = curl_multi_getcontent($ch);
            $bodies[$key] = ($code >= 200 && $code < 300 && $raw) ? $raw : null;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        // freenewsapi
        if (!empty($bodies['api'])) {
            $decoded = json_decode($bodies['api'], true);
            foreach (($decoded['results'] ?? []) as $item) {
                $ts = !empty($item['published_at']) ? strtotime($item['published_at']) : 0;
                if ($ts < $weekStart) continue;
                $collected[] = [
                    'title'        => trim($item['title'] ?? 'Untitled'),
                    'url'          => $item['url'] ?? '#',
                    'description'  => $item['description'] ?? '',
                    'published_at' => $item['published_at'] ?? null,
                    'source'       => $item['host'] ?? ($item['sitename'] ?? 'News'),
                    'ts'           => $ts,
                ];
            }
        }

        // Google News RSS
        if (!empty($bodies['gnews'])) {
            $xml = @simplexml_load_string($bodies['gnews']);
            if ($xml && isset($xml->channel->item)) {
                foreach ($xml->channel->item as $item) {
                    $title = trim((string)$item->title);
                    if (preg_match('/\s+-\s+(.+)$/', $title, $m)) {
                        $source = trim($m[1]);
                        $title  = trim(preg_replace('/\s+-\s+.+$/', '', $title));
                    } else {
                        $source = (string)($item->source ?? 'Google News');
                    }
                    $pub = (string)($item->pubDate ?? '');
                    $ts  = $pub ? strtotime($pub) : 0;
                    if ($ts < $weekStart) continue;
                    $collected[] = [
                        'title'        => $title,
                        'url'          => (string)$item->link,
                        'description'  => strip_tags((string)($item->description ?? '')),
                        'published_at' => $pub ? date('c', $ts) : null,
                        'source'       => $source ?: 'Google News',
                        'ts'           => $ts,
                    ];
                }
            }
        }

        // FE News RSS
        if (!empty($bodies['fe'])) {
            $xml = @simplexml_load_string($bodies['fe']);
            if ($xml && isset($xml->channel->item)) {
                $keywords = ['job', 'employment', 'labour', 'labor', 'career', 'vacancy', 'unemployment', 'neet', 'employability', 'skills', 'apprentice'];
                foreach ($xml->channel->item as $item) {
                    $title = trim((string)$item->title);
                    $desc  = strip_tags((string)($item->description ?? ''));
                    $hay   = strtolower($title . ' ' . $desc);
                    $match = false;
                    foreach ($keywords as $kw) {
                        if (strpos($hay, $kw) !== false) { $match = true; break; }
                    }
                    if (!$match) continue;
                    $pub = (string)($item->pubDate ?? '');
                    $ts  = $pub ? strtotime($pub) : 0;
                    if ($ts < $weekStart) continue;
                    $collected[] = [
                        'title'        => $title,
                        'url'          => (string)$item->link,
                        'description'  => $desc,
                        'published_at' => $pub ? date('c', $ts) : null,
                        'source'       => 'FE News',
                        'ts'           => $ts,
                    ];
                }
            }
        }

        $seen = [];
        $unique = [];
        foreach ($collected as $row) {
            $key = strtolower(preg_replace('/[^a-z0-9]+/', '', $row['title']));
            if ($key === '' || isset($seen[$key])) continue;
            $seen[$key] = true;
            $unique[] = $row;
        }
        usort($unique, fn($a, $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
        $newsItems = array_slice($unique, 0, 10);

        if (empty($newsItems)) {
            $newsError = 'No job-market news found for this week.';
        }

        @file_put_contents($newsCacheFile, json_encode([
            'items' => $newsItems,
            'error' => $newsError,
            'cached_at' => time(),
        ]));
    } catch (Throwable $e) {
        $newsError = 'News temporarily unavailable.';
    }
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

$candidateResources = [
    ['https://nationalcareers.service.gov.uk/', 'bi-compass', 'National Careers Service'],
    ['https://findajob.dwp.gov.uk/', 'bi-search', 'Find a job (GOV.UK)'],
    ['https://www.gov.uk/browse/working', 'bi-bank', 'Working, jobs & pensions'],
    ['https://www.acas.org.uk/', 'bi-shield-check', 'ACAS advice'],
    ['https://www.citizensadvice.org.uk/work/', 'bi-people', 'Citizens Advice Work'],
    ['https://www.prospects.ac.uk/', 'bi-mortarboard', 'Prospects careers'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/dashboard.css'); ?>">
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

<header class="top-nav">
    <div class="nav-content">
        <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open navigation menu" aria-expanded="false">
            <i class="bi bi-list"></i>
        </button>
        <a href="Boss_dashboard.php" class="brand-logo"><img src="../assets/img/ITOL_logo.png" alt="ABS Logo"></a>
        <div class="user-actions">
            <span class="welcome-text">Welcome back, <strong><?= htmlspecialchars($username) ?></strong></span>
            <div class="profile-menu-container">
                <img src="<?= htmlspecialchars($profile_pic) ?>" alt="Profile" class="nav-profile-pic" onclick="toggleProfileMenu()">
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
$nav=[
    ['Boss_dashboard.php','bi-speedometer2','Dashboard'],
    ['ATS_dashboard.php','bi-kanban','ATS System'],
    ['contacts.php','bi-person-rolodex','Contacts'],
    ['reports.php','bi-bar-chart-line','Reports'],
    ['settings.php','bi-gear','Settings'],
];
foreach($nav as [$href,$icon,$label]):
    $active=(basename($_SERVER['PHP_SELF'])===$href)?'active':'';
?>
    <a href="<?=$href?>" class="<?=$active?> sidebar-item"><i class="bi <?=$icon?>"></i><span><?=$label?></span></a>
<?php endforeach; ?>
    <div class="sidebar-support"><h6>Need Help?</h6><p>Contact support team</p><a href="support.php" class="support-btn">Contact Support</a></div>
</aside>

<main class="dashboard-container">
<div class="main-content">

    <!-- TAB BAR -->
    <div class="dash-tabs" role="tablist">
        <button type="button" class="dash-tab active" data-tab="dashboard"><i class="bi bi-house-door"></i> Dashboard</button>
        <button type="button" class="dash-tab" data-tab="overview"><i class="bi bi-bar-chart"></i> Overview</button>
        <button type="button" class="dash-tab" data-tab="pipeline"><i class="bi bi-diagram-3"></i> Pipeline</button>
        <button type="button" class="dash-tab" data-tab="activity"><i class="bi bi-activity"></i> Activity</button>
        <button type="button" class="dash-tab" data-tab="news"><i class="bi bi-newspaper"></i> News</button>
        <?php if ($isBoss): ?>
        <button type="button" class="dash-tab" data-tab="team"><i class="bi bi-people"></i> Team</button>
        <?php endif; ?>
    </div>
    
    <!-- ══════════ TAB: DASHBOARD ══════════ -->
    <div class="tab-panel active" id="tab-dashboard">

        <div class="dash-panel" style="padding:12px 16px;margin-top:20px;">
           <h3><i class="bi bi-briefcase"></i> UK Job Resources</h3>
            <div class="job-strip-outer">
                <button class="strip-btn" type="button" onclick="document.getElementById('js').scrollBy({left:-320,behavior:'smooth'})" aria-label="Scroll left"><i class="bi bi-chevron-left"></i></button>
                <div class="job-strip" id="js">
                    <?php foreach ($job_sites as [$url, $lbl, $col, $mono, $title]): ?>
                    <a href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener" class="job-icon-card" title="Open <?= htmlspecialchars($title) ?> in a new tab">
                        <span class="job-mono" style="background:<?= $col ?>" aria-hidden="true"><?= htmlspecialchars($mono) ?></span>
                        <span class="job-name"><?= htmlspecialchars($lbl) ?></span>
                        <i class="bi bi-arrow-up-right job-ext" aria-hidden="true"></i>
                    </a>
                    <?php endforeach; ?>
                </div>
                <button class="strip-btn" type="button" onclick="document.getElementById('js').scrollBy({left:320,behavior:'smooth'})" aria-label="Scroll right"><i class="bi bi-chevron-right"></i></button>
            </div>
        </div>

        <div class="snap-grid">
            <div class="snap-card" style="--snap:#1a7f5a">
                <span class="s-icon"><i class="bi bi-people" aria-hidden="true"></i></span>
                <div>
                    <div class="s-val"><?= (int)($stats['active'] ?? 0) ?></div>
                    <div class="s-lbl">Active</div>
                </div>
            </div>
            <div class="snap-card" style="--snap:#0d6efd">
                <span class="s-icon"><i class="bi bi-trophy" aria-hidden="true"></i></span>
                <div>
                    <div class="s-val"><?= (int)($stats['placed'] ?? 0) ?></div>
                    <div class="s-lbl">Placed</div>
                </div>
            </div>
            <div class="snap-card" style="--snap:#dc3545">
                <span class="s-icon"><i class="bi bi-alarm" aria-hidden="true"></i></span>
                <div>
                    <div class="s-val"><?= count($deadlineSoon) ?></div>
                    <div class="s-lbl">Deadlines ≤14d</div>
                </div>
            </div>
            <div class="snap-card" style="--snap:#6f42c1">
                <span class="s-icon"><i class="bi bi-person-plus" aria-hidden="true"></i></span>
                <div>
                    <div class="s-val"><?= (int)$thisMonth ?></div>
                    <div class="s-lbl">Added this month</div>
                </div>
            </div>
        </div>

        <div class="dash-panel">
            <h3><i class="bi bi-calendar3" style="color:#1a7f5a"></i> UK Calendar &amp; Bank Holidays</h3>
            <div class="cal-wrap">
                <div>
                    <div class="cal-header">
                        <button type="button" class="cal-nav-btn" id="calPrev" aria-label="Previous month">❮</button>
                        <h4 id="calTitle">October 2026</h4>
                        <button type="button" class="cal-nav-btn" id="calNext" aria-label="Next month">❯</button>
                    </div>
                    <div class="cal-grid" id="calGrid"></div>
                    <div style="margin-top:10px;font-size:.72rem;color:#888;display:flex;gap:14px;flex-wrap:wrap;">
                        <span><span style="display:inline-block;width:10px;height:10px;border-radius:3px;background:#1a7f5a;vertical-align:middle;"></span> Today</span>
                        <span><span style="display:inline-block;width:10px;height:10px;border-radius:3px;background:#fff3cd;border:1px solid #ffe08a;vertical-align:middle;"></span> Bank holiday</span>
                    </div>
                </div>
                <div>
                    <div style="font-size:.78rem;font-weight:700;color:#888;text-transform:uppercase;letter-spacing:.04em;margin-bottom:8px;">Upcoming holidays</div>
                    <?php if (empty($upcomingHolidays)): ?>
                        <p style="color:#888;font-size:.84rem;">No upcoming bank holidays listed.</p>
                    <?php else: foreach ($upcomingHolidays as $ymd => $hname): ?>
                        <div class="holiday-list-item">
                            <span class="holiday-date"><?= date('d M Y', strtotime($ymd)) ?></span>
                            <span style="text-align:right;"><?= htmlspecialchars($hname) ?></span>
                        </div>
                    <?php endforeach; endif; ?>
                    <div style="margin-top:14px;font-size:.72rem;color:#aaa;">England &amp; Wales · GOV.UK</div>
                </div>
            </div>
        </div>

        <div class="dash-grid">
            <div class="dash-panel" style="margin-bottom:0;">
                <h3><i class="bi bi-link-45deg" style="color:#0d6efd"></i> Candidate resources</h3>
                <?php foreach ($candidateResources as [$url, $icon, $label]): ?>
                <a href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener noreferrer" class="resource-link">
                    <i class="bi <?= $icon ?>"></i> <?= htmlspecialchars($label) ?>
                </a>
                <?php endforeach; ?>
            </div>
            <div class="dash-panel" style="margin-bottom:0;">
                <h3><i class="bi bi-lightning" style="color:#fd7e14"></i> Quick links</h3>
                <div class="apps-container" style="margin:0;">
                    <a href="ATS_dashboard.php" class="app-card"><i class="bi bi-file-earmark-text"></i> ATS Checker</a>
                    <a href="contacts.php" class="app-card"><i class="bi bi-person-rolodex"></i> All Contacts</a>
                    <?php if ($isBoss): ?>
                    <a href="ExportContacts.php" class="app-card"><i class="bi bi-file-earmark-excel"></i> Export Excel</a>
                    <?php endif; ?>
                    <a href="reports.php" class="app-card"><i class="bi bi-bar-chart-line"></i> Reports</a>
                </div>
                <div style="margin-top:16px;font-size:.78rem;font-weight:700;color:#888;text-transform:uppercase;letter-spacing:.04em;margin-bottom:8px;">Useful today</div>
                <div style="font-size:.84rem;color:#444;line-height:1.55;">
                    <div style="margin-bottom:6px;"><strong><?= count($deadlineSoon) ?></strong> contact<?= count($deadlineSoon) !== 1 ? 's' : '' ?> with deadline in next 14 days</div>
                    <div style="margin-bottom:6px;"><strong><?= (int)$stalled ?></strong> stalled (0 workflow steps)</div>
                    <div><strong><?= (int)$noNotes ?></strong> active with no notes yet</div>
                </div>
            </div>
        </div>
    </div>

    <!-- ══════════ TAB: OVERVIEW ══════════ -->
    <div class="tab-panel" id="tab-overview">

        <div class="stat-grid">
            <a href="contacts.php" class="stat-card" style="--accent:#6c757d">
                <span class="stat-icon"></span>
                <div class="stat-num" style="color:#333"><?= $stats['total'] ?></div>
                <div class="stat-lbl">Total Contacts</div>
            </a>
            <a href="contacts.php?status_filter=active" class="stat-card" style="--accent:#1a7f5a">
                <span class="stat-icon"></span>
                <div class="stat-num" style="color:#1a7f5a"><?= $stats['active'] ?></div>
                <div class="stat-lbl">Active</div>
            </a>
            <a href="contacts.php?status_filter=inactive" class="stat-card" style="--accent:#dc3545">
                <span class="stat-icon"></span>
                <div class="stat-num" style="color:#dc3545"><?= $stats['inactive'] ?></div>
                <div class="stat-lbl">Inactive</div>
            </a>
            <a href="contacts.php?status_filter=opted_out" class="stat-card" style="--accent:#fd7e14">
                <span class="stat-icon"></span>
                <div class="stat-num" style="color:#fd7e14"><?= $stats['opted_out'] ?></div>
                <div class="stat-lbl">Opted Out</div>
            </a>
            <a href="contacts.php?status_filter=defaulter" class="stat-card" style="--accent:#dc3545">
                <span class="stat-icon"></span>
                <div class="stat-num" style="color:#dc3545"><?= $stats['defaulters'] ?></div>
                <div class="stat-lbl">Defaulters</div>
            </a>
            <a href="contacts.php?status_filter=no_contact" class="stat-card" style="--accent:#6c757d">
                <span class="stat-icon"></span>
                <div class="stat-num" style="color:#6c757d"><?= $stats['no_contact'] ?></div>
                <div class="stat-lbl">No Contact</div>
            </a>
            <div class="stat-card" style="--accent:#6f42c1">
                <span class="stat-icon"></span>
                <div class="stat-num" style="color:#6f42c1"><?= $thisMonth ?></div>
                <div class="stat-lbl">Added This Month</div>
            </div>
            <div class="stat-card" style="--accent:#dc3545">
                <span class="stat-icon"></span>
                <div class="stat-num" style="color:#dc3545"><?= $stats['deadline_reached'] ?></div>
                <div class="stat-lbl">Deadlines Hit</div>
            </div>
            <a href="contacts.php?placed_filter=placed" class="stat-card" style="--accent:#0d6efd">
                <span class="stat-icon"></span>
                <div class="stat-num" style="color:#0d6efd"><?= $stats['placed'] ?></div>
                <div class="stat-lbl">Placed</div>
            </a>
        </div>

        <div class="dash-grid-3">
            <div class="dash-panel" style="margin-bottom:0;">
                <h3><i class="bi bi-graph-up-arrow" style="color:#1a7f5a"></i> Placements — Last 6 Months</h3>
                <div class="chart-wrap"><canvas id="placementsChart"></canvas></div>
            </div>
            <div class="dash-panel" style="margin-bottom:0;">
                <h3><i class="bi bi-person-plus" style="color:#0d6efd"></i> New Contacts — Last 6 Months</h3>
                <div class="chart-wrap"><canvas id="intakeChart"></canvas></div>
            </div>
            <div class="dash-panel" style="margin-bottom:0;">
                <h3><i class="bi bi-pie-chart" style="color:#fd7e14"></i> Contact Status</h3>
                <div class="chart-wrap"><canvas id="statusChart"></canvas></div>
            </div>
        </div>

        <div class="dash-grid" style="margin-top:20px;">
            <div class="dash-panel" style="margin-bottom:0;">
                <h3><i class="bi bi-mortarboard" style="color:#6f42c1"></i> Contacts by Course</h3>
                <div class="chart-wrap"><canvas id="courseChart"></canvas></div>
            </div>
            <div class="dash-panel" style="margin-bottom:0;">
                <h3><i class="bi bi-box-seam" style="color:#0d6efd"></i> Contacts by Package</h3>
                <div class="chart-wrap"><canvas id="packageChart"></canvas></div>
            </div>
        </div>
    </div>

    <!-- ══════════ TAB: PIPELINE ══════════ -->
    <div class="tab-panel" id="tab-pipeline">

        <div class="dash-grid" style="margin-bottom:20px;">
            <div class="dash-panel" style="margin-bottom:0;">
                <h3><i class="bi bi-diagram-3" style="color:#1a7f5a"></i> Workflow Completion</h3>
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                    <span style="font-size:.82rem;color:#555;">Overall across all contacts</span>
                    <span style="font-weight:800;font-size:1.15rem;color:#1a7f5a;"><?= $wfPct ?>%</span>
                </div>
                <div class="prog-bar-bg" style="margin-bottom:16px;">
                    <div class="prog-bar-fill" style="width:<?= $wfPct ?>%"></div>
                </div>
                <?php foreach ($stepRows as $step):
                    $pct = ($step['total'] > 0) ? round(($step['done'] / $step['total']) * 100) : 0;
                    $col = $pct >= 75 ? '#1a7f5a' : ($pct >= 40 ? '#fd7e14' : '#dc3545');
                ?>
                <div class="heatmap-row">
                    <span style="font-size:.78rem;color:#555;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($step['step_name']) ?></span>
                    <div class="heatmap-bar-bg">
                        <div class="heatmap-bar-fill" style="width:<?= $pct ?>%;background:<?= $col ?>;"></div>
                    </div>
                    <span class="heatmap-pct" style="color:<?= $col ?>"><?= $pct ?>%</span>
                </div>
                <?php endforeach; ?>
                <div style="display:flex;gap:20px;margin-top:14px;padding-top:12px;border-top:1px solid rgba(0,0,0,.06);font-size:.75rem;color:#666;">
                    <span>1st Notice: <strong><?= $notices['first'] ?></strong></span>
                    <span>2nd Notice: <strong><?= $notices['second'] ?></strong></span>
                    <span>3rd Notice: <strong><?= $notices['third'] ?></strong></span>
                </div>
            </div>

            <div class="dash-panel" style="margin-bottom:0;">
                <h3>
                    <i class="bi bi-alarm" style="color:#dc3545"></i> Deadlines: Next 14 Days
                    <span style="margin-left:auto;font-size:.73rem;font-weight:400;color:#888;"><?= count($deadlineSoon) ?> contact<?= count($deadlineSoon) !== 1 ? 's' : '' ?></span>
                </h3>
                <?php if (empty($deadlineSoon)): ?>
                    <p style="color:#888;font-size:.84rem;">No upcoming deadlines — all clear! 🎉</p>
                <?php else: foreach ($deadlineSoon as $d):
                    $days = (int)$d['days_left'];
                    $cls = $days <= 3 ? 'days-urgent' : ($days <= 7 ? 'days-warning' : 'days-ok');
                ?>
                <div class="deadline-row">
                    <div>
                        <a href="contact_preview.php?id=<?= $d['id'] ?>" style="text-decoration:none;color:#333;font-weight:600;">
                            <?= htmlspecialchars($d['name'] . ' ' . $d['surname']) ?>
                        </a>
                        <?php if ($isBoss): ?>
                            <div style="font-size:.7rem;color:#999;"><?= htmlspecialchars($d['assigned_user']) ?></div>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <span style="font-size:.72rem;color:#aaa;"><?= date('d M', strtotime($d['end_date'])) ?></span>
                        <span class="days-badge <?= $cls ?>"><?= $days ?> day<?= $days !== 1 ? 's' : '' ?></span>
                    </div>
                </div>
                <?php endforeach; endif; ?>
            </div>
        </div>

        <div class="dash-panel">
            <h3><i class="bi bi-patch-check" style="color:#1a7f5a"></i> Recently Placed</h3>
            <?php if (empty($recentPlaced)): ?>
                <p style="color:#888;font-size:.84rem;">No placements recorded yet.</p>
            <?php else: foreach ($recentPlaced as $p): ?>
            <div class="placed-item">
                <div class="placed-avatar"><?= strtoupper(substr($p['name'], 0, 1) . substr($p['surname'], 0, 1)) ?></div>
                <div style="flex:1;">
                    <a href="contact_preview.php?id=<?= $p['id'] ?>" style="text-decoration:none;color:#333;font-weight:600;">
                        <?= htmlspecialchars($p['name'] . ' ' . $p['surname']) ?>
                    </a>
                    <span style="font-size:.7rem;color:#999;margin-left:6px;"><?= htmlspecialchars($p['course'] ?? '') ?></span>
                    <?php if ($isBoss): ?>
                        <div style="font-size:.7rem;color:#999;"><?= htmlspecialchars($p['assigned_user']) ?></div>
                    <?php endif; ?>
                    <div style="font-size:.7rem;color:#aaa;margin-top:2px;">
                        <?= !empty($p['placement_date']) ? date('d M Y', strtotime($p['placement_date'])) : 'Date unknown' ?>
                    </div>
                </div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>

    <!-- ══════════ TAB: ACTIVITY ══════════ -->
    <div class="tab-panel" id="tab-activity">

        <div class="dash-grid">
            <div class="dash-panel">
                <h3><i class="bi bi-journal-text" style="color:#6f42c1"></i> Recent Notes</h3>
                <?php if (empty($recentNotes)): ?>
                    <p style="color:#888;font-size:.84rem;">No notes yet.</p>
                <?php else: foreach ($recentNotes as $n): ?>
                <div class="note-item">
                    <div class="note-meta">
                        <a href="contact_preview.php?id=<?= $n['contact_id'] ?>" style="color:#0d6efd;text-decoration:none;font-weight:600;">
                            <?= htmlspecialchars($n['name'] . ' ' . $n['surname']) ?>
                        </a>
                        <?php if (!empty($n['title'])): ?>
                            &nbsp;·&nbsp; <em><?= htmlspecialchars($n['title']) ?></em>
                        <?php endif; ?>
                        &nbsp;·&nbsp; <?= htmlspecialchars($n['created_by'] ?? '') ?>
                        &nbsp;·&nbsp; <?= !empty($n['date']) ? date('d M, H:i', strtotime($n['date'])) : '' ?>
                    </div>
                    <div style="color:#444;"><?= htmlspecialchars(mb_substr($n['content'], 0, 130)) ?><?= mb_strlen($n['content']) > 130 ? '…' : '' ?></div>
                </div>
                <?php endforeach; endif; ?>
            </div>

            <div class="dash-panel">
                <h3><i class="bi bi-person-plus" style="color:#0d6efd"></i> Recently Added Contacts</h3>
                <?php if (empty($recentContacts)): ?>
                    <p style="color:#888;font-size:.84rem;">No contacts yet.</p>
                <?php else: foreach ($recentContacts as $rc): ?>
                <div class="feed-item">
                    <span class="feed-dot"></span>
                    <div style="flex:1;">
                        <a href="contact_preview.php?id=<?= $rc['id'] ?>" style="text-decoration:none;color:#333;font-weight:600;">
                            <?= htmlspecialchars($rc['name'] . ' ' . $rc['surname']) ?>
                        </a>
                        <span style="font-size:.7rem;color:#999;margin-left:6px;"><?= htmlspecialchars($rc['course'] ?? '') ?></span>
                        <?php if ($isBoss): ?>
                            <span style="font-size:.7rem;color:#aaa;margin-left:6px;">→ <?= htmlspecialchars($rc['assigned_user']) ?></span>
                        <?php endif; ?>
                    </div>
                    <span style="font-size:.72rem;color:#aaa;white-space:nowrap;"><?= date('d M Y', strtotime($rc['start_date'])) ?></span>
                </div>
                <?php endforeach; endif; ?>
            </div>
        </div>

        <?php if (crm_setting('show_online_status')): ?>
        <div class="dash-panel">
            <h3><span class="online-dot"></span> Staff Online Now
                <span style="margin-left:auto;font-size:.75rem;font-weight:400;color:#888;"><?= count($onlineUsers) ?> active</span>
            </h3>
            <?php if (empty($onlineUsers)): ?>
                <p style="color:#888;font-size:.82rem;">No users active in the last 15 minutes.</p>
            <?php else: foreach ($onlineUsers as $ou): ?>
            <div class="online-row">
                <div style="display:flex;align-items:center;gap:6px;">
                    <span class="online-dot"></span>
                    <strong><?= htmlspecialchars($ou['username']) ?></strong>
                </div>
                <span class="page-pill"><?= htmlspecialchars(basename($ou['last_page_visited'] ?? '')) ?></span>
            </div>
            <?php endforeach; endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- ══════════ TAB: NEWS ══════════ -->
    <div class="tab-panel" id="tab-news">
        <div class="dash-panel">
            <h3>
                <i class="bi bi-newspaper" style="color:#0d6efd"></i>
                Job Market News
                <span style="margin-left:auto;font-size:.73rem;font-weight:400;color:#888;">
                    This week · UK employment &amp; careers
                </span>
            </h3>
            <?php if ($newsError): ?>
                <p style="color:#888;font-size:.84rem;"><?= htmlspecialchars($newsError) ?></p>
            <?php elseif (empty($newsItems)): ?>
                <p style="color:#888;font-size:.84rem;">No recent articles found.</p>
            <?php else: ?>
                <?php foreach ($newsItems as $n):
                    $ts   = $n['published_at'] ? strtotime($n['published_at']) : false;
                    $day  = $ts ? date('d', $ts) : '–';
                    $mon  = $ts ? date('M', $ts) : '';
                    $ago  = $ts ? date('d M Y', $ts) : '';
                    $snip = mb_substr(strip_tags($n['description']), 0, 140);
                    if (mb_strlen($n['description']) > 140) $snip .= '…';
                ?>
                <div class="news-item">
                    <div class="news-date">
                        <span class="day"><?= $day ?></span>
                        <?= htmlspecialchars($mon) ?>
                    </div>
                    <div class="news-body">
                        <a href="<?= htmlspecialchars($n['url']) ?>" target="_blank" rel="noopener noreferrer">
                            <?= htmlspecialchars($n['title']) ?>
                        </a>
                        <div class="news-meta">
                            <?= htmlspecialchars($n['source']) ?>
                            <?php if ($ago): ?> · <?= $ago ?><?php endif; ?>
                        </div>
                        <?php if ($snip): ?>
                            <div class="news-snippet"><?= htmlspecialchars($snip) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
            <div style="margin-top:12px;font-size:.72rem;color:#aaa;text-align:right;">
                freenewsapi.ai · Google News · FE News · free · this week only
            </div>
        </div>
    </div>

    <!-- ══════════ TAB: TEAM (boss) ══════════ -->
    <?php if ($isBoss): ?>
    <div class="tab-panel" id="tab-team">
        <?php if (!empty($leaderboard)):
            $maxPlaced = max(array_column($leaderboard, 'placed') ?: [1]);
            $maxPlaced = max($maxPlaced, 1);
        ?>
        <div class="dash-panel">
            <h3><i class="bi bi-trophy" style="color:#fd7e14"></i> Staff Leaderboard</h3>
            <div class="lb-row" style="font-size:.7rem;padding-bottom:5px;border-bottom:2px solid rgba(0,0,0,.1);font-weight:700;color:#888;text-transform:uppercase;">
                <span>#</span><span>User</span>
                <span style="text-align:right;">Total</span>
                <span style="text-align:right;">Active</span>
                <span style="text-align:right;">Placed</span>
            </div>
            <?php foreach ($leaderboard as $i => $lb): ?>
            <div class="lb-row">
                <span style="color:#aaa;font-weight:600;"><?= $i + 1 ?></span>
                <div>
                    <a href="contacts.php?assigned_user=<?= urlencode($lb['assigned_user']) ?>"
                       style="text-decoration:none;color:#333;font-weight:700;">
                        <?= ($i === 0) ? '🥇' : (($i === 1) ? '🥈' : (($i === 2) ? '🥉' : '')) ?>
                        <?= htmlspecialchars($lb['assigned_user']) ?>
                    </a>
                    <div class="lb-bar-bg">
                        <div class="lb-bar-fill" style="width:<?= round(($lb['placed'] / $maxPlaced) * 100) ?>%"></div>
                    </div>
                </div>
                <span style="text-align:right;color:#555;"><?= $lb['total'] ?></span>
                <span style="text-align:right;color:#1a7f5a;font-weight:600;"><?= $lb['active'] ?></span>
                <span style="text-align:right;" class="lb-placed"><?= $lb['placed'] ?></span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="dash-panel">
            <p style="color:#888;">No leaderboard data yet.</p>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

</div>
</main>

<script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
<script>
const userProfileData = <?= json_encode($userData) ?>;
const csrfToken       = <?= json_encode($csrfToken) ?>;
const UK_HOLIDAYS     = <?= json_encode($ukBankHolidays) ?>;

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

// ── Calendar ─────────────────────────────────────────────
(function() {
    const monthNames = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    const dow = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
    let view = new Date();
    view.setDate(1);

    const titleEl = document.getElementById('calTitle');
    const gridEl  = document.getElementById('calGrid');
    if (!titleEl || !gridEl) return;

    function ymd(d) {
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return y + '-' + m + '-' + day;
    }

    function render() {
        titleEl.textContent = monthNames[view.getMonth()] + ' ' + view.getFullYear();
        gridEl.innerHTML = '';
        dow.forEach(d => {
            const el = document.createElement('div');
            el.className = 'cal-dow';
            el.textContent = d;
            gridEl.appendChild(el);
        });

        const year = view.getFullYear();
        const month = view.getMonth();
        const first = new Date(year, month, 1);
        // Monday-based: getDay() Sun=0 → convert
        let startPad = (first.getDay() + 6) % 7;
        const daysInMonth = new Date(year, month + 1, 0).getDate();
        const prevDays = new Date(year, month, 0).getDate();
        const todayStr = ymd(new Date());

        for (let i = 0; i < 42; i++) {
            const cell = document.createElement('div');
            cell.className = 'cal-day';
            let dayNum, cellDate, isOther = false;

            if (i < startPad) {
                dayNum = prevDays - startPad + i + 1;
                cellDate = new Date(year, month - 1, dayNum);
                isOther = true;
            } else if (i >= startPad + daysInMonth) {
                dayNum = i - startPad - daysInMonth + 1;
                cellDate = new Date(year, month + 1, dayNum);
                isOther = true;
            } else {
                dayNum = i - startPad + 1;
                cellDate = new Date(year, month, dayNum);
            }

            const key = ymd(cellDate);
            cell.textContent = dayNum;
            if (isOther) cell.classList.add('other');
            if (key === todayStr) cell.classList.add('today');
            if (UK_HOLIDAYS[key]) {
                cell.classList.add('holiday');
                cell.title = UK_HOLIDAYS[key];
                const dot = document.createElement('span');
                dot.className = 'dot';
                cell.appendChild(dot);
            }
            gridEl.appendChild(cell);
        }
    }

    document.getElementById('calPrev').addEventListener('click', () => {
        view.setMonth(view.getMonth() - 1);
        render();
    });
    document.getElementById('calNext').addEventListener('click', () => {
        view.setMonth(view.getMonth() + 1);
        render();
    });
    render();
})();

// ── Profile ──────────────────────────────────────────────
function toggleProfileMenu() { document.getElementById('profileDropdown').classList.toggle('show'); }
window.onclick = e => {
    if(!e.target.matches('.nav-profile-pic'))
        document.getElementById('profileDropdown').classList.remove('show');
};

// ══ CHARTS ══════════════════════════════════════════════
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
            backgroundColor:'rgba(26,127,90,.75)',borderRadius:8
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
            backgroundColor:'rgba(13,110,253,.65)',borderRadius:8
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
            borderWidth:2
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
            backgroundColor:palette10, borderWidth:2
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
            backgroundColor:palette10, borderRadius:8
        }]
    },
    options:{ responsive:true,maintainAspectRatio:false,
              plugins:{legend:{display:false}},
              scales:{y:{beginAtZero:true,ticks:{stepSize:1}}} }
});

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
</body>
</html>