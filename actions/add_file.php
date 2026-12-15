<?php
session_start();
header('Content-Type: application/json');
require_once '../config/config.php';
// ==========================================
// DEBUG MODE (Turn off in production)
// ==========================================
error_reporting(E_ALL);
ini_set('display_errors', 1);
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
// CHECK FILE UPLOAD STATUS
// ==========================================
if ($file['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['success' => false, 'error' => 'Upload error code: ' . $file['error']]);
    exit;
}
// ==========================================
// VALIDATE FILE TYPE AND SIZE
// ==========================================
$allowedTypes = [ "pdf", "jpg", "jpeg", "png", "doc", "docx", "xls", "xlsx",
    "ppt", "pptx", "txt", "csv", "gif", "bmp", "tif", "tiff",
    "odt", "ods", "odp", "rtf", "mdb", "accdb", "html", "htm",
    "xml", "json", "zip", "rar"];
$maxSize = 500 * 1024 * 1024; // 500 MB limit
$filename = basename($file['name']);
$fileExt = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
if (!in_array($fileExt, $allowedTypes)) {
    echo json_encode(['success' => false, 'error' => 'Invalid file type. Allowed: ' . implode(', ', $allowedTypes)]);
    exit;
}
if ($file['size'] > $maxSize) {
    echo json_encode(['success' => false, 'error' => 'File too large. Max size is 10MB']);
    exit;
}
// ==========================================
// CREATE UPLOAD DIRECTORY
// ==========================================
$uploadDir = "uploads/contact_$contact_id/";
if (!is_dir($uploadDir)) {
    if (!mkdir($uploadDir, 0777, true)) {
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
if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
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
    echo json_encode(['success' => false, 'error' => 'Database prepare error: ' . $conn->error]);
    exit;
}
// "i" (int) for contact_id, "s" (string) for name, "s" (string) for path, "i" (int) for size
$stmt->bind_param("issi", $contact_id, $cleanName, $targetPath, $file['size']);
if ($stmt->execute()) {
    echo json_encode(['success' => true, 'message' => 'File saved to database']);
} else {
    echo json_encode(['success' => false, 'error' => 'Execute failed: ' . $stmt->error]);
}
$stmt->close();
$conn->close();
exit;
?>