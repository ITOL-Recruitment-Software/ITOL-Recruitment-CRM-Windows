<?php
/**
 * CRM-wide switches saved from Settings → System / Security.
 * Read them with crm_setting('maintenance_mode').
 *
 * Where they are kept:
 * - The defaults are in crm_settings_defaults() below.
 * - The live values are in config/data/settings.local.json, which is only on
 *   the server (in .gitignore), so deploying new code never resets them.
 * - config/data/settings.json is the old file, still in the repository. It is
 *   read only while settings.local.json doesn't exist yet: the first time the
 *   new code runs, its values are copied to settings.local.json and it is
 *   never read again.
 */

if (!function_exists('crm_settings_defaults')) {
    function crm_settings_defaults(): array
    {
        return [
            'maintenance_mode'    => false, // only bosses can use the CRM
            'allow_staff_exports' => false, // staff may export their own contacts and reports
            'show_online_status'  => true,  // show who is online in Settings
            'audit_log_enabled'   => true,  // record user and settings changes
            'festive_theme'       => true,  // Christmas / New Year look in December and early January
            'remember_me_enabled' => false, // "Keep me signed in for 30 days" on the sign-in page
            'ivy_enabled'         => false, // Ivy: needs attention, next steps (includes/ivy.php)
        ];
    }

    /** The live settings file: server-only, never in the repository. */
    function crm_settings_file(): string
    {
        return dirname(__DIR__) . '/config/data/settings.local.json';
    }

    /** The old settings file (in the repository). Read only until settings.local.json exists. */
    function crm_settings_legacy_file(): string
    {
        return dirname(__DIR__) . '/config/data/settings.json';
    }

    /**
     * The file to read: settings.local.json, or the first time only, the old
     * settings.json, which is then copied to settings.local.json so the live
     * values move over by themselves. Returns '' when neither exists.
     */
    function crm_settings_read_path(): string
    {
        $file = crm_settings_file();
        if (is_file($file)) {
            return $file;
        }
        $legacy = crm_settings_legacy_file();
        if (!is_file($legacy)) {
            return '';
        }
        // Copy through a temporary file and rename, so no request ever sees half a file.
        $dir = dirname($file);
        if (is_writable($dir)) {
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@copy($legacy, $tmp) && !is_file($file)) {
                @rename($tmp, $file);
            }
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        return is_file($file) ? $file : $legacy;
    }

    /** All switches, saved values over the defaults. Unknown saved keys are ignored. */
    function crm_settings(bool $reload = false): array
    {
        static $settings = null;
        if ($settings === null || $reload) {
            $settings = crm_settings_defaults();
            $file = crm_settings_read_path();
            if ($file !== '') {
                $json = json_decode((string) @file_get_contents($file), true);
                if (is_array($json)) {
                    foreach ($settings as $key => $default) {
                        if (array_key_exists($key, $json)) {
                            $settings[$key] = (bool) $json[$key];
                        }
                    }
                }
            }
        }
        return $settings;
    }

    function crm_setting(string $key): bool
    {
        return (bool) (crm_settings()[$key] ?? false);
    }

    /** Saves the switches to settings.local.json. Returns false when config/data/ isn't writable. */
    function crm_save_settings(array $values): bool
    {
        $data = [];
        foreach (crm_settings_defaults() as $key => $default) {
            $data[$key] = (bool) ($values[$key] ?? $default);
        }
        $file = crm_settings_file();
        $dir  = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $ok   = $json !== false && @file_put_contents($file, $json, LOCK_EX) !== false;
        if ($ok) {
            crm_settings(true);
        }
        return $ok;
    }

    /** May this user export? Bosses always; staff only when the switch is on. */
    function crm_can_export(string $role): bool
    {
        return strtolower($role) === 'boss' || crm_setting('allow_staff_exports');
    }

    /**
     * Maintenance mode: while it's on, only bosses can use the CRM pages;
     * everyone else signed in sees a "closed for maintenance" page.
     * Called from includes/ui.php, which every CRM page loads. The sign-in
     * and sign-out pages stay open so a boss can still sign in.
     */
    function crm_enforce_maintenance(): void
    {
        if (!crm_setting('maintenance_mode') || empty($_SESSION['username'])) {
            return;
        }
        $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (in_array(strtolower($page), ['login.php', 'logout.php'], true)) {
            return;
        }
        // Role from the database (current), falling back to the one saved at sign-in.
        $role = strtolower((string) ($_SESSION['role'] ?? ''));
        if (isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli) {
            $stmt = $GLOBALS['conn']->prepare('SELECT role FROM users WHERE username = ?');
            if ($stmt) {
                $name = (string) $_SESSION['username'];
                $stmt->bind_param('s', $name);
                $stmt->execute();
                $role = strtolower((string) ($stmt->get_result()->fetch_assoc()['role'] ?? ''));
                $stmt->close();
            }
        }
        if ($role === 'boss') {
            return;
        }
        require_once __DIR__ . '/abort.php';
        abort(503, 'The CRM is closed for maintenance. Please try again a little later.');
    }
}
