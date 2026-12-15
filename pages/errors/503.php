<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure'   => isset($_SERVER['HTTPS']),
        'cookie_samesite' => 'Strict',
    ]);
}

$errorCode    = 503;
$errorTitle   = 'Service Unavailable';
$errorMessage = 'The service is temporarily unavailable. Please try again later.';
$errorIcon    = 'bi-hourglass-split';
$errorTone    = 'warn';

require __DIR__ . '/../../includes/error_page.php';
