<?php
/**
 * Save one custom field value on a student (inline editing on the student
 * page and Edit contact). POST: csrf_token, contact_id, field_id, value.
 * Answers JSON: {success, value, display, changed}.
 * Who may edit: cf_can_edit() in includes/custom_fields.php. The field list
 * itself is managed in Settings → Custom fields (boss only).
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/custom_fields.php';

function cf_action_fail(int $status, string $error): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $error]);
    exit();
}

if (!isset($_SESSION['username'])) {
    cf_action_fail(401, 'Not logged in');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cf_action_fail(405, 'Invalid request method');
}
try {
    CsrfToken::verify($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
} catch (Exception $e) {
    cf_action_fail(403, 'Invalid or missing CSRF token');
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

$contactId = (int) ($_POST['contact_id'] ?? 0);
$fieldId = (int) ($_POST['field_id'] ?? 0);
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
if (!$field || !$field['active']) {
    cf_action_fail(404, 'This field no longer exists');
}
if (!$contact) {
    cf_action_fail(404, 'Student not found');
}
if (!cf_can_edit($field, $role, $username, $contact)) {
    cf_action_fail(403, 'You can\'t change this field');
}

[$ok, $value] = cf_normalise_value($field, $_POST['value'] ?? '');
if (!$ok) {
    cf_action_fail(422, $value);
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
