<?php
/**
 * Recycle bin for contacts (boss only). POST: csrf_token, op = restore | purge,
 * ids[] (bin entry ids). Answers JSON: {success, restored|purged, skipped}.
 * See includes/contact_delete.php.
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/contact_delete.php';

function contact_bin_fail(int $status, string $error): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $error]);
    exit();
}

if (!isset($_SESSION['username'])) {
    contact_bin_fail(401, 'Not logged in');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    contact_bin_fail(405, 'Invalid request method');
}
try {
    CsrfToken::verify($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
} catch (Exception $e) {
    contact_bin_fail(403, 'Invalid or missing CSRF token');
}

// The role comes from the database, not the session, so a role change applies at once.
$username = (string) $_SESSION['username'];
$stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
$stmt->bind_param('s', $username);
$stmt->execute();
$role = (string) ($stmt->get_result()->fetch_assoc()['role'] ?? '');
$stmt->close();
if ($role !== 'boss') {
    contact_bin_fail(403, 'Only a boss account can use the recycle bin');
}

$op = (string) ($_POST['op'] ?? '');
if (!in_array($op, ['restore', 'purge'], true)) {
    contact_bin_fail(400, 'Unknown action');
}
$ids = contact_delete_ids($_POST['ids'] ?? []);
if ($ids === []) {
    contact_bin_fail(400, 'Nothing selected');
}
if (count($ids) > CONTACT_DELETE_MAX) {
    contact_bin_fail(400, 'At most ' . CONTACT_DELETE_MAX . ' at a time');
}

try {
    if ($op === 'restore') {
        $result = contact_bin_restore($conn, $ids);
        $count = $result['restored'];
        $details = 'Restored ' . $count . ' contact(s) from the recycle bin: ' . implode(', ', array_slice($result['names'], 0, 5));
        $reply = ['success' => true, 'restored' => $count, 'skipped' => $result['skipped']];
    } else {
        $count = contact_bin_purge($conn, $ids);
        $details = 'Deleted ' . $count . ' contact(s) for good from the recycle bin';
        $reply = ['success' => true, 'purged' => $count, 'skipped' => []];
    }
} catch (Throwable $e) {
    error_log('contact_bin: ' . $e->getMessage());
    contact_bin_fail(500, 'Database error: nothing was changed');
}

if ($count > 0) {
    $action = $op === 'restore' ? 'restore_contacts' : 'purge_contacts';
    $details = mb_substr($details, 0, 255);
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    try {
        $log = $conn->prepare('INSERT INTO audit_log (username, action, details, ip_address) VALUES (?, ?, ?, ?)');
        $log->bind_param('ssss', $username, $action, $details, $ip);
        $log->execute();
        $log->close();
    } catch (Throwable $e) {
        error_log('contact_bin: audit log failed: ' . $e->getMessage());
    }
}

echo json_encode($reply);
