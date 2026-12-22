<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';

// 1. Auth
if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

// 2. Method
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit();
}

// 3. CSRF
$token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
try {
    CsrfToken::verify($token);
} catch (Exception $e) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit();
}

// 4. Collect & sanitise inputs
$name     = trim($_POST['applicant_name']     ?? '');
$email    = trim($_POST['applicant_email']    ?? '');
$phone    = trim($_POST['applicant_phone']    ?? '');
$location = trim($_POST['applicant_location'] ?? '');
$jobId    = (int)($_POST['job_id']            ?? 0);
$score    = (int)($_POST['match_score']       ?? 0);
$status   = $_POST['status'] ?? 'new';
$summary  = trim($_POST['ai_summary']         ?? '');

// Validate
if ($name === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Applicant name is required']);
    exit();
}
if (!in_array($status, ['new','reviewing','shortlist','rejected','hired'], true)) {
    $status = 'new';
}
$score = max(0, min(100, $score));
$jobId = $jobId > 0 ? $jobId : null; // NULL if no job selected

// JSON fields — pass through as-is (already JSON strings from JS)
$scoreBreakdown = $_POST['score_breakdown']  ?? '{}';
$matchedSkills  = $_POST['matched_skills']   ?? '[]';
$missingSkills  = $_POST['missing_skills']   ?? '[]';
$matchedSoft    = $_POST['matched_soft']     ?? '[]';
$missingSoft    = $_POST['missing_soft']     ?? '[]';
$recommendations= $_POST['recommendations'] ?? '[]';
$atsChecks      = $_POST['ats_checks']       ?? '[]';

// Validate JSON fields — replace malformed or non-string values with empty defaults.
// (Variable names are used because PHP does not allow references as array keys.)
foreach ([
    'scoreBreakdown'  => '{}',
    'matchedSkills'   => '[]',
    'missingSkills'   => '[]',
    'matchedSoft'     => '[]',
    'missingSoft'     => '[]',
    'recommendations' => '[]',
    'atsChecks'       => '[]',
] as $fieldName => $default) {
    if (!is_string($$fieldName) || json_decode($$fieldName) === null) {
        $$fieldName = $default;
    }
}

// 5. Insert
$stmt = $conn->prepare("
    INSERT INTO applications
        (applicant_name, applicant_email, applicant_phone, applicant_location,
         job_id, match_score, status, ai_summary,
         score_breakdown, matched_skills, missing_skills,
         matched_soft_skills, missing_soft_skills,
         recommendations, ats_checks, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
");

if (!$stmt) {
    error_log('save_application prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database prepare error: ' . $conn->error]);
    exit();
}

$stmt->bind_param(
    'ssssiissssssss',
    $name, $email, $phone, $location,
    $jobId, $score, $status, $summary,
    $scoreBreakdown, $matchedSkills, $missingSkills,
    $matchedSoft, $missingSoft,
    $recommendations, $atsChecks
);

if ($stmt->execute()) {
    $newId = $conn->insert_id;
    $stmt->close();
    echo json_encode(['success' => true, 'id' => $newId]);
} else {
    error_log('save_application execute failed: ' . $stmt->error);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $stmt->error]);
    $stmt->close();
}
?>