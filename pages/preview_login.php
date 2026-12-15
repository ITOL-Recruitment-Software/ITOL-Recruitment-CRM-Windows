<?php
declare(strict_types=1);
session_start([
    'cookie_httponly' => true,
    'cookie_secure' => isset($_SERVER['HTTPS']),
    'cookie_samesite' => 'Lax',
]);
require_once __DIR__ . '/../config/config.php';

// Instant demo session (preview only)
$_SESSION['user_id'] = 1;
$_SESSION['username'] = 'demo';
$_SESSION['role'] = 'boss';
$_SESSION['LAST_ACTIVITY'] = time();
$_SESSION['developer_mode'] = false;

$go = $_GET['go'] ?? 'Job_board.php';
$allowed = [
    'Job_board.php', 'ATS_dashboard.php', 'Boss_dashboard.php', 'settings.php',
    'contacts.php', 'reports.php', 'Interviews.php', 'support.php', 'Login.php',
];
if (!in_array($go, $allowed, true)) {
    $go = 'Job_board.php';
}
header('Location: ' . $go);
exit;
