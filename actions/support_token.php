<?php
/**
 * The signed-in user's form token, for the Windows app's "Record a problem"
 * window, which sends the recording to actions/process_support.php from the
 * app rather than from a CRM page. GET only; same-origin JSON (no CORS), so
 * other websites can't read it.
 */
declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';

if (!isset($_SESSION['username']) || !is_string($_SESSION['username']) || $_SESSION['username'] === '') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in to the CRM first.']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}
echo json_encode(['success' => true, 'csrf_token' => CsrfToken::get(), 'username' => (string) $_SESSION['username']]);
