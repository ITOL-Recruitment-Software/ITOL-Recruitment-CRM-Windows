<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure'   => isset($_SERVER['HTTPS']),
        'cookie_samesite' => 'Strict',
    ]);
}

$errorCode    = 500;
$errorTitle   = 'Server Error';
$errorMessage = 'Something went wrong on our side. Please try again in a moment.';
$errorIcon    = 'bi-exclamation-octagon';
$errorTone    = 'danger';

require __DIR__ . '/../../includes/error_page.php';
