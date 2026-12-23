<?php
/**
 * Shared look-and-feel for every CRM page.
 *
 * Put `<?= crm_head_assets() ?>` just before </head>. It adds:
 *  - the light/dark theme, applied before the page draws so there's no flash
 *    (choice saved per device; first visit follows the Windows/OS setting);
 *  - the CRM icon set (assets/css/icons.css), drawn locally, no icon CDN;
 *  - the dark theme overrides (assets/css/theme.css);
 *  - the shared popup style and script (crm-modal);
 *  - the notifications bell style and script (see crm_notification_bell()).
 * assets/js/theme.js adds the sun/moon switch to the top bar.
 *  - in December, early January and 7–14 February, the festive theme (includes/seasonal.php,
 *    assets/css/seasonal.css, assets/js/seasonal.js).
 */

require_once __DIR__ . '/profile_modal.php';
require_once __DIR__ . '/app_settings.php';
require_once __DIR__ . '/nav.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/topnav.php';
if (is_file(__DIR__ . '/seasonal.php')) {
    require_once __DIR__ . '/seasonal.php'; // Christmas / New Year themes
}

if (!function_exists('crm_asset_url')) {
    /** ../assets/<path>?v=<modified time>, so browsers pick up changes. */
    function crm_asset_url(string $path): string
    {
        $file = dirname(__DIR__) . '/assets/' . $path;
        $v    = @filemtime($file) ?: 1;
        return '../assets/' . $path . '?v=' . $v;
    }
}

if (!function_exists('crm_head_assets')) {
    function crm_head_assets(): string
    {
        static $printed = false;
        if ($printed) {
            return '';
        }
        $printed = true;

        // Runs first: sets data-theme on <html> from the saved choice.
        $init = "<script>(function(){try{var t=localStorage.getItem('crm-theme');"
              . "if(t!=='dark'&&t!=='light'){t=window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';}"
              . "document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','light');}})();</script>\n";

        // Festive theme: the server decides the season; each person can turn it
        // off on their device (localStorage crm-festive = off).
        $season = function_exists('crm_season') ? crm_season() : '';
        $festive = '';
        if ($season !== '') {
            $init .= "<script>(function(){var r=document.documentElement;r.setAttribute('data-season-available','" . $season . "');"
                   . "try{if(localStorage.getItem('crm-festive')==='off'&&!/[?&]season=/.test(location.search))return;}catch(e){}"
                   . "r.setAttribute('data-season','" . $season . "');})();</script>\n";
            $festive = '<link rel="stylesheet" href="' . crm_asset_url('css/seasonal.css') . '">' . "\n"
                     . '<script src="' . crm_asset_url('js/seasonal.js') . '" defer></script>' . "\n";
        }

        return $init
            . '<link rel="stylesheet" href="' . crm_asset_url('css/icons.css') . '">' . "\n"
            . '<link rel="stylesheet" href="' . crm_asset_url('css/theme.css') . '">' . "\n"
            . '<script src="' . crm_asset_url('js/theme.js') . '" defer></script>' . "\n"
            . '<link rel="stylesheet" href="' . crm_asset_url('css/notify-bell.css') . '">' . "\n"
            . '<link rel="stylesheet" href="' . crm_asset_url('css/topnav.css') . '">' . "\n"
            . '<link rel="stylesheet" href="' . crm_asset_url('css/crm-lists.css') . '">' . "\n"
            . '<script src="' . crm_asset_url('js/topnav.js') . '" defer></script>' . "\n"
            . '<script src="' . crm_asset_url('js/notifications.js') . '" defer></script>' . "\n"
            . $festive
            . crm_modal_assets();
    }
}

// Every CRM page loads this file, so maintenance mode is enforced here.
crm_enforce_maintenance();
