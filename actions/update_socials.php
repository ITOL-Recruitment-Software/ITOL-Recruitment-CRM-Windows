<?php
session_start();
require_once '../config/config.php';
require_once '../middleware/CsrfToken.php';

// 1. Authentication — was completely missing in the original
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

// 3. CSRF verification — was completely missing in the original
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
$contact_id = isset($_POST['id']) ? intval($_POST['id']) : 0;

if ($contact_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid contact ID']);
    exit();
}

// Sanitise URLs — allow empty string (clearing a link), but reject
// anything that isn't a plausible http/https URL or blank.
function sanitiseUrl(string $value): string {
    $value = trim($value);
    if ($value === '') return '';
    // filter_var rejects anything that isn't a well-formed URL
    return filter_var($value, FILTER_VALIDATE_URL) ? $value : '';
}

$linkedin  = sanitiseUrl($_POST['linkedin']  ?? '');
$github    = sanitiseUrl($_POST['github']    ?? '');
$portfolio = sanitiseUrl($_POST['portfolio'] ?? '');

// 5. Role-based access: staff can only update contacts assigned to them
$current_role = $_SESSION['role'] ?? 'staff';
$username     = $_SESSION['username'];

if ($current_role === 'staff') {
    // Verify this contact is assigned to the logged-in user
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
$stmt = $conn->prepare("UPDATE contacts SET linkedin = ?, github = ?, portfolio = ? WHERE id = ?");
$stmt->bind_param("sssi", $linkedin, $github, $portfolio, $contact_id);

if ($stmt->execute()) {
    echo json_encode(['success' => true]);
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error']);
}

$stmt->close();
?>