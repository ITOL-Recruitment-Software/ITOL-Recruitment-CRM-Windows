<?php
/**
 * The new-badge pop-up was closed: mark the signed-in user's new badges as seen
 * (includes/badges.php). POST csrf_token. Only ever changes the user's own rows.
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/badges.php';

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
session_write_close();

try {
    echo json_encode(['success' => true, 'seen' => badge_mark_seen($conn, $username)]);
} catch (Throwable $e) {
    error_log('badges_seen: ' . $e->getMessage());
    $fail(500, 'Could not save.');
}
