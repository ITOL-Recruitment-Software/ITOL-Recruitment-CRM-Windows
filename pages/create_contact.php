<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';

// 1. Authentication Check
if (!isset($_SESSION['username']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'boss') {
    header("Location: Login.php");
    exit();
}

/* 
 Rate Limiting to 10 per 60 seconds
*/

$limit = 100 ; // limiting to only 10 / 60 seconds
$timeWindow = 60;

// Check current signed in user
$userId = $username ?? session_id();

$key = 'rate_limit_' . $userId;
$currentTime = time();

// Starting the Request Counter for Rate Limit :)
if (!isset($_SESSION[$key])) {
    $_SESSION[$key] = [
        'count' => 0,
        'start_time' => $currentTime
    ];
}

$rateLimit = &$_SESSION[$key];

// RESETING the Counter after the time window expires
if (($currentTime - $rateLimit['start_time']) >= $timeWindow) {
    $rateLimit['count'] = 0;
    $rateLimit['start_time'] = $currentTime;
}

// Checking Whether the limit has been over 10 in the last 60 Seconds
if ($rateLimit['count'] >= $limit) {
    http_response_code(429);

    header('Content-type: application/json');
    header('Retry-After: ' . (
        $timeWindow - ($currentTime - $rateLimit['start_time'])
    ));
    header('Location: ../404.php');

    /*
    echo json_encode([
        'success' => false, 
        'message' => 'Too many requests have been sent Weirdo!!! What 2 minutes then try again!!! :)'
    ]);
    */  

    exit;
}

// Count this Request
$rateLimit['count']++;
/*
// Continue processing the request in json
header('Content-Type: application/json');

echo json_encode([
    'success' => true, 
    'message' => 'Request accepted Nerd!!', 
    'requests_remaining' => $limit - $rateLimit['count']
]);

/*
This is the end of the rate limiting Hopefully it works :) and does not crash the server.
 */

// 2. Process Form Submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    CsrfToken::verify($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    
    // Collect and sanitize inputs
    $name = $_POST['name'];
    $surname = $_POST['surname'];
    $profile_id = $_POST['profile_id'];
    $company = $_POST['company'];
    $phone = $_POST['phone'];
    $email = $_POST['email'];
    $start_date = $_POST['start_date'];
    $end_date = $_POST['end_date'];
    $guaranteed = $_POST['guaranteed'];
    $certificate = $_POST['certificate'];
    $course = $_POST['course'];
    $package = $_POST['package'];
    $assigned_user = $_POST['assigned_user'];
    $linkedin = $_POST['linkedin'];
    $github = $_POST['github'];
    $portfolio = $_POST['portfolio'];

    
    $stmt = $conn->prepare("
    INSERT INTO contacts (
            name, surname, profile_id, company, phone, email,
            start_date, end_date, guaranteed, certificate,
            course, package, assigned_user, linkedin, github, portfolio
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    
    if (!$stmt) {
        error_log("SQL prepare failed: " . $conn->error);
        http_response_code(500);
        exit("Unable to process the contact at this time.");
    }
    
    $stmt->bind_param("ssssssssssssssss", 
        $name, $surname, $profile_id, $company, $phone, $email, 
        $start_date, $end_date, $guaranteed, $certificate, 
        $course, $package, $assigned_user, $linkedin, $github, $portfolio
    );
    

    if ($stmt->execute()) {
        // Redirect back with success message
        header("Location: contacts.php?success=1");
    } else {
        // Handle error
        echo "Error: " . $stmt->error;
    }

    $stmt->close();
    $conn->close();
} else {
    // Redirect if accessed directly
    header("Location: contacts.php");
}
?>