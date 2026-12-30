<?php
session_start();
header('Content-Type: application/json');
require_once '../config/config.php';
require_once '../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/note_types.php';

// 1. Authentication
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

// 3. CSRF verification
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
$contactId  = isset($_POST['contact_id']) ? intval($_POST['contact_id']) : 0;
$noteId     = isset($_POST['note_id']) ? intval($_POST['note_id']) : 0; // > 0 = edit that note
$noteText   = trim($_POST['note']  ?? '');
$noteTitle  = trim($_POST['title'] ?? '');

if ($contactId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid contact ID']);
    exit();
}

if ($noteText === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Note cannot be empty']);
    exit();
}

if (mb_strlen($noteText) > 5000) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Note exceeds maximum length of 5000 characters']);
    exit();
}

// 5. Role-based ownership: staff can only add notes to their own contacts
$current_role = strtolower(trim((string) ($_SESSION['role'] ?? 'staff')));
$username     = $_SESSION['username'];

if ($current_role === 'staff') {
    $check = $conn->prepare("SELECT id FROM contacts WHERE id = ? AND assigned_user = ?");
    $check->bind_param("is", $contactId, $username);
    $check->execute();
    $check->store_result();
    if ($check->num_rows === 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access denied']);
        exit();
    }
    $check->close();
}

// 6a. Edit: same rules as adding (staff only on their own contacts), and the
//     note must belong to this contact. Its date and author stay as they were.
if ($noteId > 0) {
    $find = $conn->prepare('SELECT id FROM notes WHERE id = ? AND contact_id = ?');
    $find->bind_param('ii', $noteId, $contactId);
    $find->execute();
    $found = (bool) $find->get_result()->fetch_row();
    $find->close();
    if (!$found) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'That note no longer exists. Reload the page.']);
        exit();
    }
    $editTitle = $noteTitle !== '' ? $noteTitle : null;
    $stmt = $conn->prepare('UPDATE notes SET title = ?, content = ? WHERE id = ? AND contact_id = ?');
    $stmt->bind_param('ssii', $editTitle, $noteText, $noteId, $contactId);
    if (!$stmt->execute()) {
        error_log('notes UPDATE failed: ' . $stmt->error);
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'The note could not be saved. Please try again.']);
        exit();
    }
    $stmt->close();
    if (isset($_POST['note_type'])) {
        try {
            note_type_set($conn, $noteId, (int) $_POST['note_type']);
        } catch (Throwable $e) {
            error_log('update_note: note type: ' . $e->getMessage());
        }
    }
    echo json_encode(['success' => true, 'edited' => true]);
    exit();
}

// 6. Insert — `date` has DEFAULT current_timestamp() so we omit it.
//    Columns: contact_id, content, created_by
//    (title is nullable — we leave it NULL for plain notes)
$noteTitle  = $noteTitle !== '' ? $noteTitle : null;

$stmt = $conn->prepare(
    "INSERT INTO notes (contact_id, title, content, created_by) VALUES (?, ?, ?, ?)"
);
$stmt->bind_param("isss", $contactId, $noteTitle, $noteText, $username);
$success = $stmt->execute();

if (!$success) {
    error_log("notes INSERT failed: " . $stmt->error);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $stmt->error]);
    $stmt->close();
    exit();
}

$noteId = (int) $stmt->insert_id;
$stmt->close();

// Note type (Settings → Lists & tags). The note is saved either way; a
// problem with its type is only logged. Type 0 = none.
try {
    note_type_set($conn, $noteId, (int) ($_POST['note_type'] ?? 0));
} catch (Throwable $e) {
    error_log('update_note: note type: ' . $e->getMessage());
}

echo json_encode(['success' => true]);
?>