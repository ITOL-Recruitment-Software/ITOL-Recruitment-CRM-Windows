<?php
/**
 * Tasks JSON API (used by pages/tasks.php).
 *
 * POST only, signed-in users only, CSRF token required (csrf_token field or
 * X-CSRF-Token header). Every answer is JSON: {success: bool, message?: string, ...}.
 *
 * action=list             view=mine|all|done, assignee, priority, q, sort  → {tasks, summary, counts, today}
 * action=create           title, notes, assigned_to, contact_id, due_date, priority → {task}
 * action=update           task_id + the same fields                        → {task}
 * action=status           task_id, status=todo|in_progress|done            → {task}
 * action=delete           task_id                                          → {}
 * action=contacts_search  q                                                → {contacts: [{id, name, profile_id}]}
 *
 * Who can do what (checked here, never trusted from the browser):
 *  - The role is read from the users table.
 *  - A boss sees and manages every task and can assign to any active user.
 *  - Everyone else only sees and manages tasks assigned to them, and can only
 *    assign to themselves.
 *  - Staff may only link their own students (contacts.assigned_user); a student
 *    already on a task they are editing (e.g. linked by a boss) may stay.
 *  - Someone else's task answers 403 "not found or not yours".
 */

declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/departments.php';
require_once __DIR__ . '/../includes/tasks.php';
require_once __DIR__ . '/../includes/notifications.php';

function tasks_respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function tasks_fail(int $code, string $message, array $extra = []): never
{
    tasks_respond($code, ['success' => false, 'message' => $message] + $extra);
}

/**
 * Tell people about a task change (does nothing if notifications aren't set up).
 *  assigned: a task was given to someone else → tell them;
 *  done:     someone completed a task another person gave them → tell the giver.
 */
function tasks_notify(mysqli $conn, string $event, array $task, string $actor): void
{
    if (!function_exists('notify')) {
        return;
    }
    $title = (string) ($task['title'] ?? '');
    $contactId = isset($task['contact_id']) && (int) $task['contact_id'] > 0 ? (int) $task['contact_id'] : null;
    if ($event === 'assigned') {
        $bits = [];
        if (!empty($task['due_date'])) {
            $bits[] = 'Due ' . date('D j M', strtotime((string) $task['due_date']));
        }
        if (($task['priority'] ?? 'normal') !== 'normal') {
            $bits[] = tasks_label(tasks_priorities(), (string) $task['priority']) . ' priority';
        }
        if ($contactId !== null && isset($task['c_id'])) {
            $bits[] = 'Student: ' . tasks_contact_name($task['c_name'] ?? null, $task['c_surname'] ?? null, $contactId);
        }
        notify($conn, (string) $task['assigned_to'], 'task_assigned', $actor . ' gave you a task: ' . $title,
            $bits ? implode(' · ', $bits) : null, 'tasks.php', $contactId, $actor);
    } elseif ($event === 'done') {
        $creator = (string) ($task['created_by'] ?? '');
        if ($creator !== '' && $creator !== (string) $task['assigned_to']) {
            notify($conn, $creator, 'task_completed', $actor . ' completed: ' . $title, null, 'tasks.php', $contactId, $actor);
        }
    }
}

/** 422 with per-field errors, for the popup. */
function tasks_invalid(array $errors): never
{
    tasks_fail(422, 'Please fix the highlighted fields.', ['errors' => $errors]);
}

// 1. Signed in
if (!isset($_SESSION['username']) || !is_string($_SESSION['username']) || $_SESSION['username'] === '') {
    tasks_fail(401, 'Your session has ended. Please sign in again.');
}

// 2. POST only
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    tasks_fail(405, 'Method not allowed.');
}

// 3. CSRF
$submittedToken = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
if (!CsrfToken::validate(is_string($submittedToken) ? $submittedToken : null)) {
    tasks_fail(403, 'Your session token has expired. Refresh the page and try again.');
}

$username = (string) $_SESSION['username'];
// Nothing below writes to the session; release the lock so other tabs aren't held up.
session_write_close();

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_errno) {
    tasks_fail(503, 'The database is unavailable. Please try again shortly.');
}

try {
    if (!crm_table_exists($conn, 'tasks')) {
        tasks_fail(503, TASKS_NOT_SET_UP, ['not_set_up' => true]);
    }
    if (!crm_tasks_ready($conn)) {
        error_log('process_tasks.php: tasks table is missing columns: ' . implode(', ', crm_tasks_missing_columns($conn)));
        tasks_fail(503, TASKS_OLD_TABLE, ['not_set_up' => true]);
    }

    // 4. Role from the database, never from the browser
    $role = tasks_user_role($conn, $username);
    if ($role === null) {
        tasks_fail(401, 'Your account could not be found. Please sign in again.');
    }
    $isBoss = tasks_is_boss($role);
    $today  = tasks_today();

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    /**
     * Validate the popup fields and every permission rule behind them.
     * $existing is the task being edited (null when creating).
     */
    $checkFields = static function (?array $existing) use ($conn, $username, $role): array {
        $v = tasks_validate($_POST, $username);
        $errors = $v['errors'];
        $val = $v['values'];

        if (!isset($errors['assigned_to'])) {
            $unchanged = $existing !== null && hash_equals((string) $existing['assigned_to'], $val['assigned_to']);
            if (!$unchanged) {
                if (!tasks_can_assign($username, $role, $val['assigned_to'])) {
                    $errors['assigned_to'] = 'You can only add tasks to your own list.';
                } elseif (!tasks_user_is_active($conn, $val['assigned_to'])) {
                    $errors['assigned_to'] = 'Choose an active team member.';
                }
            }
        }

        if (!isset($errors['contact_id']) && $val['contact_id'] !== null) {
            $unchanged = $existing !== null && (int) ($existing['contact_id'] ?? 0) === $val['contact_id'];
            if (!$unchanged) {
                $contact = tasks_fetch_contact($conn, $val['contact_id']);
                // Same answer whether the student doesn't exist or isn't theirs.
                if (!$contact || !tasks_can_link_contact($username, $role, $contact['assigned_user'] ?? null)) {
                    $errors['contact_id'] = 'Choose one of your students from the list.';
                }
            }
        }

        if ($errors) {
            tasks_invalid($errors);
        }
        return $val;
    };

    switch ($action) {
        case 'list': {
            $filters = tasks_filters($_POST, $isBoss);
            tasks_respond(200, ['success' => true] + tasks_list($conn, $username, $isBoss, $filters, $today));
        }

        case 'contacts_search': {
            $q = tasks_clean_text($_POST['q'] ?? '');
            $q = mb_substr(preg_replace('/\s+/u', ' ', $q) ?? '', 0, TASKS_SEARCH_MAX, 'UTF-8');
            tasks_respond(200, ['success' => true, 'contacts' => tasks_search_contacts($conn, $username, $role, $q)]);
        }

        case 'create': {
            $val = $checkFields(null);
            $id = tasks_exec(
                $conn,
                "INSERT INTO tasks (title, notes, assigned_to, created_by, contact_id, due_date, priority, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'todo')",
                'ssssiss',
                [$val['title'], $val['notes'], $val['assigned_to'], $username, $val['contact_id'], $val['due_date'], $val['priority']]
            );
            $task = tasks_fetch($conn, $id);
            if ($task && $val['assigned_to'] !== $username) {
                tasks_notify($conn, 'assigned', $task, $username);
            }
            tasks_respond(201, [
                'success' => true,
                'message' => $val['assigned_to'] === $username ? 'Task added.' : 'Task added to ' . $val['assigned_to'] . '’s list.',
                'task'    => $task ? tasks_out($task, $today) : null,
            ]);
        }

        case 'update':
        case 'status':
        case 'delete': {
            $id = tasks_id($_POST['task_id'] ?? null);
            if ($id === 0) {
                tasks_fail(400, 'Missing task number.');
            }
            $task = tasks_fetch($conn, $id);
            // Same answer whether the task doesn't exist or belongs to someone else.
            if (!$task || !tasks_can_manage($username, $role, (string) $task['assigned_to'])) {
                tasks_fail(403, 'That task was not found, or it is not yours.');
            }

            if ($action === 'delete') {
                tasks_exec($conn, 'DELETE FROM tasks WHERE id = ?', 'i', [$id]);
                tasks_respond(200, ['success' => true, 'message' => 'Task deleted.', 'task_id' => $id]);
            }

            if ($action === 'status') {
                $status = $_POST['status'] ?? null;
                if (!tasks_valid_status($status)) {
                    tasks_fail(422, 'Choose a valid status.', ['errors' => ['status' => 'Choose a valid status.']]);
                }
                $completedAt = tasks_completed_at($status, (string) $task['status'], $task['completed_at'] ?? null, date('Y-m-d H:i:s'));
                tasks_exec(
                    $conn,
                    'UPDATE tasks SET status = ?, completed_at = ?, updated_at = NOW() WHERE id = ?',
                    'ssi',
                    [$status, $completedAt, $id]
                );
                $fresh = tasks_fetch($conn, $id) ?? $task;
                if ($status === 'done' && $task['status'] !== 'done') {
                    tasks_notify($conn, 'done', $fresh, $username);
                }
                $messages = ['done' => 'Task completed.', 'todo' => 'Task reopened.', 'in_progress' => 'Marked as in progress.'];
                tasks_respond(200, [
                    'success' => true,
                    'message' => $status === 'todo' && $task['status'] !== 'done' ? 'Marked as to do.' : $messages[$status],
                    'task'    => tasks_out($fresh, $today),
                ]);
            }

            // update
            $val = $checkFields($task);
            tasks_exec(
                $conn,
                'UPDATE tasks SET title = ?, notes = ?, assigned_to = ?, contact_id = ?, due_date = ?, priority = ?, updated_at = NOW()
                  WHERE id = ?',
                'sssissi',
                [$val['title'], $val['notes'], $val['assigned_to'], $val['contact_id'], $val['due_date'], $val['priority'], $id]
            );
            $fresh = tasks_fetch($conn, $id) ?? $task;
            if ($val['assigned_to'] !== (string) $task['assigned_to'] && $val['assigned_to'] !== $username) {
                tasks_notify($conn, 'assigned', $fresh, $username);
            }
            tasks_respond(200, ['success' => true, 'message' => 'Task saved.', 'task' => tasks_out($fresh, $today)]);
        }

        default:
            tasks_fail(400, 'Unknown action.');
    }
} catch (Throwable $e) {
    error_log('process_tasks.php: ' . $e->getMessage());
    tasks_fail(500, 'Something went wrong on our side. Please try again.');
}
