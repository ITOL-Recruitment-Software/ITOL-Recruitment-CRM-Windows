<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/no_guarantee.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/github.php';

// 1. Session Timeout
$timeout = 7200;
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    header("Location: Login.php");
    exit();
}
$_SESSION['LAST_ACTIVITY'] = time();

// 2. Auth
if (!isset($_SESSION['username'])) {
    header("Location: Login.php");
    exit();
}
$username  = $_SESSION['username'];
$csrfToken = CsrfToken::generate();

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


// 3. Activity Logging
$lastPage = basename($_SERVER['PHP_SELF']);
function getClientIP() {
    if (!empty($_SERVER['HTTP_CLIENT_IP']))       return $_SERVER['HTTP_CLIENT_IP'];
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
}
$ipAddress  = getClientIP();
$updateStmt = $conn->prepare("UPDATE users SET last_login_time = NOW(), last_ip_address = ?, last_page_visited = ? WHERE username = ?");
$updateStmt->bind_param("sss", $ipAddress, $lastPage, $username);
$updateStmt->execute();
$updateStmt->close();

// 4. User Role & Profile
$role_stmt = $conn->prepare("SELECT username, email, profile_pic, role FROM users WHERE username = ?");
$role_stmt->bind_param("s", $username);
$role_stmt->execute();
$userData     = $role_stmt->get_result()->fetch_assoc();
$role_stmt->close();
$current_role = $userData['role']        ?? 'staff';
$canExport    = crm_can_export((string) $current_role);
$profile_pic  = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';

// 5. Filter inputs
$search          = trim((is_string($_GET['search'] ?? null) ? $_GET['search'] : ''));
$filter_user     = ($current_role === 'boss') ? trim((is_string($_GET['assigned_user'] ?? null) ? $_GET['assigned_user'] : '')) : '';
$status_filter   = (is_string($_GET['status_filter'] ?? null) ? $_GET['status_filter'] : '');
$course_filter   = (is_string($_GET['course_filter'] ?? null) ? $_GET['course_filter'] : '');
$placed_filter   = (is_string($_GET['placed_filter'] ?? null) ? $_GET['placed_filter'] : '');
$package_filter  = (is_string($_GET['package_filter'] ?? null) ? $_GET['package_filter'] : '');
$date_from       = (is_string($_GET['date_from'] ?? null) ? $_GET['date_from'] : '');
$date_to         = (is_string($_GET['date_to'] ?? null) ? $_GET['date_to'] : '');
$refund_filter   = (is_string($_GET['refund_filter'] ?? null) ? $_GET['refund_filter'] : '');   // for guarantee tab
// No-guarantee tab filters
$ng_completed      = in_array($_GET['ng_completed'] ?? '', ['yes', 'no'], true) ? $_GET['ng_completed'] : '';
$ng_payment_missed = in_array($_GET['ng_payment_missed'] ?? '', ['yes', 'no'], true) ? $_GET['ng_payment_missed'] : '';
$ng_failed_exam    = in_array($_GET['ng_failed_exam'] ?? '', ['yes', 'no'], true) ? $_GET['ng_failed_exam'] : '';
$active_tab      = (is_string($_GET['tab'] ?? null) ? $_GET['tab'] : 'contacts');

// 6. All Contacts Query
$sql    = "SELECT * FROM contacts WHERE 1=1";
$params = [];
$types  = "";

if ($current_role === 'staff') {
    $sql     .= " AND assigned_user = ?";
    $params[] = $username;
    $types   .= "s";
} elseif ($current_role === 'boss' && $filter_user !== '') {
    $sql     .= " AND assigned_user = ?";
    $params[] = $filter_user;
    $types   .= "s";
}
if ($search !== '') {
    $sql       .= " AND (profile_id LIKE ? OR name LIKE ? OR surname LIKE ? OR email LIKE ? OR phone LIKE ?)";
    $term       = "%$search%";
    $params     = array_merge($params, array_fill(0, 5, $term));
    $types     .= "sssss";
}
if ($course_filter !== '') {
    $sql     .= " AND course = ?";
    $params[] = $course_filter;
    $types   .= "s";
}
if ($package_filter !== '') {
    $sql     .= " AND package = ?";
    $params[] = $package_filter;
    $types   .= "s";
}
if ($placed_filter === 'placed') {
    $sql .= " AND placed_transitioned = 'Placed'";
} elseif ($placed_filter === 'placed_no_date') {
    $sql .= " AND placed_transitioned = 'Placed' AND placement_date IS NULL";
} elseif ($placed_filter === 'not_placed') {
    $sql .= " AND (placed_transitioned IS NULL OR placed_transitioned <> 'Placed')";
}
if ($status_filter === 'active') {
    $sql .= " AND active = 1";
} elseif ($status_filter === 'inactive') {
    $sql .= " AND active = 0";
} elseif ($status_filter === 'opted_out') {
    $sql .= " AND opted_out = 1";
} elseif ($status_filter === 'defaulter') {
    $sql .= " AND defaulter = 1";
} elseif ($status_filter === 'no_contact') {
    $sql .= " AND NoContact = 1";
}
if ($date_from !== '') {
    $sql     .= " AND start_date >= ?";
    $params[] = $date_from;
    $types   .= "s";
}
if ($date_to !== '') {
    $sql     .= " AND start_date <= ?";
    $params[] = $date_to;
    $types   .= "s";
}
$sql .= " ORDER BY start_date DESC";
$stmt = $conn->prepare($sql);
if (!empty($params)) $stmt->bind_param($types, ...$params);
$stmt->execute();
$result      = $stmt->get_result();
$total_count = $result->num_rows;

// 7. Guarantee Students Query
$g_sql    = "SELECT * FROM contacts WHERE guaranteed = 1";
$g_params = [];
$g_types  = "";

if ($current_role === 'staff') {
    $g_sql     .= " AND assigned_user = ?";
    $g_params[] = $username;
    $g_types   .= "s";
} elseif ($current_role === 'boss' && $filter_user !== '') {
    $g_sql     .= " AND assigned_user = ?";
    $g_params[] = $filter_user;
    $g_types   .= "s";
}
if ($search !== '') {
    $g_sql     .= " AND (profile_id LIKE ? OR name LIKE ? OR surname LIKE ? OR email LIKE ? OR phone LIKE ?)";
    $term       = "%$search%";
    $g_params   = array_merge($g_params, array_fill(0, 5, $term));
    $g_types   .= "sssss";
}
if ($course_filter !== '') {
    $g_sql     .= " AND course = ?";
    $g_params[] = $course_filter;
    $g_types   .= "s";
}
if ($package_filter !== '') {
    $g_sql     .= " AND package = ?";
    $g_params[] = $package_filter;
    $g_types   .= "s";
}
if ($placed_filter === 'placed') {
    $g_sql .= " AND placed_transitioned = 'Placed'";
} elseif ($placed_filter === 'placed_no_date') {
    $g_sql .= " AND placed_transitioned = 'Placed' AND placement_date IS NULL";
} elseif ($placed_filter === 'not_placed') {
    $g_sql .= " AND (placed_transitioned IS NULL OR placed_transitioned <> 'Placed')";
}
if ($refund_filter === 'yes') {
    $g_sql .= " AND refund_given = 1";
} elseif ($refund_filter === 'no') {
    $g_sql .= " AND (refund_given = 0 OR refund_given IS NULL)";
}
if ($date_from !== '') {
    $g_sql     .= " AND start_date >= ?";
    $g_params[] = $date_from;
    $g_types   .= "s";
}
if ($date_to !== '') {
    $g_sql     .= " AND start_date <= ?";
    $g_params[] = $date_to;
    $g_types   .= "s";
}
$g_sql .= " ORDER BY start_date ASC";
$g_stmt = $conn->prepare($g_sql);
if (!empty($g_params)) $g_stmt->bind_param($g_types, ...$g_params);
$g_stmt->execute();
$g_result = $g_stmt->get_result();
$g_total  = $g_result->num_rows;

// 7b. No-Guarantee Students Query (filters shared with ExportContacts.php)
$ngColumnsReady = ng_columns_ready($conn);
$ng_query = ng_list_query([
    'assigned_user'     => $current_role === 'staff' ? $username : $filter_user,
    'search'            => $search,
    'course_filter'     => $course_filter,
    'package_filter'    => $package_filter,
    'placed_filter'     => $placed_filter,
    'date_from'         => $date_from,
    'date_to'           => $date_to,
    'ng_completed'      => $ng_completed,
    'ng_payment_missed' => $ng_payment_missed,
    'ng_failed_exam'    => $ng_failed_exam,
], $ngColumnsReady);
$ng_stmt = $conn->prepare($ng_query['sql']);
if ($ng_query['params']) $ng_stmt->bind_param($ng_query['types'], ...$ng_query['params']);
$ng_stmt->execute();
$ng_result = $ng_stmt->get_result();
$ng_total  = $ng_result->num_rows;

// 7c. GitHub students (Data Analysis, Coding, AI Engineering) — same staff scope as the tabs above
$gh_course = (is_string($_GET['gh_course'] ?? null) && isset(github_course_labels()[$_GET['gh_course']])) ? $_GET['gh_course'] : '';
$gh_link   = in_array($_GET['gh_link'] ?? '', ['yes', 'no'], true) ? $_GET['gh_link'] : '';
$gh_where  = " WHERE course IN (" . implode(',', array_fill(0, count(github_course_db_values()), '?')) . ")";
$gh_params = github_course_db_values();
$gh_types  = str_repeat('s', count($gh_params));
if ($current_role === 'staff') {
    $gh_where   .= " AND assigned_user = ?";
    $gh_params[] = $username;
    $gh_types   .= "s";
} elseif ($current_role === 'boss' && $filter_user !== '') {
    $gh_where   .= " AND assigned_user = ?";
    $gh_params[] = $filter_user;
    $gh_types   .= "s";
}
if ($search !== '') {
    $gh_where   .= " AND (profile_id LIKE ? OR name LIKE ? OR surname LIKE ? OR CONCAT(name, ' ', surname) LIKE ? OR email LIKE ? OR github LIKE ?)";
    $gh_params   = array_merge($gh_params, array_fill(0, 6, "%$search%"));
    $gh_types   .= "ssssss";
}
// Per-course counts (tab badge and the course switch), before the course / link filters
$gh_counts = array_fill_keys(array_keys(github_course_labels()), 0);
$ghc_stmt = $conn->prepare("SELECT course, COUNT(*) AS n FROM contacts" . $gh_where . " GROUP BY course");
$ghc_stmt->bind_param($gh_types, ...$gh_params);
$ghc_stmt->execute();
foreach ($ghc_stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $ghc) {
    $code = github_course_code($ghc['course']);
    if ($code !== null) $gh_counts[$code] += (int) $ghc['n'];
}
$ghc_stmt->close();
$gh_total_all = array_sum($gh_counts);

$gh_students = [];
if ($active_tab === 'github') {
    $gh_sql_where = $gh_where;
    $gh_list_params = $gh_params;
    $gh_list_types  = $gh_types;
    if ($gh_course !== '') {
        $variants = array_values(array_filter(github_course_db_values(), fn($v) => github_course_code($v) === $gh_course));
        $gh_sql_where   .= " AND course IN (" . implode(',', array_fill(0, count($variants), '?')) . ")";
        $gh_list_params  = array_merge($gh_list_params, $variants);
        $gh_list_types  .= str_repeat('s', count($variants));
    }
    if ($gh_link === 'yes') {
        $gh_sql_where .= " AND github IS NOT NULL AND TRIM(github) <> ''";
    } elseif ($gh_link === 'no') {
        $gh_sql_where .= " AND (github IS NULL OR TRIM(github) = '')";
    }
    $ghl_stmt = $conn->prepare("SELECT id, name, surname, course, assigned_user, github FROM contacts" . $gh_sql_where . " ORDER BY name ASC, surname ASC");
    $ghl_stmt->bind_param($gh_list_types, ...$gh_list_params);
    $ghl_stmt->execute();
    $gh_students = $ghl_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $ghl_stmt->close();
}

// 8. Users dropdown
$users_result = $conn->query(
    "SELECT username FROM users WHERE LOWER(role) NOT IN ('developer','boss') ORDER BY username ASC"
);

// 9. Helpers
function getCourseColorClass($course) {
    $map = [
        'BA' => 'course-ba', 'CIPD' => 'course-cipd', 'Coding' => 'course-coding',
        'CSS' => 'course-css', 'Cyber' => 'course-cyber', 'Data' => 'course-data',
        'DMI' => 'course-dmi', 'IT' => 'course-it', 'AI_Engineer' => 'course-ai',
        'NEBOSH' => 'course-nebosh', 'PFQ PM' => 'course-pfq', 'PM' => 'course-pm',
        'PM Workshop' => 'course-pm-workshop', 'PRINCE2' => 'course-prince2',
        'CYSA' => 'course-cysa', 'WSD' => 'course-wsd',
    ];
    return $map[$course] ?? 'course-default';
}
$courses  = ['BA','CIPD','Coding','CSS','Cyber','Data','DMI','IT','AI_Engineer','NEBOSH','PFQ PM','PM','PM Workshop','PRINCE2','CYSA','WSD'];
$packages = ['Placement','Amazon','WorkShop','CV'];

function filterUrl($overrides = [], $remove = []) {
    $params = $_GET;
    foreach ($remove as $k) unset($params[$k]);
    foreach ($overrides as $k => $v) $params[$k] = $v;
    return '?' . http_build_query($params);
}

$activeFilters = 0;
foreach (['assigned_user','status_filter','course_filter','placed_filter','package_filter','date_from','date_to','refund_filter','ng_completed','ng_payment_missed','ng_failed_exam'] as $f) {
    if (!empty($_GET[$f])) $activeFilters++;
}

function getGuaranteeStatus($row) {
    $start  = $row['start_date'] ?? null;
    $placed = ($row['placed_transitioned'] === 'Placed');
    if (!$start) return ['label' => 'No Start Date', 'class' => 'guarantee-unknown'];
    $startDate = new DateTime($start);
    $now       = new DateTime();
    $diff      = $startDate->diff($now);
    $months    = ($diff->y * 12) + $diff->m;
    if ($placed) return ['label' => 'Placed – No Refund', 'class' => 'guarantee-placed'];
    if ($months >= 12) return ['label' => 'Eligible for Refund', 'class' => 'guarantee-eligible'];
    $remaining = 12 - $months;
    return ['label' => $remaining . ' month' . ($remaining !== 1 ? 's' : '') . ' remaining', 'class' => 'guarantee-pending'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contacts | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/contact.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/contact.css'); ?>">
    <?php if ($active_tab === 'github'): ?><link rel="stylesheet" href="<?= crm_asset_url('css/github.css') ?>"><?php endif; ?>
    <style>
        .course-ba{background-color:#FFEBEE!important}.course-cipd{background-color:#FCE4EC!important}
        .course-coding{background-color:#F3E5F5!important}.course-css{background-color:#EDE7F6!important}
        .course-cyber{background-color:#E8EAF6!important}.course-data{background-color:#E3F2FD!important}
        .course-dmi{background-color:#E1F5FE!important}.course-it{background-color:#E0F7FA!important}
        .course-ai{background-color:#E0F2F1!important}.course-nebosh{background-color:#E8F5E9!important}
        .course-pfq{background-color:#F1F8E9!important}.course-pm{background-color:#F9FBE7!important}
        .course-pm-workshop{background-color:#FFFDE7!important}.course-prince2{background-color:#FFF8E1!important}
        .course-cysa{background-color:#FFF3E0!important}.course-wsd{background-color:#FBE9E7!important}
        .course-default{background-color:#FFFFFF!important}
        .contacts-tabs-row{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:18px;flex-wrap:wrap;width:100%}
        .filter-top-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px;width:100%}
        .search-group{position:relative;flex:1 1 220px;min-width:180px;max-width:100%}
        .search-icon{position:absolute;left:14px;top:50%;transform:translateY(-50%);color:#999;font-size:.95rem;pointer-events:none}
        .search-input{width:100%;padding-left:40px!important}
        .course-select{flex:0 1 150px;min-width:130px}
        .search-btn{padding:10px 18px;white-space:nowrap;flex-shrink:0}
        .export-btn{display:inline-flex;align-items:center;gap:6px;padding:9px 16px;border-radius:12px;background:rgba(0,0,0,.04);border:1px solid rgba(0,0,0,.08);color:#333;font-size:.85rem;font-weight:600;text-decoration:none;transition:all .2s;white-space:nowrap;flex-shrink:0}
        .export-btn:hover{background:rgba(0,0,0,.07)}
        .filter-panel{background:rgba(255,255,255,.65);backdrop-filter:blur(12px);border:1px solid rgba(0,0,0,.06);border-radius:16px;padding:0;margin-bottom:16px;display:none;overflow:hidden;width:100%}
        .filter-panel.open{display:block}
        .filter-panel-header{display:flex;align-items:center;justify-content:space-between;padding:14px 20px;border-bottom:1px solid rgba(0,0,0,.06);font-size:.85rem;font-weight:700;color:#444;flex-wrap:wrap;gap:8px}
        .filter-panel-header i{margin-right:6px;color:var(--color-vibrant-teal,#00b2a9)}
        .clear-filters-link{font-size:.8rem;font-weight:600;color:#888;text-decoration:none;display:flex;align-items:center;gap:4px}
        .clear-filters-link:hover{color:#e74c3c}
        .filter-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:14px;padding:18px 20px}
        .filter-group label{display:block;font-size:.72rem;font-weight:700;color:#666;margin-bottom:5px;text-transform:uppercase;letter-spacing:.04em}
        .filter-group select,.filter-group input[type=date]{width:100%;padding:8px 12px;border-radius:10px;border:1px solid rgba(0,0,0,.12);background:#fff;font-family:inherit;font-size:.85rem;color:#333;cursor:pointer}
        .filter-actions{padding:0 20px 18px;display:flex;gap:10px;flex-wrap:wrap}
        .apply-btn{padding:9px 22px}
        .filter-toggle-btn{display:inline-flex;align-items:center;gap:7px;padding:9px 16px;border-radius:12px;border:1px solid rgba(0,0,0,.1);background:rgba(255,255,255,.8);font-family:inherit;font-size:.85rem;font-weight:600;color:#444;cursor:pointer;transition:all .15s;white-space:nowrap;flex-shrink:0}
        .filter-toggle-btn:hover{background:#fff;border-color:rgba(0,178,169,.3)}
        .filter-badge{display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 5px;border-radius:50%;background:#e74c3c;color:#fff;font-size:.68rem;font-weight:700}
        .result-count{display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:20px;background:rgba(0,0,0,.05);font-size:.82rem;font-weight:600;color:#555;white-space:nowrap;flex-shrink:0}
        .chips-row{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;width:100%}
        .active-chip{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:20px;background:rgba(0,178,169,.12);color:#007a73;font-size:.78rem;font-weight:600;text-decoration:none;transition:all .15s;max-width:100%}
        .active-chip:hover{background:rgba(0,178,169,.2)}
        .active-chip i{font-size:.75rem}
        .guarantee-eligible{background:#fef3c7;color:#92400e;padding:3px 10px;border-radius:20px;font-size:.75rem;font-weight:700;white-space:nowrap}
        .guarantee-pending{background:#e0f2fe;color:#0369a1;padding:3px 10px;border-radius:20px;font-size:.75rem;font-weight:700;white-space:nowrap}
        .guarantee-placed{background:#d1fae5;color:#065f46;padding:3px 10px;border-radius:20px;font-size:.75rem;font-weight:700;white-space:nowrap}
        .ng-heading h4{margin:6px 0 2px;font-size:.9rem;font-weight:700;display:flex;align-items:center;gap:6px}
        .ng-heading p{margin:0;font-size:.78rem;color:#777}
        .ng-duration p{margin:4px 0 0;font-weight:600;color:#0369a1}
        [data-ng][hidden]{display:none !important}
        .ng-flag-yes{background:#fee2e2;color:#991b1b;padding:3px 10px;border-radius:20px;font-size:.75rem;font-weight:700;white-space:nowrap}
        .ng-date{white-space:nowrap}
        .ng-reason{max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .guarantee-unknown{background:#f3f4f6;color:#4b5563;padding:3px 10px;border-radius:20px;font-size:.75rem;font-weight:700;white-space:nowrap}
        .refund-select{padding:5px 10px;border-radius:8px;border:1px solid rgba(0,0,0,.12);font-size:.82rem;font-family:inherit;background:#fff;cursor:pointer;max-width:100%}
        .placed-badge{display:inline-block;padding:2px 8px;border-radius:20px;background:#d4edda;color:#1a7f5a;font-size:.72rem;font-weight:700;margin-left:6px;white-space:nowrap}
    
        /* Mobile menu */
        .menu-toggle {
            display: none; align-items: center; justify-content: center;
            width: 42px; height: 42px; border: none; border-radius: 12px;
            background: rgba(0,178,169,0.1); color: #00B2A9; font-size: 1.4rem;
            cursor: pointer; flex-shrink: 0;
        }
        .sidebar-overlay {
            display: none; position: fixed; inset: 0; background: rgba(27,29,33,0.45);
            z-index: 1090; opacity: 0; transition: opacity 0.25s ease;
        }
        .sidebar-overlay.show { display: block; opacity: 1; }
        body.menu-open { overflow: hidden; }
        @media (max-width: 1200px) {
            .menu-toggle { display: inline-flex; }
            .sidebar {
                display: flex !important; flex-direction: column;
                position: fixed; top: var(--top-nav-height, 72px); left: 0;
                width: min(280px, 85vw); height: calc(100vh - var(--top-nav-height, 72px));
                z-index: 1100; transform: translateX(-105%);
                transition: transform 0.28s cubic-bezier(0.4,0,0.2,1);
                box-shadow: 0 20px 50px rgba(27,29,33,0.12);
                background: rgba(255,255,255,0.97); overflow-y: auto;
            }
            .sidebar.open { transform: translateX(0); }
            .welcome-text { display: none; }
        }
        @media (max-width: 600px) {
            .stat-grid, .dashboard-row, .dash-grid { grid-template-columns: 1fr !important; }
        }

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
            <span class="welcome-text">Welcome back, <strong><?php echo htmlspecialchars($username); ?></strong></span>
            <?= crm_notification_bell() ?>
            <div class="profile-menu-container">
                <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile" class="nav-profile-pic" onclick="toggleProfileMenu()">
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
    <div class="main-content">
        <div class="contacts-tabs-row">
            <div class="contacts-tabs">
                <a href="<?= filterUrl(['tab' => 'contacts'], []) ?>" class="contacts-tab <?= $active_tab === 'contacts' ? 'active' : '' ?>">
                    <i class="bi bi-people"></i> All Contacts
                </a>
                <a href="<?= filterUrl(['tab' => 'guarantee'], []) ?>" class="contacts-tab <?= $active_tab === 'guarantee' ? 'active' : '' ?>">
                    <i class="bi bi-shield-check"></i> Guarantee Students
                    <?php if ($g_total > 0): ?><span class="tab-count"><?= $g_total ?></span><?php endif; ?>
                </a>
                <a href="<?= filterUrl(['tab' => 'no_guarantee'], []) ?>" class="contacts-tab <?= $active_tab === 'no_guarantee' ? 'active' : '' ?>">
                    <i class="bi bi-shield-x"></i> No-Guarantee Students
                    <?php if ($ng_total > 0): ?><span class="tab-count"><?= $ng_total ?></span><?php endif; ?>
                </a>
                <a href="<?= filterUrl(['tab' => 'github'], []) ?>" class="contacts-tab <?= $active_tab === 'github' ? 'active' : '' ?>">
                    <i class="bi bi-github"></i> GitHub Students
                    <?php if ($gh_total_all > 0): ?><span class="tab-count"><?= $gh_total_all ?></span><?php endif; ?>
                </a>
            </div>
            <?php if ($current_role === 'boss'): ?>
                <button class="cta-button" id="openModalBtn">+ New Contact</button>
            <?php endif; ?>
        </div>

        <section class="glass-card">
            <?php if ($active_tab === 'contacts'): ?>
            <!-- ===================== ALL CONTACTS ===================== -->
            <form method="GET" action="contacts.php" id="filterForm">
                <input type="hidden" name="tab" value="contacts">
                <div class="filter-top-row">
                    <div class="search-group">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" name="search" class="glass-input search-input"
                               placeholder="Search by ID, Name, Email, Phone…"
                               value="<?= htmlspecialchars($search) ?>">
                    </div>
                    <select name="course_filter" class="glass-input course-select">
                        <option value="">All Courses</option>
                        <?php foreach ($courses as $c): ?>
                            <option value="<?= htmlspecialchars($c, ENT_QUOTES) ?>" <?= ($course_filter === $c) ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="cta-button search-btn">Search</button>
                    <?php if (in_array($current_role, ['boss', 'staff'], true)): ?>
                    <button type="button" class="filter-toggle-btn" onclick="toggleFilters()">
                        Filters
                        <?php if ($activeFilters > 0): ?><span class="filter-badge"><?= $activeFilters ?></span><?php endif; ?>
                    </button>
                    <?php endif; ?>
                    <?php if ($canExport): ?>
                    <a href="ExportContacts.php?<?= http_build_query(array_filter([
                        'search' => $search, 'assigned_user' => $filter_user, 'status_filter' => $status_filter,
                        'course_filter' => $course_filter, 'placed_filter' => $placed_filter,
                        'package_filter' => $package_filter, 'date_from' => $date_from, 'date_to' => $date_to
                    ])) ?>" class="export-btn">
                        <i class="bi bi-file-earmark-excel"></i> Export
                    </a>
                    <?php endif; ?>
                    <div class="result-count"><i class="bi bi-people"></i> <?= $total_count ?> contact<?= $total_count !== 1 ? 's' : '' ?></div>
                </div>

                <?php if (in_array($current_role, ['boss', 'staff'], true)): ?>
                <div class="filter-panel <?= $activeFilters > 0 ? 'open' : '' ?>" id="filterPanel">
                    <div class="filter-panel-header">
                        <span><i class="bi bi-funnel"></i> Advanced Filters</span>
                        <a href="contacts.php?tab=contacts" class="clear-filters-link">Clear all</a>
                    </div>
                    <div class="filter-grid">
                        <?php if ($current_role === 'boss'): ?>
                        <div class="filter-group">
                            <label>Assigned User</label>
                            <select name="assigned_user">
                                <option value="">All Users</option>
                                <?php $users_result->data_seek(0); while ($u = $users_result->fetch_assoc()): ?>
                                <option value="<?= htmlspecialchars($u['username']) ?>" <?= ($filter_user === $u['username']) ? 'selected' : '' ?>><?= htmlspecialchars($u['username']) ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                        <div class="filter-group">
                            <label>Status</label>
                            <select name="status_filter">
                                <option value="">All Statuses</option>
                                <option value="active" <?= $status_filter === 'active' ? 'selected' : '' ?>>Active</option>
                                <option value="inactive" <?= $status_filter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                                <option value="opted_out" <?= $status_filter === 'opted_out' ? 'selected' : '' ?>>Opted Out</option>
                                <option value="defaulter" <?= $status_filter === 'defaulter' ? 'selected' : '' ?>>Defaulter</option>
                                <option value="no_contact" <?= $status_filter === 'no_contact' ? 'selected' : '' ?>>No Contact</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label>Placement</label>
                            <select name="placed_filter">
                                <option value="">All</option>
                                <option value="placed" <?= $placed_filter === 'placed' ? 'selected' : '' ?>>Placed</option>
                                <option value="placed_no_date" <?= $placed_filter === 'placed_no_date' ? 'selected' : '' ?>>Placed – no date</option>
                                <option value="not_placed" <?= $placed_filter === 'not_placed' ? 'selected' : '' ?>>Not Placed</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label>Package</label>
                            <select name="package_filter">
                                <option value="">All Packages</option>
                                <?php foreach ($packages as $p): ?>
                                <option value="<?= htmlspecialchars($p, ENT_QUOTES) ?>" <?= ($package_filter === $p) ? 'selected' : '' ?>><?= htmlspecialchars($p) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label>Start Date From</label>
                            <input type="date" name="date_from" value="<?= htmlspecialchars($date_from) ?>">
                        </div>
                        <div class="filter-group">
                            <label>Start Date To</label>
                            <input type="date" name="date_to" value="<?= htmlspecialchars($date_to) ?>">
                        </div>
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="cta-button apply-btn">Apply Filters</button>
                    </div>
                </div>

                <?php
                $chipMap = [
                    'assigned_user' => ['label' => 'User', 'value' => $filter_user],
                    'status_filter' => ['label' => 'Status', 'value' => $status_filter],
                    'placed_filter' => ['label' => 'Placed', 'value' => $placed_filter],
                    'package_filter'=> ['label' => 'Package', 'value' => $package_filter],
                    'course_filter' => ['label' => 'Course', 'value' => $course_filter],
                    'date_from'     => ['label' => 'From', 'value' => $date_from],
                    'date_to'       => ['label' => 'To', 'value' => $date_to],
                ];
                $hasChips = array_filter($chipMap, fn($c) => $c['value'] !== '');
                if (!empty($hasChips)): ?>
                <div class="chips-row">
                    <?php foreach ($hasChips as $key => $chip): ?>
                        <a href="<?= filterUrl([], [$key]) ?>" class="active-chip" title="Remove filter">
                            <?= htmlspecialchars($chip['label']) ?>: <strong><?= htmlspecialchars($chip['value']) ?></strong>
                            <i class="bi bi-x"></i>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php endif; ?>
            </form>

            <div class="table-container">
                <table class="contacts-table">
                    <thead>
                        <tr>
                            <th>Profile ID</th><th>Name</th><th>Start Date</th><th>Course</th>
                            <th>Package</th><th>Company</th><th>Assigned User</th><th>Status</th>
                            <?php if ($current_role === 'boss'): ?><th>Actions</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($result && $result->num_rows > 0):
                        $result->data_seek(0);
                        while ($row = $result->fetch_assoc()):
                            $rowClass = getCourseColorClass($row['course']);
                            $isPlaced = ($row['placed_transitioned'] === 'Placed');
                    ?>
                        <tr class="<?= $rowClass ?>" onclick="window.location='contact_preview.php?id=<?= (int)$row['id'] ?>'" style="cursor:pointer;">
                            <td><?= htmlspecialchars($row['profile_id'] ?? '') ?></td>
                            <td>
                                <?= htmlspecialchars($row['name'] . ' ' . $row['surname']) ?>
                                <?php if ($isPlaced): ?><span class="placed-badge">Placed</span><?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($row['start_date'] ?? '') ?></td>
                            <td><?= htmlspecialchars($row['course'] ?? '') ?></td>
                            <td><?= htmlspecialchars($row['package'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($row['company'] ?? '') ?></td>
                            <td><?= htmlspecialchars($row['assigned_user'] ?? '') ?></td>
                            <td>
                                <?php
                                $badges = [];
                                if (!empty($row['active']) && $row['active'] == 1)       $badges[] = ['Active','#d4edda','#1a7f5a'];
                                if (!empty($row['opted_out']) && $row['opted_out'] == 1) $badges[] = ['Opted Out','#fff3cd','#856404'];
                                if (!empty($row['defaulter']) && $row['defaulter'] == 1) $badges[] = ['Defaulter','#f8d7da','#721c24'];
                                if (!empty($row['NoContact']) && $row['NoContact'] == 1) $badges[] = ['No Contact','#e2e3e5','#383d41'];
                                if (empty($badges)) $badges[] = ['Inactive','#e2e3e5','#383d41'];
                                foreach ($badges as [$label, $bg, $color]):
                                ?>
                                <span style="display:inline-block;padding:2px 8px;border-radius:20px;background:<?= $bg ?>;color:<?= $color ?>;font-size:.72rem;font-weight:700;margin:1px;"><?= $label ?></span>
                                <?php endforeach; ?>
                            </td>
                            <?php if ($current_role === 'boss'): ?>
                            <td><a href="editContact.php?id=<?= (int)$row['id'] ?>" class="edit-btn" onclick="event.stopPropagation()">Edit</a></td>
                            <?php endif; ?>
                        </tr>
                    <?php endwhile; else: ?>
                        <tr><td colspan="9" style="text-align:center;padding:20px;">No contacts found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php elseif ($active_tab === 'github'): ?>
            <!-- ===================== GITHUB STUDENTS ===================== -->
            <div class="gh-scope">
            <form method="GET" action="contacts.php" id="githubFilterForm">
                <input type="hidden" name="tab" value="github">
                <?php if ($gh_course !== ''): ?><input type="hidden" name="gh_course" value="<?= htmlspecialchars($gh_course) ?>"><?php endif; ?>
                <div class="filter-top-row">
                    <div class="search-group">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" name="search" class="glass-input search-input" aria-label="Search students"
                               placeholder="Search by name, email or GitHub…"
                               value="<?= htmlspecialchars($search) ?>">
                    </div>
                    <select name="gh_link" class="glass-input course-select" aria-label="GitHub link" onchange="this.form.submit()">
                        <option value="">Any GitHub link</option>
                        <option value="yes" <?= $gh_link === 'yes' ? 'selected' : '' ?>>Has GitHub</option>
                        <option value="no" <?= $gh_link === 'no' ? 'selected' : '' ?>>No GitHub link</option>
                    </select>
                    <?php if ($current_role === 'boss'): ?>
                    <select name="assigned_user" class="glass-input course-select" aria-label="Advisor" onchange="this.form.submit()">
                        <option value="">All advisors</option>
                        <?php $users_result->data_seek(0); while ($u = $users_result->fetch_assoc()): ?>
                        <option value="<?= htmlspecialchars($u['username']) ?>" <?= ($filter_user === $u['username']) ? 'selected' : '' ?>><?= htmlspecialchars($u['username']) ?></option>
                        <?php endwhile; ?>
                    </select>
                    <?php endif; ?>
                    <button type="submit" class="cta-button search-btn">Search</button>
                    <div class="result-count"><?= count($gh_students) ?> student<?= count($gh_students) !== 1 ? 's' : '' ?></div>
                </div>
            </form>

            <div class="gh-filters">
                <nav class="gh-segment" aria-label="Course">
                    <a href="<?= htmlspecialchars(filterUrl(['tab' => 'github'], ['gh_course'])) ?>" aria-current="<?= $gh_course === '' ? 'true' : 'false' ?>">All <span class="gh-segment__n"><?= $gh_total_all ?></span></a>
                    <?php foreach (github_course_labels() as $code => $label): ?>
                    <a href="<?= htmlspecialchars(filterUrl(['tab' => 'github', 'gh_course' => $code])) ?>" aria-current="<?= $gh_course === $code ? 'true' : 'false' ?>"><?= htmlspecialchars($label) ?> <span class="gh-segment__n"><?= $gh_counts[$code] ?></span></a>
                    <?php endforeach; ?>
                </nav>
                <?php if ($search !== '' || $gh_link !== '' || $filter_user !== '' || $gh_course !== ''): ?>
                <a href="contacts.php?tab=github" class="clear-filters-link">Clear filters</a>
                <?php endif; ?>
            </div>

            <?php if (!$gh_students): ?>
                <p class="gh-empty-list">No Data Analysis, Coding or AI Engineering students match these filters.</p>
            <?php else: ?>
            <div class="gh-cards" data-gh-cards>
                <?php foreach ($gh_students as $st):
                    $stId     = (int) $st['id'];
                    $stName   = trim(($st['name'] ?? '') . ' ' . ($st['surname'] ?? ''));
                    $stLink   = trim((string) ($st['github'] ?? ''));
                    $stUser   = github_username_from_url($stLink);
                    $stCode   = github_course_code($st['course']);
                    $stClass  = ['Data' => 'data', 'Coding' => 'coding', 'AI_Engineer' => 'ai'][$stCode] ?? 'data';
                    $stInit   = strtoupper(mb_substr((string) ($st['name'] ?? ''), 0, 1) . mb_substr((string) ($st['surname'] ?? ''), 0, 1)) ?: '?';
                ?>
                <article class="gh-card<?= $stUser !== null ? ' is-loading' : '' ?>" data-gh-card data-contact-id="<?= $stId ?>"<?= $stUser !== null ? ' data-gh-user="' . htmlspecialchars($stUser) . '"' : '' ?>>
                    <div class="gh-card__head">
                        <span class="gh-avatar" data-gh-avatar aria-hidden="true"><?= htmlspecialchars($stInit) ?></span>
                        <div class="gh-card__who">
                            <a class="gh-card__name" href="contact_preview.php?id=<?= $stId ?>"><?= htmlspecialchars($stName !== '' ? $stName : 'Contact #' . $stId) ?></a>
                            <div class="gh-card__meta">
                                <span class="gh-course gh-course--<?= $stClass ?>"><?= htmlspecialchars(github_course_label($st['course'])) ?></span>
                                <span><?= htmlspecialchars((string) ($st['assigned_user'] ?? '')) ?></span>
                            </div>
                        </div>
                    </div>
                    <?php if ($stUser !== null): ?>
                        <a class="gh-card__user" href="https://github.com/<?= htmlspecialchars(rawurlencode($stUser)) ?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-github" aria-hidden="true"></i> <?= htmlspecialchars($stUser) ?><span class="gh-sr"> on GitHub (opens in a new tab)</span></a>
                        <div class="gh-card__body" data-gh-body aria-live="polite"></div>
                    <?php elseif ($stLink === ''): ?>
                        <div class="gh-card__empty"><strong>No GitHub link</strong><a href="contact_preview.php?id=<?= $stId ?>&amp;add=github">Add one</a></div>
                    <?php else: ?>
                        <div class="gh-card__empty"><strong>GitHub link isn’t a profile address</strong><a href="contact_preview.php?id=<?= $stId ?>&amp;add=github">Fix the link</a></div>
                    <?php endif; ?>
                </article>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            </div>

            <?php elseif ($active_tab !== 'no_guarantee'): ?>
            <!-- ===================== GUARANTEE STUDENTS ===================== -->
            <form method="GET" action="contacts.php" id="guaranteeFilterForm">
                <input type="hidden" name="tab" value="guarantee">

                <div class="filter-top-row">
                    <div class="search-group">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" name="search" class="glass-input search-input"
                               placeholder="Search guarantee students…"
                               value="<?= htmlspecialchars($search) ?>">
                    </div>

                    <select name="course_filter" class="glass-input course-select">
                        <option value="">All Courses</option>
                        <?php foreach ($courses as $c): ?>
                            <option value="<?= htmlspecialchars($c, ENT_QUOTES) ?>" <?= ($course_filter === $c) ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <button type="submit" class="cta-button search-btn">Search</button>

                    <?php if (in_array($current_role, ['boss', 'staff'], true)): ?>
                    <button type="button" class="filter-toggle-btn" onclick="toggleGuaranteeFilters()">
                        Filters
                        <?php if ($activeFilters > 0): ?><span class="filter-badge"><?= $activeFilters ?></span><?php endif; ?>
                    </button>
                    <?php endif; ?>

                    <?php if ($canExport): ?>
                    <a href="ExportContacts.php?tab=guarantee&<?= http_build_query(array_filter([
                        'search' => $search, 'assigned_user' => $filter_user, 'course_filter' => $course_filter,
                        'placed_filter' => $placed_filter, 'package_filter' => $package_filter,
                        'date_from' => $date_from, 'date_to' => $date_to, 'refund_filter' => $refund_filter
                    ])) ?>" class="export-btn">
                        <i class="bi bi-file-earmark-excel"></i> Export
                    </a>
                    <?php endif; ?>

                    <div class="result-count"><i class="bi bi-shield-check"></i> <?= $g_total ?> guarantee student<?= $g_total !== 1 ? 's' : '' ?></div>
                </div>

                <?php if (in_array($current_role, ['boss', 'staff'], true)): ?>
                <div class="filter-panel <?= $activeFilters > 0 ? 'open' : '' ?>" id="guaranteeFilterPanel">
                    <div class="filter-panel-header">
                        <span><i class="bi bi-funnel"></i> Advanced Filters</span>
                        <a href="contacts.php?tab=guarantee" class="clear-filters-link">Clear all</a>
                    </div>
                    <div class="filter-grid">
                        <?php if ($current_role === 'boss'): ?>
                        <div class="filter-group">
                            <label>Assigned User</label>
                            <select name="assigned_user">
                                <option value="">All Users</option>
                                <?php $users_result->data_seek(0); while ($u = $users_result->fetch_assoc()): ?>
                                <option value="<?= htmlspecialchars($u['username']) ?>" <?= ($filter_user === $u['username']) ? 'selected' : '' ?>><?= htmlspecialchars($u['username']) ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <?php endif; ?>

                        <div class="filter-group">
                            <label>Placement</label>
                            <select name="placed_filter">
                                <option value="">All</option>
                                <option value="placed" <?= $placed_filter === 'placed' ? 'selected' : '' ?>>Placed</option>
                                <option value="placed_no_date" <?= $placed_filter === 'placed_no_date' ? 'selected' : '' ?>>Placed – no date</option>
                                <option value="not_placed" <?= $placed_filter === 'not_placed' ? 'selected' : '' ?>>Not Placed</option>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>Package</label>
                            <select name="package_filter">
                                <option value="">All Packages</option>
                                <?php foreach ($packages as $p): ?>
                                <option value="<?= htmlspecialchars($p, ENT_QUOTES) ?>" <?= ($package_filter === $p) ? 'selected' : '' ?>><?= htmlspecialchars($p) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>Refund Status</label>
                            <select name="refund_filter">
                                <option value="">All Refund Status</option>
                                <option value="yes" <?= $refund_filter === 'yes' ? 'selected' : '' ?>>Refunded</option>
                                <option value="no"  <?= $refund_filter === 'no'  ? 'selected' : '' ?>>Not Refunded</option>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>Start Date From</label>
                            <input type="date" name="date_from" value="<?= htmlspecialchars($date_from) ?>">
                        </div>

                        <div class="filter-group">
                            <label>Start Date To</label>
                            <input type="date" name="date_to" value="<?= htmlspecialchars($date_to) ?>">
                        </div>
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="cta-button apply-btn">Apply Filters</button>
                    </div>
                </div>

                <?php
                // Active filter chips for Guarantee tab
                $gChipMap = [
                    'assigned_user'  => ['label' => 'User',    'value' => $filter_user],
                    'placed_filter'  => ['label' => 'Placed',  'value' => $placed_filter],
                    'package_filter' => ['label' => 'Package', 'value' => $package_filter],
                    'course_filter'  => ['label' => 'Course',  'value' => $course_filter],
                    'refund_filter'  => ['label' => 'Refund',  'value' => $refund_filter],
                    'date_from'      => ['label' => 'From',    'value' => $date_from],
                    'date_to'        => ['label' => 'To',      'value' => $date_to],
                ];
                $gHasChips = array_filter($gChipMap, fn($c) => $c['value'] !== '');
                if (!empty($gHasChips)): ?>
                <div class="chips-row">
                    <?php foreach ($gHasChips as $key => $chip): ?>
                        <a href="<?= filterUrl(['tab' => 'guarantee'], [$key]) ?>" class="active-chip" title="Remove filter">
                            <?= htmlspecialchars($chip['label']) ?>: <strong><?= htmlspecialchars($chip['value']) ?></strong>
                            <i class="bi bi-x"></i>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php endif; ?>
            </form>

            <div class="table-container">
                <table class="contacts-table">
                    <thead>
                        <tr>
                            <th>Profile ID</th><th>Name</th><th>Start Date</th><th>Course</th>
                            <th>Package</th><th>Assigned User</th><th>Placement</th>
                            <th>Guarantee Status</th><th>Refund Given</th>
                            <?php if ($current_role === 'boss'): ?><th>Actions</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($g_result && $g_result->num_rows > 0):
                        $g_result->data_seek(0);
                        while ($row = $g_result->fetch_assoc()):
                            $rowClass    = getCourseColorClass($row['course']);
                            $isPlaced    = ($row['placed_transitioned'] === 'Placed');
                            $status      = getGuaranteeStatus($row);
                            $refundGiven = (int)($row['refund_given'] ?? 0);
                    ?>
                        <tr class="<?= $rowClass ?>" onclick="window.location='contact_preview.php?id=<?= (int)$row['id'] ?>'" style="cursor:pointer;">
                            <td><?= htmlspecialchars($row['profile_id'] ?? '') ?></td>
                            <td>
                                <?= htmlspecialchars($row['name'] . ' ' . $row['surname']) ?>
                                <?php if ($isPlaced): ?><span class="placed-badge">Placed</span><?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($row['start_date'] ?? '') ?></td>
                            <td><?= htmlspecialchars($row['course'] ?? '') ?></td>
                            <td><?= htmlspecialchars($row['package'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($row['assigned_user'] ?? '') ?></td>
                            <td><?= $isPlaced ? '<span class="placed-badge">Placed</span>' : '<span style="color:#888;">Not Placed</span>' ?></td>
                            <td><span class="<?= $status['class'] ?>"><?= htmlspecialchars($status['label']) ?></span></td>
                            <td onclick="event.stopPropagation()">
                                <?php if ($current_role === 'boss'): ?>
                                <select class="refund-select" data-id="<?= (int)$row['id'] ?>" onchange="updateRefund(this)">
                                    <option value="0" <?= $refundGiven === 0 ? 'selected' : '' ?>>No</option>
                                    <option value="1" <?= $refundGiven === 1 ? 'selected' : '' ?>>Yes</option>
                                </select>
                                <?php else: ?>
                                    <?= $refundGiven === 1 ? '<span class="guarantee-placed">Yes</span>' : '<span class="guarantee-unknown">No</span>' ?>
                                <?php endif; ?>
                            </td>
                            <?php if ($current_role === 'boss'): ?>
                            <td><a href="editContact.php?id=<?= (int)$row['id'] ?>" class="edit-btn" onclick="event.stopPropagation()">Edit</a></td>
                            <?php endif; ?>
                        </tr>
                    <?php endwhile; else: ?>
                        <tr><td colspan="10" style="text-align:center;padding:20px;">No guarantee students found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php elseif ($active_tab === 'no_guarantee'): ?>
            <!-- ===================== NO-GUARANTEE STUDENTS ===================== -->
            <form method="GET" action="contacts.php" id="noGuaranteeFilterForm">
                <input type="hidden" name="tab" value="no_guarantee">

                <div class="filter-top-row">
                    <div class="search-group">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" name="search" class="glass-input search-input"
                               placeholder="Search no-guarantee students…"
                               value="<?= htmlspecialchars($search) ?>">
                    </div>

                    <select name="course_filter" class="glass-input course-select">
                        <option value="">All Courses</option>
                        <?php foreach ($courses as $c): ?>
                            <option value="<?= htmlspecialchars($c, ENT_QUOTES) ?>" <?= ($course_filter === $c) ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <button type="submit" class="cta-button search-btn">Search</button>

                    <button type="button" class="filter-toggle-btn" onclick="document.getElementById('noGuaranteeFilterPanel')?.classList.toggle('open')">
                        Filters
                        <?php if ($activeFilters > 0): ?><span class="filter-badge"><?= $activeFilters ?></span><?php endif; ?>
                    </button>

                    <?php if ($canExport): ?>
                    <a href="ExportContacts.php?tab=no_guarantee&<?= http_build_query(array_filter([
                        'search' => $search, 'assigned_user' => $filter_user, 'course_filter' => $course_filter,
                        'placed_filter' => $placed_filter, 'package_filter' => $package_filter,
                        'date_from' => $date_from, 'date_to' => $date_to, 'ng_completed' => $ng_completed,
                        'ng_payment_missed' => $ng_payment_missed, 'ng_failed_exam' => $ng_failed_exam
                    ])) ?>" class="export-btn">
                        <i class="bi bi-file-earmark-excel"></i> Export
                    </a>
                    <?php endif; ?>

                    <div class="result-count"><i class="bi bi-shield-x"></i> <?= $ng_total ?> no-guarantee student<?= $ng_total !== 1 ? 's' : '' ?></div>
                </div>

                <div class="filter-panel <?= $activeFilters > 0 ? 'open' : '' ?>" id="noGuaranteeFilterPanel">
                    <div class="filter-panel-header">
                        <span><i class="bi bi-funnel"></i> Advanced Filters</span>
                        <a href="contacts.php?tab=no_guarantee" class="clear-filters-link">Clear all</a>
                    </div>
                    <div class="filter-grid">
                        <?php if ($current_role === 'boss'): ?>
                        <div class="filter-group">
                            <label>Assigned User</label>
                            <select name="assigned_user">
                                <option value="">All Users</option>
                                <?php $users_result->data_seek(0); while ($u = $users_result->fetch_assoc()): ?>
                                <option value="<?= htmlspecialchars($u['username']) ?>" <?= ($filter_user === $u['username']) ? 'selected' : '' ?>><?= htmlspecialchars($u['username']) ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <?php endif; ?>

                        <div class="filter-group">
                            <label>Course Completed</label>
                            <select name="ng_completed">
                                <option value="">All</option>
                                <option value="yes" <?= $ng_completed === 'yes' ? 'selected' : '' ?>>Exam passed</option>
                                <option value="no"  <?= $ng_completed === 'no'  ? 'selected' : '' ?>>Not completed yet</option>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>Payment Missed</label>
                            <select name="ng_payment_missed">
                                <option value="">All</option>
                                <option value="yes" <?= $ng_payment_missed === 'yes' ? 'selected' : '' ?>>Yes</option>
                                <option value="no"  <?= $ng_payment_missed === 'no'  ? 'selected' : '' ?>>No</option>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>Failed Exam</label>
                            <select name="ng_failed_exam">
                                <option value="">All</option>
                                <option value="yes" <?= $ng_failed_exam === 'yes' ? 'selected' : '' ?>>Yes</option>
                                <option value="no"  <?= $ng_failed_exam === 'no'  ? 'selected' : '' ?>>No</option>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>Placement</label>
                            <select name="placed_filter">
                                <option value="">All</option>
                                <option value="placed" <?= $placed_filter === 'placed' ? 'selected' : '' ?>>Placed</option>
                                <option value="placed_no_date" <?= $placed_filter === 'placed_no_date' ? 'selected' : '' ?>>Placed – no date</option>
                                <option value="not_placed" <?= $placed_filter === 'not_placed' ? 'selected' : '' ?>>Not Placed</option>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>Package</label>
                            <select name="package_filter">
                                <option value="">All Packages</option>
                                <?php foreach ($packages as $p): ?>
                                <option value="<?= htmlspecialchars($p, ENT_QUOTES) ?>" <?= ($package_filter === $p) ? 'selected' : '' ?>><?= htmlspecialchars($p) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>Enrolled From</label>
                            <input type="date" name="date_from" value="<?= htmlspecialchars($date_from) ?>">
                        </div>

                        <div class="filter-group">
                            <label>Enrolled To</label>
                            <input type="date" name="date_to" value="<?= htmlspecialchars($date_to) ?>">
                        </div>
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="cta-button apply-btn">Apply Filters</button>
                    </div>
                </div>

                <?php
                $ngLabels = ['yes' => 'Yes', 'no' => 'No'];
                $ngChipMap = [
                    'assigned_user'     => ['label' => 'User',             'value' => $filter_user],
                    'course_filter'     => ['label' => 'Course',           'value' => $course_filter],
                    'ng_completed'      => ['label' => 'Completed',        'value' => $ngLabels[$ng_completed] ?? ''],
                    'ng_payment_missed' => ['label' => 'Payment missed',   'value' => $ngLabels[$ng_payment_missed] ?? ''],
                    'ng_failed_exam'    => ['label' => 'Failed exam',      'value' => $ngLabels[$ng_failed_exam] ?? ''],
                    'placed_filter'     => ['label' => 'Placed',           'value' => $placed_filter],
                    'package_filter'    => ['label' => 'Package',          'value' => $package_filter],
                    'date_from'         => ['label' => 'Enrolled from',    'value' => $date_from],
                    'date_to'           => ['label' => 'Enrolled to',      'value' => $date_to],
                ];
                $ngHasChips = array_filter($ngChipMap, fn($c) => $c['value'] !== '');
                if (!empty($ngHasChips)): ?>
                <div class="chips-row">
                    <?php foreach ($ngHasChips as $key => $chip): ?>
                        <a href="<?= filterUrl(['tab' => 'no_guarantee'], [$key]) ?>" class="active-chip" title="Remove filter">
                            <?= htmlspecialchars($chip['label']) ?>: <strong><?= htmlspecialchars($chip['value']) ?></strong>
                            <i class="bi bi-x"></i>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </form>

            <div class="table-container">
                <table class="contacts-table">
                    <thead>
                        <tr>
                            <th>Profile ID</th><th>Name</th><th>Enrolled</th><th>Course</th>
                            <th>Assigned User</th><th>Exam Passed</th><th>Time Taken</th>
                            <th>Payment Missed</th><th>Failed Exam</th><th>Other Reason</th>
                            <?php if ($current_role === 'boss'): ?><th>Actions</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($ng_result && $ng_result->num_rows > 0):
                        $ng_result->data_seek(0);
                        while ($row = $ng_result->fetch_assoc()):
                            $rowClass   = getCourseColorClass($row['course']);
                            $isPlaced   = ($row['placed_transitioned'] === 'Placed');
                            $examPassed = ng_row_value($row, NG_COL_EXAM_PASSED);
                            $examPassed = ($examPassed === null || $examPassed === '' || str_starts_with((string) $examPassed, '0000')) ? null : substr((string) $examPassed, 0, 10);
                            $duration   = ng_course_duration($row['enrolled_date'] ?? null, $examPassed);
                            $payMissed  = ng_row_value($row, NG_COL_PAY_MISSED);
                            $failedExam = ng_row_value($row, NG_COL_FAILED_EXAM);
                            $reason     = trim((string) (ng_row_value($row, NG_COL_OTHER_REASON) ?? ''));
                            $yesNo = static fn ($v): string => ($v !== null && $v !== '' && (int) $v === 1)
                                ? '<span class="ng-flag-yes">Yes</span>'
                                : (($v === null || $v === '') ? '<span style="color:#888;">—</span>' : 'No');
                    ?>
                        <tr class="<?= $rowClass ?>" onclick="window.location='contact_preview.php?id=<?= (int)$row['id'] ?>'" style="cursor:pointer;">
                            <td><?= htmlspecialchars((string) $row['profile_id']) ?></td>
                            <td>
                                <?= htmlspecialchars($row['name'] . ' ' . $row['surname']) ?>
                                <?php if ($isPlaced): ?><span class="placed-badge">Placed</span><?php endif; ?>
                            </td>
                            <td class="ng-date"><?= htmlspecialchars((string) ($row['enrolled_date'] ?? '—')) ?></td>
                            <td><?= htmlspecialchars((string) $row['course']) ?></td>
                            <td><?= htmlspecialchars((string) $row['assigned_user']) ?></td>
                            <td class="ng-date"><?= $examPassed !== null ? htmlspecialchars($examPassed) : '<span style="color:#888;">—</span>' ?></td>
                            <td>
                                <?php if ($duration !== null): ?>
                                    <span class="guarantee-pending" title="<?= (int) $duration['days'] ?> days"><?= htmlspecialchars($duration['label']) ?></span>
                                <?php elseif ($examPassed === null): ?>
                                    <span class="guarantee-unknown">Not completed</span>
                                <?php else: ?>
                                    <span class="guarantee-eligible">Check dates</span>
                                <?php endif; ?>
                            </td>
                            <td><?= $yesNo($payMissed) ?></td>
                            <td><?= $yesNo($failedExam) ?></td>
                            <td class="ng-reason" title="<?= htmlspecialchars($reason) ?>"><?= $reason !== '' ? htmlspecialchars($reason) : '<span style="color:#888;">—</span>' ?></td>
                            <?php if ($current_role === 'boss'): ?>
                            <td><a href="editContact.php?id=<?= (int)$row['id'] ?>" class="edit-btn" onclick="event.stopPropagation()">Edit</a></td>
                            <?php endif; ?>
                        </tr>
                    <?php endwhile; else: ?>
                        <tr><td colspan="11" style="text-align:center;padding:20px;">No no-guarantee students found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </div>
</main>

<?php if ($current_role === 'boss'): ?>
<div id="contactModal" class="glass-modal">
    <div class="glass-modal-content">
        <span class="glass-close-modal" id="closeModalBtn">&times;</span>
        <h3 class="full-width">Add New Contact</h3>
        <form id="addContactForm" data-no-guarantee onsubmit="event.preventDefault(); submitContact();">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <div class="form-grid">
                <div><label>Name</label><input type="text" name="name" required placeholder="First Name"></div>
                <div><label>Surname</label><input type="text" name="surname" required placeholder="Last Name"></div>
                <div><label>Profile ID</label><input type="text" name="profile_id" required></div>
                <div><label>Company</label>
                    <select name="company">
                        <option value="Career Smarter">Career Smarter</option>
                        <option value="ITOL Recruit">ITOL Recruit</option>
                        <option value="ITonlinelearning">ITonlinelearning</option>
                    </select>
                </div>
                <div><label>Phone</label><input type="text" name="phone"></div>
                <div><label>Email</label><input type="email" name="email"></div>
                <div><label>Start Date</label><input type="date" name="start_date" id="start_date" required></div>
                <div><label>Deadline Date</label><input type="date" name="end_date" id="end_date" required></div>
                <div><label>Guarantee</label>
                    <select name="guaranteed">
                        <option value="0">No</option>
                        <option value="1">Yes</option>
                    </select>
                </div>
                <div><label>Certificate</label>
                    <select name="certificate">
                        <option value="no">No</option>
                        <option value="yes">Yes</option>
                    </select>
                </div>
                <div><label>Course</label>
                    <select name="course">
                        <option value="None">None</option>
                        <?php foreach ($courses as $c): ?>
                            <option value="<?= htmlspecialchars($c, ENT_QUOTES) ?>"><?= htmlspecialchars($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>Package</label>
                    <select name="package" required>
                        <?php foreach ($packages as $p): ?>
                            <option value="<?= htmlspecialchars($p, ENT_QUOTES) ?>"><?= htmlspecialchars($p) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <!-- No-guarantee details: shown only when Guarantee = No (issues #10, #12) -->
                <div class="full-width ng-heading" data-ng>
                    <h4>No-guarantee details</h4>
                    <p>Recorded for students without a guarantee. The exam and reason fields can be filled in later from Edit Contact.</p>
                </div>
                <div data-ng><label>Enrolled Date</label><input type="date" name="enrolled_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                <div data-ng><label>Exam Passed Date</label><input type="date" name="exams_passed_date" max="<?= date('Y-m-d') ?>"></div>
                <div data-ng><label>Payment Missed</label>
                    <select name="payment_missed">
                        <option value="0">No</option>
                        <option value="1">Yes</option>
                    </select>
                </div>
                <div data-ng><label>Failed Exam</label>
                    <select name="failed_exam">
                        <option value="0">No</option>
                        <option value="1">Yes</option>
                    </select>
                </div>
                <div class="full-width" data-ng><label>Other Reason</label><input type="text" name="guarantee_other_reason" maxlength="50" placeholder="Optional, up to 50 characters"></div>
                <div class="full-width ng-duration" data-ng><label>Time Taken to Complete the Course</label><p data-ng-duration></p></div>

                <div class="full-width"><label>Assigned User</label>
                    <select name="assigned_user" required>
                        <option value="">Select User</option>
                        <?php $users_result->data_seek(0); while ($u = $users_result->fetch_assoc()): ?>
                        <option value="<?= htmlspecialchars($u['username']) ?>"><?= htmlspecialchars($u['username']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div><label>LinkedIn</label><input type="url" name="linkedin" placeholder="https://linkedin.com/in/username"></div>
                <div><label>GitHub</label><input type="url" name="github" placeholder="https://github.com/username"></div>
                <div><label>Portfolio</label><input type="url" name="portfolio" placeholder="https://yourwebsite.com"></div>
                <!-- Used instead of the Enrolled Date field while it is hidden (Guarantee = Yes) -->
                <input type="hidden" name="enrolled_date" value="<?= date('Y-m-d') ?>" data-ng-hidden-enrolled>
                <input type="hidden" name="rr_received" value="0">
                <input type="hidden" name="placed_transitioned" value="0">
            </div>
            <button type="submit" class="cta-button full-width" style="margin-top:25px;">Save Contact</button>
        </form>
    </div>
</div>
<?php endif; ?>

<script src="../assets/js/no-guarantee.js?v=<?= filemtime(__DIR__ . '/../assets/js/no-guarantee.js') ?>"></script>
<?php if ($active_tab === 'github'): ?><script src="<?= crm_asset_url('js/github.js') ?>"></script><?php endif; ?>
<script>
const csrfToken = <?= json_encode($csrfToken) ?>;
const userProfileData = <?= json_encode($userData) ?>;

function toggleFilters() {
    document.getElementById('filterPanel')?.classList.toggle('open');
}

function toggleGuaranteeFilters() {
    document.getElementById('guaranteeFilterPanel')?.classList.toggle('open');
}

document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('contactModal');
    const openBtn = document.getElementById('openModalBtn');
    const closeBtn = document.getElementById('closeModalBtn');
    if (openBtn) openBtn.onclick = () => modal.style.display = 'flex';
    // contacts.php?new=1 (from the dashboard's "New contact" button) opens the form straight away
    if (openBtn && modal && new URLSearchParams(location.search).get('new') === '1') {
        modal.style.display = 'flex';
    }
    if (closeBtn) closeBtn.onclick = () => modal.style.display = 'none';

    const startInput = document.getElementById('start_date');
    const endInput = document.getElementById('end_date');
    if (startInput) {
        startInput.addEventListener('change', function () {
            const d = new Date(this.value);
            if (!isNaN(d)) {
                d.setFullYear(d.getFullYear() + 1);
                endInput.value = d.toISOString().split('T')[0];
            }
        });
    }
});

function toggleProfileMenu() {
    document.getElementById('profileDropdown').classList.toggle('show');
}



function submitContact() {
    const formData = new FormData(document.getElementById('addContactForm'));
    fetch('../actions/save_contact.php', {
        method: 'POST', credentials: 'include',
        headers: { 'X-CSRF-Token': csrfToken }, body: formData,
    })
    .then(async r => {
        const text = await r.text();
        try { return JSON.parse(text); }
        catch { throw new Error('Bad server response'); }
    })
    .then(data => {
        if (data.success) {
            alert('Contact added successfully!');
            document.getElementById('contactModal').style.display = 'none';
            location.reload();
        } else alert('Error: ' + data.message);
    })
    .catch(err => {
        console.error(err);
        alert('An error occurred while saving the contact.');
    });
}

function updateRefund(selectEl) {
    const id = selectEl.dataset.id;
    const value = selectEl.value;
    const body = new URLSearchParams({ id, refund_given: value, csrf_token: csrfToken });
    selectEl.disabled = true;
    fetch('../actions/update_refund.php', {
        method: 'POST', credentials: 'include',
        headers: { 'X-CSRF-Token': csrfToken }, body
    })
    .then(r => r.json())
    .then(data => {
        selectEl.disabled = false;
        if (!data.success) {
            alert('Error: ' + (data.message || 'Could not update'));
            selectEl.value = value === '1' ? '0' : '1';
        }
    })
    .catch(() => {
        selectEl.disabled = false;
        alert('Network error');
        selectEl.value = value === '1' ? '0' : '1';
    });
}

window.onclick = function (event) {
    if (!event.target.matches('.nav-profile-pic'))
        document.getElementById('profileDropdown')?.classList.remove('show');
    const modal = document.getElementById('contactModal');
    if (modal && event.target === modal) modal.style.display = 'none';
};
</script>

<script>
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