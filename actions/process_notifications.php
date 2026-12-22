<?php
/**
 * Notifications JSON API (the bell in the top bar and pages/notifications.php).
 *
 * POST only, signed-in users only, CSRF token required (csrf_token field or
 * X-CSRF-Token header). Every answer is JSON: {success: bool, message?: string, ...}.
 *
 * action=list            tab=all|unread|students|tasks|support|messages|system, page, limit
 *                        → {items, unread, counts, page, has_more}
 *                        (also runs the reminder sweep, at most every 15 minutes)
 * action=mark_read       ids (array or "1,2") or id      → {unread, counts, changed}
 * action=mark_all_read   [tab]                           → {unread, counts, changed}
 * action=delete          ids or id                       → {unread, counts, removed}
 * action=clear_read                                      → {unread, counts, removed}
 * action=prefs_get                                       → {prefs}
 * action=prefs_save      prefs[type]=0|1                 → {prefs}
 *
 * Everyone only ever sees and changes their own notifications: every query is
 * limited to the signed-in username. Ids that aren't theirs answer 403.
 */

declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/departments.php';
require_once __DIR__ . '/../includes/notifications.php';

function notif_respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function notif_fail(int $code, string $message, array $extra = []): never
{
    notif_respond($code, ['success' => false, 'message' => $message] + $extra);
}

// 1. Signed in
if (!isset($_SESSION['username']) || !is_string($_SESSION['username']) || $_SESSION['username'] === '') {
    notif_fail(401, 'Your session has ended. Please sign in again.');
}

// 2. POST only
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    notif_fail(405, 'Method not allowed.');
}

// 3. CSRF
$submittedToken = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
if (!CsrfToken::validate(is_string($submittedToken) ? $submittedToken : null)) {
    notif_fail(403, 'Your session token has expired. Refresh the page and try again.');
}

$username = (string) $_SESSION['username'];
$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

// The sweep remembers its last run in the session, so decide now, then release
// the session lock so other tabs aren't held up.
$sweep = $action === 'list' && notify_sweep_due(
    is_int($_SESSION[NOTIFY_SESSION_KEY] ?? null) ? $_SESSION[NOTIFY_SESSION_KEY] : null,
    time()
);
if ($sweep) {
    $_SESSION[NOTIFY_SESSION_KEY] = time();
}
session_write_close();

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_errno) {
    notif_fail(503, 'The database is unavailable. Please try again shortly.');
}

try {
    if (!notify_ready($conn)) {
        notif_fail(503, NOTIFY_NOT_SET_UP, ['not_set_up' => true]);
    }

    // 4. The account must exist; the role (for team summaries) comes from the database.
    $role = notify_user_role($conn, $username);
    if ($role === null) {
        notif_fail(401, 'Your account could not be found. Please sign in again.');
    }

    $state = static function () use ($conn, $username): array {
        $counts = notify_counts($conn, $username);
        return ['unread' => $counts['unread'], 'counts' => $counts];
    };

    /** Ids from the request that belong to this user; 403 when none do. */
    $ownedIds = static function () use ($conn, $username): array {
        $ids = notify_ids($_POST['ids'] ?? ($_POST['id'] ?? null));
        if (!$ids) {
            notif_fail(422, 'Choose a notification.', ['errors' => ['ids' => 'Choose a notification.']]);
        }
        $owned = notify_owned_ids($conn, $username, $ids);
        if (!$owned) {
            // Same answer whether it doesn't exist or belongs to someone else.
            notif_fail(403, 'That notification was not found, or it is not yours.');
        }
        return $owned;
    };

    switch ($action) {
        case 'list': {
            if ($sweep) {
                notify_sweep($conn, $username, $role);
            }
            $filters = notify_filters($_POST);
            notif_respond(200, ['success' => true] + notify_list($conn, $username, $filters));
        }

        case 'mark_read': {
            $changed = notify_mark_read($conn, $username, $ownedIds());
            notif_respond(200, ['success' => true, 'changed' => $changed] + $state());
        }

        case 'mark_all_read': {
            $tab = notify_filters($_POST)['tab'];
            $changed = notify_mark_all_read($conn, $username, $tab);
            notif_respond(200, [
                'success' => true,
                'changed' => $changed,
                'message' => $changed === 0 ? 'Nothing unread.' : ($changed === 1 ? '1 notification marked as read.' : $changed . ' notifications marked as read.'),
            ] + $state());
        }

        case 'delete': {
            $removed = notify_delete($conn, $username, $ownedIds());
            notif_respond(200, ['success' => true, 'removed' => $removed, 'message' => 'Notification removed.'] + $state());
        }

        case 'clear_read': {
            $removed = notify_clear_read($conn, $username);
            notif_respond(200, [
                'success' => true,
                'removed' => $removed,
                'message' => $removed === 0 ? 'No read notifications to clear.' : ($removed === 1 ? '1 read notification cleared.' : $removed . ' read notifications cleared.'),
            ] + $state());
        }

        case 'prefs_get': {
            notif_respond(200, ['success' => true, 'prefs' => notify_prefs_get($conn, $username)]);
        }

        case 'prefs_save': {
            if (!notify_prefs_ready($conn)) {
                notif_fail(503, NOTIFY_NOT_SET_UP, ['not_set_up' => true]);
            }
            $changes = notify_prefs_from_input($_POST['prefs'] ?? null);
            if (!$changes) {
                notif_fail(422, 'Nothing to save.', ['errors' => ['prefs' => 'Nothing to save.']]);
            }
            notify_prefs_save($conn, $username, $changes);
            notif_respond(200, ['success' => true, 'message' => 'Preferences saved.', 'prefs' => notify_prefs_get($conn, $username)]);
        }

        default:
            notif_fail(400, 'Unknown action.');
    }
} catch (Throwable $e) {
    error_log('process_notifications.php: ' . $e->getMessage());
    notif_fail(500, 'Something went wrong on our side. Please try again.');
}
