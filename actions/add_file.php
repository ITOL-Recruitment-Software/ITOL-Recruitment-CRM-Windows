<?php
session_start();
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
require_once '../config/config.php';
require_once '../middleware/CsrfToken.php';
// ==========================================
// ERRORS ARE LOGGED, NOT SHOWN TO THE BROWSER
// ==========================================
ini_set('display_errors', '0');
// ==========================================
// AUTHENTICATION
// ==========================================
if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not logged in']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}
// ==========================================
// CSRF VERIFICATION (contact_preview.php already sends csrf_token)
// ==========================================
$submittedToken = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
if (!CsrfToken::validate(is_string($submittedToken) ? $submittedToken : null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid or missing CSRF token']);
    exit;
}
// ==========================================
// CHECK INPUTS
// ==========================================
$contact_id = $_POST['contact_id'] ?? null;
if (!$contact_id || !isset($_FILES['file'])) {
    echo json_encode(['success' => false, 'error' => 'Missing contact ID or file']);
    exit;
}
$contact_id = intval($contact_id);
$file = $_FILES['file'];
// ==========================================
// CHECK THE CONTACT EXISTS
// ==========================================
$check = $conn->prepare("SELECT id FROM contacts WHERE id = ?");
if (!$check) {
    error_log('add_file: contact lookup prepare failed: ' . $conn->error);
    echo json_encode(['success' => false, 'error' => 'Database error']);
    exit;
}
$check->bind_param("i", $contact_id);
$check->execute();
$contactExists = (bool) $check->get_result()->fetch_assoc();
$check->close();
if ($contact_id <= 0 || !$contactExists) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Contact not found']);
    exit;
}
// Staff can only add files to contacts assigned to them (same rule as delete_file.php)
if (($_SESSION['role'] ?? 'staff') === 'staff') {
    $username = $_SESSION['username'];
    $check = $conn->prepare("SELECT id FROM contacts WHERE id = ? AND assigned_user = ?");
    $check->bind_param("is", $contact_id, $username);
    $check->execute();
    $check->store_result();
    if ($check->num_rows === 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access denied']);
        exit;
    }
    $check->close();
}
// ==========================================
// CHECK FILE UPLOAD STATUS
// ==========================================
if (!is_array($file) || !isset($file['error']) || is_array($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
    $code = is_array($file) && isset($file['error']) && !is_array($file['error']) ? $file['error'] : 'invalid';
    echo json_encode(['success' => false, 'error' => 'Upload error code: ' . $code]);
    exit;
}
// ==========================================
// VALIDATE FILE TYPE AND SIZE
// ==========================================
$allowedTypes = [ "pdf", "jpg", "jpeg", "png", "doc", "docx", "xls", "xlsx",
    "ppt", "pptx", "txt", "csv", "gif", "bmp", "tif", "tiff",
    "odt", "ods", "odp", "rtf", "mdb", "accdb",
    "json", "zip", "rar"];
// html, htm and xml were removed: opened from the CRM they could run
// scripts with the logged-in user's session (stored XSS).
$maxSize = 500 * 1024 * 1024; // 500 MB limit
$filename = basename($file['name']);
$fileExt = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
if (!in_array($fileExt, $allowedTypes)) {
    echo json_encode(['success' => false, 'error' => 'Invalid file type. Allowed: ' . implode(', ', $allowedTypes)]);
    exit;
}
if ($file['size'] > $maxSize) {
    echo json_encode(['success' => false, 'error' => 'File too large. Max size is ' . round($maxSize / 1024 / 1024) . 'MB']);
    exit;
}
// ==========================================
// CREATE UPLOAD DIRECTORY
// ==========================================
// Stored path stays "uploads/contact_N/..." (relative to actions/) so
// existing records keep working; the physical folder is resolved from __DIR__.
$uploadDir = "uploads/contact_$contact_id/";
$physicalDir = __DIR__ . '/' . $uploadDir;
if (!is_dir($physicalDir)) {
    if (!mkdir($physicalDir, 0755, true)) {
        echo json_encode(['success' => false, 'error' => 'Failed to create upload directory']);
        exit;
    }
}
// ==========================================
// SANITIZE AND MOVE FILE
// ==========================================
$cleanName = preg_replace('/[^a-zA-Z0-9_\.\-\s]/', '_', $filename); // Replace weird characters
$cleanName = str_replace(["'", ' ', " "], '_', $cleanName); // Remove single, double, and back quotes
$cleanName = trim($cleanName); // Remove spaces at ends
$targetPath = $uploadDir . time() . '_' . $cleanName;
if (!move_uploaded_file($file['tmp_name'], __DIR__ . '/' . $targetPath)) {
    echo json_encode(['success' => false, 'error' => 'Failed to move uploaded file']);
    exit;
}
// ==========================================
// INSERT FILE RECORD
// ==========================================
// Check your table: Ensure these 4 columns exist exactly as named here
$stmt = $conn->prepare("
    INSERT INTO files (contact_id, file_name, file_path, file_size, uploaded_at)
    VALUES (?, ?, ?, ?, NOW())
");
if (!$stmt) {
    error_log('add_file: prepare failed: ' . $conn->error);
    echo json_encode(['success' => false, 'error' => 'Database error']);
    exit;
}
// "i" (int) for contact_id, "s" (string) for name, "s" (string) for path, "i" (int) for size
$stmt->bind_param("issi", $contact_id, $cleanName, $targetPath, $file['size']);
if ($stmt->execute()) {
    $newFileId = (int) $stmt->insert_id;
    $cvVersion = null;
    // "This is a CV" ticked: add it as the student's newest CV version (includes/cv_versions.php).
    if (!empty($_POST['is_cv'])) {
        try {
            require_once __DIR__ . '/../includes/cv_versions.php';
            $cvVersion = cv_mark($conn, (int) $contact_id, $newFileId, (string) ($_SESSION['username'] ?? ''));
        } catch (Throwable $e) {
            error_log('add_file: cv version: ' . $e->getMessage());
        }
    }
    echo json_encode(['success' => true, 'message' => 'File saved to database', 'file_id' => $newFileId, 'cv_version' => $cvVersion]);
} else {
    error_log('add_file: insert failed: ' . $stmt->error);
    echo json_encode(['success' => false, 'error' => 'Database error']);
}
$stmt->close();
$conn->close();
exit;
?>