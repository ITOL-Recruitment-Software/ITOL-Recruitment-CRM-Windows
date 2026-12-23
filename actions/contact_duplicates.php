<?php
/**
 * Duplicate finder actions (boss only). POST: csrf_token, op, ids[].
 *   op=merge:  keep (contact id), choice[<column>] = contact id whose value to keep
 *   op=ignore: mark these contacts as "not duplicates" of each other
 * Answers JSON: {success, ...}. See includes/contact_duplicates.php.
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/contact_duplicates.php';

function dup_action_fail(int $status, string $error): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $error]);
    exit();
}

if (!isset($_SESSION['username'])) {
    dup_action_fail(401, 'Not logged in');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    dup_action_fail(405, 'Invalid request method');
}
try {
    CsrfToken::verify($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
} catch (Exception $e) {
    dup_action_fail(403, 'Invalid or missing CSRF token');
}

$username = (string) $_SESSION['username'];
$stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
$stmt->bind_param('s', $username);
$stmt->execute();
$role = strtolower((string) ($stmt->get_result()->fetch_assoc()['role'] ?? ''));
$stmt->close();
if ($role !== 'boss') {
    dup_action_fail(403, 'Only a boss account can merge contacts');
}

$op = (string) ($_POST['op'] ?? '');
$ids = contact_delete_ids($_POST['ids'] ?? []);
if (count($ids) < 2) {
    dup_action_fail(400, 'Choose at least two contacts');
}
if (count($ids) > DUP_MAX_MERGE) {
    dup_action_fail(400, 'At most ' . DUP_MAX_MERGE . ' contacts at a time');
}

function dup_action_audit(mysqli $conn, string $username, string $action, string $details): void
{
    $details = mb_substr($details, 0, 255);
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    try {
        $log = $conn->prepare('INSERT INTO audit_log (username, action, details, ip_address) VALUES (?, ?, ?, ?)');
        if ($log) {
            $log->bind_param('ssss', $username, $action, $details, $ip);
            $log->execute();
            $log->close();
        }
    } catch (Throwable $e) {
        error_log('contact_duplicates: audit log failed: ' . $e->getMessage());
    }
}

if ($op === 'ignore') {
    try {
        dup_ignore($conn, $ids, $username);
    } catch (Throwable $e) {
        error_log('contact_duplicates: ' . $e->getMessage());
        dup_action_fail(500, 'Database error');
    }
    dup_action_audit($conn, $username, 'ignore_duplicates', 'Marked as not duplicates: contacts ' . implode(', ', $ids));
    echo json_encode(['success' => true]);
    exit();
}

if ($op !== 'merge') {
    dup_action_fail(400, 'Unknown action');
}

$keep = (int) ($_POST['keep'] ?? 0);
$choices = [];
foreach ((array) ($_POST['choice'] ?? []) as $col => $from) {
    if (is_string($col) && is_scalar($from)) {
        $choices[$col] = (int) $from;
    }
}

try {
    $result = dup_merge($conn, $ids, $keep, $choices, $username);
    $stmt = $conn->prepare('SELECT name, surname FROM contacts WHERE id = ?');
    $stmt->bind_param('i', $keep);
    $stmt->execute();
    $kept = $stmt->get_result()->fetch_assoc();
    $stmt->close();
} catch (InvalidArgumentException $e) {
    dup_action_fail(400, $e->getMessage());
} catch (Throwable $e) {
    error_log('contact_duplicates: merge: ' . $e->getMessage());
    dup_action_fail(500, 'Database error: nothing was merged');
}

$keptName = trim(($kept['name'] ?? '') . ' ' . ($kept['surname'] ?? ''));
dup_action_audit($conn, $username, 'merge_contacts', 'Merged ' . implode(', ', $result['names']) . ' into ' . $keptName . ' (#' . $keep . ')');
echo json_encode(['success' => true, 'kept' => $keep, 'merged' => $result['merged']]);
