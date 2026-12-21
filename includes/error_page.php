<?php
/**
 * Shared error page renderer.
 * Expected variables before include:
 *   $errorCode (int)      — HTTP status code
 *   $errorTitle (string)  — short title
 *   $errorMessage (string)— user-facing explanation
 *   $errorIcon (string)   — bootstrap icon class e.g. bi-search
 *   $errorTone (string)   — '', 'warn', 'danger', 'info'
 * Optional:
 *   $homeUrl, $loginUrl, $supportUrl
 */

declare(strict_types=1);

if (!isset($errorCode)) {
    $errorCode = 500;
}

http_response_code((int) $errorCode);

$errorTitle   = $errorTitle   ?? 'Something went wrong';
$errorMessage = $errorMessage ?? 'An unexpected error occurred. Please try again later.';
$errorIcon    = $errorIcon    ?? 'bi-exclamation-triangle';
$errorTone    = $errorTone    ?? '';

// Resolve relative links based on whether we are under /pages/errors or /pages
$script = $_SERVER['SCRIPT_NAME'] ?? '';
$inErrorsFolder = str_contains($script, '/pages/errors/');
$basePages = $inErrorsFolder ? '..' : '.';
$baseRoot  = $inErrorsFolder ? '../..' : '..';

$homeUrl    = $homeUrl    ?? $basePages . '/Boss_dashboard.php';
$loginUrl   = $loginUrl   ?? $basePages . '/Login.php';
$supportUrl = $supportUrl ?? $basePages . '/support.php';
$cssUrl     = $baseRoot . '/assets/css/errors.css';
$logoUrl    = $baseRoot . '/assets/img/ITOL_logo.png';

$loggedIn = !empty($_SESSION['username'] ?? null);
$cssVersion = @filemtime(__DIR__ . '/../assets/css/errors.css') ?: time();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= (int) $errorCode ?> — <?= htmlspecialchars($errorTitle) ?> | ABS CRM</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= htmlspecialchars($cssUrl) ?>?v=<?= $cssVersion ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($baseRoot . '/assets/css/icons.css') ?>?v=<?= @filemtime(__DIR__ . '/../assets/css/icons.css') ?: 1 ?>">
</head>
<body class="error-page">
    <div class="error-card" role="alert">
        <div class="error-brand">
            <img src="<?= htmlspecialchars($logoUrl) ?>" alt="ABS Recruitment"
                 onerror="this.style.display='none'; this.nextElementSibling.style.display='inline';">
            <span style="display:none;">ABS Recruitment CRM</span>
        </div>

        <div class="error-icon <?= htmlspecialchars($errorTone) ?>">
            <i class="bi <?= htmlspecialchars($errorIcon) ?>" aria-hidden="true"></i>
        </div>

        <div class="error-code"><?= (int) $errorCode ?></div>
        <h1 class="error-title"><?= htmlspecialchars($errorTitle) ?></h1>
        <p class="error-message"><?= htmlspecialchars($errorMessage) ?></p>

        <div class="error-actions">
            <?php if ($loggedIn): ?>
                <a class="btn btn-primary" href="<?= htmlspecialchars($homeUrl) ?>">
                    <i class="bi bi-speedometer2"></i> Go to Dashboard
                </a>
            <?php else: ?>
                <a class="btn btn-primary" href="<?= htmlspecialchars($loginUrl) ?>">
                    <i class="bi bi-box-arrow-in-right"></i> Sign In
                </a>
            <?php endif; ?>
            <a class="btn btn-secondary" href="javascript:history.back()">
                <i class="bi bi-arrow-left"></i> Go Back
            </a>
            <a class="btn btn-secondary" href="<?= htmlspecialchars($supportUrl) ?>">
                <i class="bi bi-life-preserver"></i> Support
            </a>
        </div>

        <div class="error-meta">
            ABS Recruitment CRM · If this keeps happening, contact your administrator.
        </div>
    </div>
</body>
</html>
