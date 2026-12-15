<?php

declare(strict_types=1);

/**
 * Abort the current request and show a branded error page.
 *
 * Usage:
 *   require_once __DIR__ . '/../includes/abort.php';
 *   abort(404);
 *   abort(403, 'You cannot edit this contact.');
 */
function abort(int $code, ?string $customMessage = null): never
{
    $allowed = [400, 401, 403, 404, 500, 503];
    if (!in_array($code, $allowed, true)) {
        $code = 500;
    }

    $map = [
        400 => ['Bad Request', 'The request could not be understood or was invalid.', 'bi-slash-circle', 'warn'],
        401 => ['Unauthorized', 'You need to sign in to access this page.', 'bi-lock', 'info'],
        403 => ['Access Denied', 'You do not have permission to view this resource.', 'bi-shield-lock', 'danger'],
        404 => ['Page Not Found', 'The page you are looking for does not exist or has been moved.', 'bi-search', ''],
        500 => ['Server Error', 'Something went wrong on our side. Please try again in a moment.', 'bi-exclamation-octagon', 'danger'],
        503 => ['Service Unavailable', 'The service is temporarily unavailable. Please try again later.', 'bi-hourglass-split', 'warn'],
    ];

    [$title, $message, $icon, $tone] = $map[$code];
    if ($customMessage !== null && $customMessage !== '') {
        $message = $customMessage;
    }

    $errorCode    = $code;
    $errorTitle   = $title;
    $errorMessage = $message;
    $errorIcon    = $icon;
    $errorTone    = $tone;

    // When called from pages/, assets path is ../assets — error_page detects folder
    // Force pages-relative URLs when abort() is used from /pages/*.php
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if (str_contains($script, '/pages/') && !str_contains($script, '/pages/errors/')) {
        $homeUrl    = 'Boss_dashboard.php';
        $loginUrl   = 'Login.php';
        $supportUrl = 'support.php';
    }

    require __DIR__ . '/error_page.php';
    exit;
}
