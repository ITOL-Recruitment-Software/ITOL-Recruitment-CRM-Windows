<?php
session_start();
header('Content-Type: application/json');

require_once '../config/config.php';
require_once '../middleware/CsrfToken.php';

// REMOVED: ini_set display_errors / error_reporting — corrupts JSON output.

// 1. Authentication — was completely missing in the original
if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not logged in']);
    exit();
}

// 2. Method check
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit();
}

// 3. CSRF verification — was completely missing in the original
$submittedToken = $_POST['csrf_token']
    ?? $_SERVER['HTTP_X_CSRF_TOKEN']
    ?? null;

try {
    CsrfToken::verify($submittedToken);
} catch (Exception $e) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid or missing CSRF token']);
    exit();
}

// 4. Input validation
$noteId = isset($_POST['note_id']) ? intval($_POST['note_id']) : 0;

if ($noteId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid note ID']);
    exit();
}

// 5. Ownership check — verify the note belongs to a contact that this user
//    is allowed to manage. Without this, any logged-in user can delete any
//    note in the system just by guessing an ID.
$current_role = strtolower(trim((string) ($_SESSION['role'] ?? 'staff')));
$username     = $_SESSION['username'];

if ($current_role === 'staff') {
    // Note must belong to a contact assigned to this user
    $check = $conn->prepare("
        SELECT n.id
        FROM notes n
        JOIN contacts c ON c.id = n.contact_id
        WHERE n.id = ?
          AND c.assigned_user = ?
    ");
    $check->bind_param("is", $noteId, $username);
    $check->execute();
    $check->store_result();

    if ($check->num_rows === 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access denied']);
        exit();
    }
    $check->close();
}

// 6. Delete — ownership confirmed above, safe to proceed
try {
    $stmt = $conn->prepare("DELETE FROM notes WHERE id = ?");
    $stmt->bind_param("i", $noteId);
    $result = $stmt->execute();
    $stmt->close();
    if ($result) {
        try {
            require_once __DIR__ . '/../includes/note_types.php';
            note_type_forget($conn, $noteId);
        } catch (Throwable $e) {
            error_log('delete_note: note type: ' . $e->getMessage());
        }
    }

    echo json_encode(['success' => $result]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'A server error occurred']);
}
?>