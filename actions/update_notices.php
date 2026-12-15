<?php
header('Content-Type: application/json');

session_start();
require_once '../config/config.php';
require_once '../middleware/CsrfToken.php';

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
$id     = intval($_POST['id'] ?? 0);
$column = $_POST['column']   ?? '';
$status = $_POST['status']   ?? '';

if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid contact ID']);
    exit();
}

// Whitelist columns — already present in original, kept as-is
$allowed = ['first_notice', 'second_notice', 'third_notice'];
if (!in_array($column, $allowed, true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid column']);
    exit();
}

// Whitelist status values — original accepted any string
if (!in_array($status, ['0', '1'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid status value']);
    exit();
}

// 5. Role-based ownership: staff can only update their own contacts
$current_role = $_SESSION['role'] ?? 'staff';
$username     = $_SESSION['username'];

if ($current_role === 'staff') {
    $check = $conn->prepare("SELECT id FROM contacts WHERE id = ? AND assigned_user = ?");
    $check->bind_param("is", $id, $username);
    $check->execute();
    $check->store_result();
    if ($check->num_rows === 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access denied']);
        exit();
    }
    $check->close();
}

// 6. Update — $column is safe: validated against whitelist above
$stmt = $conn->prepare("UPDATE contacts SET $column = ? WHERE id = ?");
$stmt->bind_param("si", $status, $id);

if ($stmt->execute()) {
    echo json_encode(['success' => true]);
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $conn->error]);
}

$stmt->close();
?>