<?php
/**
 * Serve an uploaded candidate file to a logged-in user.
 *
 * Used by pages/contact_preview.php instead of linking to the stored
 * path directly (those relative links resolved to /pages/uploads/...).
 * Access matches contact_preview.php: any logged-in user.
 */
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/uploads.php';

header('X-Content-Type-Options: nosniff');

if (!isset($_SESSION['username'])) {
    http_response_code(401);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not logged in.');
}

// Release the session lock so other CRM requests are not blocked while
// a large file downloads.
session_write_close();

$fileId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($fileId <= 0) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Invalid file ID.');
}

$stmt = $conn->prepare('SELECT file_name, file_path FROM files WHERE id = ?');
if (!$stmt) {
    error_log('download_file: prepare failed: ' . $conn->error);
    http_response_code(500);
    exit;
}
$stmt->bind_param('i', $fileId);
$stmt->execute();
$file = $stmt->get_result()->fetch_assoc();
$stmt->close();

$physicalPath = $file ? crm_upload_physical_path((string) $file['file_path']) : null;
if ($physicalPath === null) {
    if ($file) {
        error_log("download_file: file {$fileId} not found on disk ({$file['file_path']})");
    }
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('File not found.');
}

$downloadName = (string) ($file['file_name'] ?: basename($physicalPath));
$extension    = strtolower(pathinfo($downloadName, PATHINFO_EXTENSION));
$inline       = crm_upload_is_inline($downloadName);
$contentType  = CRM_UPLOAD_INLINE_TYPES[$extension] ?? 'application/octet-stream';
$asciiName    = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName);

header('Content-Type: ' . $contentType);
header(sprintf(
    "Content-Disposition: %s; filename=\"%s\"; filename*=UTF-8''%s",
    $inline ? 'inline' : 'attachment',
    $asciiName,
    rawurlencode($downloadName)
));
header('Content-Length: ' . filesize($physicalPath));
header('Cache-Control: private, no-store');

readfile($physicalPath);
exit;
