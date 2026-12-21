<?php
// Secure session initialization parameters
session_start([
    'cookie_httponly' => true,
    'cookie_secure' => isset($_SERVER['HTTPS']), 
    'cookie_samesite' => 'Strict'
]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';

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

    $username = trim((string) ($_POST['username'] ?? ''));
    $password = trim((string) ($_POST['password'] ?? ''));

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

                // Every role starts on the dashboard.
                header("Location: Boss_dashboard.php");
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
    <title>Sign in · ITOL CRM</title>
    <link rel="stylesheet" href="../assets/css/login.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/login.css'); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<?= crm_head_assets() ?>
</head>
<body>
    <!-- Main Form Content Wrapper -->
    <div class="login-wrapper">
        <div class="login-card">

            <div class="login-header">
                <h1>Welcome Back</h1>
                <p>Please enter your details to sign in to your dashboard.</p>
            </div>

            <?php if (!empty($message)): ?>
                <div class="error-message" role="alert">
                    <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                    <span><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php endif; ?>

            <form class="login-form" method="POST" action="" id="loginForm">
                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" placeholder="Your username" required autocomplete="username" autocapitalize="none" spellcheck="false"
                        value="<?= htmlspecialchars((string) ($_POST['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"<?= empty($message) ? ' autofocus' : '' ?>>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="input-wrapper">
                        <input type="password" id="password" name="password" placeholder="••••••••" required autocomplete="current-password"<?= !empty($message) ? ' autofocus' : '' ?>>
                        <button type="button" class="toggle-password" id="togglePassword" aria-label="Show password" aria-pressed="false">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                </div>

                <button type="submit" class="cta-button">
                    <span>Sign in</span>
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
        <span><i class="bi bi-lock" aria-hidden="true"></i> Trouble signing in? Ask your CRM administrator to reset your password.</span>
        <span class="login-footer__sep" aria-hidden="true">•</span>
        <span>&copy; <?= date('Y') ?> IT Online Learning</span>
    </footer>

    <script>
        // Show or hide the password
        (function () {
            var btn = document.getElementById('togglePassword');
            var input = document.getElementById('password');
            if (btn && input) {
                btn.addEventListener('click', function () {
                    var show = input.type === 'password';
                    input.type = show ? 'text' : 'password';
                    btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                    btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                    btn.classList.toggle('is-on', show);
                    input.focus();
                });
            }
            var form = document.getElementById('loginForm');
            if (form) {
                form.addEventListener('submit', function () {
                    var cta = form.querySelector('.cta-button');
                    if (cta) cta.classList.add('is-loading');
                });
            }
        })();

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