<?php
session_start();
header('Content-Type: application/json');
require_once '../config/config.php';
require_once '../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/uploads.php';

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
$fileId = isset($_POST['file_id']) ? intval($_POST['file_id']) : 0;
if ($fileId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid file ID']);
    exit();
}

$username     = $_SESSION['username'];
$current_role = $_SESSION['role'] ?? 'staff';

// 5. Fetch the file record so we know the path and can check ownership
$stmt = $conn->prepare("SELECT f.id, f.file_path, f.file_name, f.contact_id, c.assigned_user
                        FROM files f
                        JOIN contacts c ON c.id = f.contact_id
                        WHERE f.id = ?");
$stmt->bind_param("i", $fileId);
$stmt->execute();
$file = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$file) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'File not found']);
    exit();
}

// 6. Role-based access: staff can only delete files on their own contacts
if ($current_role === 'staff' && $file['assigned_user'] !== $username) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access denied']);
    exit();
}

// 7. Delete the physical file from disk
//    add_file.php stores paths relative to actions/ ("uploads/contact_N/...");
//    older records may be relative to the web root. crm_upload_physical_path()
//    resolves both and only returns files inside an uploads folder.
$physicalPath = crm_upload_physical_path((string) $file['file_path']);

if ($physicalPath === null) {
    error_log("delete_file: file {$fileId} not found on disk ({$file['file_path']}); removing DB record only");
} elseif (!unlink($physicalPath)) {
    error_log("delete_file: could not unlink {$physicalPath}");
    // Non-fatal — still remove the DB record so the UI stays clean.
}

// 8. Delete the DB record
$del = $conn->prepare("DELETE FROM files WHERE id = ?");
$del->bind_param("i", $fileId);
$success = $del->execute();
$del->close();

if ($success) {
    // Forget it as a CV version, if it was one (includes/cv_versions.php).
    require_once __DIR__ . '/../includes/cv_versions.php';
    cv_forget_file($conn, $fileId);
    echo json_encode(['success' => true]);
} else {
    error_log("delete_file: DB delete failed for file id {$fileId}: " . $conn->error);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database error']);
}
?>