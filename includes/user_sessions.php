<?php
/**
 * Sessions and devices: where each person is signed in.
 *
 * - Every sign-in gets a row in user_sessions (device, IP address, when).
 *   The session holds the row's id and a random key ($_SESSION['auth_sid']).
 * - crm_session_guard() (includes/auth_security.php) calls us_touch() on
 *   each request: it notes the time (at most once a minute) and ends the
 *   session if it was signed out from another device.
 * - Sign-in & security lists the active ones, with "Sign out" for each and
 *   "Sign out everywhere else".
 * - New device: the first sign-in from a browser or app not seen for this
 *   person in 90 days sends them a notification ("New sign-in").
 * - Keep me signed in (off until a boss turns it on in Settings → Security):
 *   a 30-day cookie (selector:validator, the validator stored hashed) that
 *   signs the person back in on this device. Used once, then replaced.
 *
 * Tables (created at sign-in, or by database/migrations/2027_01_09_user_sessions.sql):
 * user_sessions, user_remember_tokens. Nothing existing is changed.
 */
declare(strict_types=1);

const US_ACTIVE_MINUTES = 120;      // same as the pages' 2-hour idle timeout
const US_TOUCH_SECONDS = 60;
const US_REMEMBER_DAYS = 30;
const US_NEW_DEVICE_DAYS = 90;
const US_KEEP_DAYS = 180;           // rows older than this are tidied away
const US_REMEMBER_COOKIE = 'itol_remember';

// ── Pure helpers ─────────────────────────────────────────────────

/** "Chrome on Windows", "ITOL Windows app", "Safari on iPhone"… */
function us_device_label(string $ua): string
{
    if ($ua === '') {
        return 'Unknown device';
    }
    if (stripos($ua, 'Electron/') !== false) {
        return 'ITOL Windows app';
    }
    $os = match (true) {
        (bool) preg_match('/iPhone/i', $ua) => 'iPhone',
        (bool) preg_match('/iPad/i', $ua) => 'iPad',
        (bool) preg_match('/Android/i', $ua) => 'Android',
        (bool) preg_match('/Windows/i', $ua) => 'Windows',
        (bool) preg_match('/Mac OS X|Macintosh/i', $ua) => 'Mac',
        (bool) preg_match('/CrOS/i', $ua) => 'Chromebook',
        (bool) preg_match('/Linux/i', $ua) => 'Linux',
        default => '',
    };
    $browser = match (true) {
        (bool) preg_match('/Edg(e|A|iOS)?\//', $ua) => 'Edge',
        (bool) preg_match('/OPR\/|Opera/', $ua) => 'Opera',
        (bool) preg_match('/Firefox\/|FxiOS/', $ua) => 'Firefox',
        (bool) preg_match('/Chrome\/|CriOS/', $ua) => 'Chrome',
        (bool) preg_match('/Safari\//', $ua) => 'Safari',
        default => 'Browser',
    };
    return $os === '' ? $browser : $browser . ' on ' . $os;
}

/** What counts as "the same device" for new-device alerts: the label. */
function us_device_key(string $ua): string
{
    return hash('sha256', us_device_label($ua));
}

/** A cookie value "selector:validator" split, or null. */
function us_parse_cookie(?string $value): ?array
{
    if (!is_string($value) || !preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $value, $m)) {
        return null;
    }
    return ['selector' => $m[1], 'validator' => $m[2]];
}

function us_cookie_options(int $expires): array
{
    return [
        'expires' => $expires,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function us_remember_enabled(): bool
{
    return function_exists('crm_setting') && crm_setting('remember_me_enabled');
}

// ── Database ─────────────────────────────────────────────────────

function us_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->query("CREATE TABLE IF NOT EXISTS user_sessions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL,
        sid_hash CHAR(64) NOT NULL,
        device VARCHAR(80) NOT NULL DEFAULT '',
        device_key CHAR(64) NOT NULL DEFAULT '',
        user_agent VARCHAR(255) NOT NULL DEFAULT '',
        ip_address VARCHAR(45) NULL DEFAULT NULL,
        method VARCHAR(20) NOT NULL DEFAULT 'password',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ended_at DATETIME NULL DEFAULT NULL,
        ended_reason VARCHAR(30) NULL DEFAULT NULL,
        KEY idx_user_sessions_user (username, ended_at, last_seen_at),
        KEY idx_user_sessions_device (username, device_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS user_remember_tokens (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL,
        selector CHAR(24) NOT NULL,
        validator_hash CHAR(64) NOT NULL,
        session_id INT NULL DEFAULT NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_user_remember_selector (selector),
        KEY idx_user_remember_user (username)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function us_ready(mysqli $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $r = $conn->query("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('user_sessions', 'user_remember_tokens')");
            $ready = $r && (int) $r->fetch_assoc()['n'] === 2;
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

function us_exec(mysqli $conn, string $sql, string $types, array $params): int
{
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    return $n;
}

function us_rows(mysqli $conn, string $sql, string $types, array $params): array
{
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Record a sign-in for the current (already regenerated) session.
 * $method: 'password', 'two_step' or 'remembered'. Never stops a sign-in:
 * any database problem is logged and ignored.
 */
function us_start(mysqli $conn, string $username, string $method = 'password', bool $remember = false, ?string $ip = null): void
{
    try {
        us_ensure($conn);
        $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $device = us_device_label($ua);
        $key = us_device_key($ua);
        $ip = $ip ?? (function_exists('auth_client_ip') ? auth_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $sid = bin2hex(random_bytes(32));
        $hash = hash('sha256', $sid);

        // New device? Only when this person has signed in before (so turning
        // this on doesn't alert everyone once), and not with this device lately.
        $seen = us_rows($conn, 'SELECT
                COUNT(*) AS total,
                SUM(device_key = ? AND created_at > NOW() - INTERVAL ' . US_NEW_DEVICE_DAYS . ' DAY) AS same
            FROM user_sessions WHERE username = ?', 'ss', [$key, $username])[0] ?? ['total' => 0, 'same' => 0];

        us_exec($conn, 'INSERT INTO user_sessions (username, sid_hash, device, device_key, user_agent, ip_address, method)
            VALUES (?, ?, ?, ?, ?, ?, ?)', 'sssssss', [$username, $hash, $device, $key, $ua, $ip, $method]);
        $id = (int) $conn->insert_id;
        $_SESSION['auth_sid'] = ['id' => $id, 'key' => $sid];

        if ((int) $seen['total'] > 0 && (int) $seen['same'] === 0 && $method !== 'remembered' && function_exists('notify')) {
            notify($conn, $username, 'new_sign_in', 'New sign-in: ' . $device,
                'Someone signed in to your account from ' . $device . ($ip ? ' (' . $ip . ')' : '') . '. If this wasn\'t you, change your password and sign out everywhere else.',
                'account_security.php', null, null, 'new_sign_in:' . $id);
        }

        if ($remember && us_remember_enabled()) {
            us_remember_issue($conn, $username, $id);
        }

        // Tidy up old rows (only in these new tables).
        if (random_int(1, 20) === 1) {
            $conn->query('DELETE FROM user_sessions WHERE created_at < NOW() - INTERVAL ' . US_KEEP_DAYS . ' DAY');
            $conn->query('DELETE FROM user_remember_tokens WHERE expires_at < NOW()');
        }
    } catch (Throwable $e) {
        error_log('user_sessions: start: ' . $e->getMessage());
    }
}

/**
 * Each request: note the time, and say whether this session was signed out
 * from another device. Returns false when the session must end.
 */
function us_touch(mysqli $conn): bool
{
    $s = $_SESSION['auth_sid'] ?? null;
    if (!is_array($s) || empty($s['id']) || !us_ready($conn)) {
        return true; // signed in before this existed: nothing to check
    }
    try {
        $row = us_rows($conn, 'SELECT sid_hash, ended_at, TIMESTAMPDIFF(SECOND, last_seen_at, NOW()) AS idle FROM user_sessions WHERE id = ?', 'i', [(int) $s['id']])[0] ?? null;
        if (!$row || !hash_equals((string) $row['sid_hash'], hash('sha256', (string) $s['key']))) {
            return true; // row tidied away: carry on as before
        }
        if ($row['ended_at'] !== null) {
            return false;
        }
        if ((int) $row['idle'] >= US_TOUCH_SECONDS) {
            us_exec($conn, 'UPDATE user_sessions SET last_seen_at = NOW() WHERE id = ?', 'i', [(int) $s['id']]);
        }
    } catch (Throwable $e) {
        error_log('user_sessions: touch: ' . $e->getMessage());
    }
    return true;
}

/** The current session's row id, or 0. */
function us_current_id(): int
{
    $s = $_SESSION['auth_sid'] ?? null;
    return is_array($s) ? (int) ($s['id'] ?? 0) : 0;
}

/** Where this person is signed in now (newest first). */
function us_active(mysqli $conn, string $username): array
{
    if (!us_ready($conn)) {
        return [];
    }
    // Remembered sign-ins only count while Keep me signed in is turned on.
    $remembered = us_remember_enabled()
        ? ' OR EXISTS (SELECT 1 FROM user_remember_tokens t WHERE t.session_id = s.id AND t.expires_at > NOW())'
        : '';
    return us_rows($conn, 'SELECT s.id, s.device, s.ip_address, s.method, s.created_at, s.last_seen_at,
            (SELECT MAX(t.expires_at) FROM user_remember_tokens t WHERE t.session_id = s.id AND t.expires_at > NOW()) AS remembered_until
        FROM user_sessions s
        WHERE s.username = ? AND s.ended_at IS NULL
          AND (s.last_seen_at > NOW() - INTERVAL ' . US_ACTIVE_MINUTES . ' MINUTE' . $remembered . ')
        ORDER BY s.last_seen_at DESC', 's', [$username]);
}

/** Recent sign-ins (newest first). */
function us_recent(mysqli $conn, string $username, int $limit = 10): array
{
    if (!us_ready($conn)) {
        return [];
    }
    return us_rows($conn, 'SELECT id, device, ip_address, method, created_at, ended_at, ended_reason
        FROM user_sessions WHERE username = ? ORDER BY created_at DESC, id DESC LIMIT ?', 'si', [$username, $limit]);
}

/** End one of this person's sessions (and its keep-me-signed-in cookie). */
function us_end(mysqli $conn, string $username, int $id, string $reason = 'signed_out'): bool
{
    if (!us_ready($conn)) {
        return false;
    }
    $n = us_exec($conn, 'UPDATE user_sessions SET ended_at = NOW(), ended_reason = ? WHERE id = ? AND username = ? AND ended_at IS NULL', 'sis', [$reason, $id, $username]);
    us_exec($conn, 'DELETE FROM user_remember_tokens WHERE session_id = ? AND username = ?', 'is', [$id, $username]);
    return $n > 0;
}

/** End all this person's sessions except $keepId. Returns how many. */
function us_end_others(mysqli $conn, string $username, int $keepId, string $reason = 'signed_out_elsewhere'): int
{
    if (!us_ready($conn)) {
        return 0;
    }
    $n = us_exec($conn, 'UPDATE user_sessions SET ended_at = NOW(), ended_reason = ? WHERE username = ? AND id <> ? AND ended_at IS NULL', 'ssi', [$reason, $username, $keepId]);
    us_exec($conn, 'DELETE FROM user_remember_tokens WHERE username = ? AND (session_id IS NULL OR session_id <> ?)', 'si', [$username, $keepId]);
    return $n;
}

// ── Keep me signed in ────────────────────────────────────────────

function us_remember_issue(mysqli $conn, string $username, int $sessionId): void
{
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + US_REMEMBER_DAYS * 86400;
    us_exec($conn, 'INSERT INTO user_remember_tokens (username, selector, validator_hash, session_id, expires_at) VALUES (?, ?, ?, ?, FROM_UNIXTIME(?))',
        'sssii', [$username, $selector, hash('sha256', $validator), $sessionId, $expires]);
    setcookie(US_REMEMBER_COOKIE, $selector . ':' . $validator, us_cookie_options($expires));
}

function us_remember_forget_cookie(): void
{
    if (isset($_COOKIE[US_REMEMBER_COOKIE])) {
        setcookie(US_REMEMBER_COOKIE, '', us_cookie_options(time() - 42000));
        unset($_COOKIE[US_REMEMBER_COOKIE]);
    }
}

/**
 * Sign out: end this session's row and its keep-me-signed-in token.
 * $sid is $_SESSION['auth_sid'] from before the session was cleared.
 */
function us_sign_out(mysqli $conn, $sid, ?string $cookie): void
{
    try {
        if (!us_ready($conn)) {
            return;
        }
        if (is_array($sid) && !empty($sid['id'])) {
            $row = us_rows($conn, 'SELECT username, sid_hash FROM user_sessions WHERE id = ?', 'i', [(int) $sid['id']])[0] ?? null;
            if ($row && hash_equals((string) $row['sid_hash'], hash('sha256', (string) ($sid['key'] ?? '')))) {
                us_end($conn, (string) $row['username'], (int) $sid['id'], 'signed_out');
            }
        }
        $c = us_parse_cookie($cookie);
        if ($c) {
            us_exec($conn, 'DELETE FROM user_remember_tokens WHERE selector = ?', 's', [$c['selector']]);
        }
    } catch (Throwable $e) {
        error_log('user_sessions: sign out: ' . $e->getMessage());
    }
}

/**
 * The sign-in page calls this when nobody is signed in: a valid
 * keep-me-signed-in cookie returns the user row (and swaps the cookie for a
 * new one); anything else returns null and removes the cookie.
 */
function us_remember_check(mysqli $conn): ?array
{
    $c = us_parse_cookie($_COOKIE[US_REMEMBER_COOKIE] ?? null);
    if (!$c) {
        us_remember_forget_cookie();
        return null;
    }
    try {
        if (!us_remember_enabled() || !us_ready($conn)) {
            us_remember_forget_cookie();
            return null;
        }
        $t = us_rows($conn, 'SELECT id, username, validator_hash, session_id FROM user_remember_tokens WHERE selector = ? AND expires_at > NOW()', 's', [$c['selector']])[0] ?? null;
        if (!$t) {
            us_remember_forget_cookie();
            return null;
        }
        if (!hash_equals((string) $t['validator_hash'], hash('sha256', $c['validator']))) {
            // Right selector, wrong validator: the cookie may have been
            // copied. End all of this person's remembered sign-ins.
            us_exec($conn, 'DELETE FROM user_remember_tokens WHERE username = ?', 's', [(string) $t['username']]);
            us_remember_forget_cookie();
            return null;
        }
        us_exec($conn, 'DELETE FROM user_remember_tokens WHERE id = ?', 'i', [(int) $t['id']]);
        if (!empty($t['session_id'])) {
            us_exec($conn, "UPDATE user_sessions SET ended_at = NOW(), ended_reason = 'renewed' WHERE id = ? AND ended_at IS NULL", 'i', [(int) $t['session_id']]);
        }
        $user = us_rows($conn, 'SELECT * FROM users WHERE username = ?', 's', [(string) $t['username']])[0] ?? null;
        if (!$user || (int) ($user['active'] ?? 1) !== 1) {
            us_remember_forget_cookie();
            return null;
        }
        return $user;
    } catch (Throwable $e) {
        error_log('user_sessions: remember: ' . $e->getMessage());
        return null;
    }
}

/** "Just now", "5 minutes ago", "Today 14:05", "12 Jan 09:30". */
function us_when(?string $at, ?int $now = null): string
{
    if (!$at) {
        return '—';
    }
    $t = strtotime($at);
    $now = $now ?? time();
    $ago = $now - $t;
    if ($ago < 90) {
        return 'Just now';
    }
    if ($ago < 3600) {
        return intdiv($ago, 60) . ' minutes ago';
    }
    if (date('Y-m-d', $t) === date('Y-m-d', $now)) {
        return 'Today ' . date('H:i', $t);
    }
    if (date('Y-m-d', $t) === date('Y-m-d', $now - 86400)) {
        return 'Yesterday ' . date('H:i', $t);
    }
    return date('j M' . (date('Y', $t) === date('Y', $now) ? '' : ' Y') . ' H:i', $t);
}

/** How someone signed in, in words. */
function us_method_label(string $method): string
{
    return [
        'password' => 'Password',
        'two_step' => 'Password and code',
        'backup_code' => 'Password and backup code',
        'remembered' => 'Kept signed in',
    ][$method] ?? 'Password';
}
