<?php
/** Sessions and devices. Run: php tests/user-sessions/user_sessions_test.php */
declare(strict_types=1);

require __DIR__ . '/../../includes/user_sessions.php';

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

// ── Device names ────────────────────────────────────────────────
$ua = [
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36' => 'Chrome on Windows',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0' => 'Edge on Windows',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0' => 'Firefox on Windows',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_6) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15' => 'Safari on Mac',
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1' => 'Safari on iPhone',
    'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36' => 'Chrome on Android',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) itol-recruitment-crm-desktop/1.0.4 Chrome/140.0.0.0 Electron/45.0.0 Safari/537.36' => 'ITOL Windows app',
    '' => 'Unknown device',
    'curl/8.0' => 'Browser',
];
foreach ($ua as $agent => $want) {
    $check(us_device_label($agent) === $want, "device: $want");
}
$check(us_device_key(array_keys($ua)[0]) === us_device_key(str_replace('131', '132', array_keys($ua)[0])), 'a browser update is the same device');
$check(us_device_key(array_keys($ua)[0]) !== us_device_key(array_keys($ua)[2]), 'another browser is a new device');

// ── Keep me signed in cookie ────────────────────────────────────
$sel = str_repeat('a', 24);
$val = str_repeat('b', 64);
$check(us_parse_cookie("$sel:$val") === ['selector' => $sel, 'validator' => $val], 'cookie parsed');
foreach ([null, '', 'x', "$sel:$val:x", "$sel;$val", strtoupper("$sel:$val"), substr($sel, 1) . ":$val"] as $bad) {
    $check(us_parse_cookie($bad) === null, 'bad cookie refused: ' . var_export($bad, true));
}
$o = us_cookie_options(123);
$check($o['httponly'] === true && $o['samesite'] === 'Lax' && $o['path'] === '/' && $o['expires'] === 123, 'cookie is HTTP-only');
$check(US_REMEMBER_DAYS === 30 && US_ACTIVE_MINUTES === 120, '30 days; active means the last 2 hours');
$check(!us_remember_enabled(), 'off without settings');

// ── Words ───────────────────────────────────────────────────────
$now = strtotime('2027-01-15 12:00:00');
$check(us_when('2027-01-15 11:59:30', $now) === 'Just now', 'just now');
$check(us_when('2027-01-15 11:40:00', $now) === '20 minutes ago', 'minutes');
$check(us_when('2027-01-15 08:05:00', $now) === 'Today 08:05', 'today');
$check(us_when('2027-01-14 18:00:00', $now) === 'Yesterday 18:00', 'yesterday');
$check(us_when('2027-01-02 09:30:00', $now) === '2 Jan 09:30', 'this year');
$check(us_when('2026-12-02 09:30:00', $now) === '2 Dec 2026 09:30', 'last year');
$check(us_when(null) === '—', 'no date');
$check(us_method_label('two_step') === 'Password and code' && us_method_label('remembered') === 'Kept signed in' && us_method_label('?') === 'Password', 'how');

// ── Wiring ──────────────────────────────────────────────────────
$login = $src('pages/Login.php');
$check(substr_count($login, 'us_start(') === 2, 'password and remembered sign-ins are recorded');
$check(str_contains($login, 'us_remember_check($conn)') && str_contains($login, "!isset(\$_GET['signed_out'])"), 'remembered sign-in, but not straight after signing out');
$check(str_contains($login, '<?php if ($rememberOn): ?>'), 'checkbox only when a boss turned it on');
$check(str_contains($login, "'remember' => \$rememberOn && !empty(\$_POST['remember'])"), 'remember carried through the two-step code');
$check(str_contains($src('pages/two_factor.php'), 'us_start('), 'two-step sign-ins are recorded');
$check(str_contains($src('includes/auth_security.php'), 'if (!us_touch($conn))'), 'signed-out devices end on their next click');
$logout = $src('pages/logout.php');
$check(strpos($logout, 'session_destroy()') < strpos($logout, 'require_once'), 'logout ends the session before touching the database');
$check(str_contains($logout, 'us_remember_forget_cookie()') && str_contains($logout, 'us_sign_out('), 'logout forgets this device');
$acct = $src('pages/account_security.php');
$check(str_contains($acct, "'us_end'") && str_contains($acct, "'us_end_others'") && str_contains($acct, 'us_end_others($conn, $username, us_current_id())'), 'sign out one or everywhere else, only your own');
$check(str_contains($acct, '$id === us_current_id()'), "can't end this device from the list");
$inc = $src('includes/user_sessions.php');
$check(str_contains($inc, "\$selector, hash('sha256', \$validator), \$sessionId"), 'validator stored hashed');
$check(str_contains($inc, 'DELETE FROM user_remember_tokens WHERE username = ?'), 'a copied cookie ends every remembered sign-in');
$check(str_contains($inc, "(int) (\$user['active'] ?? 1) !== 1"), 'deactivated users are not signed back in');
$check(str_contains($inc, "(int) \$seen['total'] > 0") && str_contains($inc, "'new_sign_in'"), 'new-device alert, not on the first recorded sign-in');
$check(!preg_match('/\b(ALTER|DROP)\b/', $inc) && !preg_match('/(UPDATE|DELETE FROM)\s+(users|login_logs|notifications)\b/i', $inc), 'never changes existing tables');
$check(str_contains($src('includes/app_settings.php'), "'remember_me_enabled' => false"), 'Keep me signed in is off by default');
$check(str_contains($src('includes/notifications.php'), "'new_sign_in'"), 'alert type');
$check(str_contains($src('pages/settings.php'), "['audit_log_enabled', 'remember_me_enabled']"), 'boss switch');
$mig = $src('database/migrations/2027_01_09_user_sessions.sql');
$check(substr_count($mig, 'CREATE TABLE IF NOT EXISTS') === 2 && !preg_match('/^\s*(ALTER|UPDATE|DELETE|DROP|INSERT|TRUNCATE)\b/mi', $mig), 'migration only creates new tables');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
