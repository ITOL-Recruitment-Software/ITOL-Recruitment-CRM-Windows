<?php
/**
 * Support tickets JSON API (used by pages/support.php).
 *
 * POST only, signed-in users only, CSRF token required (csrf_token field or
 * X-CSRF-Token header). Every answer is JSON: {success: bool, message?: string, ...}.
 *
 * action=create   subject, category, priority, message[, page_url]  → {ticket_id}
 * action=list     (boss) status=active|all|open|in_progress|resolved|closed, category, q
 *                 (staff) their own tickets only                     → {tickets, counts}
 * action=get      ticket_id                                          → {ticket, replies}
 * action=reply    ticket_id, message                                 → {ticket, replies}
 * action=status   ticket_id, status (boss only)                      → {ticket, replies}
 *
 * Who can do what (checked here, never trusted from the browser):
 *  - The role is read from the users table.
 *  - A boss sees every ticket, can reply to any ticket and change its status.
 *  - Everyone else sees and replies to their own tickets only, and can't set
 *    the status. When they reply to one of their resolved or closed tickets it
 *    reopens (status 'open') so the bosses see the new message.
 *  - Someone else's ticket answers 403 "not found or not yours".
 */

declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/departments.php';
require_once __DIR__ . '/../includes/support.php';
require_once __DIR__ . '/../includes/notifications.php';

function support_respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function support_fail(int $code, string $message, array $extra = []): never
{
    support_respond($code, ['success' => false, 'message' => $message] + $extra);
}

/**
 * Tell the other side about a reply or status change (does nothing if
 * notifications aren't set up). A reply from the ticket's owner goes to the
 * bosses; anyone else's reply, and a status change, goes to the owner.
 */
function support_notify(mysqli $conn, string $event, array $ticket, string $actor, string $text): void
{
    if (!function_exists('notify')) {
        return;
    }
    $id = (int) $ticket['id'];
    $owner = (string) $ticket['username'];
    $subject = (string) $ticket['subject'];
    $url = 'support.php?ticket=' . $id;
    if ($event === 'reply') {
        $recipients = hash_equals($owner, $actor) ? notify_bosses($conn) : [$owner];
        notify_many($conn, $recipients, 'support_reply', $actor . ' replied to ticket #' . $id . ': ' . $subject, $text, $url, null, $actor);
    } else {
        notify($conn, $owner, 'support_status', 'Ticket #' . $id . ' is now ' . $text, $subject, $url, null, $actor);
    }
}

// 1. Signed in
if (!isset($_SESSION['username']) || !is_string($_SESSION['username']) || $_SESSION['username'] === '') {
    support_fail(401, 'Your session has ended. Please sign in again.');
}

// 2. POST only
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    support_fail(405, 'Method not allowed.');
}

// 3. CSRF (same check as CsrfToken::verify(), answered as JSON for the page)
$submittedToken = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
if (!CsrfToken::validate(is_string($submittedToken) ? $submittedToken : null)) {
    support_fail(403, 'Your session token has expired. Refresh the page and try again.');
}

$username = (string) $_SESSION['username'];
// Nothing below writes to the session; release the lock so other tabs aren't held up.
session_write_close();

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_errno) {
    support_fail(503, 'The database is unavailable. Please try again shortly.');
}

try {
    if (!support_schema_ready($conn)) {
        support_fail(503, SUPPORT_NOT_SET_UP, ['not_set_up' => true]);
    }

    // 4. Role from the database, never from the browser
    $stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
    if (!$stmt) {
        throw new RuntimeException('prepare failed');
    }
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $userRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$userRow) {
        support_fail(401, 'Your account could not be found. Please sign in again.');
    }
    $role   = (string) ($userRow['role'] ?? '');
    $isBoss = support_is_boss($role);

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    switch ($action) {
        case 'create': {
            $v = support_validate_ticket($_POST);
            if ($v['errors']) {
                support_fail(422, 'Please fix the highlighted fields.', ['errors' => $v['errors']]);
            }
            $val = $v['values'];
            $stmt = $conn->prepare(
                'INSERT INTO support_tickets (username, subject, category, priority, message, status, page_url)
                 VALUES (?, ?, ?, ?, ?, \'open\', ?)'
            );
            if (!$stmt) {
                throw new RuntimeException('prepare failed');
            }
            $stmt->bind_param('ssssss', $username, $val['subject'], $val['category'], $val['priority'], $val['message'], $val['page_url']);
            if (!$stmt->execute()) {
                throw new RuntimeException('insert failed');
            }
            $id = (int) $stmt->insert_id;
            $stmt->close();
            support_respond(201, [
                'success'   => true,
                'message'   => "Ticket #$id sent. You'll see replies under My tickets.",
                'ticket_id' => $id,
            ]);
        }

        case 'list': {
            $filters = support_inbox_filters($_POST);
            support_respond(200, ['success' => true] + support_list($conn, $username, $isBoss, $filters));
        }

        case 'get':
        case 'reply':
        case 'status': {
            $id = support_ticket_id($_POST['ticket_id'] ?? null);
            if ($id === 0) {
                support_fail(400, 'Missing ticket number.');
            }
            $ticket = support_fetch_ticket($conn, $id);
            // Same answer whether the ticket doesn't exist or belongs to someone
            // else, so ticket numbers can't be probed.
            if (!$ticket || !support_can_access($username, $role, (string) $ticket['username'])) {
                support_fail(403, 'That ticket was not found, or it is not yours.');
            }

            if ($action === 'get') {
                support_respond(200, support_detail($conn, $ticket));
            }

            if ($action === 'reply') {
                $error = support_validate_reply($_POST['message'] ?? '');
                if ($error !== null) {
                    support_fail(422, $error, ['errors' => ['message' => $error]]);
                }
                $message   = support_clean_text($_POST['message']);
                $newStatus = support_status_after_reply((string) $ticket['status'], $role);

                $conn->begin_transaction();
                $stmt = $conn->prepare('INSERT INTO support_ticket_replies (ticket_id, username, message) VALUES (?, ?, ?)');
                if (!$stmt) {
                    throw new RuntimeException('prepare failed');
                }
                $stmt->bind_param('iss', $id, $username, $message);
                $ok = $stmt->execute();
                $stmt->close();
                // Always bump updated_at (ON UPDATE only fires when a value changes).
                $stmt = $conn->prepare('UPDATE support_tickets SET status = ?, updated_at = NOW() WHERE id = ?');
                if (!$stmt) {
                    throw new RuntimeException('prepare failed');
                }
                $stmt->bind_param('si', $newStatus, $id);
                $ok = $ok && $stmt->execute();
                $stmt->close();
                if (!$ok) {
                    $conn->rollback();
                    throw new RuntimeException('reply failed');
                }
                $conn->commit();

                support_notify($conn, 'reply', $ticket, $username, $message);
                $out = support_detail($conn, support_fetch_ticket($conn, $id) ?? $ticket);
                $out['message'] = $newStatus !== $ticket['status']
                    ? 'Reply sent. The ticket has been reopened.'
                    : 'Reply sent.';
                support_respond(200, $out);
            }

            // status
            if (!$isBoss) {
                support_fail(403, 'Only a boss can change a ticket’s status.');
            }
            $status = $_POST['status'] ?? null;
            if (!support_valid_status($status)) {
                support_fail(422, 'Choose a valid status.', ['errors' => ['status' => 'Choose a valid status.']]);
            }
            $stmt = $conn->prepare('UPDATE support_tickets SET status = ?, updated_at = NOW() WHERE id = ?');
            if (!$stmt) {
                throw new RuntimeException('prepare failed');
            }
            $stmt->bind_param('si', $status, $id);
            if (!$stmt->execute()) {
                throw new RuntimeException('status update failed');
            }
            $stmt->close();
            if ($status !== (string) $ticket['status']) {
                support_notify($conn, 'status', $ticket, $username, strtolower(support_label(support_statuses(), $status)));
            }
            $out = support_detail($conn, support_fetch_ticket($conn, $id) ?? $ticket);
            $out['message'] = 'Status changed to ' . support_label(support_statuses(), $status) . '.';
            support_respond(200, $out);
        }

        default:
            support_fail(400, 'Unknown action.');
    }
} catch (Throwable $e) {
    try {
        $conn->rollback(); // no-op unless a reply was half-written
    } catch (Throwable $ignored) {
    }
    error_log('process_support.php: ' . $e->getMessage());
    support_fail(500, 'Something went wrong on our side. Please try again.');
}
