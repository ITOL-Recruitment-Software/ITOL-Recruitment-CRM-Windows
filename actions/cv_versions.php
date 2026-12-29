<?php
/**
 * CV versions on the student page (includes/cv_versions.php).
 *
 * POST op=mark|current|unmark, contact_id, file_id, csrf_token
 *   mark    - make an uploaded file the student's newest CV version (and current)
 *   current - make one of their CVs the current one (the ATS check loads it first)
 *   unmark  - stop treating the file as a CV (the file stays)
 *
 * Same rule as uploading files: staff only on students assigned to them.
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/cv_versions.php';

$fail = static function (int $status, string $error): void {
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $error]);
    exit;
};

if (!isset($_SESSION['username'])) {
    $fail(401, 'Not logged in');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $fail(405, 'Invalid request method');
}
try {
    CsrfToken::verify($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
} catch (Exception $e) {
    $fail(403, 'Invalid or missing CSRF token');
}
$username = (string) $_SESSION['username'];
$role = strtolower(trim((string) ($_SESSION['role'] ?? 'staff')));
session_write_close();

$op = (string) ($_POST['op'] ?? '');
$contactId = (int) ($_POST['contact_id'] ?? 0);
$fileId = (int) ($_POST['file_id'] ?? 0);
if (!in_array($op, ['mark', 'current', 'unmark'], true) || $contactId <= 0 || $fileId <= 0) {
    $fail(400, 'Invalid request');
}

$stmt = $conn->prepare('SELECT assigned_user FROM contacts WHERE id = ?');
$stmt->bind_param('i', $contactId);
$stmt->execute();
$contact = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$contact) {
    $fail(404, 'Student not found');
}
if ($role === 'staff' && (string) $contact['assigned_user'] !== $username) {
    $fail(403, 'Access denied');
}

try {
    if ($op === 'mark') {
        $version = cv_mark($conn, $contactId, $fileId, $username);
        $message = 'Saved as CV version ' . $version . '. It is now the current CV.';
    } elseif ($op === 'current') {
        cv_set_current($conn, $contactId, $fileId);
        $message = 'This is now the current CV.';
    } else {
        cv_unmark($conn, $contactId, $fileId);
        $message = 'No longer a CV version. The file is still there.';
    }
    echo json_encode(['success' => true, 'message' => $message, 'cvs' => cv_list($conn, $contactId)]);
} catch (DomainException $e) {
    $fail(422, $e->getMessage());
} catch (Throwable $e) {
    error_log('cv_versions: ' . $e->getMessage());
    $fail(500, 'Could not save. Please try again.');
}
