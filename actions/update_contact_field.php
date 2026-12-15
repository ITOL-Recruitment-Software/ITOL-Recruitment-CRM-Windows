<?php
session_start();
header('Content-Type: application/json');

require_once '../config/config.php';
// require_once '../middleware/CsrfToken.php';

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
/* $submittedToken = $input['csrf_token']
    ?? $_SERVER['HTTP_X_CSRF_TOKEN']
    ?? null;
*/
/*try {
    CsrfToken::verify($submittedToken);
} catch (Exception $e) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid or missing CSRF token']);
    exit();
}
*/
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

            if ($type === 'placed_transitioned') {
                // This column stores a string 'Placed'/'Pending' rather than a boolean
                $status = ($val === 1) ? 'Placed' : 'Pending';
                $stmt   = $conn->prepare("UPDATE contacts SET placed_transitioned = ? WHERE id = ?");
                $stmt->bind_param("si", $status, $id);
            } else {
                $stmt = $conn->prepare("UPDATE contacts SET $type = ? WHERE id = ?");
                $stmt->bind_param("ii", $val, $id);
            }

            $response['success'] = $stmt->execute();
            $stmt->close();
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

            $stmt = $conn->prepare("UPDATE contacts SET $field = ? WHERE id = ?");
            $stmt->bind_param("si", $value, $id);
            $response['success'] = $stmt->execute();
            $stmt->close();
            break;

        case 'update_placement':
            $date = trim($input['placement_date'] ?? '');

            // Validate date format before writing to DB
            $parsed = DateTime::createFromFormat('Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                http_response_code(400);
                $response['error'] = 'Invalid placement date format (expected YYYY-MM-DD)';
                break;
            }

            $stmt = $conn->prepare("UPDATE contacts SET placement_date = ? WHERE id = ?");
            $stmt->bind_param("si", $date, $id);
            $response['success'] = $stmt->execute();
            $stmt->close();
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