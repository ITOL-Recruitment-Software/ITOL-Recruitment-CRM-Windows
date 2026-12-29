<?php

declare(strict_types=1);

/**
 * Application bootstrap / database config
 * Project root is one level above this file.
 */
define('CRM_ROOT', dirname(__DIR__));
define('CRM_PAGES', CRM_ROOT . '/pages');
define('CRM_ACTIONS', CRM_ROOT . '/actions');
define('CRM_ASSETS', CRM_ROOT . '/assets');

if (!defined('CRM_BASE_URL')) {
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if (str_contains($script, '/pages/')) {
        define('CRM_BASE_URL', rtrim(dirname(dirname($script)), '/') ?: '');
    } else {
        define('CRM_BASE_URL', rtrim(dirname($script), '/') ?: '');
    }
}

define('CRM_ASSETS_URL', CRM_BASE_URL . '/assets');
define('CRM_PAGES_URL', CRM_BASE_URL . '/pages');
define('CRM_ACTIONS_URL', CRM_BASE_URL . '/actions');

$appDebug = filter_var($_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN);
if ($appDebug) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
} else {
    mysqli_report(MYSQLI_REPORT_OFF);
}

$envFile = $_ENV['ITOL_CRM_ENV_FILE'] ?? getenv('ITOL_CRM_ENV_FILE') ?: (__DIR__ . '/.env');

if (!file_exists($envFile)) {
    $legacyEnvFile = __DIR__ . '/../../987584584212547822144/.env';
    if (file_exists($legacyEnvFile)) {
        $envFile = $legacyEnvFile;
    }
}

if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (!str_contains($line, '=')) continue;
        [$name, $value] = explode('=', $line, 2);
        $name = trim($name);
        $value = trim(trim($value), "\"'");
        $_ENV[$name] = $value;
        putenv("$name=$value");
    }
}

$appDebug = filter_var($_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN);

// Desktop-only access: when DESKTOP_APP_ONLY=true, refuse anything that is not
// the ITOL Recruitment CRM desktop app (see docs/DESKTOP_ONLY.md).
require_once __DIR__ . '/../includes/desktop_only.php';
crm_enforce_desktop_app();

define('ADZUNA_APP_ID',  $_ENV['ADZUNA_APP_ID']  ?? getenv('ADZUNA_APP_ID')  ?: '');
define('ADZUNA_APP_KEY', $_ENV['ADZUNA_APP_KEY'] ?? getenv('ADZUNA_APP_KEY') ?: '');
define('THEMUSE_API_KEY', $_ENV['THEMUSE_API_KEY'] ?? getenv('THEMUSE_API_KEY') ?: '');
define('USAJOBS_API_KEY', $_ENV['USAJOBS_API_KEY'] ?? getenv('USAJOBS_API_KEY') ?: '');
define('USAJOBS_EMAIL',   $_ENV['USAJOBS_EMAIL']   ?? getenv('USAJOBS_EMAIL')   ?: '');
define('JOOBLE_API_KEY',  $_ENV['JOOBLE_API_KEY']  ?? getenv('JOOBLE_API_KEY')  ?: '');

$dbHost = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost';
$dbUser = $_ENV['DB_USER'] ?? getenv('DB_USER') ?: '';
$dbPass = $_ENV['DB_PASS'] ?? getenv('DB_PASS') ?: '';
$dbName = $_ENV['DB_NAME'] ?? getenv('DB_NAME') ?: '';

try {
    $conn = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
    $conn->set_charset('utf8mb4');
} catch (Throwable $e) {
    if ($appDebug) {
        die('Database connection failed: ' . htmlspecialchars($e->getMessage()));
    }
    error_log('CRM DB connection failed: ' . $e->getMessage());
    http_response_code(503);
    die('Service temporarily unavailable. Please try again later.');
}

// Signed-in sessions: a deactivated or deleted user is signed out straight
// away, and role changes apply on the next click (includes/auth_security.php).
require_once __DIR__ . '/../includes/auth_security.php';
crm_session_guard($conn);

?>
