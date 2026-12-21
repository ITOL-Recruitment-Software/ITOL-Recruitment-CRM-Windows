<?php
/**
 * Excel export for the Reports page: ?table=staff|courses|deadlines|nocontact|stuck
 * plus the same filters as pages/reports.php. HTML table saved as .xls (same
 * approach as ExportContacts.php). Staff only get their own contacts, and only
 * when exports are allowed for staff in Settings.
 */
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/departments.php';
require_once __DIR__ . '/../includes/reports_data.php';

if (!isset($_SESSION['username'])) {
    header('Location: Login.php');
    exit();
}
$timeout = 7200;
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    header('Location: Login.php');
    exit();
}
$_SESSION['LAST_ACTIVITY'] = time();
$username = (string) $_SESSION['username'];

$stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
$stmt->bind_param('s', $username);
$stmt->execute();
$role = (string) ($stmt->get_result()->fetch_assoc()['role'] ?? 'staff');
$stmt->close();

if (!crm_can_export($role)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'You do not have permission to export reports.';
    exit();
}

$tables = rp_export_tables();
$table = is_string($_GET['table'] ?? null) ? $_GET['table'] : '';
if (!isset($tables[$table])) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unknown report table.';
    exit();
}

$deptAvailable = crm_column_exists($conn, 'users', 'department');
$f = rp_parse_filters($_GET, $role, $username, $deptAvailable);

$e = static fn ($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$pct = static fn ($v): string => number_format((float) $v, 1) . '%';
$name = static fn (array $r): string => trim(($r['name'] ?? '') . ' ' . ($r['surname'] ?? ''));

// Columns: heading => function(row) returning the cell text.
$listCols = [
    'Profile ID'    => static fn ($r) => $r['profile_id'] ?? '',
    'Name'          => $name,
    'Email'         => static fn ($r) => $r['email'] ?? '',
    'Phone'         => static fn ($r) => $r['phone'] ?? '',
    'Course'        => static fn ($r) => $r['course'] ?? '',
    'Package'       => static fn ($r) => $r['package'] ?? '',
    'Assigned To'   => static fn ($r) => $r['assigned_user'] ?? '',
    'Enrolled Date' => static fn ($r) => $r['enrolled_date'] ?? '',
];

switch ($table) {
    case 'staff':
        $sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'contacts';
        $dir  = ($_GET['dir'] ?? '') === 'asc' ? 'asc' : 'desc';
        $rows = rp_sort_staff(rp_staff($conn, $f, $deptAvailable), $sort, $dir);
        $cols = ['Staff Member' => static fn ($r) => $r['user']];
        if ($deptAvailable) $cols['Department'] = static fn ($r) => $r['department'];
        $cols += [
            'Contacts'             => static fn ($r) => $r['contacts'],
            'Active'               => static fn ($r) => $r['active'],
            'Placed'               => static fn ($r) => $r['placed'],
            'Placement Rate'       => static fn ($r) => $pct($r['rate']),
            'Opted Out'            => static fn ($r) => $r['opted_out'],
            'Avg Workflow Progress' => static fn ($r) => $pct($r['progress']),
        ];
        break;
    case 'courses':
        $rows = rp_courses($conn, $f);
        $cols = [
            'Course'         => static fn ($r) => $r['course'],
            'Contacts'       => static fn ($r) => $r['contacts'],
            'Active'         => static fn ($r) => $r['active'],
            'Placed'         => static fn ($r) => $r['placed'],
            'Placement Rate' => static fn ($r) => $pct($r['rate']),
            'Opted Out'      => static fn ($r) => $r['opted_out'],
        ];
        break;
    case 'deadlines':
        $rows = rp_deadlines($conn, $f, null);
        $cols = $listCols + [
            'Deadline'  => static fn ($r) => $r['end_date'] ?? '',
            'Days Left' => static fn ($r) => $r['days_left'] ?? '',
        ];
        break;
    case 'nocontact':
        $rows = rp_nocontact($conn, $f, null);
        $cols = $listCols + ['Deadline' => static fn ($r) => $r['end_date'] ?? ''];
        break;
    default: // stuck
        $rows = rp_stuck($conn, $f, null);
        $cols = $listCols + [
            'Current Stage'   => static fn ($r) => $r['stage'] ?? '',
            'Last Update'     => static fn ($r) => $r['last_update'] ? substr((string) $r['last_update'], 0, 10) : 'Never',
            'Days Since'      => static fn ($r) => $r['idle_days'] ?? '',
        ];
}

$filename = 'Report_' . str_replace(' ', '_', ucwords(str_replace('nocontact', 'no contact', $table))) . '_' . date('Y-m-d') . '.xls';
header('Content-Type: application/vnd.ms-excel; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');
echo "\xEF\xBB\xBF";

$chips = rp_filter_chips($f);
if ($f['scope_user'] !== null) $chips[] = 'Assigned to ' . $f['scope_user'];

echo '<table border="1" cellpadding="5" cellspacing="0">';
echo '<tr><td colspan="' . count($cols) . '" style="font-size:14pt;font-weight:bold;">' . $e($tables[$table]) . '</td></tr>';
echo '<tr><td colspan="' . count($cols) . '">Exported ' . $e(date('j M Y H:i')) . ' by ' . $e($username)
   . ' &middot; Filters: ' . $e($chips ? implode(', ', $chips) : 'none') . '</td></tr>';
echo "<tr style='background:#00B2A9;color:#FFFFFF;font-weight:bold;'>";
foreach (array_keys($cols) as $h) echo '<th>' . $e($h) . '</th>';
echo '</tr>';
if ($rows) {
    foreach ($rows as $r) {
        echo '<tr>';
        foreach ($cols as $fn) echo '<td>' . $e($fn($r)) . '</td>';
        echo '</tr>';
    }
} else {
    echo '<tr><td colspan="' . count($cols) . '" style="text-align:center;">No rows match these filters.</td></tr>';
}
echo '</table>';
$conn->close();
exit();
