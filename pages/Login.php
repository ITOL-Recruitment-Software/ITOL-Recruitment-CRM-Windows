<?php
// Secure session initialization parameters
session_start([
    'cookie_httponly' => true,
    'cookie_secure' => isset($_SERVER['HTTPS']), 
    'cookie_samesite' => 'Strict'
]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/auth_security.php';
require_once __DIR__ . '/../includes/two_factor.php';
require_once __DIR__ . '/../includes/user_sessions.php';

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
$notice = "";
if (isset($_GET['ended'])) {
    $notice = AUTH_ENDED_MESSAGE;
} elseif (isset($_GET['code_expired'])) {
    $message = "That took too long, or too many codes were wrong. Please sign in again.";
} elseif (isset($_GET['signed_out'])) {
    $notice = "You've signed out.";
}

// =============================
// Keep me signed in: a valid cookie signs the person straight back in
// (includes/user_sessions.php). Off unless a boss turned it on.
// =============================
$rememberOn = us_remember_enabled();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && empty($_SESSION['username']) && isset($_COOKIE[US_REMEMBER_COOKIE])
    && !isset($_GET['signed_out']) && !isset($_GET['ended'])) {
    $remembered = us_remember_check($conn);
    if ($remembered) {
        session_regenerate_id(true);
        $_SESSION = [
            'user_id' => $remembered['id'],
            'username' => $remembered['username'],
            'role' => $remembered['role'],
            'developer_mode' => ($remembered['role'] === 'developer'),
        ];
        CsrfToken::rotate();
        us_start($conn, (string) $remembered['username'], 'remembered', true);
        logAttempt($conn, (string) $remembered['username'], "success");
        if (tf_after_password($conn, $remembered) === 'setup') {
            $_SESSION['tf_setup_required'] = true;
            header("Location: account_security.php?setup=1");
            exit();
        }
        header("Location: Boss_dashboard.php");
        exit();
    }
}

// =============================
// Handle Login
// =============================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username = trim((string) ($_POST['username'] ?? ''));
    $password = trim((string) ($_POST['password'] ?? ''));
    $clientIp = auth_client_ip();

    // -------------------------------------------------------------
    // RATE LIMITER: Brute-Force Check (Max 5 failures per username,
    // and AUTH_IP_MAX_FAILED per computer, in 15 mins)
    // -------------------------------------------------------------
    if (!CsrfToken::validate(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        // The sign-in form must come from this page (stops other sites signing people in).
        $message = "The sign-in form expired. Please try again.";
    } elseif (auth_user_failures($conn, $username) >= AUTH_USER_MAX_FAILED) {
        $message = "Too many failed attempts. Please try again in 15 minutes.";
        logAttempt($conn, $username, "locked_out");
    } elseif (auth_ip_failures($conn, $clientIp) >= AUTH_IP_MAX_FAILED) {
        $message = "Too many failed attempts from this computer. Please try again in 15 minutes.";
        logAttempt($conn, $username, "ip_locked");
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

                $next = tf_after_password($conn, $userData);
                if ($next === 'code') {
                    // Two-step sign-in: not signed in yet. The code page
                    // (two_factor.php) finishes the sign-in.
                    session_regenerate_id(true);
                    $_SESSION = ['tf_pending' => [
                        'user_id' => (int) $userData['id'],
                        'username' => (string) $userData['username'],
                        'at' => time(),
                        'tries' => 0,
                        'remember' => $rememberOn && !empty($_POST['remember']),
                    ]];
                    CsrfToken::rotate();
                    header("Location: two_factor.php");
                    exit();
                }

                $_SESSION['user_id'] = $userData['id'];
                $_SESSION['username'] = $userData['username'];
                $_SESSION['role'] = $userData['role'];
                $_SESSION['developer_mode'] = ($userData['role'] === 'developer');

                session_regenerate_id(true);
                CsrfToken::rotate();
                logAttempt($conn, $username, "success");
                us_start($conn, (string) $userData['username'], 'password', $rememberOn && !empty($_POST['remember']));

                // Every role starts on the dashboard, unless the team requires
                // two-step sign-in and this person hasn't set it up yet.
                if ($next === 'setup') {
                    $_SESSION['tf_setup_required'] = true;
                    header("Location: account_security.php?setup=1");
                    exit();
                }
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
    auth_log_attempt($conn, (string) $username, (string) $status, auth_client_ip());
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
                    <span><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php elseif ($notice !== ''): ?>
                <div class="notice-message" role="status">
                    <span><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php endif; ?>

            <form class="login-form" method="POST" action="Login.php" id="loginForm">
                <?= CsrfToken::field() ?>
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

                <?php if ($rememberOn): ?>
                <label class="remember-me">
                    <input type="checkbox" name="remember" value="1"<?= !empty($_POST['remember']) ? ' checked' : '' ?>>
                    <span>Keep me signed in for <?= US_REMEMBER_DAYS ?> days</span>
                </label>
                <?php endif; ?>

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
        <span>Trouble signing in? Ask your CRM administrator to reset your password.</span>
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