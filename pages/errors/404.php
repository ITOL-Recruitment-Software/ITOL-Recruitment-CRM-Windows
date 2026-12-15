<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure'   => isset($_SERVER['HTTPS']),
        'cookie_samesite' => 'Strict',
    ]);
}

$errorCode    = 404;
$errorTitle   = 'Page Not Found';
$errorMessage = 'The page you are looking for does not exist or has been moved.';
$errorIcon    = 'bi-search';
$errorTone    = '';

require __DIR__ . '/../../includes/error_page.php';
