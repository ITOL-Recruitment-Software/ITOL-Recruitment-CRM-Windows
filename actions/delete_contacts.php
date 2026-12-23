<?php
/**
 * Move one or more contacts to the recycle bin (boss only). POST: csrf_token,
 * ids[] (or "ids" as a comma list). Answers JSON: {success, deleted}.
 * See includes/contact_delete.php; restoring is actions/contact_bin.php.
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/contact_delete.php';

function delete_contacts_fail(int $status, string $error): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $error]);
    exit();
}

if (!isset($_SESSION['username'])) {
    delete_contacts_fail(401, 'Not logged in');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    delete_contacts_fail(405, 'Invalid request method');
}
try {
    CsrfToken::verify($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
} catch (Exception $e) {
    delete_contacts_fail(403, 'Invalid or missing CSRF token');
}

// The role comes from the database, not the session, so a role change applies at once.
$username = (string) $_SESSION['username'];
$stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
$stmt->bind_param('s', $username);
$stmt->execute();
$role = (string) ($stmt->get_result()->fetch_assoc()['role'] ?? '');
$stmt->close();
if ($role !== 'boss') {
    delete_contacts_fail(403, 'Only a boss account can delete contacts');
}

$ids = contact_delete_ids($_POST['ids'] ?? []);
if ($ids === []) {
    delete_contacts_fail(400, 'No contacts selected');
}
if (count($ids) > CONTACT_DELETE_MAX) {
    delete_contacts_fail(400, 'Delete at most ' . CONTACT_DELETE_MAX . ' contacts at a time');
}

try {
    $result = contact_delete_many($conn, $ids, $username);
} catch (Throwable $e) {
    error_log('delete_contacts: ' . $e->getMessage());
    delete_contacts_fail(500, 'Database error: nothing was deleted');
}

if ($result['deleted'] > 0) {
    $names = implode(', ', array_slice($result['names'], 0, 5)) . (count($result['names']) > 5 ? ', …' : '');
    $details = mb_substr('Moved ' . $result['deleted'] . ' contact(s) to the recycle bin: ' . $names, 0, 255);
    $action = 'delete_contacts';
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    try {
        $log = $conn->prepare('INSERT INTO audit_log (username, action, details, ip_address) VALUES (?, ?, ?, ?)');
        $log->bind_param('ssss', $username, $action, $details, $ip);
        $log->execute();
        $log->close();
    } catch (Throwable $e) {
        error_log('delete_contacts: audit log failed: ' . $e->getMessage());
    }
}

// Entries past their 30 days go now, rather than needing a scheduled job.
try {
    contact_bin_purge_expired($conn);
} catch (Throwable $e) {
    error_log('delete_contacts: bin clean-up failed: ' . $e->getMessage());
}

echo json_encode(['success' => true, 'deleted' => $result['deleted']]);
