<?php
// Secure session initialization parameters
session_start([
    'cookie_httponly' => true,
    'cookie_secure' => isset($_SERVER['HTTPS']), 
    'cookie_samesite' => 'Strict'
]);

require_once __DIR__ . '/../config/config.php';

// =============================
// Developer Mode Configuration
// =============================
define('DEV_MODE', false); // TURNED OFF FOR PRODUCTION SECURITY

// =============================
// Create Required Tables
// =============================
$conn->query("
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role ENUM('staff','manager','boss','developer') NOT NULL DEFAULT 'staff',
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

$conn->query("
CREATE TABLE IF NOT EXISTS login_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username_attempted VARCHAR(50),
    status VARCHAR(20),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

$message = "";

// =============================
// Handle Login
// =============================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username = trim($_POST['username']);
    $password = trim($_POST['password']);

    // -------------------------------------------------------------
    // RATE LIMITER: Brute-Force Check (Max 5 failures per 15 mins)
    // -------------------------------------------------------------
    $lockout_minutes = 15;
    $max_failed_attempts = 5;

    $check_lock = $conn->prepare("
        SELECT COUNT(*) as failed_count 
        FROM login_logs 
        WHERE username_attempted = ? 
          AND status = 'failed' 
          AND created_at > NOW() - INTERVAL ? MINUTE
    ");
    $check_lock->bind_param("si", $username, $lockout_minutes);
    $check_lock->execute();
    $lock_result = $check_lock->get_result()->fetch_assoc();
    $check_lock->close();

    if ($lock_result['failed_count'] >= $max_failed_attempts) {
        $message = "Too many failed attempts. Please try again in 15 minutes.";
        logAttempt($conn, $username, "locked_out");
    } else {
        // =============================
        // Fetch user from database
        // =============================
        $stmt = $conn->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 1) {
            $userData = $result->fetch_assoc();

            if (!$userData['active']) {
                $message = "Invalid username or password!";
                logAttempt($conn, $username, "inactive");
            }
            elseif (password_verify($password, $userData['password'])) {

                $_SESSION['user_id'] = $userData['id'];
                $_SESSION['username'] = $userData['username'];
                $_SESSION['role'] = $userData['role'];
                $_SESSION['developer_mode'] = ($userData['role'] === 'developer');

                session_regenerate_id(true);
                logAttempt($conn, $username, "success");

                // Role-based redirects
                switch ($userData['role']) {
                    case 'boss':
                        header("Location: Boss_dashboard.php");
                        break;
                    case 'staff':
                        header("Location: Boss_dashboard.php");
                        break;
                    case 'developer':
                        header("Location: dev_dashboard.php");
                        break;
                    default:
                        header("Location: Boss_dashboard.php");
                }
                exit();
            }
            else {
                $message = "Invalid username or password!";
                logAttempt($conn, $username, "failed");
            }
        } else {
            password_verify($password, '$2y$10$abcdefghijklmnopqrstuv');
            $message = "Invalid username or password!";
            logAttempt($conn, $username, "failed");
        }

        $stmt->close();
    }
}

function logAttempt($conn, $username, $status) {
    $stmt = $conn->prepare("
        INSERT INTO login_logs (username_attempted, status)
        VALUES (?, ?)
    ");
    $stmt->bind_param("ss", $username, $status);
    $stmt->execute();
    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login Page</title>
    <link rel="stylesheet" href="../assets/css/login.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/login.css'); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body>
    <!-- Main Form Content Wrapper -->
    <div class="login-wrapper">
        <div class="login-card">

            <div class="login-header">
                <h1>Welcome Back</h1>
                <p>Please enter your details to sign in to your dashboard.</p>
            </div>

            <!-- Social Logins Grid -->
            <div class="social-group">
                <!-- HubSpot -->
                <button type="button" class="social-button hubspot-btn">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
                        <path d="M21.386 10.142a3.86 3.86 0 0 0-4.757-2.73 3.86 3.86 0 0 0-4.636-1.503l-4.14-4.14a.827.827 0 0 0-1.17 0l-.827.828a.827.827 0 0 0 0 1.17l4.088 4.087a3.862 3.862 0 0 0 .502 4.908L8.14 15.07a3.856 3.856 0 1 0 1.488 1.488l2.307-2.307a3.863 3.863 0 0 0 4.908.502l4.087 4.088a.827.827 0 0 0 1.17 0l.828-.827a.827.827 0 0 0 0-1.17l-4.14-4.14a3.855 3.855 0 0 0 2.598-2.572zm-15.6 9.073a1.543 1.543 0 1 1 0-3.086 1.543 1.543 0 0 1 0 3.086zm8.103-8.103a1.543 1.543 0 1 1 0-3.086 1.543 1.543 0 0 1 0 3.086z"/>
                    </svg>
                    <span>HubSpot</span>
                </button>

                <!-- Microsoft -->
                <button type="button" class="social-button microsoft-btn">
                    <svg viewBox="0 0 23 23" width="16" height="16" xmlns="http://www.w3.org/2000/svg">
                        <path fill="#f25022" d="M0 0h11v11H0z"/>
                        <path fill="#7fba00" d="M12 0h11v11H12z"/>
                        <path fill="#00a4ef" d="M0 12h11v11H0z"/>
                        <path fill="#ffb900" d="M12 12h11v11H12z"/>
                    </svg>
                    <span>Microsoft</span>
                </button>
            </div>

            <div class="divider">
                <span>or sign in with email</span>
            </div>

            <!-- Error Notification Alert Box 
            <?php if(!empty($message)): ?>
                <div class="error-message" style="color: #de3831; background-color: #fce8e6; padding: 12px; border-radius: 6px; text-align: center; margin-bottom: 20px; font-weight: 500; font-size: 14px; border: 1px solid #f7c9c5;">
                    <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>
            -->

            <!-- Main Form (Updated attributes) -->
            <form class="login-form" method="POST" action="">
                <div class="form-group">
                    <label for="email">Email Address</label>
                    <input type="text" id="username" name="username" placeholder="Username" required autocomplete="off">
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="input-wrapper">
                        <input type="password" id="password" name="password" placeholder="••••••••" required autocomplete="current-password">
                        <button type="button" class="toggle-password" aria-label="Toggle password visibility">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                </div>

                <div class="form-options">
                    <label class="checkbox-container">
                        <input type="checkbox" id="remember-me">
                        <span class="checkmark"></span>
                        Keep me signed in
                    </label>
                </div>

                <button type="submit" class="cta-button">
                    <span>Sign In to Account</span>
                </button>

                <!-- New Redirection Area -->
                <div class="form-redirect">
                    <span>Looking for careers?</span>
                    <a href="https://www.itolrecruit.com/" class="redirect-link">Go to ITOLRecruit</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Fixed Bottom Left Secondary Logo Area -->
    <div class="bottom-left-logo">
        <img src="../assets/img/ITOL_logo.png" alt="Company Logo">
    </div>

    <footer class="login-footer">
        <a href="#">Privacy Policy</a>
        <span>•</span>
        <a href="#">Terms of Service</a>
        <span>•</span>
        <a href="#">Contact Support</a>
    </footer>

    <!-- New Floating Chat Widget 
    <div class="chat-widget close">
        <div class="chat-header" onclick="document.querySelector('.chat-widget').classList.toggle('close')">
            <div class="chat-status-group">
                <div class="status-dot"></div>
                <span class="chat-title">ITOL Assistant</span>
            </div>
            <svg class="chevron-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="18 15 12 9 6 15"></polyline>
            </svg>
        </div>
        <div class="chat-body">
            <div class="chat-message bot">
                <p>Hi there! 👋 Need any help signing into your ITOL account?</p>
            </div>
        </div>
        <div class="chat-footer">
            <input type="text" placeholder="Type a message..." aria-label="Chat message text">
            <button class="chat-send-btn" aria-label="Send message">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="22" y1="2" x2="11" y2="13"></line>
                    <polygon points="22 2 15 22 11 13 2 9 22 2"></polygon>
                </svg>
            </button>
        </div>
    </div>
-->
    <script src="../assets/js/login.js"></script>
    <script>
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
</body>
</html>