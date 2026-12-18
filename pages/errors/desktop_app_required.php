<?php
/**
 * Shown to web browsers when the CRM is set to desktop-only
 * (includes/desktop_only.php). Expects $baseUrl, $appLink, $contact and
 * $misconfigured from crm_enforce_desktop_app().
 *
 * The page tries to open the installed desktop app with an itol-crm:// link.
 * A browser cannot tell for certain whether the app is installed, so if the
 * page does not lose focus within a few seconds it assumes the app is
 * missing and says to contact the administrator.
 */

declare(strict_types=1);

if (!isset($appLink, $baseUrl)) {
    http_response_code(404);
    exit;
}

$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$cssUrl  = $baseUrl . '/assets/css/errors.css';
$logoUrl = $baseUrl . '/assets/img/ITOL_logo.png';
$contact = (string) ($contact ?? '');
$contactIsEmail = filter_var($contact, FILTER_VALIDATE_EMAIL) !== false;
$misconfigured = (bool) ($misconfigured ?? false);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Use the desktop app | ITOL Recruitment CRM</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= $h($cssUrl) ?>">
    <style>
        [hidden] { display: none !important; }
        .desktop-contact { margin-top: .75rem; font-weight: 600; }
    </style>
</head>
<body class="error-page">
    <div class="error-card" role="alert">
        <div class="error-brand">
            <img src="<?= $h($logoUrl) ?>" alt="ITOL Recruitment"
                 onerror="this.style.display='none'; this.nextElementSibling.style.display='inline';">
            <span style="display:none;">ITOL Recruitment CRM</span>
        </div>

        <?php if ($misconfigured): ?>
            <div class="error-icon danger"><i class="bi bi-shield-lock" aria-hidden="true"></i></div>
            <h1 class="error-title">The CRM is not available</h1>
            <p class="error-message">Access to the CRM is not set up correctly. Please contact your administrator.</p>
        <?php else: ?>
            <!-- Trying to open the app -->
            <div id="state-opening">
                <div class="error-icon info"><i class="bi bi-window-desktop" aria-hidden="true"></i></div>
                <h1 class="error-title">Opening the ITOL CRM app…</h1>
                <p class="error-message">The CRM is available only in the ITOL Recruitment CRM desktop app. If your browser asks, choose <strong>Open</strong>.</p>
            </div>

            <!-- The page lost focus: the app most likely opened -->
            <div id="state-opened" hidden>
                <div class="error-icon info"><i class="bi bi-check-circle" aria-hidden="true"></i></div>
                <h1 class="error-title">Continue in the desktop app</h1>
                <p class="error-message">The CRM has opened in the ITOL Recruitment CRM app. You can close this browser tab.</p>
            </div>

            <!-- Nothing happened: the app is probably not installed -->
            <div id="state-missing" hidden>
                <div class="error-icon warn"><i class="bi bi-person-lock" aria-hidden="true"></i></div>
                <h1 class="error-title">Desktop app required</h1>
                <p class="error-message">The CRM can't be opened in a web browser, and the ITOL Recruitment CRM app doesn't seem to be installed on this computer. Please contact your administrator for access to the CRM.</p>
            </div>

            <div class="error-actions">
                <a class="btn btn-primary" id="open-app" href="<?= $h($appLink) ?>">
                    <i class="bi bi-box-arrow-up-right"></i> Open the desktop app
                </a>
            </div>
        <?php endif; ?>

        <?php if ($contact !== ''): ?>
            <p class="error-message desktop-contact">
                Administrator:
                <?php if ($contactIsEmail): ?>
                    <a href="mailto:<?= $h($contact) ?>"><?= $h($contact) ?></a>
                <?php else: ?>
                    <?= $h($contact) ?>
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <div class="error-meta">ITOL Recruitment CRM · Desktop app only</div>
    </div>

    <?php if (!$misconfigured): ?>
    <script>
    (function () {
        var link = document.getElementById('open-app').href;
        var states = ['opening', 'opened', 'missing'];
        var opened = false;
        var timer = null;

        function show(name) {
            states.forEach(function (s) {
                document.getElementById('state-' + s).hidden = s !== name;
            });
        }
        // Opening an external app takes focus away from the page. A browser
        // gives no other sign, so this is a best guess, not a guarantee.
        function markOpened() {
            if (opened) return;
            opened = true;
            clearTimeout(timer);
            show('opened');
        }
        window.addEventListener('blur', markOpened);
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) markOpened();
        });

        function tryOpen() {
            opened = false;
            show('opening');
            clearTimeout(timer);
            timer = setTimeout(function () { if (!opened) show('missing'); }, 3000);
            window.location.href = link;
        }
        document.getElementById('open-app').addEventListener('click', function (e) {
            e.preventDefault();
            tryOpen();
        });
        tryOpen();
    })();
    </script>
    <?php endif; ?>
</body>
</html>
