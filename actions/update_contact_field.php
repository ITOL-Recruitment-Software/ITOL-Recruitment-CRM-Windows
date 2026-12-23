<?php
session_start();
header('Content-Type: application/json');

require_once '../config/config.php';
require_once '../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/required_fields.php';

// REMOVED: mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT) used for
// debugging — in production this causes SQL errors to throw uncaught exceptions
// that may leak schema details into the JSON error response.
// Keep it in local dev only, behind an environment flag if needed.

// 1. Authentication
if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

// 2. Method check
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit();
}

// 3. Parse JSON body
$input  = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON body']);
    exit();
}

// 4. CSRF — token comes from the JSON body OR the custom header.
//    contact_preview.php sends it as the X-CSRF-Token header for this endpoint,
//    so the header fallback is what actually fires here.
$submittedToken = $input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
if (!CsrfToken::validate(is_string($submittedToken) ? $submittedToken : null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Your session token has expired. Refresh the page and try again.']);
    exit();
}

/**
 * A placement date from the browser: YYYY-MM-DD, from 2000 up to a year ahead.
 * Returns the date, or null with $error set.
 */
function placement_date_or_error(string $date, ?string &$error): ?string
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        $error = 'Enter the placement date as a full date.';
        return null;
    }
    if ($date < '2000-01-01' || $date > date('Y-m-d', strtotime('+1 year'))) {
        $error = 'The placement date must be between 2000 and a year from today.';
        return null;
    }
    return $date;
}

// 5. Common input extraction
$action = $input['action'] ?? '';
$id     = intval($input['id'] ?? 0);

if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid ID']);
    exit();
}

// 6. Role-based ownership check — staff may only modify their own contacts
$current_role = $_SESSION['role'] ?? 'staff';
$username     = $_SESSION['username'];

if ($current_role === 'staff') {
    $check = $conn->prepare("SELECT id FROM contacts WHERE id = ? AND assigned_user = ?");
    $check->bind_param("is", $id, $username);
    $check->execute();
    $check->store_result();
    if ($check->num_rows === 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access denied']);
        exit();
    }
    $check->close();
}

// 7. Action dispatch
try {
    $response = ['success' => false];

    switch ($action) {

        case 'toggle_status':
            $type = $input['type'] ?? '';
            $val  = intval($input['value'] ?? 0);

            $allowed = ['active', 'opted_out', 'placed_transitioned', 'defaulter', 'NoContact'];

            if (!in_array($type, $allowed, true)) {
                http_response_code(400);
                $response['error'] = 'Invalid column';
                break;
            }

            // Whitelist the value too — only 0 or 1 are valid toggle states
            if (!in_array($val, [0, 1], true)) {
                http_response_code(400);
                $response['error'] = 'Invalid value';
                break;
            }

            if ($type === 'placed_transitioned' && $val === 1) {
                // Marking as placed records the placement date: the date chosen in the
                // popup, else the one already saved, else today.
                $chosen = trim((string) ($input['placement_date'] ?? ''));
                $date = null;
                if ($chosen !== '') {
                    $err = null;
                    $date = placement_date_or_error($chosen, $err);
                    if ($date === null) {
                        http_response_code(422);
                        $response['error'] = $err;
                        break;
                    }
                }
                // Required details before Placed (Settings → Lists & tags). Nothing ticked = no check.
                $rules = req_rules($conn);
                if ($rules['save'] || $rules['placed']) {
                    $row = $conn->prepare('SELECT * FROM contacts WHERE id = ?');
                    $row->bind_param('i', $id);
                    $row->execute();
                    $current = $row->get_result()->fetch_assoc() ?: [];
                    $row->close();
                    $missing = req_missing($rules, 'placed', $current, cf_values_for_contact($conn, (int) $id), cf_fields($conn));
                    if ($missing) {
                        http_response_code(422);
                        $response['error'] = req_message($missing, 'Before marking as placed, fill in');
                        break;
                    }
                }
                $stmt = $conn->prepare(
                    "UPDATE contacts SET placed_transitioned = 'Placed',
                            placement_date = COALESCE(?, placement_date, CURDATE())
                      WHERE id = ?"
                );
                $stmt->bind_param("si", $date, $id);
            } elseif ($type === 'placed_transitioned') {
                // This column stores a string 'Placed'/'Pending' rather than a boolean.
                // The placement date is kept, so re-marking as placed restores it.
                $stmt = $conn->prepare("UPDATE contacts SET placed_transitioned = 'Pending' WHERE id = ?");
                $stmt->bind_param("i", $id);
            } else {
                $stmt = $conn->prepare("UPDATE contacts SET $type = ? WHERE id = ?");
                $stmt->bind_param("ii", $val, $id);
            }

            $response['success'] = $stmt->execute();
            $stmt->close();

            // Tell the student's advisor (if someone else did it) and the bosses.
            if ($response['success'] && $type === 'placed_transitioned' && $val === 1 && function_exists('notify_student_placed')) {
                notify_student_placed($conn, $id, (string) $username);
            }
            break;

        case 'update_field':
            $field = $input['field'] ?? '';
            $value = $input['value'] ?? '';

            // Whitelist every field that may be updated via this action
            $allowed_fields = ['job_title', 'address', 'phone', 'email', 'company', 'course'];

            if (!in_array($field, $allowed_fields, true)) {
                http_response_code(400);
                $response['error'] = 'Invalid field';
                break;
            }

            // A detail required to save (Settings → Lists & tags) can be changed but not emptied.
            if (req_is_empty($field, $value) && in_array('contact:' . $field, req_rules($conn)['save'], true)) {
                http_response_code(422);
                $response['error'] = REQ_CONTACT_FIELDS[$field] . ' is required, so it can\'t be left empty.';
                break;
            }

            $stmt = $conn->prepare("UPDATE contacts SET $field = ? WHERE id = ?");
            $stmt->bind_param("si", $value, $id);
            $response['success'] = $stmt->execute();
            $stmt->close();
            break;

        case 'update_placement':
            // Change the date of an existing placement by hand
            $err  = null;
            $date = placement_date_or_error(trim((string) ($input['placement_date'] ?? '')), $err);
            if ($date === null) {
                http_response_code(422);
                $response['error'] = $err;
                break;
            }

            $stmt = $conn->prepare("UPDATE contacts SET placement_date = ? WHERE id = ? AND placed_transitioned = 'Placed'");
            $stmt->bind_param("si", $date, $id);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();

            if ($changed === 0) {
                // Either the date was already this, or the contact isn't placed
                $chk = $conn->prepare("SELECT placed_transitioned FROM contacts WHERE id = ?");
                $chk->bind_param("i", $id);
                $chk->execute();
                $row = $chk->get_result()->fetch_assoc();
                $chk->close();
                if (!$row) {
                    http_response_code(404);
                    $response['error'] = 'Contact not found.';
                    break;
                }
                if ($row['placed_transitioned'] !== 'Placed') {
                    http_response_code(409);
                    $response['error'] = 'Mark the student as placed first.';
                    break;
                }
            }
            $response['success'] = true;
            $response['placement_date'] = $date;
            $response['label'] = date('j F Y', strtotime($date));
            break;

        default:
            http_response_code(400);
            $response['error'] = 'Unknown action';
            break;
    }

    echo json_encode($response);

} catch (Exception $e) {
    http_response_code(500);
    // Return a generic message in production — don't leak $e->getMessage()
    // which may contain table/column names from SQL errors.
    echo json_encode(['success' => false, 'error' => 'A server error occurred']);
}

$conn->close();
?>