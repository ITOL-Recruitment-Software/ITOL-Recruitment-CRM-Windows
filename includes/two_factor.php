<?php
/**
 * Two-step sign-in: after the password, a 6-digit code from an authenticator
 * app (Microsoft Authenticator, Google Authenticator, Authy…), or one of ten
 * single-use backup codes.
 *
 * - Each person turns it on in Sign-in & security (pages/account_security.php).
 * - A boss can require it for bosses or for everyone (Settings → Security);
 *   someone who must have it and hasn't set it up is sent to set it up right
 *   after signing in, and can't use the CRM until they have.
 * - Off for everyone by default: nothing changes until someone turns it on.
 *
 * Codes follow RFC 6238 (TOTP: SHA-1, 30 seconds, 6 digits), accepting the
 * code before and after the current one for clock drift, and never the same
 * code twice. Backup codes are stored hashed (password_hash).
 *
 * Tables (created when first needed, or by
 * database/migrations/2027_01_08_two_factor.sql): user_two_factor,
 * user_backup_codes, two_factor_settings. Nothing existing is changed.
 */
declare(strict_types=1);

const TF_DIGITS = 6;
const TF_PERIOD = 30;
const TF_WINDOW = 1;          // steps either side of now
const TF_BACKUP_COUNT = 10;
const TF_PENDING_SECONDS = 300; // time to enter the code after the password
const TF_MAX_TRIES = 5;       // wrong codes before going back to the password
const TF_ISSUER = 'ITOL CRM';
const TF_POLICIES = ['none' => 'Not required', 'bosses' => 'Required for bosses', 'everyone' => 'Required for everyone'];

// ── Codes (pure) ─────────────────────────────────────────────────

function tf_base32_encode(string $bytes): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bytes) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

function tf_base32_decode(string $text): ?string
{
    $text = strtoupper(preg_replace('/[\s=-]+/', '', $text));
    if ($text === '' || preg_match('/[^A-Z2-7]/', $text)) {
        return null;
    }
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($text) as $c) {
        $bits .= str_pad(decbin(strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

/** A new random secret (160 bits, as base32). */
function tf_new_secret(): string
{
    return tf_base32_encode(random_bytes(20));
}

/** The code for a time step (RFC 4226 / 6238). */
function tf_code(string $secret, int $step): string
{
    $key = tf_base32_decode($secret) ?? '';
    $hash = hash_hmac('sha1', pack('J', $step), $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $num = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
    return str_pad((string) ($num % (10 ** TF_DIGITS)), TF_DIGITS, '0', STR_PAD_LEFT);
}

function tf_step(?int $time = null): int
{
    return intdiv($time ?? time(), TF_PERIOD);
}

/**
 * Check a code. Returns the matching time step, or null. Steps at or before
 * $lastStep are refused, so a code can't be used twice.
 */
function tf_verify(string $secret, string $code, int $lastStep = 0, ?int $time = null): ?int
{
    $code = preg_replace('/\s+/', '', $code);
    if (!preg_match('/^\d{' . TF_DIGITS . '}$/', (string) $code)) {
        return null;
    }
    $now = tf_step($time);
    for ($i = -TF_WINDOW; $i <= TF_WINDOW; $i++) {
        $step = $now + $i;
        if ($step > $lastStep && hash_equals(tf_code($secret, $step), $code)) {
            return $step;
        }
    }
    return null;
}

/** The link authenticator apps read from the QR code. */
function tf_otpauth_uri(string $secret, string $username): string
{
    $label = rawurlencode(TF_ISSUER . ':' . $username);
    return 'otpauth://totp/' . $label . '?secret=' . $secret . '&issuer=' . rawurlencode(TF_ISSUER)
        . '&algorithm=SHA1&digits=' . TF_DIGITS . '&period=' . TF_PERIOD;
}

/** Ten backup codes like "k7m2-9xqp" (no look-alike characters). */
function tf_new_backup_codes(int $count = TF_BACKUP_COUNT): array
{
    $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
    $codes = [];
    while (count($codes) < $count) {
        $c = '';
        for ($i = 0; $i < 8; $i++) {
            $c .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $codes[substr($c, 0, 4) . '-' . substr($c, 4)] = true;
    }
    return array_keys($codes);
}

/** Backup codes are compared without case, spaces or the dash. */
function tf_normalise_backup(string $code): string
{
    return strtolower(preg_replace('/[^A-Za-z0-9]/', '', $code));
}

/** Does this person have to use two-step sign-in under the policy? */
function tf_required_for(string $policy, string $role): bool
{
    return $policy === 'everyone' || ($policy === 'bosses' && in_array(strtolower($role), ['boss', 'developer'], true));
}

// ── Database ─────────────────────────────────────────────────────

function tf_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->query("CREATE TABLE IF NOT EXISTS user_two_factor (
        username VARCHAR(50) NOT NULL PRIMARY KEY,
        secret VARCHAR(64) NOT NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        last_step BIGINT NOT NULL DEFAULT 0,
        enabled_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS user_backup_codes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        used_at DATETIME NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_user_backup_codes_user (username)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS two_factor_settings (
        id TINYINT NOT NULL PRIMARY KEY,
        required_for VARCHAR(20) NOT NULL DEFAULT 'none',
        updated_by VARCHAR(50) NULL DEFAULT NULL,
        updated_at DATETIME NULL DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function tf_tables_ready(mysqli $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $r = $conn->query("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('user_two_factor', 'user_backup_codes', 'two_factor_settings')");
            $ready = $r && (int) $r->fetch_assoc()['n'] === 3;
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** 'none', 'bosses' or 'everyone'. */
function tf_policy(mysqli $conn): string
{
    if (!tf_tables_ready($conn)) {
        return 'none';
    }
    $r = $conn->query('SELECT required_for FROM two_factor_settings WHERE id = 1');
    $p = (string) ($r ? ($r->fetch_assoc()['required_for'] ?? 'none') : 'none');
    return isset(TF_POLICIES[$p]) ? $p : 'none';
}

function tf_set_policy(mysqli $conn, string $policy, string $by): void
{
    if (!isset(TF_POLICIES[$policy])) {
        throw new DomainException('Unknown policy');
    }
    tf_ensure($conn);
    $stmt = $conn->prepare('INSERT INTO two_factor_settings (id, required_for, updated_by, updated_at) VALUES (1, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE required_for = VALUES(required_for), updated_by = VALUES(updated_by), updated_at = NOW()');
    $stmt->bind_param('ss', $policy, $by);
    $stmt->execute();
    $stmt->close();
}

/** The person's row, or null. */
function tf_get(mysqli $conn, string $username): ?array
{
    if (!tf_tables_ready($conn)) {
        return null;
    }
    $stmt = $conn->prepare('SELECT * FROM user_two_factor WHERE username = ?');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function tf_enabled(mysqli $conn, string $username): bool
{
    $row = tf_get($conn, $username);
    return $row !== null && (int) $row['enabled'] === 1;
}

/** Start setting up: a new secret, not yet on. Returns the secret. */
function tf_start(mysqli $conn, string $username): string
{
    tf_ensure($conn);
    $secret = tf_new_secret();
    $stmt = $conn->prepare('INSERT INTO user_two_factor (username, secret, enabled) VALUES (?, ?, 0)
        ON DUPLICATE KEY UPDATE secret = IF(enabled = 1, secret, VALUES(secret))');
    $stmt->bind_param('ss', $username, $secret);
    $stmt->execute();
    $stmt->close();
    $row = tf_get($conn, $username);
    if ($row && (int) $row['enabled'] === 1) {
        throw new DomainException('Two-step sign-in is already on.');
    }
    return $secret;
}

/** Finish setting up with a code from the app. Returns the new backup codes. */
function tf_confirm(mysqli $conn, string $username, string $code): array
{
    $row = tf_get($conn, $username);
    if (!$row) {
        throw new DomainException('Start again: scan the QR code first.');
    }
    if ((int) $row['enabled'] === 1) {
        throw new DomainException('Two-step sign-in is already on.');
    }
    $step = tf_verify((string) $row['secret'], $code, (int) $row['last_step']);
    if ($step === null) {
        throw new DomainException("That code didn't match. Check the time on your phone is right, and type the newest code.");
    }
    $stmt = $conn->prepare('UPDATE user_two_factor SET enabled = 1, last_step = ?, enabled_at = NOW() WHERE username = ?');
    $stmt->bind_param('is', $step, $username);
    $stmt->execute();
    $stmt->close();
    return tf_replace_backup_codes($conn, $username);
}

/** New backup codes (the old ones stop working). Returns them in plain text, once. */
function tf_replace_backup_codes(mysqli $conn, string $username): array
{
    tf_ensure($conn);
    $codes = tf_new_backup_codes();
    $conn->begin_transaction();
    $del = $conn->prepare('DELETE FROM user_backup_codes WHERE username = ?');
    $del->bind_param('s', $username);
    $del->execute();
    $del->close();
    $ins = $conn->prepare('INSERT INTO user_backup_codes (username, code_hash) VALUES (?, ?)');
    foreach ($codes as $c) {
        $hash = password_hash(tf_normalise_backup($c), PASSWORD_DEFAULT);
        $ins->bind_param('ss', $username, $hash);
        $ins->execute();
    }
    $ins->close();
    $conn->commit();
    return $codes;
}

function tf_backup_left(mysqli $conn, string $username): int
{
    if (!tf_tables_ready($conn)) {
        return 0;
    }
    $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM user_backup_codes WHERE username = ? AND used_at IS NULL');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $n = (int) ($stmt->get_result()->fetch_assoc()['n'] ?? 0);
    $stmt->close();
    return $n;
}

/** Turn it off and forget the secret and backup codes. */
function tf_disable(mysqli $conn, string $username): void
{
    if (!tf_tables_ready($conn)) {
        return;
    }
    foreach (['DELETE FROM user_two_factor WHERE username = ?', 'DELETE FROM user_backup_codes WHERE username = ?'] as $sql) {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Check a code typed at sign-in: an app code, or a backup code (used up).
 * Returns 'app', 'backup' or null.
 */
function tf_check_sign_in(mysqli $conn, string $username, string $input): ?string
{
    $row = tf_get($conn, $username);
    if (!$row || (int) $row['enabled'] !== 1) {
        return null;
    }
    $digits = preg_replace('/\s+/', '', $input);
    if (preg_match('/^\d{' . TF_DIGITS . '}$/', (string) $digits)) {
        $step = tf_verify((string) $row['secret'], (string) $digits, (int) $row['last_step']);
        if ($step === null) {
            return null;
        }
        // Only move forward, so two quick sign-ins can't both use one code.
        $stmt = $conn->prepare('UPDATE user_two_factor SET last_step = ? WHERE username = ? AND last_step < ?');
        $stmt->bind_param('isi', $step, $username, $step);
        $stmt->execute();
        $ok = $stmt->affected_rows === 1;
        $stmt->close();
        return $ok ? 'app' : null;
    }
    $backup = tf_normalise_backup($input);
    if (strlen($backup) !== 8) {
        return null;
    }
    $stmt = $conn->prepare('SELECT id, code_hash FROM user_backup_codes WHERE username = ? AND used_at IS NULL');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as $r) {
        if (password_verify($backup, (string) $r['code_hash'])) {
            $id = (int) $r['id'];
            $use = $conn->prepare('UPDATE user_backup_codes SET used_at = NOW() WHERE id = ? AND used_at IS NULL');
            $use->bind_param('i', $id);
            $use->execute();
            $ok = $use->affected_rows === 1;
            $use->close();
            return $ok ? 'backup' : null;
        }
    }
    return null;
}

/** Everyone's status for Settings → Security: username => ['on' => bool, 'since' => ?string]. */
function tf_team_status(mysqli $conn): array
{
    if (!tf_tables_ready($conn)) {
        return [];
    }
    $out = [];
    $r = $conn->query('SELECT username, enabled, enabled_at FROM user_two_factor');
    foreach ($r ? $r->fetch_all(MYSQLI_ASSOC) : [] as $row) {
        $out[(string) $row['username']] = ['on' => (int) $row['enabled'] === 1, 'since' => $row['enabled_at']];
    }
    return $out;
}

// ── The sign-in steps ────────────────────────────────────────────

/**
 * After a correct password: what happens next. Returns 'code' (ask for the
 * code: the session holds only a pending sign-in), 'setup' (signed in, but
 * must set up two-step first) or 'done' (signed in as before).
 */
function tf_after_password(mysqli $conn, array $user): string
{
    $username = (string) $user['username'];
    if (tf_enabled($conn, $username)) {
        return 'code';
    }
    return tf_required_for(tf_policy($conn), (string) $user['role']) ? 'setup' : 'done';
}

/** Scripts someone who still has to set up two-step sign-in may use. */
function tf_setup_allowed(string $scriptFile): bool
{
    return in_array(basename($scriptFile), ['account_security.php', 'two_factor.php', 'Login.php', 'logout.php'], true);
}
