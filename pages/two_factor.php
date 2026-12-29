<?php
/**
 * Second step of signing in (includes/two_factor.php): after a correct
 * password, Login.php keeps only a pending sign-in in the session and sends
 * the person here for the 6-digit code from their authenticator app, or a
 * backup code. They have 5 minutes and 5 tries; wrong codes also count
 * towards the usual lockout.
 */
session_start([
    'cookie_httponly' => true,
    'cookie_secure' => isset($_SERVER['HTTPS']),
    'cookie_samesite' => 'Strict',
]);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/auth_security.php';
require_once __DIR__ . '/../includes/two_factor.php';
require_once __DIR__ . '/../includes/user_sessions.php';

header('Cache-Control: no-store');

$pending = $_SESSION['tf_pending'] ?? null;
$restart = static function (): never {
    $_SESSION = [];
    session_regenerate_id(true);
    header('Location: Login.php?code_expired=1');
    exit;
};
if (!is_array($pending) || empty($pending['username'])) {
    header('Location: Login.php');
    exit;
}
if (time() - (int) ($pending['at'] ?? 0) > TF_PENDING_SECONDS) {
    $restart();
}

$username = (string) $pending['username'];
$message = '';
$useBackup = isset($_GET['backup']) || isset($_POST['use_backup']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $code = trim((string) ($_POST['code'] ?? ''));
    $ip = auth_client_ip();
    if (!CsrfToken::validate(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        $message = 'The form expired. Please try again.';
    } elseif (auth_user_failures($conn, $username) >= AUTH_USER_MAX_FAILED) {
        auth_log_attempt($conn, $username, 'locked_out', $ip);
        $restart();
    } elseif ($code === '') {
        $message = $useBackup ? 'Type one of your backup codes.' : 'Type the 6-digit code from your app.';
    } else {
        $how = tf_check_sign_in($conn, $username, $code);
        // The account must still be active.
        $stmt = $conn->prepare('SELECT * FROM users WHERE username = ?');
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if ($how !== null && $user && (int) ($user['active'] ?? 1) === 1) {
            session_regenerate_id(true);
            $_SESSION = [
                'user_id' => $user['id'],
                'username' => $user['username'],
                'role' => $user['role'],
                'developer_mode' => ($user['role'] === 'developer'),
            ];
            CsrfToken::rotate();
            auth_log_attempt($conn, $username, 'success', $ip);
            us_start($conn, (string) $user['username'], $how === 'backup' ? 'backup_code' : 'two_step', !empty($pending['remember']), $ip);
            if ($how === 'backup') {
                $left = tf_backup_left($conn, $username);
                header('Location: account_security.php?backup_used=' . $left);
                exit;
            }
            header('Location: Boss_dashboard.php');
            exit;
        }
        auth_log_attempt($conn, $username, 'failed_2fa', $ip);
        $_SESSION['tf_pending']['tries'] = (int) ($pending['tries'] ?? 0) + 1;
        if ($_SESSION['tf_pending']['tries'] >= TF_MAX_TRIES) {
            $restart();
        }
        $message = $useBackup
            ? "That backup code didn't work. Each code works once."
            : "That code didn't work. Type the newest code from your app.";
    }
}
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Two-step sign-in · ITOL CRM</title>
    <link rel="stylesheet" href="../assets/css/login.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/login.css'); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<?= crm_head_assets() ?>
</head>
<body>
    <div class="login-wrapper">
        <div class="login-card">
            <div class="login-header">
                <h1>Two-step sign-in</h1>
                <?php if ($useBackup): ?>
                    <p>Type one of the backup codes you saved when you set up two-step sign-in.</p>
                <?php else: ?>
                    <p>Open your authenticator app and type the 6-digit code for <strong>ITOL CRM (<?= $h($username) ?>)</strong>.</p>
                <?php endif; ?>
            </div>

            <?php if ($message !== ''): ?>
                <div class="error-message" role="alert"><span><?= $h($message) ?></span></div>
            <?php endif; ?>

            <form class="login-form" method="POST" action="two_factor.php<?= $useBackup ? '?backup=1' : '' ?>" id="codeForm">
                <?= CsrfToken::field() ?>
                <?php if ($useBackup): ?><input type="hidden" name="use_backup" value="1"><?php endif; ?>
                <div class="form-group">
                    <label for="code"><?= $useBackup ? 'Backup code' : 'Code' ?></label>
                    <?php if ($useBackup): ?>
                        <input type="text" id="code" name="code" placeholder="abcd-2345" required autofocus autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="20" class="code-input">
                    <?php else: ?>
                        <input type="text" id="code" name="code" placeholder="123456" required autofocus autocomplete="one-time-code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" class="code-input">
                    <?php endif; ?>
                </div>

                <button type="submit" class="cta-button"><span>Verify</span></button>

                <div class="form-redirect form-redirect--stack">
                    <?php if ($useBackup): ?>
                        <a href="two_factor.php" class="redirect-link">Use the code from my app instead</a>
                    <?php else: ?>
                        <a href="two_factor.php?backup=1" class="redirect-link">Lost your phone? Use a backup code</a>
                    <?php endif; ?>
                    <a href="logout.php" class="redirect-link redirect-link--muted">Back to sign in</a>
                </div>
            </form>
        </div>
    </div>

    <div class="bottom-left-logo">
        <img src="../assets/img/ITOL_logo.png" alt="Company Logo">
    </div>

    <footer class="login-footer">
        <span>No phone and no backup codes? Ask a boss to reset two-step sign-in for you in Settings → Security.</span>
    </footer>

    <script>
        (function () {
            var form = document.getElementById('codeForm');
            var input = document.getElementById('code');
            if (!form || !input) return;
            // Six digits typed: send straight away.
            input.addEventListener('input', function () {
                if (input.inputMode === 'numeric' && /^\d{6}$/.test(input.value.replace(/\s/g, ''))) {
                    form.requestSubmit ? form.requestSubmit() : form.submit();
                }
            });
            form.addEventListener('submit', function () {
                var cta = form.querySelector('.cta-button');
                if (cta) cta.classList.add('is-loading');
            });
        })();
    </script>
</body>
</html>
