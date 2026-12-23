<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/no_guarantee.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/github.php';
require_once __DIR__ . '/../includes/contact_delete.php';
require_once __DIR__ . '/../includes/contact_duplicates.php';
require_once __DIR__ . '/../includes/custom_fields_ui.php';
require_once __DIR__ . '/../includes/crm_lists.php';
require_once __DIR__ . '/../includes/tags.php';
require_once __DIR__ . '/../includes/required_fields.php';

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
// Custom field filter (All Contacts tab): one field and the value to match.
$cf_fields = [];
try {
    $cf_fields = cf_fields($conn);
} catch (Throwable $e) {
    error_log('contacts: custom fields: ' . $e->getMessage());
}
// Tags (Settings → Lists & tags) and the tag filter on the All Contacts tab.
$all_tags = [];
try {
    $all_tags = tags_all($conn);
} catch (Throwable $e) {
    error_log('contacts: tags: ' . $e->getMessage());
}
$tag_filter = (int) ($_GET['tag_filter'] ?? 0);
if (!isset($all_tags[$tag_filter])) {
    $tag_filter = 0;
}
// What the boss made required (Settings → Lists & tags → Required details).
$req_rules = req_rules($conn);
$cf_filter_field = $cf_fields[(int) ($_GET['cf_field'] ?? 0)] ?? null;
$cf_filter_value = $cf_filter_field ? cf_filter_value($cf_filter_field, is_string($_GET['cf_value'] ?? null) ? $_GET['cf_value'] : '') : '';
if ($cf_filter_value === '') {
    $cf_filter_field = null;
}
// Custom fields the boss chose to show as columns in the All contacts table.
$cf_list_fields = array_slice(array_filter($cf_fields, static fn($f) => $f['show_in_list']), 0, CF_MAX_LIST_COLUMNS, true);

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
[$cfSql, $cfTypes, $cfParams] = cf_filter_sql($cf_filter_field, $cf_filter_value, 'contacts.id');
if ($cfSql !== '') {
    $sql   .= " AND $cfSql";
    $params = array_merge($params, $cfParams);
    $types .= $cfTypes;
}
[$tagSql, $tagTypes, $tagParams] = tags_filter_sql($tag_filter, 'contacts.id');
if ($tagSql !== '') {
    $sql   .= " AND $tagSql";
    $params = array_merge($params, $tagParams);
    $types .= $tagTypes;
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

// Recycle bin (boss only): entries past their 30 days are removed first.
$bin_count = 0;
$bin_rows  = [];
if ($current_role === 'boss') {
    try {
        contact_bin_purge_expired($conn);
        $bin_count = contact_bin_count($conn);
        if ($active_tab === 'bin') {
            $bin_rows = contact_bin_list($conn);
        }
    } catch (Throwable $e) {
        error_log('contacts: recycle bin: ' . $e->getMessage());
    }
}

// Duplicates (boss only): contacts with the same email, phone, profile ID or name.
$dup_groups = [];
$dup_fields = [];
if ($current_role === 'boss') {
    try {
        $dup_groups = dup_groups($conn);
        $dup_fields = dup_fields($conn);
    } catch (Throwable $e) {
        error_log('contacts: duplicates: ' . $e->getMessage());
    }
}
$dup_likely = count(array_filter($dup_groups, static fn($g) => $g['strong']));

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
/** Row colour: the colour set for the course in Settings, else the usual course colour. */
function crmCourseRowClass($course) {
    static $colours = null;
    if ($colours === null) {
        global $conn;
        $colours = crm_list_colours($conn, 'course');
    }
    $course = (string) $course;
    return isset($colours[$course]) ? 'row-tint row-tint--' . $colours[$course] : getCourseColorClass($course);
}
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
// Choices from Settings → Lists & tags (the usual lists until the boss changes them).
$courses   = crm_list_values($conn, 'course');
$packages  = crm_list_values($conn, 'package');
$companies = crm_list_values($conn, 'company');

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
if ($cf_filter_field && $active_tab === 'contacts') $activeFilters++;
if ($tag_filter && $active_tab === 'contacts') $activeFilters++;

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
        .search-input{width:100%}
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
        .filter-group[hidden]{display:none}
        .filter-group select,.filter-group input[type=date],.filter-group input[type=text]{width:100%;padding:8px 12px;border-radius:10px;border:1px solid rgba(0,0,0,.12);background:#fff;font-family:inherit;font-size:.85rem;color:#333;cursor:pointer}
        .filter-actions{padding:0 20px 18px;display:flex;gap:10px;flex-wrap:wrap}
        .apply-btn{padding:9px 22px}
        .filter-toggle-btn{display:inline-flex;align-items:center;gap:7px;padding:9px 16px;border-radius:12px;border:1px solid rgba(0,0,0,.1);background:rgba(255,255,255,.8);font-family:inherit;font-size:.85rem;font-weight:600;color:#444;cursor:pointer;transition:all .15s;white-space:nowrap;flex-shrink:0}
        .filter-toggle-btn:hover{background:#fff;border-color:rgba(0,178,169,.3)}
        .filter-badge{display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 5px;border-radius:50%;background:#e74c3c;color:#fff;font-size:.68rem;font-weight:700}
        .result-count{display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:20px;background:rgba(0,0,0,.05);font-size:.82rem;font-weight:600;color:#555;white-space:nowrap;flex-shrink:0}
        .chips-row{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;width:100%}
        .active-chip{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:20px;background:rgba(0,178,169,.12);color:#007a73;font-size:.78rem;font-weight:600;text-decoration:none;transition:all .15s;max-width:100%}
        .active-chip:hover{background:rgba(0,178,169,.2)}
        .active-chip__x{font-size:1rem;line-height:1}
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

/* Select and delete (boss) */
.contacts-table .sel-col { width: 40px; padding-left: 14px !important; padding-right: 4px !important; cursor: default; }
.contacts-table .sel-col input { width: 16px; height: 16px; accent-color: var(--color-vibrant-teal, #00b2a9); cursor: pointer; vertical-align: middle; }
.contacts-table tr.is-selected > td { background: rgba(0, 178, 169, 0.12) !important; }
.row-actions { white-space: nowrap; }
.row-actions .edit-btn { display: inline-flex; font: inherit; font-size: .8rem; cursor: pointer; }
.row-actions .row-delete { margin-left: 6px; color: #dc2626 !important; }
.row-actions .row-delete:hover { background: rgba(220, 38, 38, .1) !important; border-color: rgba(220, 38, 38, .35) !important; }
html[data-theme="dark"] .row-actions .row-delete { color: #f87171 !important; }
.sel-bar { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); z-index: 900; display: flex; align-items: center; gap: 8px; padding: 8px 8px 8px 18px; border-radius: 14px; background: #0f172a; color: #fff; box-shadow: 0 12px 32px rgba(15, 23, 42, .35); font-size: .9rem; }
.sel-bar[hidden] { display: none; }
.sel-bar__count { font-weight: 700; margin-right: 8px; }
.sel-bar__btn { height: 34px; padding: 0 14px; border-radius: 9px; border: 1px solid rgba(255,255,255,.18); background: transparent; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
.sel-bar__btn:hover { background: rgba(255,255,255,.1); }
.sel-bar__btn--danger { background: #dc2626; border-color: #dc2626; }
.sel-bar__btn--danger:hover { background: #b91c1c; }
html[data-theme="dark"] .sel-bar { background: #1f2937; border: 1px solid rgba(255,255,255,.1); }
.crm-modal .crm-btn--danger { background: #dc2626; border-color: #dc2626; color: #fff; }
.crm-modal .crm-btn--danger:hover { background: #b91c1c; }
.crm-modal .crm-btn--danger:disabled { opacity: .6; cursor: wait; }
.dc-text { margin: 0 0 8px; font-weight: 600; }
.dc-names { margin: 0 0 12px; padding-left: 18px; max-height: 160px; overflow: auto; font-size: .9rem; }
.dc-note { margin: 0; font-size: .82rem; color: var(--crm-text-muted, #64748b); }
/* Recycle bin */
.bin-intro { display: flex; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
.bin-intro__title { margin: 0 0 4px; font-size: 1.1rem; font-weight: 800; }
.bin-intro__text { margin: 0; font-size: .86rem; color: var(--crm-text-muted, #64748b); max-width: 70ch; }
.bin-merged { display: block; font-size: .76rem; color: var(--crm-text-muted, #64748b); }
.bin-merged a { color: var(--color-vibrant-teal, #00b2a9); font-weight: 600; }
.bin-table tbody tr { cursor: default; }
.bin-days { display: inline-block; padding: 2px 9px; border-radius: 20px; font-size: .74rem; font-weight: 700; background: #f1f5f9; color: #475569; }
.bin-days--soon { background: #fee2e2; color: #991b1b; }
html[data-theme="dark"] .bin-days { background: rgba(148, 163, 184, .15); color: #cbd5e1; }
html[data-theme="dark"] .bin-days--soon { background: rgba(239, 68, 68, .16); color: #fca5a5; }
.bin-empty { text-align: center; padding: 28px !important; color: var(--crm-text-muted, #64748b); }
.sel-bar__btn--primary { background: var(--color-vibrant-teal, #00b2a9); border-color: var(--color-vibrant-teal, #00b2a9); }
.sel-bar__btn--primary:hover { background: #009a92; }
/* New contact popup: white fields with black text in light and dark mode */
.ac-modal .crm-modal__body { gap: 22px; }
.ac-section { display: flex; flex-direction: column; gap: 12px; }
.ac-section[hidden] { display: none; }
.ac-section + .ac-section { padding-top: 18px; border-top: 1px solid rgba(15, 23, 42, .07); }
.ac-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px 16px; }
.ac-grid--3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.ac-field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.ac-field--wide { grid-column: 1 / -1; }
.ac-field label { font-size: .82rem; font-weight: 600; color: #334155; }
.ac-modal .ac-field input,
.ac-modal .ac-field select {
    width: 100%; height: 42px; box-sizing: border-box; margin: 0; padding: 0 12px;
    border: 1.5px solid #cbd5e1; border-radius: 10px;
    background: #ffffff !important; color: #0f172a !important; -webkit-text-fill-color: #0f172a;
    color-scheme: light; font: inherit; font-size: .92rem; outline: none;
    transition: border-color .15s, box-shadow .15s;
}
.ac-modal .ac-field input::placeholder { color: #94a3b8; -webkit-text-fill-color: #94a3b8; }
.ac-modal .ac-field select option { background: #ffffff; color: #0f172a; }
.ac-modal .ac-field input:focus,
.ac-modal .ac-field select:focus { border-color: var(--color-vibrant-teal, #00b2a9); box-shadow: 0 0 0 3px rgba(0, 178, 169, .18); }
.ac-modal .ac-field .is-invalid { border-color: #dc2626; box-shadow: 0 0 0 3px rgba(220, 38, 38, .15); }
.ac-hint { margin: 0; font-size: .76rem; color: #64748b; }
.ac-duration { margin: 0; font-weight: 600; color: #0369a1; font-size: .9rem; }
.ac-section--ng { padding: 16px !important; border: 1px solid rgba(3, 105, 161, .2) !important; border-radius: 14px; background: rgba(14, 165, 233, .05); }
.ac-section--ng:not([hidden]) + .ac-section { border-top: 0; padding-top: 0; }
.ac-modal .crm-btn--primary:disabled { opacity: .7; cursor: wait; }
html[data-theme="dark"] .ac-field label { color: #e2e8f0; }
html[data-theme="dark"] .ac-section + .ac-section { border-top-color: rgba(255, 255, 255, .08); }
html[data-theme="dark"] .ac-hint { color: #94a3b8; }
html[data-theme="dark"] .ac-duration { color: #7dd3fc; }
html[data-theme="dark"] .ac-section--ng { border-color: rgba(125, 211, 252, .25) !important; background: rgba(14, 165, 233, .08); }
@media (max-width: 720px) { .ac-grid, .ac-grid--3 { grid-template-columns: 1fr; } }
/* Custom fields: New contact boxes, table columns, bulk "Set field" (v1.0.4) */
.ac-field[hidden] { display: none; }
.ac-label { font-size: .82rem; font-weight: 600; color: #334155; }
.ac-modal .ac-field textarea { width: 100%; box-sizing: border-box; margin: 0; padding: 9px 12px; border: 1.5px solid #cbd5e1; border-radius: 10px; background: #ffffff !important; color: #0f172a !important; -webkit-text-fill-color: #0f172a; color-scheme: light; font: inherit; font-size: .92rem; resize: vertical; outline: none; }
.ac-modal .ac-field textarea:focus { border-color: var(--color-vibrant-teal, #00b2a9); box-shadow: 0 0 0 3px rgba(0, 178, 169, .18); }
.ac-multi { display: flex; flex-wrap: wrap; gap: 6px 14px; padding: 9px 12px; border: 1.5px solid #cbd5e1; border-radius: 10px; background: #fff; color: #0f172a; }
.ac-modal .ac-multi__opt { display: inline-flex; align-items: center; gap: 6px; font-size: .88rem; font-weight: 500; color: #0f172a; cursor: pointer; }
.ac-modal .ac-multi__opt input { width: 16px; height: 16px; padding: 0; accent-color: var(--color-vibrant-teal, #00b2a9); }
html[data-theme="dark"] .ac-label { color: #cbd5e1; }
.cf-cell { max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cf-cell--empty { color: var(--crm-text-muted, #94a3b8); }
.bf-value .cf-input { width: 100%; }
.row-tags { margin-left: 4px; }
.row-tags .crm-chip { font-size: .66rem; padding: 1px 7px; }
.tag-pick { border: 0; margin: 0 0 14px; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
.tag-pick legend { font-size: .85rem; font-weight: 600; margin-bottom: 8px; padding: 0; }
.tag-pick__opt { display: inline-flex; align-items: center; gap: 7px; padding: 6px 10px; border: 1px solid rgba(15, 23, 42, .12); border-radius: 10px; cursor: pointer; font-size: .88rem; }
.tag-pick__opt input { width: 15px !important; height: 15px; margin: 0; padding: 0; accent-color: var(--color-vibrant-teal, #00b2a9); }
.tag-pick__opt:has(input:checked) { border-color: var(--color-vibrant-teal, #00b2a9); background: rgba(0, 178, 169, .08); }
html[data-theme="dark"] .tag-pick__opt { border-color: rgba(255, 255, 255, .14); }
</style>
<?= crm_head_assets() ?>
<link rel="stylesheet" href="<?= crm_asset_url('css/custom-fields.css') ?>">
</head>
<body>
<?= crm_top_nav(['username' => $username ?? '', 'profile_pic' => $profile_pic ?? '']) ?>
<?php render_profile_modal($userData ?? []); ?>

<?php crm_sidebar(); ?>

<main class="dashboard-container">
    <div class="main-content">
        <div class="contacts-tabs-row">
            <div class="contacts-tabs">
                <a href="<?= filterUrl(['tab' => 'contacts'], []) ?>" class="contacts-tab <?= $active_tab === 'contacts' ? 'active' : '' ?>">
                    All Contacts
                </a>
                <a href="<?= filterUrl(['tab' => 'guarantee'], []) ?>" class="contacts-tab <?= $active_tab === 'guarantee' ? 'active' : '' ?>">
                    Guarantee Students
                    <?php if ($g_total > 0): ?><span class="tab-count"><?= $g_total ?></span><?php endif; ?>
                </a>
                <a href="<?= filterUrl(['tab' => 'no_guarantee'], []) ?>" class="contacts-tab <?= $active_tab === 'no_guarantee' ? 'active' : '' ?>">
                    No-Guarantee Students
                    <?php if ($ng_total > 0): ?><span class="tab-count"><?= $ng_total ?></span><?php endif; ?>
                </a>
                <a href="<?= filterUrl(['tab' => 'github'], []) ?>" class="contacts-tab <?= $active_tab === 'github' ? 'active' : '' ?>">
                    GitHub Students
                    <?php if ($gh_total_all > 0): ?><span class="tab-count"><?= $gh_total_all ?></span><?php endif; ?>
                </a>
                <?php if ($current_role === 'boss'): ?>
                <a href="contacts.php?tab=duplicates" class="contacts-tab <?= $active_tab === 'duplicates' ? 'active' : '' ?>">
                    Duplicates
                    <?php if ($dup_groups): ?><span class="tab-count<?= $dup_likely > 0 ? ' tab-count--warn' : '' ?>"><?= count($dup_groups) ?></span><?php endif; ?>
                </a>
                <a href="contacts.php?tab=bin" class="contacts-tab <?= $active_tab === 'bin' ? 'active' : '' ?>">
                    Recycle bin
                    <?php if ($bin_count > 0): ?><span class="tab-count"><?= $bin_count ?></span><?php endif; ?>
                </a>
                <?php endif; ?>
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
                        'package_filter' => $package_filter, 'date_from' => $date_from, 'date_to' => $date_to,
                        'cf_field' => $cf_filter_field['id'] ?? null, 'cf_value' => $cf_filter_field ? $cf_filter_value : null,
                        'tag_filter' => $tag_filter ?: null,
                    ])) ?>" class="export-btn">
                        Export
                    </a>
                    <?php endif; ?>
                    <div class="result-count"><?= $total_count ?> contact<?= $total_count !== 1 ? 's' : '' ?></div>
                </div>

                <?php if (in_array($current_role, ['boss', 'staff'], true)): ?>
                <div class="filter-panel <?= $activeFilters > 0 ? 'open' : '' ?>" id="filterPanel">
                    <div class="filter-panel-header">
                        <span>Advanced Filters</span>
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
                        <?php if ($cf_fields): ?>
                        <div class="filter-group">
                            <label for="cfFilterField">Custom field</label>
                            <select name="cf_field" id="cfFilterField">
                                <option value="">Any</option>
                                <?php foreach ($cf_fields as $f): ?>
                                <option value="<?= (int) $f['id'] ?>" data-type="<?= htmlspecialchars($f['type']) ?>" data-options="<?= htmlspecialchars(json_encode($f['options'], JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>" <?= ($cf_filter_field['id'] ?? 0) === $f['id'] ? 'selected' : '' ?>><?= htmlspecialchars($f['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="filter-group" id="cfFilterValueGroup" data-value="<?= htmlspecialchars($cf_filter_value) ?>">
                            <label for="cfFilterValue">Custom field value</label>
                            <input type="text" name="cf_value" id="cfFilterValue" value="<?= htmlspecialchars($cf_filter_value) ?>" placeholder="Contains…">
                        </div>
                        <?php endif; ?>
                        <?php if ($all_tags): ?>
                        <div class="filter-group">
                            <label for="tagFilter">Tag</label>
                            <select name="tag_filter" id="tagFilter">
                                <option value="">Any</option>
                                <?php foreach ($all_tags as $t): ?>
                                <option value="<?= (int) $t['id'] ?>" <?= $tag_filter === $t['id'] ? 'selected' : '' ?>><?= htmlspecialchars($t['value']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="cta-button apply-btn">Apply Filters</button>
                    </div>
                </div>

                <?php
                $chipMap = [
                    'cf_field'      => ['label' => $cf_filter_field['label'] ?? '', 'value' => $cf_filter_field ? cf_display($cf_filter_field, $cf_filter_value) : '', 'remove' => ['cf_field', 'cf_value']],
                    'tag_filter'    => ['label' => 'Tag', 'value' => $tag_filter ? $all_tags[$tag_filter]['value'] : ''],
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
                        <a href="<?= filterUrl([], $chip['remove'] ?? [$key]) ?>" class="active-chip" title="Remove filter">
                            <?= htmlspecialchars($chip['label']) ?>: <strong><?= htmlspecialchars($chip['value']) ?></strong>
                            <span class="active-chip__x" aria-hidden="true">&times;</span>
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
                            <?php if ($current_role === 'boss'): ?><th class="sel-col"><input type="checkbox" class="sel-all" aria-label="Select all contacts on this page"></th><?php endif; ?><th>Profile ID</th><th>Name</th><th>Start Date</th><th>Course</th>
                            <th>Package</th><th>Company</th><th>Assigned User</th><th>Status</th>
                            <?php foreach ($cf_list_fields as $lf): ?><th><?= htmlspecialchars($lf['label']) ?></th><?php endforeach; ?>
                            <?php if ($current_role === 'boss'): ?><th>Actions</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    // Values for the custom field columns, read once for every row on the page.
                    $cf_list_values = [];
                    $row_tags = [];
                    if (($cf_list_fields || $all_tags) && $result && $result->num_rows > 0) {
                        $listIds = [];
                        $result->data_seek(0);
                        while ($r = $result->fetch_assoc()) { $listIds[] = (int) $r['id']; }
                        try {
                            $cf_list_values = $cf_list_fields ? cf_values_for_contacts($conn, $listIds) : [];
                            $row_tags = $all_tags ? tags_for_contacts($conn, $listIds) : [];
                        } catch (Throwable $e) {
                            error_log('contacts: custom field columns / tags: ' . $e->getMessage());
                        }
                    }
                    if ($result && $result->num_rows > 0):
                        $result->data_seek(0);
                        while ($row = $result->fetch_assoc()):
                            $rowClass = crmCourseRowClass($row['course']);
                            $isPlaced = ($row['placed_transitioned'] === 'Placed');
                    ?>
                        <tr class="<?= $rowClass ?>" data-contact-id="<?= (int)$row['id'] ?>" data-contact-name="<?= htmlspecialchars(trim(($row['name'] ?? '') . ' ' . ($row['surname'] ?? ''))) ?>" onclick="window.location='contact_preview.php?id=<?= (int)$row['id'] ?>'" style="cursor:pointer;">
                            <?php if ($current_role === 'boss'): ?><td class="sel-col" onclick="event.stopPropagation()"><input type="checkbox" class="sel-row" value="<?= (int)$row['id'] ?>" aria-label="Select <?= htmlspecialchars(trim(($row['name'] ?? '') . ' ' . ($row['surname'] ?? ''))) ?>"></td><?php endif; ?>
                            <td><?= htmlspecialchars($row['profile_id'] ?? '') ?></td>
                            <td>
                                <?= htmlspecialchars($row['name'] . ' ' . $row['surname']) ?>
                                <?php if ($isPlaced): ?><span class="placed-badge">Placed</span><?php endif; ?>
                                <?php if (!empty($row_tags[(int) $row['id']])): ?><span class="crm-chips row-tags"><?= tags_chips($row_tags[(int) $row['id']], $all_tags) ?></span><?php endif; ?>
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
                            <?php foreach ($cf_list_fields as $lf): $lv = cf_display($lf, $cf_list_values[(int) $row['id']][$lf['id']] ?? ''); ?>
                            <td class="cf-cell<?= $lv === '' ? ' cf-cell--empty' : '' ?>" title="<?= htmlspecialchars($lv) ?>"><?= $lv === '' ? '—' : htmlspecialchars($lv) ?></td>
                            <?php endforeach; ?>
                            <?php if ($current_role === 'boss'): ?>
                            <td class="row-actions" onclick="event.stopPropagation()"><a href="editContact.php?id=<?= (int)$row['id'] ?>" class="edit-btn">Edit</a><button type="button" class="edit-btn row-delete" data-delete-one="<?= (int)$row['id'] ?>">Delete</button></td>
                            <?php endif; ?>
                        </tr>
                    <?php endwhile; else: ?>
                        <tr><td colspan="<?= 10 + count($cf_list_fields) ?>" style="text-align:center;padding:20px;">No contacts found.</td></tr>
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
                        <a class="gh-card__user" href="https://github.com/<?= htmlspecialchars(rawurlencode($stUser)) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($stUser) ?><span class="gh-sr"> on GitHub (opens in a new tab)</span></a>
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

            <?php elseif ($active_tab === 'duplicates' && $current_role === 'boss'): ?>
            <!-- ===================== DUPLICATES ===================== -->
            <div class="bin-intro">
                <div>
                    <h2 class="bin-intro__title">Duplicates</h2>
                    <p class="bin-intro__text">Contacts that look like the same student: the same email, phone number or profile ID, or the same name. Merging keeps one record and moves every note, file, task and ATS report from the others onto it. The others go to the recycle bin for <?= CONTACT_BIN_DAYS ?> days.</p>
                </div>
            </div>
            <?php if (!$dup_groups): ?>
                <div class="glass-card dup-empty">
                    <strong>No duplicates found</strong>
                    <p>Every contact has its own email, phone number, profile ID and name.</p>
                </div>
            <?php endif; ?>
            <div class="dup-list" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <?php foreach ($dup_groups as $g):
                $payload = json_encode(dup_merge_payload($g, $dup_fields), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
            ?>
                <section class="glass-card dup-group" data-dup-group="<?= htmlspecialchars((string) $payload, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="dup-group__head">
                        <div class="dup-group__why">
                            <span class="dup-pill <?= $g['strong'] ? 'dup-pill--likely' : 'dup-pill--possible' ?>"><?= $g['strong'] ? 'Likely duplicate' : 'Possible duplicate' ?></span>
                            <?php foreach ($g['reasons'] as $type => $values): ?>
                                <span class="dup-reason"><?= htmlspecialchars(DUP_REASONS[$type]) ?><?php if ($type !== 'name'): ?>: <strong><?= htmlspecialchars(implode(', ', array_slice($values, 0, 2))) ?></strong><?php endif; ?></span>
                            <?php endforeach; ?>
                        </div>
                        <div class="dup-group__actions">
                            <button type="button" class="edit-btn" data-dup-ignore>Not duplicates</button>
                            <button type="button" class="edit-btn edit-btn--primary" data-dup-merge>Merge…</button>
                        </div>
                    </div>
                    <div class="table-container dup-table-wrap">
                        <table class="contacts-table dup-table">
                            <thead><tr><th>Name</th><th>Profile ID</th><th>Email</th><th>Phone</th><th>Course</th><th>Assigned User</th><th>Added</th><th>Linked</th></tr></thead>
                            <tbody>
                            <?php foreach ($g['contacts'] as $cid => $c): ?>
                                <tr>
                                    <td><a class="dup-name" href="contact_preview.php?id=<?= (int) $cid ?>"><?= htmlspecialchars(trim(($c['name'] ?? '') . ' ' . ($c['surname'] ?? '')) ?: 'Contact #' . $cid) ?></a></td>
                                    <td><?= htmlspecialchars((string) ($c['profile_id'] ?? '')) ?></td>
                                    <td><?= htmlspecialchars((string) ($c['email'] ?? '')) ?></td>
                                    <td><?= htmlspecialchars((string) ($c['phone'] ?? '')) ?></td>
                                    <td><?= htmlspecialchars((string) ($c['course'] ?? '')) ?></td>
                                    <td><?= htmlspecialchars((string) ($c['assigned_user'] ?? '')) ?></td>
                                    <td class="dup-nowrap"><?= !empty($c['created_at']) ? htmlspecialchars(date('j M Y', strtotime((string) $c['created_at']))) : '' ?></td>
                                    <td class="dup-muted"><?= htmlspecialchars(dup_linked_label($c['_linked'] ?? [])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endforeach; ?>
            </div>

            <?php elseif ($active_tab === 'bin' && $current_role === 'boss'): ?>
            <!-- ===================== RECYCLE BIN ===================== -->
            <div class="bin-intro">
                <div>
                    <h2 class="bin-intro__title">Recycle bin</h2>
                    <p class="bin-intro__text">Deleted contacts stay here for <?= CONTACT_BIN_DAYS ?> days with their notes and files, then they're removed for good. Restore puts them back exactly as they were, and links their tasks again.</p>
                </div>
            </div>
            <div class="table-container">
                <table class="contacts-table bin-table">
                    <thead>
                        <tr>
                            <th class="sel-col"><input type="checkbox" class="bin-all" aria-label="Select everything in the recycle bin"></th>
                            <th>Name</th><th>Profile ID</th><th>Course</th><th>Assigned User</th>
                            <th>Deleted by</th><th>Deleted</th><th>Removed for good</th><th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($bin_rows): foreach ($bin_rows as $b): $daysLeft = (int) $b['days_left']; ?>
                        <tr data-bin-id="<?= (int) $b['id'] ?>" data-bin-name="<?= htmlspecialchars($b['full_name']) ?>">
                            <td class="sel-col"><input type="checkbox" class="bin-row" value="<?= (int) $b['id'] ?>" aria-label="Select <?= htmlspecialchars($b['full_name']) ?>"></td>
                            <td><?= htmlspecialchars($b['full_name']) ?></td>
                            <td><?= htmlspecialchars($b['profile_id']) ?></td>
                            <td><?= htmlspecialchars($b['course']) ?></td>
                            <td><?= htmlspecialchars($b['assigned_user']) ?></td>
                            <td><?= htmlspecialchars($b['deleted_by'] !== '' ? $b['deleted_by'] : '—') ?><?php if (!empty($b['merged_into'])): ?><span class="bin-merged">Merged into <a href="contact_preview.php?id=<?= (int) $b['merged_into'] ?>">#<?= (int) $b['merged_into'] ?></a></span><?php endif; ?></td>
                            <td><?= htmlspecialchars(date('j M Y, H:i', strtotime((string) $b['deleted_at']))) ?></td>
                            <td><span class="bin-days<?= $daysLeft <= 3 ? ' bin-days--soon' : '' ?>"><?= $daysLeft <= 0 ? 'Today' : 'In ' . $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's') ?></span></td>
                            <td class="row-actions"><button type="button" class="edit-btn" data-bin-restore="<?= (int) $b['id'] ?>">Restore</button><button type="button" class="edit-btn row-delete" data-bin-purge="<?= (int) $b['id'] ?>">Delete forever</button></td>
                        </tr>
                    <?php endforeach; else: ?>
                        <tr><td colspan="9" class="bin-empty">The recycle bin is empty.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php elseif ($active_tab !== 'no_guarantee'): ?>
            <!-- ===================== GUARANTEE STUDENTS ===================== -->
            <form method="GET" action="contacts.php" id="guaranteeFilterForm">
                <input type="hidden" name="tab" value="guarantee">

                <div class="filter-top-row">
                    <div class="search-group">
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
                        Export
                    </a>
                    <?php endif; ?>

                    <div class="result-count"><?= $g_total ?> guarantee student<?= $g_total !== 1 ? 's' : '' ?></div>
                </div>

                <?php if (in_array($current_role, ['boss', 'staff'], true)): ?>
                <div class="filter-panel <?= $activeFilters > 0 ? 'open' : '' ?>" id="guaranteeFilterPanel">
                    <div class="filter-panel-header">
                        <span>Advanced Filters</span>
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
                            <span class="active-chip__x" aria-hidden="true">&times;</span>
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
                            <?php if ($current_role === 'boss'): ?><th class="sel-col"><input type="checkbox" class="sel-all" aria-label="Select all contacts on this page"></th><?php endif; ?><th>Profile ID</th><th>Name</th><th>Start Date</th><th>Course</th>
                            <th>Package</th><th>Assigned User</th><th>Placement</th>
                            <th>Guarantee Status</th><th>Refund Given</th>
                            <?php if ($current_role === 'boss'): ?><th>Actions</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($g_result && $g_result->num_rows > 0):
                        $g_result->data_seek(0);
                        while ($row = $g_result->fetch_assoc()):
                            $rowClass    = crmCourseRowClass($row['course']);
                            $isPlaced    = ($row['placed_transitioned'] === 'Placed');
                            $status      = getGuaranteeStatus($row);
                            $refundGiven = (int)($row['refund_given'] ?? 0);
                    ?>
                        <tr class="<?= $rowClass ?>" data-contact-id="<?= (int)$row['id'] ?>" data-contact-name="<?= htmlspecialchars(trim(($row['name'] ?? '') . ' ' . ($row['surname'] ?? ''))) ?>" onclick="window.location='contact_preview.php?id=<?= (int)$row['id'] ?>'" style="cursor:pointer;">
                            <?php if ($current_role === 'boss'): ?><td class="sel-col" onclick="event.stopPropagation()"><input type="checkbox" class="sel-row" value="<?= (int)$row['id'] ?>" aria-label="Select <?= htmlspecialchars(trim(($row['name'] ?? '') . ' ' . ($row['surname'] ?? ''))) ?>"></td><?php endif; ?>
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
                            <td class="row-actions" onclick="event.stopPropagation()"><a href="editContact.php?id=<?= (int)$row['id'] ?>" class="edit-btn">Edit</a><button type="button" class="edit-btn row-delete" data-delete-one="<?= (int)$row['id'] ?>">Delete</button></td>
                            <?php endif; ?>
                        </tr>
                    <?php endwhile; else: ?>
                        <tr><td colspan="11" style="text-align:center;padding:20px;">No guarantee students found.</td></tr>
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
                        Export
                    </a>
                    <?php endif; ?>

                    <div class="result-count"><?= $ng_total ?> no-guarantee student<?= $ng_total !== 1 ? 's' : '' ?></div>
                </div>

                <div class="filter-panel <?= $activeFilters > 0 ? 'open' : '' ?>" id="noGuaranteeFilterPanel">
                    <div class="filter-panel-header">
                        <span>Advanced Filters</span>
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
                            <span class="active-chip__x" aria-hidden="true">&times;</span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </form>

            <div class="table-container">
                <table class="contacts-table">
                    <thead>
                        <tr>
                            <?php if ($current_role === 'boss'): ?><th class="sel-col"><input type="checkbox" class="sel-all" aria-label="Select all contacts on this page"></th><?php endif; ?><th>Profile ID</th><th>Name</th><th>Enrolled</th><th>Course</th>
                            <th>Assigned User</th><th>Exam Passed</th><th>Time Taken</th>
                            <th>Payment Missed</th><th>Failed Exam</th><th>Other Reason</th>
                            <?php if ($current_role === 'boss'): ?><th>Actions</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($ng_result && $ng_result->num_rows > 0):
                        $ng_result->data_seek(0);
                        while ($row = $ng_result->fetch_assoc()):
                            $rowClass   = crmCourseRowClass($row['course']);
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
                        <tr class="<?= $rowClass ?>" data-contact-id="<?= (int)$row['id'] ?>" data-contact-name="<?= htmlspecialchars(trim(($row['name'] ?? '') . ' ' . ($row['surname'] ?? ''))) ?>" onclick="window.location='contact_preview.php?id=<?= (int)$row['id'] ?>'" style="cursor:pointer;">
                            <?php if ($current_role === 'boss'): ?><td class="sel-col" onclick="event.stopPropagation()"><input type="checkbox" class="sel-row" value="<?= (int)$row['id'] ?>" aria-label="Select <?= htmlspecialchars(trim(($row['name'] ?? '') . ' ' . ($row['surname'] ?? ''))) ?>"></td><?php endif; ?>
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
                            <td class="row-actions" onclick="event.stopPropagation()"><a href="editContact.php?id=<?= (int)$row['id'] ?>" class="edit-btn">Edit</a><button type="button" class="edit-btn row-delete" data-delete-one="<?= (int)$row['id'] ?>">Delete</button></td>
                            <?php endif; ?>
                        </tr>
                    <?php endwhile; else: ?>
                        <tr><td colspan="12" style="text-align:center;padding:20px;">No no-guarantee students found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </div>
</main>

<?php if ($current_role === 'boss'): ?>
<?php
// Required details (Settings): a * on the label and the required attribute.
$reqStar = static fn(string $col): string => in_array('contact:' . $col, $req_rules['save'], true) ? ' *' : '';
$reqAttr = static fn(string $col): string => in_array('contact:' . $col, $req_rules['save'], true) ? ' required' : '';
?>
<div id="contactModal" class="crm-modal ac-modal" hidden role="dialog" aria-modal="true" aria-labelledby="acTitle" style="--crm-modal-width:760px;">
    <form class="crm-modal__dialog" id="addContactForm" data-no-guarantee novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="acTitle">New contact</h2>
                <p class="crm-modal__subtitle">Add a student to the CRM. Fields marked * are required.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="acError" role="alert" hidden></p>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <section class="ac-section">
                <h3 class="crm-modal__section-title">Student</h3>
                <div class="ac-grid">
                    <div class="ac-field"><label for="acName">First name *</label><input id="acName" type="text" name="name" required autocomplete="off"></div>
                    <div class="ac-field"><label for="acSurname">Surname *</label><input id="acSurname" type="text" name="surname" required autocomplete="off"></div>
                    <div class="ac-field"><label for="acEmail">Email<?= $reqStar('email') ?></label><input id="acEmail" type="email" name="email" autocomplete="off"<?= $reqAttr('email') ?>></div>
                    <div class="ac-field"><label for="acPhone">Phone<?= $reqStar('phone') ?></label><input id="acPhone" type="tel" name="phone" autocomplete="off"<?= $reqAttr('phone') ?>></div>
                </div>
            </section>

            <section class="ac-section">
                <h3 class="crm-modal__section-title">Course and package</h3>
                <div class="ac-grid ac-grid--3">
                    <div class="ac-field"><label for="acProfile">Profile ID *</label><input id="acProfile" type="text" name="profile_id" required autocomplete="off"></div>
                    <div class="ac-field"><label for="acCourse">Course<?= $reqStar('course') ?></label><select id="acCourse" name="course"<?= $reqAttr('course') ?>>
                        <option value="<?= $reqStar('course') ? '' : 'None' ?>"><?= $reqStar('course') ? 'Choose a course' : 'None' ?></option>
                        <?php foreach ($courses as $c): ?>
                            <option value="<?= htmlspecialchars($c, ENT_QUOTES) ?>"><?= htmlspecialchars($c) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                    <div class="ac-field"><label for="acPackage">Package *</label><select id="acPackage" name="package" required>
                        <?php foreach ($packages as $p): ?>
                            <option value="<?= htmlspecialchars($p, ENT_QUOTES) ?>"><?= htmlspecialchars($p) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                    <div class="ac-field"><label for="acCompany">Company<?= $reqStar('company') ?></label><select id="acCompany" name="company"<?= $reqAttr('company') ?>>
                        <?php foreach ($companies as $co): ?>
                        <option value="<?= htmlspecialchars($co, ENT_QUOTES) ?>"><?= htmlspecialchars($co) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                    <div class="ac-field"><label for="acUser">Assigned user *</label><select id="acUser" name="assigned_user" required>
                        <option value="">Select User</option>
                        <?php $users_result->data_seek(0); while ($u = $users_result->fetch_assoc()): ?>
                        <option value="<?= htmlspecialchars($u['username']) ?>"><?= htmlspecialchars($u['username']) ?></option>
                        <?php endwhile; ?>
                    </select></div>
                    <div class="ac-field"><label for="acCert">Certificate</label><select id="acCert" name="certificate">
                        <option value="no">No</option>
                        <option value="yes">Yes</option>
                    </select></div>
                </div>
            </section>

            <section class="ac-section">
                <h3 class="crm-modal__section-title">Dates and guarantee</h3>
                <div class="ac-grid ac-grid--3">
                    <div class="ac-field"><label for="start_date">Start date *</label><input type="date" name="start_date" id="start_date" required></div>
                    <div class="ac-field"><label for="end_date">Deadline date *</label><input type="date" name="end_date" id="end_date" required><span class="ac-hint">Set to a year after the start date. You can change it.</span></div>
                    <div class="ac-field"><label for="acGuarantee">Guarantee</label><select id="acGuarantee" name="guaranteed">
                        <option value="0">No</option>
                        <option value="1">Yes</option>
                    </select></div>
                </div>
            </section>

            <!-- No-guarantee details: shown only when Guarantee = No (issues #10, #12) -->
            <section class="ac-section ac-section--ng" data-ng>
                <h3 class="crm-modal__section-title">No-guarantee details</h3>
                <p class="ac-hint">For students without a guarantee. The exam and reason can be filled in later from Edit contact.</p>
                <div class="ac-grid">
                    <div class="ac-field"><label for="acEnrolled">Enrolled date *</label><input id="acEnrolled" type="date" name="enrolled_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                    <div class="ac-field"><label for="acExam">Exam passed date</label><input id="acExam" type="date" name="exams_passed_date" max="<?= date('Y-m-d') ?>"></div>
                    <div class="ac-field"><label for="acPay">Payment missed</label><select id="acPay" name="payment_missed">
                        <option value="0">No</option>
                        <option value="1">Yes</option>
                    </select></div>
                    <div class="ac-field"><label for="acFailed">Failed exam</label><select id="acFailed" name="failed_exam">
                        <option value="0">No</option>
                        <option value="1">Yes</option>
                    </select></div>
                    <div class="ac-field ac-field--wide"><label for="acReason">Other reason</label><input id="acReason" type="text" name="guarantee_other_reason" maxlength="50" placeholder="Optional, up to 50 characters"></div>
                    <div class="ac-field ac-field--wide"><label>Time taken to complete the course</label><p class="ac-duration" data-ng-duration></p></div>
                </div>
            </section>

            <section class="ac-section">
                <h3 class="crm-modal__section-title">Social profiles</h3>
                <div class="ac-grid ac-grid--3">
                    <div class="ac-field"><label for="acLinkedin">LinkedIn<?= $reqStar('linkedin') ?></label><input id="acLinkedin" type="url" name="linkedin" placeholder="https://linkedin.com/in/…"<?= $reqAttr('linkedin') ?>></div>
                    <div class="ac-field"><label for="acGithub">GitHub<?= $reqStar('github') ?></label><input id="acGithub" type="url" name="github" placeholder="https://github.com/…"<?= $reqAttr('github') ?>></div>
                    <div class="ac-field"><label for="acPortfolio">Portfolio<?= $reqStar('portfolio') ?></label><input id="acPortfolio" type="url" name="portfolio" placeholder="https://…"<?= $reqAttr('portfolio') ?>></div>
                </div>
            </section>

            <?php $cfCreateHtml = cf_render_create_inputs($cf_fields, req_required_cf_ids($req_rules)); if ($cfCreateHtml !== ''): ?>
            <section class="ac-section" data-cf-create>
                <h3 class="crm-modal__section-title">More details</h3>
                <div class="ac-grid"><?= $cfCreateHtml ?></div>
            </section>
            <?php endif; ?>

            <!-- Used instead of the Enrolled Date field while it is hidden (Guarantee = Yes) -->
            <input type="hidden" name="enrolled_date" value="<?= date('Y-m-d') ?>" data-ng-hidden-enrolled>
            <input type="hidden" name="rr_received" value="0">
            <input type="hidden" name="placed_transitioned" value="0">
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary" id="acSubmit">Save contact</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($current_role === 'boss'): ?>
<!-- Selected contacts: a bar at the bottom of the screen, and the delete confirmation -->
<div class="sel-bar" id="selBar" hidden role="region" aria-label="Selected contacts">
    <span class="sel-bar__count" id="selCount" aria-live="polite">0 selected</span>
    <button type="button" class="sel-bar__btn" id="selClear">Clear</button>
    <?php if ($all_tags): ?><button type="button" class="sel-bar__btn" id="selTag">Tag</button><?php endif; ?>
    <?php if ($cf_fields): ?><button type="button" class="sel-bar__btn" id="selSetField">Set field</button><?php endif; ?>
    <button type="button" class="sel-bar__btn sel-bar__btn--danger" id="selDelete">Delete</button>
</div>

<?php if ($all_tags): ?>
<!-- Bulk tags: add or remove one tag on every selected student (assets/js/contact-tags.js) -->
<div id="bulkTagModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="btTitle" style="--crm-modal-width:440px;" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <form class="crm-modal__dialog" id="btForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="btTitle">Tag students</h2>
                <p class="crm-modal__subtitle" id="btSubtitle"></p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="btError" role="alert" hidden></p>
            <fieldset class="tag-pick" id="btTags">
                <legend>Tag</legend>
                <?php $first = true; foreach ($all_tags as $t): ?>
                <label class="tag-pick__opt"><input type="radio" name="bt_tag" value="<?= (int) $t['id'] ?>"<?= $first ? ' checked' : '' ?>><?= crm_chip($t['value'], $t['colour']) ?></label>
                <?php $first = false; endforeach; ?>
            </fieldset>
            <fieldset class="tag-pick tag-pick--mode">
                <legend>Do</legend>
                <label class="tag-pick__opt"><input type="radio" name="bt_mode" value="add" checked><span>Add the tag</span></label>
                <label class="tag-pick__opt"><input type="radio" name="bt_mode" value="remove"><span>Remove the tag</span></label>
            </fieldset>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary" id="btConfirm">Apply</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($cf_fields): ?>
<!-- Bulk edit: set one custom field on every selected student (assets/js/contact-bulk-field.js) -->
<div id="setFieldModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="bfTitle" style="--crm-modal-width:480px;" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <form class="crm-modal__dialog" id="bfForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="bfTitle">Set a field</h2>
                <p class="crm-modal__subtitle" id="bfSubtitle"></p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="bfError" role="alert" hidden></p>
            <div class="crm-field">
                <label for="bfField">Field</label>
                <select id="bfField" class="crm-select">
                    <?php foreach ($cf_fields as $f): ?>
                    <option value="<?= (int) $f['id'] ?>" data-field="<?= htmlspecialchars(json_encode(['id' => $f['id'], 'type' => $f['type'], 'options' => $f['options'], 'label' => $f['label'], 'max' => $f['type'] === 'longtext' ? CF_MAX_LONG : CF_MAX_TEXT], JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>"><?= htmlspecialchars($f['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="crm-field cf-card">
                <span class="crm-field__label" id="bfValueLabel">New value</span>
                <div class="bf-value cf-form" id="bfValue"></div>
                <p class="crm-field__hint">Leave it empty to clear the field. Every change is kept in the field's history.</p>
            </div>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary" id="bfConfirm">Set field</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div id="deleteContactsModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="dcTitle" style="--crm-modal-width:460px;" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <div class="crm-modal__dialog">
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="dcTitle">Delete contact</h2>
                <p class="crm-modal__subtitle">You can restore them from the Recycle bin for <?= CONTACT_BIN_DAYS ?> days.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="dcError" role="alert" hidden></p>
            <p class="dc-text" id="dcText"></p>
            <ul class="dc-names" id="dcNames"></ul>
            <p class="dc-note">Their notes, uploaded files, calls, emails, workflow steps and ATS reports go to the Recycle bin with them. Tasks about them are kept and linked again if you restore. Alerts about them are cleared.</p>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="button" class="crm-btn crm-btn--danger" id="dcConfirm">Delete</button>
        </div>
    </div>
</div>
<script src="<?= crm_asset_url('js/contact-select.js') ?>"></script>
<?php if ($all_tags): ?><script src="<?= crm_asset_url('js/contact-tags.js') ?>"></script><?php endif; ?>
<?php if ($cf_fields): ?>
<script src="<?= crm_asset_url('js/custom-fields.js') ?>"></script>
<script src="<?= crm_asset_url('js/contact-bulk-field.js') ?>"></script>
<?php endif; ?>
<?php if ($active_tab === 'duplicates'): ?>
<div id="dupModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="dupTitle" style="--crm-modal-width:860px;">
    <div class="crm-modal__dialog">
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="dupTitle">Merge contacts</h2>
                <p class="crm-modal__subtitle">Choose the record to keep, then the details to keep where the records differ.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="dupError" role="alert" hidden></p>
            <div class="dup-compare-wrap"><table class="dup-compare" id="dupCompare"></table></div>
            <p class="dup-same" id="dupSame"></p>
            <div class="dup-summary" id="dupSummary"></div>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="button" class="crm-btn crm-btn--primary" id="dupConfirm">Merge</button>
        </div>
    </div>
</div>
<link rel="stylesheet" href="<?= crm_asset_url('css/contact-duplicates.css') ?>">
<script src="<?= crm_asset_url('js/contact-duplicates.js') ?>"></script>
<?php endif; ?>
<?php if ($active_tab === 'bin'): ?>
<div class="sel-bar" id="binBar" hidden role="region" aria-label="Selected in the recycle bin">
    <span class="sel-bar__count" id="binCount" aria-live="polite">0 selected</span>
    <button type="button" class="sel-bar__btn" id="binClear">Clear</button>
    <button type="button" class="sel-bar__btn sel-bar__btn--primary" id="binRestore">Restore</button>
    <button type="button" class="sel-bar__btn sel-bar__btn--danger" id="binPurge">Delete forever</button>
</div>
<div id="binModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="binTitle" style="--crm-modal-width:460px;" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <div class="crm-modal__dialog">
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="binTitle">Restore</h2>
                <p class="crm-modal__subtitle" id="binSubtitle"></p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="binError" role="alert" hidden></p>
            <ul class="dc-names" id="binNames"></ul>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="button" class="crm-btn crm-btn--primary" id="binConfirm">Restore</button>
        </div>
    </div>
</div>
<script src="<?= crm_asset_url('js/contact-bin.js') ?>"></script>
<?php endif; ?>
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
    if (openBtn && modal) openBtn.onclick = () => CrmModal.open(modal);
    // contacts.php?new=1 (from the dashboard's "New contact" button) opens the form straight away
    if (openBtn && modal && new URLSearchParams(location.search).get('new') === '1') {
        CrmModal.open(modal);
    }
    const addForm = document.getElementById('addContactForm');
    if (addForm) addForm.addEventListener('submit', (e) => { e.preventDefault(); submitContact(); });

    // New contact: custom fields for some courses only show when one of those courses is picked.
    const acCourse = document.getElementById('acCourse');
    const cfCreate = document.querySelector('[data-cf-create]');
    if (acCourse && cfCreate) {
        const showForCourse = () => {
            let any = false;
            cfCreate.querySelectorAll('.ac-field').forEach((f) => {
                const only = f.dataset.cfCourses ? JSON.parse(f.dataset.cfCourses) : null;
                const show = !only || only.includes(acCourse.value);
                f.hidden = !show;
                f.querySelectorAll('input, select, textarea').forEach((i) => { i.disabled = !show; });
                if (show) any = true;
            });
            cfCreate.hidden = !any;
        };
        acCourse.addEventListener('change', showForCourse);
        showForCourse();
    }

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
    const form = document.getElementById('addContactForm');
    const errorEl = document.getElementById('acError');
    const btn = document.getElementById('acSubmit');
    const showError = (msg) => { errorEl.textContent = msg; errorEl.hidden = false; errorEl.scrollIntoView({ block: 'nearest' }); };
    errorEl.hidden = true;
    // Check the visible required fields (hidden no-guarantee fields are skipped).
    const missing = Array.from(form.querySelectorAll('[required]')).filter((f) => f.offsetParent !== null && !f.value.trim());
    form.querySelectorAll('.is-invalid').forEach((f) => f.classList.remove('is-invalid'));
    if (missing.length) {
        missing.forEach((f) => f.classList.add('is-invalid'));
        missing[0].focus();
        return showError('Please fill in the required fields.');
    }
    const bad = Array.from(form.querySelectorAll('input')).find((f) => f.offsetParent !== null && !f.checkValidity());
    if (bad) { bad.classList.add('is-invalid'); bad.focus(); return showError(bad.validationMessage); }

    btn.disabled = true; btn.textContent = 'Saving…';
    fetch('../actions/save_contact.php', {
        method: 'POST', credentials: 'include',
        headers: { 'X-CSRF-Token': csrfToken }, body: new FormData(form),
    })
    .then(async r => {
        const text = await r.text();
        try { return JSON.parse(text); }
        catch { throw new Error('Unexpected reply from the server'); }
    })
    .then(data => {
        if (!data.success) throw new Error(data.message || 'Could not save the contact');
        // Reload without ?new=1 so the form doesn't open again.
        const next = new URL(location.href);
        next.searchParams.delete('new');
        location.replace(next.toString());
    })
    .catch(err => {
        btn.disabled = false; btn.textContent = 'Save contact';
        showError(err.message + '.');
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
    if (!event.target.closest('.profile-menu-container'))
        document.getElementById('profileDropdown')?.classList.remove('show');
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
<script>
// Custom field filter: the value box matches the chosen field's type.
(function () {
    var field = document.getElementById('cfFilterField');
    var group = document.getElementById('cfFilterValueGroup');
    if (!field || !group) return;
    function build() {
        var opt = field.options[field.selectedIndex];
        var type = opt ? opt.getAttribute('data-type') : '';
        var current = group.querySelector('[name="cf_value"]');
        var value = current ? current.value : '';
        var control;
        if (type === 'select' || type === 'yesno' || type === 'multi') {
            control = document.createElement('select');
            var choices = type === 'yesno' ? [['1', 'Yes'], ['0', 'No']]
                : JSON.parse(opt.getAttribute('data-options') || '[]').map(function (o) { return [o, o]; });
            control.add(new Option('Any', ''));
            choices.forEach(function (c) { control.add(new Option(c[1], c[0], false, c[0] === value)); });
        } else {
            control = document.createElement('input');
            control.type = type === 'date' ? 'date' : 'text';
            control.placeholder = type === 'date' ? '' : (type === 'number' ? 'Equals…' : 'Contains…');
            control.value = (type === 'date') === /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : '';
        }
        control.name = 'cf_value';
        control.id = 'cfFilterValue';
        if (current) current.replaceWith(control); else group.appendChild(control);
        group.hidden = !field.value;
    }
    field.addEventListener('change', build);
    build();
})();
</script>
</body>
</html>