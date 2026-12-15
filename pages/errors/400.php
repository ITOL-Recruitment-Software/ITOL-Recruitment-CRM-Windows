<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure'   => isset($_SERVER['HTTPS']),
        'cookie_samesite' => 'Strict',
    ]);
}

$errorCode    = 400;
$errorTitle   = 'Bad Request';
$errorMessage = 'The request could not be understood or was invalid.';
$errorIcon    = 'bi-slash-circle';
$errorTone    = 'warn';

require __DIR__ . '/../../includes/error_page.php';
