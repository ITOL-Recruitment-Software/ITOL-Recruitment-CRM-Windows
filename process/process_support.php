<?php
session_start();
require_once '../config.php';

// Show MySQL errors while debugging
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Return JSON
header('Content-Type: application/json');

try {

    // User must be logged in
    if (!isset($_SESSION['username'])) {
        echo json_encode([
            'success' => false,
            'message' => 'User session expired.'
        ]);
        exit;
    }

    // POST only
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode([
            'success' => false,
            'message' => 'Invalid request.'
        ]);
        exit;
    }

    // CSRF Validation
    if (
        !isset($_POST['csrf_token']) ||
        !isset($_SESSION['csrf_token']) ||
        $_POST['csrf_token'] !== $_SESSION['csrf_token']
    ) {
        echo json_encode([
            'success' => false,
            'message' => 'Invalid CSRF Token.'
        ]);
        exit;
    }

    // Get form values
    $username = $_SESSION['username'];
    $subject = trim($_POST['subject'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $message = trim($_POST['message'] ?? '');

    // Validation
    if ($subject == '' || $category == '' || $message == '') {
        echo json_encode([
            'success' => false,
            'message' => 'Please complete all fields.'
        ]);
        exit;
    }

    // Prepare query
    $stmt = $conn->prepare("
        INSERT INTO support_tickets
        (username, subject, category, message)
        VALUES (?, ?, ?, ?)
    ");

    $stmt->bind_param(
        "ssss",
        $username,
        $subject,
        $category,
        $message
    );

    $stmt->execute();

    echo json_encode([
        'success' => true,
        'message' => 'Support ticket created successfully.'
    ]);

} catch (Exception $e) {

    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);

}
?>