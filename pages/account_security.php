<?php
/**
 * Sign-in & security (profile menu → Sign-in & security): each person's own
 * sign-in settings.
 *
 * Two-step sign-in (includes/two_factor.php):
 *   1. Set up: scan the QR code with an authenticator app (or type the key),
 *      then type a code from the app to confirm.
 *   2. Save the ten backup codes (shown once).
 *   3. Later: new backup codes, or turn it off (both need a current code).
 *
 * Sessions and devices (includes/user_sessions.php): where you're signed in
 * now (sign out of one, or everywhere else) and your recent sign-ins.
 *
 * When the team requires two-step sign-in (Settings → Security) and this
 * person hasn't set it up, they arrive here right after signing in
 * (?setup=1) and can't use the rest of the CRM until they have.
 */
declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_secure'   => isset($_SERVER['HTTPS']),
    'cookie_samesite' => 'Strict',
]);

$timeout = 7200;
if (!isset($_SESSION['username'])) {
    header('Location: Login.php');
    exit;
}
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    header('Location: Login.php');
    exit;
}
$_SESSION['LAST_ACTIVITY'] = time();

$username = (string) $_SESSION['username'];
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/abort.php';
require_once __DIR__ . '/../includes/two_factor.php';
require_once __DIR__ . '/../includes/user_sessions.php';

if (!isset($conn) || !$conn) {
    abort(503, 'Database connection unavailable.');
}
header('Cache-Control: no-store');

$userData = [];
$s = $conn->prepare('SELECT username, email, profile_pic, role FROM users WHERE username = ?');
$s->bind_param('s', $username);
$s->execute();
$userData = $s->get_result()->fetch_assoc() ?: [];
$s->close();
$role        = (string) ($userData['role'] ?? '');
$profile_pic = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';

$flash = static function (string $text, string $type = 'success'): void {
    $_SESSION['acct_flash'] = ['text' => $text, 'type' => $type];
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    CsrfToken::requireValid();
    $action = (string) ($_POST['action'] ?? '');
    $code = trim((string) ($_POST['code'] ?? ''));
    $policy = tf_policy($conn);
    try {
        if ($action === 'tf_start') {
            tf_start($conn, $username);
        } elseif ($action === 'tf_confirm') {
            $_SESSION['tf_new_codes'] = tf_confirm($conn, $username, $code);
            unset($_SESSION['tf_setup_required']);
            $flash('Two-step sign-in is on. Save your backup codes now.');
        } elseif ($action === 'tf_cancel') {
            if (!tf_enabled($conn, $username)) {
                tf_disable($conn, $username);
            }
        } elseif ($action === 'tf_new_codes') {
            if (tf_check_sign_in($conn, $username, $code) === null) {
                throw new DomainException("That code didn't work. Type the newest code from your app, or a backup code.");
            }
            $_SESSION['tf_new_codes'] = tf_replace_backup_codes($conn, $username);
            $flash('New backup codes made. The old ones no longer work.');
        } elseif ($action === 'us_end') {
            $id = (int) ($_POST['session'] ?? 0);
            if ($id === us_current_id()) {
                throw new DomainException('To sign out of this device, use Log out in the profile menu.');
            }
            $flash(us_end($conn, $username, $id) ? 'Signed out of that device.' : 'That device was already signed out.');
        } elseif ($action === 'us_end_others') {
            $n = us_end_others($conn, $username, us_current_id());
            $flash($n ? 'Signed out of ' . $n . ' other ' . ($n === 1 ? 'device' : 'devices') . '.' : 'You weren\'t signed in anywhere else.');
        } elseif ($action === 'tf_disable') {
            if (tf_required_for($policy, $role)) {
                throw new DomainException("Your team requires two-step sign-in, so it can't be turned off.");
            }
            if (tf_check_sign_in($conn, $username, $code) === null) {
                throw new DomainException("That code didn't work. Type the newest code from your app, or a backup code.");
            }
            tf_disable($conn, $username);
            $flash('Two-step sign-in is off.');
        }
    } catch (DomainException $e) {
        $flash($e->getMessage(), 'error');
    } catch (Throwable $e) {
        error_log('account_security: ' . $e->getMessage());
        $flash('Something went wrong. Please try again.', 'error');
    }
    header('Location: account_security.php' . (!empty($_SESSION['tf_setup_required']) ? '?setup=1' : ''));
    exit;
}

$tf        = tf_get($conn, $username);
$tfOn      = $tf !== null && (int) $tf['enabled'] === 1;
$tfSetting = $tf !== null && !$tfOn;
$policy    = tf_policy($conn);
$required  = tf_required_for($policy, $role);
$mustSetUp = !empty($_SESSION['tf_setup_required']) && !$tfOn;
$newCodes  = $_SESSION['tf_new_codes'] ?? null;
unset($_SESSION['tf_new_codes']);
$flashMsg  = $_SESSION['acct_flash'] ?? null;
unset($_SESSION['acct_flash']);
$backupLeft = $tfOn ? tf_backup_left($conn, $username) : 0;
$backupUsed = isset($_GET['backup_used']) ? max(0, (int) $_GET['backup_used']) : null;
$sessReady  = us_ready($conn);
$activeSess = $sessReady ? us_active($conn, $username) : [];
$recentSess = $sessReady ? us_recent($conn, $username, 10) : [];
$thisSess   = us_current_id();
$rememberOn = us_remember_enabled();
$failed7d   = 0;
$fs = $conn->prepare("SELECT COUNT(*) AS n FROM login_logs WHERE username_attempted = ? AND status IN ('failed', 'failed_2fa', 'locked_out') AND created_at > NOW() - INTERVAL 7 DAY");
if ($fs) {
    $fs->bind_param('s', $username);
    $fs->execute();
    $failed7d = (int) ($fs->get_result()->fetch_assoc()['n'] ?? 0);
    $fs->close();
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$v = static fn(string $f): string => (string) (@filemtime(__DIR__ . '/../' . $f) ?: time());
$codeField = static function (string $label = 'Code from your app') use ($e): string {
    $id = 'code-' . bin2hex(random_bytes(3));
    return '<label class="as-label" for="' . $id . '">' . $e($label) . '</label>'
        . '<input class="as-input as-input--code" id="' . $id . '" name="code" required autocomplete="one-time-code" inputmode="text" maxlength="20" placeholder="123456">';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign-in &amp; security | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= $v('assets/css/dashboard.css') ?>">
    <link rel="stylesheet" href="../assets/css/account-security.css?v=<?= $v('assets/css/account-security.css') ?>">
<?= crm_head_assets() ?>
</head>
<body>

<?= crm_top_nav(['username' => $username, 'profile_pic' => $profile_pic, 'home' => 'Boss_dashboard.php']) ?>
<?php render_profile_modal($userData); ?>

<?php crm_sidebar(); ?>

<main class="dashboard-container">
<div class="main-content as-page">

    <div class="as-header">
        <h1>Sign-in &amp; security</h1>
        <p>How you sign in to the CRM.</p>
    </div>

    <?php if ($mustSetUp): ?>
        <div class="as-banner as-banner--warn" role="alert">
            <strong>Your team requires two-step sign-in.</strong>
            Set it up below to carry on using the CRM. It takes about two minutes and needs your phone.
        </div>
    <?php endif; ?>
    <?php if ($backupUsed !== null): ?>
        <div class="as-banner as-banner--warn" role="status">
            You signed in with a backup code. You have <strong><?= $backupUsed ?></strong> left.
            <?= $backupUsed <= 3 ? 'Make new ones below so you don\'t run out.' : '' ?>
        </div>
    <?php endif; ?>
    <?php if ($flashMsg): ?>
        <div class="as-banner as-banner--<?= $flashMsg['type'] === 'error' ? 'error' : 'ok' ?>" role="<?= $flashMsg['type'] === 'error' ? 'alert' : 'status' ?>"><?= $e($flashMsg['text']) ?></div>
    <?php endif; ?>

    <section class="as-card" aria-labelledby="tfTitle">
        <div class="as-card__head">
            <div>
                <h2 id="tfTitle">Two-step sign-in</h2>
                <p class="as-muted">After your password, type a code from an authenticator app on your phone, so a stolen password isn't enough to get in.</p>
            </div>
            <span class="as-pill <?= $tfOn ? 'is-on' : 'is-off' ?>"><?= $tfOn ? 'On' : 'Off' ?></span>
        </div>

        <?php if ($newCodes): ?>
            <div class="as-codes" id="backupCodes">
                <h3>Your backup codes</h3>
                <p class="as-muted">If you lose your phone, sign in with one of these instead of a code. Each one works once. <strong>This is the only time they're shown</strong>: print them, or keep them in your password manager.</p>
                <ol class="as-codes__list" data-codes="<?= $e(implode(' ', $newCodes)) ?>">
                    <?php foreach ($newCodes as $c): ?><li><code><?= $e($c) ?></code></li><?php endforeach; ?>
                </ol>
                <div class="as-actions">
                    <button type="button" class="as-btn" data-codes-copy>Copy</button>
                    <button type="button" class="as-btn" data-codes-download>Download</button>
                    <button type="button" class="as-btn" data-codes-print>Print</button>
                    <a class="as-btn as-btn--primary" href="<?= $mustSetUp ? 'Boss_dashboard.php' : 'account_security.php' ?>">I've saved them</a>
                </div>
            </div>

        <?php elseif ($tfOn): ?>
            <ul class="as-facts">
                <li><span>Turned on</span><strong><?= $e($tf['enabled_at'] ? date('j M Y', strtotime((string) $tf['enabled_at'])) : '—') ?></strong></li>
                <li><span>Backup codes left</span><strong class="<?= $backupLeft <= 3 ? 'is-low' : '' ?>"><?= $backupLeft ?> of <?= TF_BACKUP_COUNT ?></strong></li>
                <li><span>Required by your team</span><strong><?= $required ? 'Yes' : 'No' ?></strong></li>
            </ul>
            <div class="as-split">
                <form method="POST" class="as-form">
                    <?= CsrfToken::field() ?>
                    <input type="hidden" name="action" value="tf_new_codes">
                    <h3>New backup codes</h3>
                    <p class="as-muted">Makes ten new codes. The old ones stop working.</p>
                    <?= $codeField('Code from your app, or a backup code') ?>
                    <button type="submit" class="as-btn">Make new codes</button>
                </form>
                <?php if (!$required): ?>
                <form method="POST" class="as-form" data-confirm="Turn off two-step sign-in? Signing in will only need your password.">
                    <?= CsrfToken::field() ?>
                    <input type="hidden" name="action" value="tf_disable">
                    <h3>Turn off</h3>
                    <p class="as-muted">Signing in will only need your password. To move to a new phone, turn it off and set it up again.</p>
                    <?= $codeField('Code from your app, or a backup code') ?>
                    <button type="submit" class="as-btn as-btn--danger">Turn off</button>
                </form>
                <?php else: ?>
                <div class="as-form">
                    <h3>New phone?</h3>
                    <p class="as-muted">Your team requires two-step sign-in, so it can't be turned off here. To move it to a new phone, ask a boss to reset it in Settings → Security, then set it up again at your next sign-in.</p>
                </div>
                <?php endif; ?>
            </div>

        <?php elseif ($tfSetting): ?>
            <?php $uri = tf_otpauth_uri((string) $tf['secret'], $username); ?>
            <ol class="as-steps">
                <li>
                    <h3>Scan this with your authenticator app</h3>
                    <p class="as-muted">Any app works: Microsoft Authenticator, Google Authenticator, Authy, 1Password… In the app, choose <em>Add account</em> and scan.</p>
                    <div class="as-qr-row">
                        <div class="as-qr" id="tfQr" data-uri="<?= $e($uri) ?>" role="img" aria-label="QR code for your authenticator app"></div>
                        <div class="as-key">
                            <span class="as-muted">Can't scan? Type this key instead (time-based):</span>
                            <code class="as-key__value" id="tfKey"><?= $e(trim(chunk_split((string) $tf['secret'], 4, ' '))) ?></code>
                            <button type="button" class="as-btn as-btn--small" data-copy-key>Copy key</button>
                        </div>
                    </div>
                </li>
                <li>
                    <h3>Type the 6-digit code the app shows</h3>
                    <form method="POST" class="as-form as-form--inline">
                        <?= CsrfToken::field() ?>
                        <input type="hidden" name="action" value="tf_confirm">
                        <?= $codeField() ?>
                        <button type="submit" class="as-btn as-btn--primary">Turn on</button>
                    </form>
                </li>
            </ol>
            <form method="POST" class="as-cancel">
                <?= CsrfToken::field() ?>
                <input type="hidden" name="action" value="tf_cancel">
                <button type="submit" class="as-link">Cancel set-up</button>
            </form>

        <?php else: ?>
            <p>You'll need an authenticator app on your phone, such as Microsoft Authenticator or Google Authenticator.</p>
            <?php if ($required && !$mustSetUp): ?>
                <p class="as-muted">Your team requires two-step sign-in, so you'll be asked to set it up at your next sign-in anyway.</p>
            <?php endif; ?>
            <form method="POST">
                <?= CsrfToken::field() ?>
                <input type="hidden" name="action" value="tf_start">
                <button type="submit" class="as-btn as-btn--primary">Set up two-step sign-in</button>
            </form>
        <?php endif; ?>
    </section>

    <?php if (!$mustSetUp): ?>
    <section class="as-card" aria-labelledby="sessTitle">
        <div class="as-card__head">
            <div>
                <h2 id="sessTitle">Where you're signed in</h2>
                <p class="as-muted">Browsers and apps signed in to your account now. Sign out of any you don't recognise, then change your password.</p>
            </div>
            <?php if (count($activeSess) > 1): ?>
            <form method="POST" data-confirm="Sign out of every other browser and app? This one stays signed in.">
                <?= CsrfToken::field() ?>
                <input type="hidden" name="action" value="us_end_others">
                <button type="submit" class="as-btn">Sign out everywhere else</button>
            </form>
            <?php endif; ?>
        </div>
        <?php if (!$sessReady || !$activeSess): ?>
            <p class="as-muted">Sign-ins are listed here from your next sign-in.</p>
        <?php else: ?>
        <ul class="as-sessions">
            <?php foreach ($activeSess as $s): $here = (int) $s['id'] === $thisSess; ?>
            <li class="as-session<?= $here ? ' is-here' : '' ?>">
                <div class="as-session__main">
                    <strong><?= $e($s['device']) ?></strong>
                    <?php if ($here): ?><span class="as-pill is-on">This device</span><?php endif; ?>
                    <span class="as-muted">
                        <?= $e($s['ip_address'] ?: 'Unknown address') ?> ·
                        Signed in <?= $e(us_when($s['created_at'])) ?> ·
                        Active <?= $e(us_when($s['last_seen_at'])) ?>
                        <?= $s['remembered_until'] && $rememberOn ? ' · Kept signed in until ' . $e(date('j M', strtotime((string) $s['remembered_until']))) : '' ?>
                    </span>
                </div>
                <?php if (!$here): ?>
                <form method="POST">
                    <?= CsrfToken::field() ?>
                    <input type="hidden" name="action" value="us_end">
                    <input type="hidden" name="session" value="<?= (int) $s['id'] ?>">
                    <button type="submit" class="as-btn as-btn--small">Sign out</button>
                </form>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>

    <section class="as-card" aria-labelledby="recentTitle">
        <div class="as-card__head">
            <div>
                <h2 id="recentTitle">Recent sign-ins</h2>
                <p class="as-muted">Your last 10 sign-ins<?= $failed7d ? ' · <strong class="as-warn">' . $failed7d . ' failed ' . ($failed7d === 1 ? 'attempt' : 'attempts') . ' in the last 7 days</strong>' : '' ?></p>
            </div>
        </div>
        <?php if (!$recentSess): ?>
            <p class="as-muted">Sign-ins are listed here from your next sign-in.</p>
        <?php else: ?>
        <div class="as-table-wrap">
            <table class="as-table">
                <thead><tr><th>When</th><th>Device</th><th>Address</th><th>How</th></tr></thead>
                <tbody>
                <?php foreach ($recentSess as $s): ?>
                    <tr>
                        <td class="as-nowrap" title="<?= $e($s['created_at']) ?>"><?= $e(us_when($s['created_at'])) ?></td>
                        <td><?= $e($s['device']) ?><?= (int) $s['id'] === $thisSess ? ' <span class="as-muted">(this device)</span>' : '' ?></td>
                        <td><?= $e($s['ip_address'] ?: '—') ?></td>
                        <td><?= $e(us_method_label((string) $s['method'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

</div>
</main>

<script src="../assets/vendor/qrcode-generator/qrcode.js?v=<?= $v('assets/vendor/qrcode-generator/qrcode.js') ?>" defer></script>
<script src="../assets/js/account-security.js?v=<?= $v('assets/js/account-security.js') ?>" defer></script>
</body>
</html>
