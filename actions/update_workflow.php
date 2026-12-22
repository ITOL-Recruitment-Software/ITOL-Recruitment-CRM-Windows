<?php
session_start();
require_once '../config/config.php';
require_once '../middleware/CsrfToken.php';

// 1. Authentication
if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

// 2. Method check
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

// 3. CSRF — check POST body first, then the custom header
$submittedToken = $_POST['csrf_token']
    ?? $_SERVER['HTTP_X_CSRF_TOKEN']
    ?? null;

try {
    CsrfToken::verify($submittedToken);
} catch (Exception $e) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid or missing CSRF token']);
    exit();
}

// 4. Input validation
$contact_id = isset($_POST['contact_id']) ? intval($_POST['contact_id']) : null;
$step_name  = isset($_POST['step_name'])  ? trim($_POST['step_name'])    : null;
$status     = isset($_POST['status'])     ? trim($_POST['status'])       : null;

// Whitelist the only two valid status values — prevents arbitrary DB writes
$allowed_statuses = ['complete', 'incomplete'];

if (!$contact_id || !$step_name || !in_array($status, $allowed_statuses, true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid data']);
    exit();
}

// 5. Role-based access: staff can only update contacts assigned to them
$current_role = $_SESSION['role'] ?? 'staff';
$username     = $_SESSION['username'];

if ($current_role === 'staff') {
    $check = $conn->prepare("SELECT id FROM contacts WHERE id = ? AND assigned_user = ?");
    $check->bind_param("is", $contact_id, $username);
    $check->execute();
    $check->store_result();
    if ($check->num_rows === 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Access denied']);
        exit();
    }
    $check->close();
}

// 6. Update
$stmt = $conn->prepare("UPDATE workflow SET status = ? WHERE contact_id = ? AND step_name = ?");
$stmt->bind_param("sis", $status, $contact_id, $step_name);
$success = $stmt->execute();
$stmt->close();

echo json_encode(['success' => $success]);
?>