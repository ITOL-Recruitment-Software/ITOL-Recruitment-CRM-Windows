<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure'   => isset($_SERVER['HTTPS']),
        'cookie_samesite' => 'Strict',
    ]);
}

$errorCode    = 403;
$errorTitle   = 'Access Denied';
$errorMessage = 'You do not have permission to view this resource.';
$errorIcon    = 'bi-shield-lock';
$errorTone    = 'danger';

require __DIR__ . '/../../includes/error_page.php';
