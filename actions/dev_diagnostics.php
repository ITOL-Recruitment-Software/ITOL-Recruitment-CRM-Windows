<?php
/**
 * Server diagnostics for the desktop app's developer debug window.
 *
 * Only users whose role is "developer" (users table) get an answer.
 * Read-only: nothing is changed on the server or in the database.
 *
 * Returns JSON:
 *   checks   [{group, name, status: ok|warning|error, detail}]
 *   sections {title: {label: value}}
 *   logs     [{file, size, lines[]}]   last lines of PHP error logs
 *
 * Secrets (.env values, passwords, keys) are never returned; email
 * addresses in log lines are masked.
 */
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function dev_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

if (!isset($_SESSION['username'])) {
    dev_json(['success' => false, 'error' => 'Not logged in'], 401);
}

require_once __DIR__ . '/../config/config.php';

$username = (string) $_SESSION['username'];
session_write_close();

$roleStmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
if (!$roleStmt) {
    dev_json(['success' => false, 'error' => 'Database error'], 500);
}
$roleStmt->bind_param('s', $username);
$roleStmt->execute();
$roleRow = $roleStmt->get_result()->fetch_assoc();
$roleStmt->close();
if (strtolower((string) ($roleRow['role'] ?? '')) !== 'developer') {
    error_log("dev_diagnostics: refused for user {$username} (not developer)");
    dev_json(['success' => false, 'error' => 'Developer role required'], 403);
}

$checks = [];
$sections = [];
$check = static function (string $group, string $name, string $status, string $detail = '') use (&$checks): void {
    $checks[] = ['group' => $group, 'name' => $name, 'status' => $status, 'detail' => $detail];
};
$bytes = static function (float $b): string {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($b >= 1024 && $i < count($units) - 1) { $b /= 1024; $i++; }
    return round($b, 1) . ' ' . $units[$i];
};
$root = defined('CRM_ROOT') ? CRM_ROOT : dirname(__DIR__);

// ── Deployment: files the current code needs, and files that must be gone ──
$required = [
    'config/config.php', 'middleware/CsrfToken.php',
    'includes/uploads.php', 'includes/ats.php',
    'actions/add_file.php', 'actions/delete_file.php', 'actions/download_file.php', 'actions/uploads/.htaccess',
    'actions/ats_contacts.php', 'actions/ats_report_save.php', 'actions/ats_report_get.php', 'actions/ats_ai.php',
    'pages/ATS_dashboard.php', 'pages/contact_preview.php',
    'assets/js/ats.js', 'assets/js/ats-engine.js', 'assets/css/ats.css',
];
$missing = array_values(array_filter($required, static fn($f) => !is_file($root . '/' . $f)));
$check('Deployment', 'Required files present', $missing ? 'error' : 'ok',
    $missing ? 'Missing: ' . implode(', ', $missing) : count($required) . ' files checked');

$mustBeGone = [
    'pages/preview_login.php', 'preview.html', 'api/api_debug.php', 'api/indeed_debug.html',
    'archive/test_db.php', 'archive/Candidates.php.removed', 'pages/DELETED_Interviews.php',
    'pages/DELETED_Job_board.php', 'actions/weekly_quote.php',
];
$present = array_values(array_filter($mustBeGone, static fn($f) => file_exists($root . '/' . $f)));
$check('Deployment', 'Removed files are gone', $present ? 'error' : 'ok',
    $present ? 'Still on the server (delete them): ' . implode(', ', $present) : count($mustBeGone) . ' retired files absent');

$newest = 0;
$newestFile = '';
foreach (['pages', 'actions', 'includes', 'assets/js', 'assets/css', 'middleware', 'config'] as $dir) {
    foreach (glob($root . '/' . $dir . '/*.{php,js,css}', GLOB_BRACE) ?: [] as $file) {
        $m = (int) @filemtime($file);
        if ($m > $newest) { $newest = $m; $newestFile = substr($file, strlen($root) + 1); }
    }
}
$check('Deployment', 'Last file change', 'ok', $newest ? date('Y-m-d H:i:s', $newest) . " ({$newestFile})" : 'unknown');

// ── PHP ──
$check('PHP', 'Version', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'error', PHP_VERSION . ' (8.1 or later needed)');
foreach (['mysqli', 'mbstring', 'curl', 'json', 'openssl', 'fileinfo', 'session'] as $ext) {
    $check('PHP', "Extension {$ext}", extension_loaded($ext) ? 'ok' : 'error', extension_loaded($ext) ? 'loaded' : 'NOT loaded');
}
$displayErrors = filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN);
$check('PHP', 'display_errors off', $displayErrors ? 'warning' : 'ok', $displayErrors ? 'On: errors are shown to users; turn off in production' : 'Off');
$check('PHP', 'Error logging on', filter_var(ini_get('log_errors'), FILTER_VALIDATE_BOOLEAN) ? 'ok' : 'warning', ini_get('error_log') ?: 'default location');

$opcache = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
$sections['PHP'] = [
    'Version'            => PHP_VERSION . ' (' . PHP_SAPI . ')',
    'Memory limit'       => ini_get('memory_limit'),
    'Upload max size'    => ini_get('upload_max_filesize'),
    'POST max size'      => ini_get('post_max_size'),
    'Max execution time' => ini_get('max_execution_time') . ' s',
    'Timezone'           => date_default_timezone_get(),
    'Server time'        => date('Y-m-d H:i:s T'),
    'OPcache'            => $opcache ? ('on, ' . ($opcache['opcache_statistics']['num_cached_scripts'] ?? '?') . ' scripts cached') : 'off',
    'Peak memory (this request)' => $bytes((float) memory_get_peak_usage(true)),
];

// ── Database ──
$dbStart = microtime(true);
$ping = $conn->query('SELECT 1');
$dbMs = round((microtime(true) - $dbStart) * 1000, 1);
$check('Database', 'Connection', $ping ? 'ok' : 'error', $ping ? "SELECT 1 in {$dbMs} ms" : 'Query failed: ' . $conn->error);

$tables = [];
$res = $conn->query('SHOW TABLES');
if ($res) {
    while ($row = $res->fetch_row()) {
        $tables[] = (string) $row[0];
    }
}
$counts = [];
foreach (['users', 'contacts', 'files', 'ats_reports'] as $table) {
    $exists = in_array($table, $tables, true);
    $status = $exists ? 'ok' : ($table === 'ats_reports' ? 'warning' : 'error');
    $detail = $exists ? 'exists' : ($table === 'ats_reports'
        ? 'missing: run database/migrations/2026_12_17_create_ats_reports.sql to enable saving ATS reports'
        : 'missing');
    if ($exists) {
        $c = $conn->query("SELECT COUNT(*) FROM `{$table}`");
        if ($c) {
            $counts[$table] = (int) $c->fetch_row()[0];
            $detail .= ", {$counts[$table]} rows";
        }
    }
    $check('Database', "Table {$table}", $status, $detail);
}
$sections['Database'] = [
    'Server version' => $conn->server_info ?? 'unknown',
    'Query time'     => "{$dbMs} ms",
    'Tables'         => count($tables),
    'Character set'  => method_exists($conn, 'character_set_name') ? $conn->character_set_name() : 'unknown',
];

// ── Storage ──
$uploads = $root . '/actions/uploads';
$check('Storage', 'Uploads folder writable', is_dir($uploads) && is_writable($uploads) ? 'ok' : 'error',
    is_dir($uploads) ? (is_writable($uploads) ? 'actions/uploads is writable' : 'actions/uploads is NOT writable') : 'actions/uploads does not exist');
$free = @disk_free_space($root);
$total = @disk_total_space($root);
if ($free !== false) {
    $check('Storage', 'Free disk space', $free < 1024 ** 3 ? 'warning' : 'ok', $bytes((float) $free) . ($total ? ' of ' . $bytes((float) $total) : ''));
}
$savePath = session_save_path() ?: sys_get_temp_dir();
$check('Storage', 'Session folder writable', is_writable($savePath) ? 'ok' : 'error', $savePath);

// ── Configuration (no secret values) ──
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$check('Configuration', 'HTTPS', $https ? 'ok' : 'warning', $https ? 'Request arrived over HTTPS' : 'Request did not arrive over HTTPS');
$appDebug = filter_var($_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN);
$check('Configuration', 'APP_DEBUG off', $appDebug ? 'warning' : 'ok', $appDebug ? 'APP_DEBUG=true: detailed errors enabled' : 'Off');
$aiKey = trim((string) ($_ENV['OPENROUTER_API_KEY'] ?? getenv('OPENROUTER_API_KEY') ?: '')) !== '';
$check('Configuration', 'ATS AI insights', 'ok', $aiKey ? 'Configured (model: ' . (($_ENV['ATS_AI_MODEL'] ?? getenv('ATS_AI_MODEL')) ?: 'openrouter/free') . ')' : 'Not configured (built-in analysis only)');
$cookie = session_get_cookie_params();
$check('Configuration', 'Session cookie flags', ($cookie['secure'] && $cookie['httponly']) ? 'ok' : 'warning',
    'secure=' . ($cookie['secure'] ? 'yes' : 'no') . ', httponly=' . ($cookie['httponly'] ? 'yes' : 'no') . ', samesite=' . ($cookie['samesite'] ?: 'not set'));

$sections['Server'] = [
    'Software'         => $_SERVER['SERVER_SOFTWARE'] ?? 'unknown',
    'CRM folder'       => $root,
    'Session lifetime' => ini_get('session.gc_maxlifetime') . ' s',
    'Rows'             => $counts ? implode(', ', array_map(static fn($t, $n) => "{$t}: {$n}", array_keys($counts), $counts)) : 'n/a',
];

// ── PHP error logs (last lines, emails masked) ──
$logCandidates = array_unique(array_filter([
    ini_get('error_log') ?: null,
    $root . '/error_log',
    $root . '/pages/error_log',
    $root . '/actions/error_log',
    $root . '/api/error_log',
    $root . '/includes/error_log',
]));
$logs = [];
foreach ($logCandidates as $file) {
    if (!is_file($file) || !is_readable($file)) {
        continue;
    }
    $size = (int) filesize($file);
    $fh = fopen($file, 'rb');
    if (!$fh) {
        continue;
    }
    fseek($fh, max(0, $size - 64 * 1024));
    $chunk = (string) stream_get_contents($fh);
    fclose($fh);
    $lines = array_slice(array_filter(explode("\n", $chunk), static fn($l) => trim($l) !== ''), -80);
    $lines = array_map(static fn($l) => mb_substr(
        preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $l) ?? $l, 0, 1000), $lines);
    $logs[] = [
        'file'  => str_starts_with($file, $root) ? substr($file, strlen($root) + 1) : $file,
        'size'  => $bytes((float) $size) . ', modified ' . date('Y-m-d H:i', (int) filemtime($file)),
        'lines' => array_values($lines),
    ];
    if (count($logs) >= 4) {
        break;
    }
}
$check('PHP', 'Error log files found', 'ok', $logs ? implode(', ', array_column($logs, 'file')) : 'none readable');

dev_json([
    'success'     => true,
    'generatedAt' => date('c'),
    'checks'      => $checks,
    'sections'    => $sections,
    'logs'        => $logs,
]);
