<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure'   => isset($_SERVER['HTTPS']),
        'cookie_samesite' => 'Strict',
    ]);
}

$errorCode    = 401;
$errorTitle   = 'Unauthorized';
$errorMessage = 'You need to sign in to access this page.';
$errorIcon    = 'bi-lock';
$errorTone    = 'info';

require __DIR__ . '/../../includes/error_page.php';
