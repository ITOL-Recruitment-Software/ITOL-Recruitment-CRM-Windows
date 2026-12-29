<?php
/**
 * Sign-in security shared by every page (loaded by config/config.php).
 *
 * - crm_session_guard(): on every request with a signed-in session, checks the
 *   user still exists and is active, and takes their role from the database.
 *   A deactivated or deleted user is signed out straight away (before, they
 *   kept their session until it timed out); a demoted or promoted user gets
 *   the new role on their next click.
 * - Login protection for pages/Login.php: besides the existing 5 failures per
 *   username in 15 minutes, at most AUTH_IP_MAX_FAILED failures from one
 *   computer (IP address) in 15 minutes, once login_logs has the ip_address
 *   column (database/migrations/2027_01_07_login_security.sql). Without the
 *   column everything works as before.
 *
 * Nothing here changes stored data except adding rows to login_logs, as the
 * login page always has.
 */
declare(strict_types=1);

const AUTH_LOCK_MINUTES = 15;
const AUTH_USER_MAX_FAILED = 5;
const AUTH_IP_MAX_FAILED = 30;
const AUTH_ENDED_MESSAGE = 'Your session has ended. Please sign in again.';

/** The visitor's IP address (REMOTE_ADDR only: forwarded headers can be faked), or ''. */
function auth_client_ip(?array $server = null): string
{
    $ip = (string) (($server ?? $_SERVER)['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
}

/** login_logs has the ip_address column (migration 2027_01_07). */
function auth_logs_have_ip(mysqli $conn): bool
{
    static $has = null;
    if ($has === null) {
        try {
            $r = $conn->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'login_logs' AND COLUMN_NAME = 'ip_address'");
            $has = $r && $r->num_rows > 0;
        } catch (Throwable $e) {
            $has = false;
        }
    }
    return $has;
}

/** Record a sign-in attempt (with the IP address when the column exists). */
function auth_log_attempt(mysqli $conn, string $username, string $status, string $ip = ''): void
{
    $username = mb_substr($username, 0, 50);
    if ($ip !== '' && auth_logs_have_ip($conn)) {
        $stmt = $conn->prepare('INSERT INTO login_logs (username_attempted, status, ip_address) VALUES (?, ?, ?)');
        $stmt->bind_param('sss', $username, $status, $ip);
    } else {
        $stmt = $conn->prepare('INSERT INTO login_logs (username_attempted, status) VALUES (?, ?)');
        $stmt->bind_param('ss', $username, $status);
    }
    $stmt->execute();
    $stmt->close();
}

/** Failed attempts for this username in the last AUTH_LOCK_MINUTES. */
function auth_user_failures(mysqli $conn, string $username): int
{
    $minutes = AUTH_LOCK_MINUTES;
    // Wrong passwords and wrong two-step codes both count.
    $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM login_logs WHERE username_attempted = ? AND status IN ('failed', 'failed_2fa') AND created_at > NOW() - INTERVAL ? MINUTE");
    $stmt->bind_param('si', $username, $minutes);
    $stmt->execute();
    $n = (int) ($stmt->get_result()->fetch_assoc()['n'] ?? 0);
    $stmt->close();
    return $n;
}

/** Failed attempts from this IP address in the last AUTH_LOCK_MINUTES (0 without the column). */
function auth_ip_failures(mysqli $conn, string $ip): int
{
    if ($ip === '' || !auth_logs_have_ip($conn)) {
        return 0;
    }
    $minutes = AUTH_LOCK_MINUTES;
    $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM login_logs WHERE ip_address = ? AND status = 'failed' AND created_at > NOW() - INTERVAL ? MINUTE");
    $stmt->bind_param('si', $ip, $minutes);
    $stmt->execute();
    $n = (int) ($stmt->get_result()->fetch_assoc()['n'] ?? 0);
    $stmt->close();
    return $n;
}

/**
 * What the guard should do for a session, given the user's row (or null if
 * the user no longer exists): 'ok', 'end', or 'role' (keep going with the
 * database role). Pure, for the tests.
 */
function auth_guard_decision(?array $row, string $sessionRole): string
{
    if ($row === null) {
        return 'end';
    }
    if (array_key_exists('active', $row) && (int) $row['active'] !== 1) {
        return 'end';
    }
    return (string) ($row['role'] ?? '') === $sessionRole ? 'ok' : 'role';
}

/** Where the sign-in page is, seen from the running script. */
function auth_login_url(string $scriptFile): string
{
    return basename(dirname($scriptFile)) === 'pages' ? 'Login.php' : '../pages/Login.php';
}

/** End the session now and answer: a redirect for page loads, 401 JSON for everything else. */
function auth_end_session(): never
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $p['path'],
            'domain' => $p['domain'],
            'secure' => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
    }
    session_destroy();

    $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
    $isPage = basename(dirname($script)) === 'pages';
    $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    if ($isPage && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !str_contains($accept, 'application/json')) {
        header('Location: ' . auth_login_url($script) . '?ended=1');
        exit;
    }
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false, 'message' => AUTH_ENDED_MESSAGE, 'error' => 'Not logged in']);
    exit;
}

/**
 * Check a signed-in session against the users table (see the top of this
 * file). Does nothing without an active, signed-in session, and lets the
 * request through if the database can't be asked.
 */
function crm_session_guard(mysqli $conn): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $username = $_SESSION['username'] ?? null;
    if (!is_string($username) || $username === '') {
        return;
    }
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $stmt = $conn->prepare('SELECT * FROM users WHERE username = ?');
        if (!$stmt) {
            return;
        }
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    } catch (Throwable $e) {
        error_log('auth guard: ' . $e->getMessage());
        return;
    }

    $decision = auth_guard_decision($row, (string) ($_SESSION['role'] ?? ''));
    if ($decision === 'end') {
        auth_end_session();
    }
    if ($decision === 'role') {
        $_SESSION['role'] = (string) $row['role'];
        $_SESSION['developer_mode'] = ($row['role'] === 'developer');
    }

    // Signed out from another device (Sign-in & security → Sign out)?
    require_once __DIR__ . '/user_sessions.php';
    if (!us_touch($conn)) {
        auth_end_session();
    }

    // Two-step sign-in is required for this person but not set up yet: only
    // the set-up page (and sign-out) can be used until it is
    // (includes/two_factor.php).
    if (!empty($_SESSION['tf_setup_required'])) {
        require_once __DIR__ . '/two_factor.php';
        if (tf_enabled($conn, $username) || !tf_required_for(tf_policy($conn), (string) $row['role'])) {
            unset($_SESSION['tf_setup_required']);
            return;
        }
        $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
        if (tf_setup_allowed($script)) {
            return;
        }
        if (basename(dirname($script)) === 'pages' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            header('Location: account_security.php?setup=1');
            exit;
        }
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Set up two-step sign-in first (Sign-in & security).', 'error' => 'Two-step sign-in required']);
        exit;
    }
}
