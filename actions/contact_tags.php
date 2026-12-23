<?php
/**
 * Tags on students (includes/tags.php). Answers JSON. POST with csrf_token.
 *
 * - op=set: a student's tags become exactly the ticked ones.
 *   contact_id, tag_ids[]. The boss, managers and developers on any student,
 *   staff on their own. Answers {success, tags: [{id, name, colour}]}.
 * - op=bulk (boss only): add or remove one tag on many students.
 *   tag_id, mode (add|remove), contact_ids[]. Answers {success, changed}.
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/tags.php';

function tag_action_fail(int $status, string $error): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $error]);
    exit();
}

function tag_action_audit(mysqli $conn, string $username, string $action, string $details): void
{
    try {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $a = $conn->prepare('INSERT INTO audit_log (username, action, details, ip_address) VALUES (?, ?, ?, ?)');
        if ($a) {
            $a->bind_param('ssss', $username, $action, $details, $ip);
            $a->execute();
            $a->close();
        }
    } catch (Throwable $e) {
        error_log('contact_tags: audit: ' . $e->getMessage());
    }
}

if (!isset($_SESSION['username'])) {
    tag_action_fail(401, 'Not logged in');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    tag_action_fail(405, 'Invalid request method');
}
try {
    CsrfToken::verify($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
} catch (Exception $e) {
    tag_action_fail(403, 'Invalid or missing CSRF token');
}

// The role comes from the database, not the session, so a role change applies at once.
$username = (string) $_SESSION['username'];
$stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
$stmt->bind_param('s', $username);
$stmt->execute();
$role = strtolower((string) ($stmt->get_result()->fetch_assoc()['role'] ?? ''));
$stmt->close();
if ($role === '') {
    tag_action_fail(403, 'Access denied');
}

$op = (string) ($_POST['op'] ?? '');
try {
    $tags = tags_all($conn);
    if ($op === 'bulk') {
        if ($role !== 'boss') {
            tag_action_fail(403, 'Only a boss can tag many students at once');
        }
        $tagId = (int) ($_POST['tag_id'] ?? 0);
        if (!isset($tags[$tagId])) {
            tag_action_fail(422, 'That tag no longer exists');
        }
        $ids = array_map('intval', (array) ($_POST['contact_ids'] ?? []));
        if (!$ids) {
            tag_action_fail(422, 'Select some students first');
        }
        $add = ($_POST['mode'] ?? 'add') !== 'remove';
        $changed = tags_bulk($conn, $tagId, $ids, $add, $username);
        tag_action_audit($conn, $username, $add ? 'tag.bulk_add' : 'tag.bulk_remove', $tags[$tagId]['value'] . ' on ' . $changed . ' of ' . count($ids) . ' students');
        echo json_encode(['success' => true, 'changed' => $changed]);
        exit();
    }
    if ($op === 'set') {
        $contactId = (int) ($_POST['contact_id'] ?? 0);
        $stmt = $conn->prepare('SELECT id, assigned_user FROM contacts WHERE id = ?');
        $stmt->bind_param('i', $contactId);
        $stmt->execute();
        $contact = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$contact) {
            tag_action_fail(404, 'Student not found');
        }
        if (!tags_can_edit($role, $username, $contact)) {
            tag_action_fail(403, 'You can only tag your own students');
        }
        $result = tags_set_for_contact($conn, $contactId, (array) ($_POST['tag_ids'] ?? []), $username);
        if ($result['added'] || $result['removed']) {
            $names = static fn(array $ids): string => implode(', ', array_map(static fn($id) => $tags[$id]['value'], $ids));
            tag_action_audit($conn, $username, 'tag.set', 'Contact #' . $contactId
                . ($result['added'] ? ' + ' . $names($result['added']) : '')
                . ($result['removed'] ? ' − ' . $names($result['removed']) : ''));
        }
        $now = tags_for_contacts($conn, [$contactId])[$contactId] ?? [];
        $out = [];
        foreach ($tags as $id => $t) {
            if (in_array($id, $now, true)) {
                $out[] = ['id' => $id, 'name' => $t['value'], 'colour' => $t['colour'] !== '' ? $t['colour'] : 'slate'];
            }
        }
        echo json_encode(['success' => true, 'tags' => $out]);
        exit();
    }
    tag_action_fail(400, 'Unknown request');
} catch (LengthException $e) {
    tag_action_fail(422, $e->getMessage());
} catch (Throwable $e) {
    error_log('contact_tags: ' . $e->getMessage());
    tag_action_fail(500, 'Could not save the tags. Please try again.');
}
