<?php
/**
 * CRM-wide switches saved from Settings → System / Security
 * (config/data/settings.json). Read them with crm_setting('maintenance_mode').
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
        ];
    }

    function crm_settings_file(): string
    {
        return dirname(__DIR__) . '/config/data/settings.json';
    }

    /** All switches, saved values over the defaults. Unknown saved keys are ignored. */
    function crm_settings(bool $reload = false): array
    {
        static $settings = null;
        if ($settings === null || $reload) {
            $settings = crm_settings_defaults();
            $file = crm_settings_file();
            if (is_file($file)) {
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

    /** Saves the switches. Returns false when config/data/ isn't writable. */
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
