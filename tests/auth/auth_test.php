<?php
/** Sign-in security. Run: php tests/auth/auth_test.php */
declare(strict_types=1);

require __DIR__ . '/../../includes/auth_security.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};
$root = dirname(__DIR__, 2);
$src = static fn(string $rel): string => (string) file_get_contents($root . '/' . $rel);

// ── Session guard decisions ─────────────────────────────────────
$check(auth_guard_decision(null, 'staff') === 'end', 'deleted user is signed out');
$check(auth_guard_decision(['role' => 'staff', 'active' => 0], 'staff') === 'end', 'deactivated user is signed out');
$check(auth_guard_decision(['role' => 'staff', 'active' => '0'], 'staff') === 'end', 'deactivated (string) is signed out');
$check(auth_guard_decision(['role' => 'staff', 'active' => 1], 'staff') === 'ok', 'active user carries on');
$check(auth_guard_decision(['role' => 'staff'], 'staff') === 'ok', 'no active column: carries on as before');
$check(auth_guard_decision(['role' => 'staff', 'active' => 1], 'boss') === 'role', 'demoted boss gets the new role');
$check(auth_guard_decision(['role' => 'boss', 'active' => 1], 'staff') === 'role', 'promoted user gets the new role');

// ── Where to send someone whose session ended ───────────────────
$check(auth_login_url('/var/www/crm/pages/contacts.php') === 'Login.php', 'from a page');
$check(auth_login_url('/var/www/crm/actions/save.php') === '../pages/Login.php', 'from an action');

// ── IP address ──────────────────────────────────────────────────
$check(auth_client_ip(['REMOTE_ADDR' => '203.0.113.9']) === '203.0.113.9', 'IPv4');
$check(auth_client_ip(['REMOTE_ADDR' => '2001:db8::1']) === '2001:db8::1', 'IPv6');
$check(auth_client_ip(['REMOTE_ADDR' => 'nope', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4']) === '', 'only REMOTE_ADDR, and only valid');
$check(AUTH_USER_MAX_FAILED === 5 && AUTH_LOCK_MINUTES === 15, 'username lockout unchanged (5 in 15 minutes)');
$check(AUTH_IP_MAX_FAILED >= 20, 'per-computer limit high enough for a shared office');

// ── Wiring ──────────────────────────────────────────────────────
$config = $src('config/config.php');
$check(str_contains($config, "require_once __DIR__ . '/../includes/auth_security.php';") && str_contains($config, 'crm_session_guard($conn);'), 'every page runs the guard');
$check(str_contains($src('includes/ats.php'), 'crm_session_guard($conn)'), 'ATS scripts run the guard too');
$login = $src('pages/Login.php');
$check(str_contains($login, 'CsrfToken::field()') && str_contains($login, 'CsrfToken::validate('), 'login form has a token');
$check(str_contains($login, 'auth_ip_failures(') && str_contains($login, 'auth_user_failures('), 'both lockouts');
$check(str_contains($login, 'session_regenerate_id(true)') && str_contains($login, 'CsrfToken::rotate()'), 'new session id and token on sign-in');
$check(str_contains($login, "password_verify(\$password, '\$2y\$10\$"), 'unknown users still take the same time');
$logout = $src('pages/logout.php');
$check(str_contains($logout, 'setcookie(session_name()') && str_contains($logout, 'session_destroy()') && str_contains($logout, 'signed_out=1'), 'logout removes the cookie');
$mig = $src('database/migrations/2027_01_07_login_security.sql');
$check(str_contains($mig, 'ADD COLUMN ip_address VARCHAR(45) NULL DEFAULT NULL') && !preg_match('/^\s*(UPDATE|DELETE|DROP|INSERT|TRUNCATE)\b/mi', $mig) && !preg_match('/\b(MODIFY|CHANGE|RENAME)\b/i', $mig), 'migration only adds a column and an index');
$inc = $src('includes/auth_security.php');
$check(!preg_match('/\b(UPDATE|DELETE FROM|ALTER|DROP)\b/', $inc), 'guard never changes stored data');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
