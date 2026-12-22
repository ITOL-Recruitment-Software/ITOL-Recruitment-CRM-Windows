<?php
/**
 * Festive themes: Christmas and New Year.
 *
 * Seasons (server date, inclusive):
 *   christmas  1 Dec – 27 Dec   snowfall, header fairy lights, festive greeting
 *   newyear   28 Dec –  3 Jan   gold sparkles, gold header shimmer, New Year greeting
 *
 * Bosses can turn the themes off for everyone in Settings → System
 * ("Festive themes", key festive_theme). Each person can also turn them off on
 * their own device with the snowflake / sparkle button in the top bar.
 * Preview any time with ?season=christmas or ?season=newyear in the address.
 * Files: assets/css/seasonal.css, assets/js/seasonal.js. See docs/features/festive-themes.md.
 */

declare(strict_types=1);

require_once __DIR__ . '/app_settings.php';

if (!function_exists('crm_season')) {
    /** 'christmas', 'newyear' or '' for a Y-m-d date. Pure. */
    function crm_season_for(string $ymd): string
    {
        if (!preg_match('/^\d{4}-(\d{2})-(\d{2})$/', $ymd, $m)) {
            return '';
        }
        $md = (int) $m[1] * 100 + (int) $m[2];
        if ($md >= 1201 && $md <= 1227) {
            return 'christmas';
        }
        if ($md >= 1228 || $md <= 103) {
            return 'newyear';
        }
        return '';
    }

    /** The season for this request: setting, ?season= preview, then today's date. */
    function crm_season(): string
    {
        $preview = $_GET['season'] ?? null;
        if (is_string($preview) && in_array($preview, ['christmas', 'newyear'], true)) {
            return $preview;
        }
        if (!crm_setting('festive_theme')) {
            return '';
        }
        return crm_season_for(date('Y-m-d'));
    }

    /** A festive greeting for special days, or null. Pure. */
    function crm_festive_greeting(string $ymd): ?string
    {
        $md = substr($ymd, 5);
        return match (true) {
            $md === '12-24'                    => 'Happy Christmas Eve',
            $md === '12-25', $md === '12-26'   => 'Merry Christmas',
            $md === '12-31'                    => "Happy New Year's Eve",
            $md === '01-01', $md === '01-02'   => 'Happy New Year',
            default                            => null,
        };
    }

    /** "12 days until Christmas" from 1–23 Dec, "Christmas is tomorrow" on the 24th, else null. Pure. */
    function crm_christmas_countdown(string $ymd): ?string
    {
        if (!preg_match('/^(\d{4})-12-(\d{2})$/', $ymd, $m)) {
            return null;
        }
        $days = 25 - (int) $m[2];
        if ($days < 1) {
            return null;
        }
        return $days === 1 ? 'Christmas is tomorrow' : $days . ' days until Christmas';
    }
}
