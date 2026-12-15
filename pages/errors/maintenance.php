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
$errorTitle   = 'Under Maintenance';
$errorMessage = 'We are performing scheduled maintenance. The CRM will be back shortly. Thank you for your patience.';
$errorIcon    = 'bi-tools';
$errorTone    = 'warn';

require __DIR__ . '/../../includes/error_page.php';
