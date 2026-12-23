<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/no_guarantee.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/custom_fields.php';
require_once __DIR__ . '/../includes/tags.php';

// ============================
// SECURITY CHECK
// ============================
if (!isset($_SESSION['username'])) {
    header("Location: Login.php");
    exit();
}

// Bosses can export; staff only when Settings → System → "Allow staff exports" is on,
// and then only their own contacts.
$role_stmt = $conn->prepare("SELECT role FROM users WHERE username = ?");
$role_stmt->bind_param("s", $_SESSION['username']);
$role_stmt->execute();
$role = strtolower($role_stmt->get_result()->fetch_assoc()['role'] ?? 'staff');
$role_stmt->close();

if (!crm_can_export($role)) {
    header("Location: contacts.php");
    exit();
}
$exportOwnOnly = ($role !== 'boss');

// ============================
// GET FILTERS FROM URL
// ============================
$tab            = (is_string($_GET['tab'] ?? null) ? $_GET['tab'] : 'contacts');
$search         = trim((is_string($_GET['search'] ?? null) ? $_GET['search'] : ''));
$filter_user    = trim((is_string($_GET['assigned_user'] ?? null) ? $_GET['assigned_user'] : ''));
$status_filter  = (is_string($_GET['status_filter'] ?? null) ? $_GET['status_filter'] : '');
$course_filter  = (is_string($_GET['course_filter'] ?? null) ? $_GET['course_filter'] : '');
$placed_filter  = (is_string($_GET['placed_filter'] ?? null) ? $_GET['placed_filter'] : '');
$package_filter = (is_string($_GET['package_filter'] ?? null) ? $_GET['package_filter'] : '');
$date_from      = (is_string($_GET['date_from'] ?? null) ? $_GET['date_from'] : '');
$date_to        = (is_string($_GET['date_to'] ?? null) ? $_GET['date_to'] : '');
$refund_filter  = (is_string($_GET['refund_filter'] ?? null) ? $_GET['refund_filter'] : '');
if ($exportOwnOnly) {
    $filter_user = (string) $_SESSION['username'];
}

// ============================
// BUILD QUERY
// ============================
$isNoGuarantee = ($tab === 'no_guarantee');
$ngColumnsReady = $isNoGuarantee && ng_columns_ready($conn);
if ($isNoGuarantee) {
    // Same query and filters as the No-Guarantee Students tab.
    $pick = static fn (string $k): string => in_array($_GET[$k] ?? '', ['yes', 'no'], true) ? $_GET[$k] : '';
    $q = ng_list_query([
        'assigned_user' => $filter_user, 'search' => $search, 'course_filter' => $course_filter,
        'package_filter' => $package_filter, 'placed_filter' => $placed_filter,
        'date_from' => $date_from, 'date_to' => $date_to,
        'ng_completed' => $pick('ng_completed'), 'ng_payment_missed' => $pick('ng_payment_missed'),
        'ng_failed_exam' => $pick('ng_failed_exam'),
    ], $ngColumnsReady);
    $stmt = $conn->prepare($q['sql']);
    if ($q['params']) $stmt->bind_param($q['types'], ...$q['params']);
    $stmt->execute();
    $result = $stmt->get_result();
} else {
if ($tab === 'guarantee') {
    $sql    = "SELECT * FROM contacts WHERE guaranteed = 1";
    $params = [];
    $types  = "";
} else {
    $sql    = "SELECT * FROM contacts WHERE 1=1";
    $params = [];
    $types  = "";
}

if ($filter_user !== '') {
    $sql     .= " AND assigned_user = ?";
    $params[] = $filter_user;
    $types   .= "s";
}

if ($search !== '') {
    $sql   .= " AND (profile_id LIKE ? OR name LIKE ? OR surname LIKE ? OR email LIKE ? OR phone LIKE ?)";
    $term   = "%$search%";
    $params = array_merge($params, array_fill(0, 5, $term));
    $types .= "sssss";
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
} elseif ($placed_filter === 'not_placed') {
    $sql .= " AND (placed_transitioned IS NULL OR placed_transitioned <> 'Placed')";
}

if ($tab !== 'guarantee') {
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
}

if ($tab === 'guarantee') {
    if ($refund_filter === 'yes') {
        $sql .= " AND refund_given = 1";
    } elseif ($refund_filter === 'no') {
        $sql .= " AND (refund_given = 0 OR refund_given IS NULL)";
    }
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

$sql .= " ORDER BY name ASC, surname ASC";

$stmt = $conn->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();
} // end: not the no-guarantee tab

// Custom fields: one column each (shown fields, in Settings order), and the
// optional Contacts filter on one field (cf_field + cf_value).
$rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
$cfFields = [];
$cfValues = [];
try {
    $cfFields = cf_fields($conn);
    $cfValues = cf_values_for_contacts($conn, array_column($rows, 'id'));
} catch (Throwable $e) {
    error_log('ExportContacts: custom fields: ' . $e->getMessage());
}
$cfFilterField = $cfFields[(int) ($_GET['cf_field'] ?? 0)] ?? null;
$cfFilterValue = trim(is_string($_GET['cf_value'] ?? null) ? $_GET['cf_value'] : '');
if ($cfFilterField && $cfFilterValue !== '') {
    $rows = array_values(array_filter($rows, static function (array $row) use ($cfValues, $cfFilterField, $cfFilterValue): bool {
        $v = $cfValues[(int) $row['id']][$cfFilterField['id']] ?? '';
        return $cfFilterField['type'] === 'text'
            ? $v !== '' && mb_stripos($v, $cfFilterValue) !== false
            : $v === $cfFilterValue;
    }));
}

// Tags: a Tags column once tags exist, and the Contacts tag filter (tag_filter).
$exTags = [];
$exRowTags = [];
try {
    $exTags = tags_all($conn);
    $exRowTags = $exTags ? tags_for_contacts($conn, array_column($rows, 'id')) : [];
} catch (Throwable $e) {
    error_log('ExportContacts: tags: ' . $e->getMessage());
}
$exTagFilter = (int) ($_GET['tag_filter'] ?? 0);
if (isset($exTags[$exTagFilter])) {
    $rows = array_values(array_filter($rows, static fn(array $row): bool => in_array($exTagFilter, $exRowTags[(int) $row['id']] ?? [], true)));
}

// ============================
// SET HEADERS FOR EXCEL DOWNLOAD
// ============================
$filename = ($tab === 'guarantee' ? 'Guarantee_Students_' : ($isNoGuarantee ? 'No_Guarantee_Students_' : 'Contacts_')) . date('Y-m-d') . '.xls';

header("Content-Type: application/vnd.ms-excel; charset=utf-8");
header("Content-Disposition: attachment; filename=\"$filename\"");
header("Pragma: no-cache");
header("Expires: 0");

// UTF-8 BOM so Excel opens special characters correctly
echo "\xEF\xBB\xBF";

// ============================
// BUILD EXCEL TABLE
// ============================
echo "<table border='1' cellpadding='5' cellspacing='0'>";
echo "<thead>";
echo "<tr style='background:#00B2A9; color:#FFFFFF; font-weight:bold;'>
        <th>Start Date</th>
        <th>Profile ID</th>
        <th>Name</th>
        <th>Surname</th>
        <th>Email</th>
        <th>Phone</th>
        <th>Course</th>
        <th>Package</th>
        <th>Company</th>
        <th>Assigned User</th>
        <th>Active</th>
        <th>Guaranteed</th>
        <th>Placed</th>
        <th>Refund Given</th>
        <th>Opted Out</th>
        <th>Defaulter</th>
        <th>No Contact</th>";
if ($isNoGuarantee) {
    echo "<th>Enrolled Date</th><th>Exam Passed Date</th><th>Time Taken</th><th>Days Taken</th>
          <th>Payment Missed</th><th>Failed Exam</th><th>Other Reason</th>";
}
foreach ($cfFields as $f) {
    echo '<th>' . htmlspecialchars($f['label']) . '</th>';
}
if ($exTags) {
    echo '<th>Tags</th>';
}
echo "</tr>";
echo "</thead>";
echo "<tbody>";

if ($rows) {
    foreach ($rows as $row) {
        $active     = ((int)($row['active'] ?? 0) === 1) ? 'Yes' : 'No';
        $guaranteed = ((int)($row['guaranteed'] ?? 0) === 1) ? 'Yes' : 'No';
        $placed     = (($row['placed_transitioned'] ?? '') === 'Placed') ? 'Yes' : 'No';
        $refund     = ((int)($row['refund_given'] ?? 0) === 1) ? 'Yes' : 'No';
        $optedOut   = ((int)($row['opted_out'] ?? 0) === 1) ? 'Yes' : 'No';
        $defaulter  = ((int)($row['defaulter'] ?? 0) === 1) ? 'Yes' : 'No';
        $noContact  = ((int)($row['NoContact'] ?? 0) === 1) ? 'Yes' : 'No';

        echo "<tr>
                <td>" . htmlspecialchars($row['start_date'] ?? '') . "</td>
                <td>" . htmlspecialchars($row['profile_id'] ?? '') . "</td>
                <td>" . htmlspecialchars($row['name'] ?? '') . "</td>
                <td>" . htmlspecialchars($row['surname'] ?? '') . "</td>
                <td>" . htmlspecialchars($row['email'] ?? '') . "</td>
                <td>" . htmlspecialchars($row['phone'] ?? '') . "</td>
                <td>" . htmlspecialchars($row['course'] ?? '') . "</td>
                <td>" . htmlspecialchars($row['package'] ?? '') . "</td>
                <td>" . htmlspecialchars($row['company'] ?? '') . "</td>
                <td>" . htmlspecialchars($row['assigned_user'] ?? '') . "</td>
                <td>$active</td>
                <td>$guaranteed</td>
                <td>$placed</td>
                <td>$refund</td>
                <td>$optedOut</td>
                <td>$defaulter</td>
                <td>$noContact</td>";
        if ($isNoGuarantee) {
            $exam = ng_row_value($row, NG_COL_EXAM_PASSED);
            $exam = ($exam === null || $exam === '' || str_starts_with((string) $exam, '0000')) ? null : substr((string) $exam, 0, 10);
            $dur  = ng_course_duration($row['enrolled_date'] ?? null, $exam);
            $flag = static function ($v): string {
                if ($v === null || $v === '') return '';
                return ((int) $v === 1) ? 'Yes' : 'No';
            };
            echo "<td>" . htmlspecialchars((string) ($row['enrolled_date'] ?? '')) . "</td>
                <td>" . htmlspecialchars((string) ($exam ?? '')) . "</td>
                <td>" . htmlspecialchars($dur['label'] ?? ($exam === null ? 'Not completed' : 'Check dates')) . "</td>
                <td>" . ($dur['days'] ?? '') . "</td>
                <td>" . $flag(ng_row_value($row, NG_COL_PAY_MISSED)) . "</td>
                <td>" . $flag(ng_row_value($row, NG_COL_FAILED_EXAM)) . "</td>
                <td>" . htmlspecialchars((string) (ng_row_value($row, NG_COL_OTHER_REASON) ?? '')) . "</td>";
        }
        foreach ($cfFields as $f) {
            // Dates as 2026-01-31 so Excel sorts them; dropdowns and text as typed.
            $v = $cfValues[(int) $row['id']][$f['id']] ?? '';
            echo '<td>' . htmlspecialchars($f['type'] === 'date' ? $v : cf_display($f, $v)) . '</td>';
        }
        if ($exTags) {
            $names = [];
            foreach ($exTags as $tid => $t) {
                if (in_array($tid, $exRowTags[(int) $row['id']] ?? [], true)) {
                    $names[] = $t['value'];
                }
            }
            echo '<td>' . htmlspecialchars(implode(', ', $names)) . '</td>';
        }
        echo "</tr>";
    }
} else {
    echo "<tr><td colspan='" . (($isNoGuarantee ? 24 : 17) + count($cfFields) + ($exTags ? 1 : 0)) . "' style='text-align:center;'>No contacts found.</td></tr>";
}

echo "</tbody>";
echo "</table>";

$stmt->close();
$conn->close();
exit();