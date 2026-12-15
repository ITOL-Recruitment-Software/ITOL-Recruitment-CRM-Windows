<?php
session_start();
require_once __DIR__ . '/../config/config.php';

// 1. Authentication Check
if (!isset($_SESSION['username'])) {
    header("Location: Login.php");
    exit();
}

// 2. CSRF Protection: Generate token if none exists
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$username = $_SESSION['username'];

/* 
 Rate Limiting to 10 per 60 seconds
*/

$limit = 10 ; // limiting to only 10 / 60 seconds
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


// 3. Fetch User Data
$stmt = $conn->prepare("SELECT email, profile_pic FROM users WHERE username = ?");
$stmt->bind_param("s", $username);
$stmt->execute();
$userData = $stmt->get_result()->fetch_assoc();

$profile_pic = !empty($userData['profile_pic']) ? $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Support | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/dashboard.css'); ?>">
    <style>
        
        .support-container {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%); /* This perfectly centers the element */
            width: 100%;
            max-width: 900px;
            padding: 40px;
            box-sizing: border-box; /* Ensures padding doesn't break width */
        }
        .support-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; }
        .support-card { background: rgba(255,255,255,0.9); backdrop-filter: blur(10px); border-radius: 20px; padding: 30px; box-shadow: 0 10px 25px rgba(0,0,0,0.05); }
        .support-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 30px; }
        .support-box { background: white; border-radius: 15px; padding: 20px; text-align: center; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        .support-box i { font-size: 30px; color: #6c5ce7; }
        .form-group { margin-bottom: 20px; }
        .glass-input { width: 100%; padding: 12px; border-radius: 10px; border: 1px solid #ddd; box-sizing: border-box; }
        .cta-button { background: #6c5ce7; color: white; border: none; padding: 12px 24px; border-radius: 10px; cursor: pointer; font-weight: 600; }
        .cta-button:hover { opacity: 0.9; }
    </style>
</head>
<body>

<!-- Navigation and Sidebar remain as per your existing implementation -->

<main class="dashboard-container">
    <div class="support-container">
        <div class="support-header">
            <h1>Support Centre</h1>
        </div>

        <div class="support-grid">
            <div class="support-box">
                <i class="bi bi-headset"></i>
                <h3>Contact Support</h3>
                <p>Submit a ticket and our team will assist you.</p>
            </div>
            <div class="support-box">
                <i class="bi bi-lightbulb"></i>
                <h3>Feature Requests</h3>
                <p>Have an idea to improve the platform?</p>
            </div>
        </div>

        <div class="support-card">
            <h2>Create Support Ticket</h2>
            <!-- Add the ID here -->
            <form id="supportForm" method="POST">
                <!-- ... (your existing CSRF and other fields) ... -->
                <!-- CSRF Protection Field -->
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">

                <div class="form-group">
                    <label for="subject">Subject</label>
                    <input type="text" id="subject" name="subject" class="glass-input" placeholder="e.g., Unable to access ATS" required>
                </div>

                <div class="form-group">
                    <label for="category">Category</label>
                    <select id="category" name="category" class="glass-input" required>
                        <option value="technical">Technical Issue</option>
                        <option value="feature">Feature Request</option>
                        <option value="account">Account/Login</option>
                        <option value="bug">Bug Report</option>
                        <option value="other">Other</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="message">Message</label>
                    <textarea id="message" name="message" class="glass-input" style="height: 120px;" placeholder="Explain your issue..." required></textarea>
                </div>

                <!-- Add an ID to the button -->
                <button type="submit" id="submitBtn" class="cta-button">
                    <i class="bi bi-send"></i> Submit Ticket
                </button>
                
                <!-- Add this line below -->
                <div id="formMessage" style="margin-top: 15px; font-weight: 500;"></div>
            </form>
        </div>
    </div>
</main>
</body>

<script>
document.getElementById("supportForm").addEventListener("submit", function(e){

    e.preventDefault();

    const form = this;
    const submitBtn = document.getElementById("submitBtn");
    const msgDiv = document.getElementById("formMessage");

    submitBtn.disabled = true;
    msgDiv.style.color = "#333";
    msgDiv.innerHTML = "Submitting...";

    fetch("../actions/process_support.php",{
        method:"POST",
        body:new FormData(form)
    })
    .then(response => response.json())
    .then(data => {

        console.log(data);

        if(data.success){

            msgDiv.style.color = "green";
            msgDiv.innerHTML = data.message;

            form.reset();

        }else{

            msgDiv.style.color = "red";
            msgDiv.innerHTML = data.message;

        }

    })
    .catch(error=>{

        console.error(error);

        msgDiv.style.color = "red";
        msgDiv.innerHTML = "An unexpected error occurred.";

    })
    .finally(()=>{

        submitBtn.disabled = false;

    });

});


    function checkCachePrompt() {
    const today = new Date().toDateString();
    const lastPrompt = localStorage.getItem('cache_prompt_date');

    if (lastPrompt !== today) {
        // Update the date immediately
        localStorage.setItem('cache_prompt_date', today);
        
        // Perform a forced reload
        location.reload(true);
    }
}

// Run on page load
window.onload = checkCachePrompt;
</script>
</html>