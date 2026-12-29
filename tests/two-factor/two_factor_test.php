<?php
/** Two-step sign-in. Run: php tests/two-factor/two_factor_test.php */
declare(strict_types=1);

require __DIR__ . '/../../includes/two_factor.php';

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

// ── RFC 6238 test values (SHA-1, 8 digits there; the last 6 digits here) ──
$secret = tf_base32_encode('12345678901234567890');
$check($secret === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'base32 encode');
$check(tf_base32_decode($secret) === '12345678901234567890', 'base32 round trip');
$check(tf_base32_decode('gezd gnbv-gy3t qojq') === '1234567890', 'key typed with spaces, dashes and lower case');
$check(tf_base32_decode('not base32!') === null, 'bad key refused');
foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $t => $want) {
    $check(tf_code($secret, tf_step($t)) === $want, "RFC 6238 code at $t");
}

// ── Checking codes ──────────────────────────────────────────────
$t = 1700000000;
$now = tf_step($t);
$check(tf_verify($secret, tf_code($secret, $now), 0, $t) === $now, 'current code');
$check(tf_verify($secret, tf_code($secret, $now - 1), 0, $t) === $now - 1, 'previous code (clock drift)');
$check(tf_verify($secret, tf_code($secret, $now + 1), 0, $t) === $now + 1, 'next code (clock drift)');
$check(tf_verify($secret, tf_code($secret, $now - 2), 0, $t) === null, 'old code refused');
$check(tf_verify($secret, tf_code($secret, $now), $now, $t) === null, 'same code twice refused');
$check(tf_verify($secret, substr(tf_code($secret, $now), 0, 3) . ' ' . substr(tf_code($secret, $now), 3), 0, $t) === $now, 'code with a space');
$check(tf_verify($secret, 'abcdef', 0, $t) === null && tf_verify($secret, '', 0, $t) === null, 'not a code');

$s = tf_new_secret();
$check(strlen($s) === 32 && tf_base32_decode($s) !== null && strlen((string) tf_base32_decode($s)) === 20, 'new secret is 160 bits');
$check($s !== tf_new_secret(), 'secrets are random');

$uri = tf_otpauth_uri('ABC', 'jo smith');
$check(str_starts_with($uri, 'otpauth://totp/ITOL%20CRM%3Ajo%20smith?secret=ABC&issuer=ITOL%20CRM'), 'authenticator link');

// ── Backup codes ────────────────────────────────────────────────
$codes = tf_new_backup_codes();
$check(count($codes) === 10 && count(array_unique($codes)) === 10, 'ten different backup codes');
$check((bool) array_product(array_map(static fn($c) => (int) preg_match('/^[a-z2-9]{4}-[a-z2-9]{4}$/', $c), $codes)), 'backup code format');
$check(!preg_match('/[01ilo]/', implode('', $codes)), 'no look-alike characters');
$check(tf_normalise_backup(' AB3D-ef7H ') === 'ab3def7h', 'backup codes ignore case, spaces and the dash');

// ── Who must use it ─────────────────────────────────────────────
$check(!tf_required_for('none', 'boss'), 'none: nobody');
$check(tf_required_for('bosses', 'boss') && tf_required_for('bosses', 'Developer') && !tf_required_for('bosses', 'staff') && !tf_required_for('bosses', 'manager'), 'bosses (and developers)');
$check(tf_required_for('everyone', 'staff'), 'everyone');
$check(array_keys(TF_POLICIES) === ['none', 'bosses', 'everyone'], 'policies');
$check(tf_setup_allowed('/x/pages/account_security.php') && tf_setup_allowed('/x/pages/logout.php') && !tf_setup_allowed('/x/pages/contacts.php') && !tf_setup_allowed('/x/actions/save_contact.php'), 'pages open while set-up is required');

// ── Wiring ──────────────────────────────────────────────────────
$login = $src('pages/Login.php');
$check(str_contains($login, "tf_after_password(\$conn, \$userData)") && str_contains($login, "'tf_pending'"), 'password step hands over to the code step');
$check(strpos($login, "\$next === 'code'") < strpos($login, "\$_SESSION['user_id'] = \$userData['id'];"), 'not signed in before the code');
$page = $src('pages/two_factor.php');
$check(str_contains($page, 'TF_PENDING_SECONDS') && str_contains($page, 'TF_MAX_TRIES') && str_contains($page, "'failed_2fa'"), 'code step: time limit, tries, logged');
$check(str_contains($page, 'session_regenerate_id(true)') && str_contains($page, 'CsrfToken::rotate()'), 'new session after the code');
$check(str_contains($page, "(int) (\$user['active'] ?? 1) === 1"), 'deactivated users still refused');
$guard = $src('includes/auth_security.php');
$check(str_contains($guard, "tf_setup_required") && str_contains($guard, 'tf_setup_allowed('), 'guard holds people who must set it up');
$check(str_contains($guard, "status IN ('failed', 'failed_2fa')"), 'wrong codes count towards the lockout');
$acct = $src('pages/account_security.php');
$check(str_contains($acct, 'CsrfToken::requireValid()'), 'account page checks the token');
$check(str_contains($acct, "tf_required_for(\$policy, \$role)") && str_contains($acct, "can't be turned off"), "can't turn off when required");
$check(substr_count($acct, 'tf_check_sign_in($conn, $username, $code) === null') === 2, 'new codes and turning off need a code');
$check(str_contains($src('includes/topnav.php'), 'account_security.php'), 'profile menu link');
$settings = $src('pages/settings.php');
$check(str_contains($settings, "'tf_policy'") && str_contains($settings, "'tf_reset'") && str_contains($settings, 'two_factor.reset'), 'boss controls, audited');
$js = $src('assets/js/account-security.js');
$check(!str_contains($js, 'innerHTML') && !str_contains($src('assets/vendor/qrcode-generator/qrcode.js'), 'innerHTML'), 'no innerHTML');
$check(str_contains($src('assets/vendor/qrcode-generator/qrcode.js'), 'Licensed under the MIT license'), 'QR library licence kept');
$inc = $src('includes/two_factor.php');
$check(!preg_match('/\b(ALTER|DROP)\b/', $inc) && !preg_match('/UPDATE\s+users\b|DELETE\s+FROM\s+users\b/i', $inc), 'never changes existing tables');
$check(str_contains($inc, 'password_hash(tf_normalise_backup('), 'backup codes stored hashed');
$mig = $src('database/migrations/2027_01_08_two_factor.sql');
$check(substr_count($mig, 'CREATE TABLE IF NOT EXISTS') === 3 && !preg_match('/^\s*(ALTER|UPDATE|DELETE|DROP|INSERT|TRUNCATE)\b/mi', $mig), 'migration only creates new tables');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
