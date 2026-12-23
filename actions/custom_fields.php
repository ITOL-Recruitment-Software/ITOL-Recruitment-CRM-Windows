<?php
/**
 * Custom field values on students. Answers JSON.
 *
 * - Save one value (inline editing on the student page and Edit contact).
 *   POST: csrf_token, contact_id, field_id, value (value[] for tick several).
 *   Answers {success, value, display, changed}.
 * - op=history: every change to one student's field.
 *   GET or POST: contact_id, field_id. Answers {success, history: [{old, new, by, at}]}.
 * - op=bulk (boss only): set one field on many students at once.
 *   POST: csrf_token, field_id, value, contact_ids[]. Answers {success, changed}.
 * Who may edit: cf_can_edit() in includes/custom_fields.php. The field list
 * itself is managed in Settings → Custom fields (boss only).
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/custom_fields.php';
require_once __DIR__ . '/../includes/required_fields.php';

function cf_action_fail(int $status, string $error): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $error]);
    exit();
}

if (!isset($_SESSION['username'])) {
    cf_action_fail(401, 'Not logged in');
}
$op = (string) ($_POST['op'] ?? $_GET['op'] ?? 'save');
// Reading the history changes nothing, so it may be a GET; everything else must be a POST with the CSRF token.
if ($op !== 'history') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        cf_action_fail(405, 'Invalid request method');
    }
    try {
        CsrfToken::verify($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    } catch (Exception $e) {
        cf_action_fail(403, 'Invalid or missing CSRF token');
    }
}

// The role comes from the database, not the session, so a role change applies at once.
$username = (string) $_SESSION['username'];
$stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
$stmt->bind_param('s', $username);
$stmt->execute();
$role = strtolower((string) ($stmt->get_result()->fetch_assoc()['role'] ?? ''));
$stmt->close();
if ($role === '') {
    cf_action_fail(403, 'Access denied');
}

if ($op === 'bulk') {
    if ($role !== 'boss') {
        cf_action_fail(403, 'Only a boss can change many students at once');
    }
    $fieldId = (int) ($_POST['field_id'] ?? 0);
    $ids = array_map('intval', (array) ($_POST['contact_ids'] ?? []));
    try {
        $field = cf_field($conn, $fieldId);
    } catch (Throwable $e) {
        error_log('custom_fields: ' . $e->getMessage());
        cf_action_fail(500, 'Database error');
    }
    if (!$field || !$field['active']) {
        cf_action_fail(404, 'This field no longer exists');
    }
    if (!array_filter($ids, static fn($i) => $i > 0)) {
        cf_action_fail(400, 'Choose at least one student');
    }
    [$ok, $value] = cf_normalise_value($field, $_POST['value'] ?? '');
    if (!$ok) {
        cf_action_fail(422, $value);
    }
    if ($value === '' && in_array('cf:' . $fieldId, req_rules($conn)['save'], true)) {
        cf_action_fail(422, $field['label'] . ' is required, so it can\'t be cleared.');
    }
    try {
        $changed = cf_set_value_bulk($conn, $fieldId, $ids, $value, $username);
    } catch (LengthException $e) {
        cf_action_fail(422, $e->getMessage());
    } catch (Throwable $e) {
        error_log('custom_fields: bulk: ' . $e->getMessage());
        cf_action_fail(500, 'Could not save. Nothing was changed.');
    }
    if ($changed > 0) {
        try {
            $a = $conn->prepare('INSERT INTO audit_log (username, action, details, ip_address) VALUES (?, ?, ?, ?)');
            if ($a) {
                $action = 'field.bulk';
                $details = 'Set ' . $field['label'] . ' to "' . mb_substr(cf_display($field, $value), 0, 80) . '" on ' . $changed . ' student' . ($changed === 1 ? '' : 's');
                $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                $a->bind_param('ssss', $username, $action, $details, $ip);
                $a->execute();
                $a->close();
            }
        } catch (Throwable $e) {
            error_log('custom_fields: audit: ' . $e->getMessage());
        }
    }
    echo json_encode(['success' => true, 'changed' => $changed, 'display' => cf_display($field, $value)]);
    exit();
}

$contactId = (int) ($_POST['contact_id'] ?? $_GET['contact_id'] ?? 0);
$fieldId = (int) ($_POST['field_id'] ?? $_GET['field_id'] ?? 0);
if ($contactId <= 0 || $fieldId <= 0) {
    cf_action_fail(400, 'Missing student or field');
}

try {
    $field = cf_field($conn, $fieldId);
    $stmt = $conn->prepare('SELECT id, assigned_user FROM contacts WHERE id = ?');
    $stmt->bind_param('i', $contactId);
    $stmt->execute();
    $contact = $stmt->get_result()->fetch_assoc();
    $stmt->close();
} catch (Throwable $e) {
    error_log('custom_fields: ' . $e->getMessage());
    cf_action_fail(500, 'Database error');
}
if (!$contact) {
    cf_action_fail(404, 'Student not found');
}
if ($op === 'history') {
    if (!$field) {
        cf_action_fail(404, 'This field no longer exists');
    }
    if (!cf_can_view($role, $username, $contact)) {
        cf_action_fail(403, 'You can\'t see this student');
    }
    try {
        $rows = cf_history($conn, $contactId, $fieldId);
    } catch (Throwable $e) {
        error_log('custom_fields: history: ' . $e->getMessage());
        cf_action_fail(500, 'Database error');
    }
    echo json_encode(['success' => true, 'history' => array_map(static function (array $r) use ($field): array {
        $t = strtotime($r['at']);
        return [
            'old' => cf_display($field, $r['old']),
            'new' => cf_display($field, $r['new']),
            'by'  => $r['by'],
            'at'  => $t ? date('j M Y, H:i', $t) : $r['at'],
        ];
    }, $rows)]);
    exit();
}
if (!$field || !$field['active']) {
    cf_action_fail(404, 'This field no longer exists');
}
if (!cf_can_edit($field, $role, $username, $contact)) {
    cf_action_fail(403, 'You can\'t change this field');
}

[$ok, $value] = cf_normalise_value($field, $_POST['value'] ?? '');
if (!$ok) {
    cf_action_fail(422, $value);
}
// Required to save (Settings → Lists & tags): it can be changed but not cleared.
if ($value === '' && in_array('cf:' . $fieldId, req_rules($conn)['save'], true)) {
    $stmt = $conn->prepare('SELECT course FROM contacts WHERE id = ?');
    $stmt->bind_param('i', $contactId);
    $stmt->execute();
    $course = (string) ($stmt->get_result()->fetch_row()[0] ?? '');
    $stmt->close();
    if (cf_applies_to($field, $course)) {
        cf_action_fail(422, $field['label'] . ' is required, so it can\'t be cleared.');
    }
}

try {
    $stored = cf_set_value($conn, $fieldId, $contactId, $value, $username);
} catch (Throwable $e) {
    error_log('custom_fields: ' . $e->getMessage());
    cf_action_fail(500, 'Could not save. Please try again.');
}

echo json_encode([
    'success' => true,
    'value'   => $stored['value'],
    'display' => cf_display($field, $stored['value']),
    'changed' => cf_changed_line($stored),
]);
