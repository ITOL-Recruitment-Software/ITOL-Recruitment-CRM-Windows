<?php
/**
 * Settings switches: live values in config/data/settings.local.json (server-only),
 * moved over once from the old config/data/settings.json.
 * Runs on a temporary copy of includes/app_settings.php, so the real config/data/ is never touched.
 *   php tests/settings/settings_file_test.php
 */
declare(strict_types=1);

$checks = 0;
$failures = 0;
$check = static function (bool $ok, string $what) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};

$root = dirname(__DIR__, 2);
$tmp  = sys_get_temp_dir() . '/crm-settings-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/includes', 0777, true);
mkdir($tmp . '/config/data', 0777, true);
copy($root . '/includes/app_settings.php', $tmp . '/includes/app_settings.php');
require $tmp . '/includes/app_settings.php';

$local  = $tmp . '/config/data/settings.local.json';
$legacy = $tmp . '/config/data/settings.json';

$check(crm_settings_file() === $local, 'live file is settings.local.json');
$check(crm_settings_legacy_file() === $legacy, 'old file is settings.json');

// Nothing saved yet: defaults, and no file is made
$s = crm_settings(true);
$check($s === crm_settings_defaults(), 'no files: defaults');
$check(!is_file($local), 'no files: nothing created');

// The old file has the live values (as on the server today)
file_put_contents($legacy, json_encode(['maintenance_mode' => true, 'show_online_status' => false]));
$check(crm_setting('maintenance_mode') === false, 'cached until reload');
crm_settings(true);
$check(crm_setting('maintenance_mode') === true && crm_setting('show_online_status') === false, 'old file values are used');
$check(is_file($local), 'old file copied to settings.local.json on first read');
$check(json_decode((string) file_get_contents($local), true) === json_decode((string) file_get_contents($legacy), true), 'copy is identical');
$check(!glob($tmp . '/config/data/*.tmp'), 'no temporary files left');

// A deploy resets the old file to the defaults: the live values stay
file_put_contents($legacy, json_encode(['maintenance_mode' => false, 'show_online_status' => true]));
crm_settings(true);
$check(crm_setting('maintenance_mode') === true && crm_setting('show_online_status') === false, 'resetting the old file changes nothing');

// Saving writes settings.local.json only
$before = (string) file_get_contents($legacy);
$check(crm_save_settings(['maintenance_mode' => false, 'audit_log_enabled' => false]), 'save works');
$saved = json_decode((string) file_get_contents($local), true);
$check($saved['maintenance_mode'] === false && $saved['audit_log_enabled'] === false, 'saved to settings.local.json');
$check((string) file_get_contents($legacy) === $before, 'old file never written');
$check(crm_setting('audit_log_enabled') === false, 'saved value read back');

// The old file disappearing (e.g. removed from git later) changes nothing
unlink($legacy);
crm_settings(true);
$check(crm_setting('audit_log_enabled') === false, 'old file gone: live values kept');

// Unknown keys and bad JSON are ignored
file_put_contents($local, '{not json');
crm_settings(true);
$check(crm_settings() === crm_settings_defaults(), 'bad JSON: defaults');

// Repository files
$ignore = (string) file_get_contents($root . '/.gitignore');
$check(str_contains($ignore, "config/data/settings.local.json"), '.gitignore keeps settings.local.json out of the repository');
$check(str_contains((string) @file_get_contents($root . '/config/data/.htaccess'), 'Require all denied'), 'config/data/ is not served to browsers');

array_map('unlink', glob($tmp . '/config/data/*') ?: []);
@rmdir($tmp . '/config/data'); @rmdir($tmp . '/config');
@unlink($tmp . '/includes/app_settings.php'); @rmdir($tmp . '/includes'); @rmdir($tmp);

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
