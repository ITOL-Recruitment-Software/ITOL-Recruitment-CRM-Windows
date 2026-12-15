<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';

header('Content-Type: application/json');

if (!isset($_SESSION['username'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

$timeout = 7200;
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    echo json_encode(['success' => false, 'message' => 'Session expired']);
    exit;
}
$_SESSION['LAST_ACTIVITY'] = time();

// Only boss can update refund status
$role_stmt = $conn->prepare("SELECT role FROM users WHERE username = ?");
$role_stmt->bind_param("s", $_SESSION['username']);
$role_stmt->execute();
$role = $role_stmt->get_result()->fetch_assoc()['role'] ?? 'staff';
$role_stmt->close();

if (strtolower($role) !== 'boss') {
    echo json_encode(['success' => false, 'message' => 'Permission denied']);
    exit;
}

try {
    CsrfToken::verify($_POST['csrf_token'] ?? null);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

$id           = intval($_POST['id'] ?? 0);
$refund_given = intval($_POST['refund_given'] ?? 0); // 0 or 1

if ($id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid contact ID']);
    exit;
}

$stmt = $conn->prepare("UPDATE contacts SET refund_given = ? WHERE id = ?");
$stmt->bind_param("ii", $refund_given, $id);

if ($stmt->execute()) {
    echo json_encode(['success' => true]);
} else {
    echo json_encode(['success' => false, 'message' => $stmt->error]);
}
$stmt->close();