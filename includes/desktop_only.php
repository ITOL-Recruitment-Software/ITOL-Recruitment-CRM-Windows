<?php
/**
 * Desktop-only access.
 *
 * When DESKTOP_APP_ONLY=true in config/.env, the CRM answers only requests
 * from the ITOL Recruitment CRM desktop app. The app sends the header
 * X-ITOL-Desktop-Key with the key from DESKTOP_APP_KEY (built into the app
 * from the ITOL_APP_KEY GitHub secret).
 *
 * A web browser gets a page that tries to open the installed app with an
 * itol-crm:// link, and otherwise tells the user to contact the administrator.
 * AJAX and form requests get a plain 403.
 *
 * Settings (config/.env):
 *   DESKTOP_APP_ONLY=false        true to refuse browsers
 *   DESKTOP_APP_KEY=              the same value as the ITOL_APP_KEY secret
 *   DESKTOP_APP_ALLOW_PATHS=      optional, comma-separated scripts that stay
 *                                 open to browsers, e.g. atsSystem/apply.php
 *   DESKTOP_APP_CONTACT=          optional, how to reach the administrator
 *
 * Loaded by config/config.php, so it covers every page and action that
 * loads the configuration.
 */

declare(strict_types=1);

const DESKTOP_APP_KEY_HEADER = 'HTTP_X_ITOL_DESKTOP_KEY';

function desktop_only_setting(string $name, string $default = ''): string
{
    $value = $_ENV[$name] ?? getenv($name);
    return is_string($value) ? trim($value) : $default;
}

/** Path of the running script relative to the CRM folder, e.g. "pages/Login.php". */
function desktop_only_script_path(): string
{
    $root = realpath(dirname(__DIR__));
    $script = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if ($root === false || $script === false || !str_starts_with($script, $root . DIRECTORY_SEPARATOR)) {
        return '';
    }
    return str_replace(DIRECTORY_SEPARATOR, '/', substr($script, strlen($root) + 1));
}

/** Web address of the CRM folder, e.g. "" at the site root or "/crm". */
function desktop_only_base_url(string $scriptPath): string
{
    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    if ($scriptPath !== '' && str_ends_with($scriptName, '/' . $scriptPath)) {
        return substr($scriptName, 0, -strlen('/' . $scriptPath));
    }
    return '';
}

/**
 * Decide whether this request may continue. Pure function for testing.
 *
 * @return string 'allow', 'refuse' or 'misconfigured'
 */
function desktop_only_decision(bool $enabled, string $expectedKey, ?string $sentKey, string $scriptPath, array $allowPaths): string
{
    if (!$enabled) {
        return 'allow';
    }
    if ($scriptPath !== '' && in_array($scriptPath, $allowPaths, true)) {
        return 'allow';
    }
    if (strlen($expectedKey) < 32) {
        return 'misconfigured';
    }
    if (is_string($sentKey) && $sentKey !== '' && hash_equals($expectedKey, $sentKey)) {
        return 'allow';
    }
    return 'refuse';
}

function desktop_only_wants_html(): bool
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    $ajax = strcasecmp((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') === 0;
    return $method === 'GET' && !$ajax && ($accept === '' || stripos($accept, 'text/html') !== false);
}

function crm_enforce_desktop_app(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $enabled = filter_var(desktop_only_setting('DESKTOP_APP_ONLY', 'false'), FILTER_VALIDATE_BOOLEAN);
    // Responses differ by this header, so shared caches must not mix them up.
    header('Vary: X-ITOL-Desktop-Key', false);
    if (!$enabled) {
        return;
    }

    $scriptPath = desktop_only_script_path();
    $allowPaths = array_values(array_filter(array_map(
        static fn (string $p): string => trim($p, " /"),
        explode(',', desktop_only_setting('DESKTOP_APP_ALLOW_PATHS'))
    )));
    $sentKey = isset($_SERVER[DESKTOP_APP_KEY_HEADER]) ? (string) $_SERVER[DESKTOP_APP_KEY_HEADER] : null;

    $decision = desktop_only_decision(true, desktop_only_setting('DESKTOP_APP_KEY'), $sentKey, $scriptPath, $allowPaths);
    if ($decision === 'allow') {
        return;
    }

    if ($decision === 'misconfigured') {
        error_log('[desktop-only] DESKTOP_APP_ONLY is on but DESKTOP_APP_KEY is missing or shorter than 32 characters; refusing all requests.');
    } elseif ($sentKey !== null && $sentKey !== '') {
        // Wrong key: an old app build or a tampered request. Never log the key.
        error_log(sprintf('[desktop-only] Wrong desktop app key for %s from %s', $scriptPath ?: '?', $_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    }

    http_response_code(403);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');

    if (!desktop_only_wants_html()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error' => 'The ITOL CRM is available only in the ITOL Recruitment CRM desktop app.',
        ]);
        exit;
    }

    $baseUrl = desktop_only_base_url($scriptPath);
    $requestPath = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if ($requestPath === '' || $requestPath[0] !== '/' || str_starts_with($requestPath, '//')) {
        $requestPath = '/';
    }
    $appLink = 'itol-crm://open?path=' . rawurlencode($requestPath);
    $contact = desktop_only_setting('DESKTOP_APP_CONTACT');
    $misconfigured = $decision === 'misconfigured';

    require __DIR__ . '/../pages/errors/desktop_app_required.php';
    exit;
}
