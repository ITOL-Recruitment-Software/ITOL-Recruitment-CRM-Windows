<?php
/**
 * The top bar shared by every signed-in CRM page.
 *
 *   <?= crm_top_nav(['username' => $username, 'profile_pic' => $profile_pic]) ?>
 *
 * Left: menu button (small screens), logo, then text shortcuts with a teal
 * underline on the current page. Right: Alerts (crm_notification_bell()),
 * the light/dark switch (added by assets/js/theme.js) and the account button
 * (photo, or initials when there is no photo) with My Profile, the festive
 * switch (assets/js/seasonal.js, in season only) and Log out.
 *
 * The look is in assets/css/topnav.css; assets/js/topnav.js opens and closes
 * the account menu. Words, not icons: see
 * docs/architecture.md ("Icons").
 */

if (!function_exists('crm_top_nav_links')) {
    /** [href, label, pages that count as "here"] */
    function crm_top_nav_links(string $home): array
    {
        return [
            [$home, 'Dashboard', [basename($home)]],
            ['ATS_dashboard.php', 'ATS check', ['ATS_dashboard.php']],
            ['calendar.php', 'Calendar', ['calendar.php']],
            ['contacts.php?new=1', 'New contact', []],
        ];
    }
}

if (!function_exists('crm_initials')) {
    /** "Darren van der velde" -> "DV", "advisor1" -> "AD". */
    function crm_initials(string $name): string
    {
        $words = preg_split('/[\s._-]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$words) {
            return '?';
        }
        $first = mb_substr($words[0], 0, 1, 'UTF-8');
        $last  = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1, 'UTF-8') : mb_substr($words[0], 1, 1, 'UTF-8');
        return mb_strtoupper($first . $last, 'UTF-8');
    }
}

if (!function_exists('crm_has_own_photo')) {
    /** False for the stock picture and generated avatars, so initials show instead. */
    function crm_has_own_photo(?string $pic): bool
    {
        $pic = trim((string) $pic);
        return $pic !== ''
            && stripos($pic, 'ProfileLogo.jpg') === false
            && stripos($pic, 'ui-avatars.com') === false;
    }
}

if (!function_exists('crm_top_nav')) {
    function crm_top_nav(array $o = []): string
    {
        $e        = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $username = (string) ($o['username'] ?? ($_SESSION['username'] ?? ''));
        $pic      = (string) ($o['profile_pic'] ?? '');
        $home     = (string) ($o['home'] ?? 'Boss_dashboard.php');
        $menu     = ($o['menu'] ?? true) !== false; // pages with their own small-screen sidebar script
        $here     = basename((string) parse_url((string) ($_SERVER['SCRIPT_NAME'] ?? ''), PHP_URL_PATH));

        $links = '';
        foreach (crm_top_nav_links($home) as [$href, $label, $pages]) {
            $on = in_array($here, $pages, true);
            $links .= '<a href="' . $e($href) . '" class="tn-link' . ($on ? ' is-current' : '') . '"'
                    . ($on ? ' aria-current="page"' : '') . '>' . $e($label) . '</a>';
        }

        $avatar = crm_has_own_photo($pic)
            ? '<img src="' . $e($pic) . '" alt="" onerror="this.remove()">'
            : '';

        return '<header class="top-nav crm-topnav">'
            . '<div class="nav-content">'
            . ($menu ? '<button type="button" class="menu-toggle" id="menuToggle" aria-label="Open navigation menu" aria-expanded="false">'
                . '<i class="bi bi-list" aria-hidden="true"></i></button>' : '')
            . '<a href="' . $e($home) . '" class="brand-logo"><img src="../assets/img/ITOL_logo.png" alt="ITOL" onerror="this.style.display=\'none\'"></a>'
            . '<span class="tn-divider" aria-hidden="true"></span>'
            . '<nav class="tn-links" aria-label="Shortcuts">' . $links . '</nav>'
            . '<div class="user-actions">'
            . crm_notification_bell()
            . '<div class="profile-menu-container">'
            . '<button type="button" class="nav-profile-pic tn-avatar"'
            . ' aria-haspopup="true" aria-expanded="false" aria-controls="profileDropdown" aria-label="Account menu for ' . $e($username) . '"'
            . ' title="' . $e($username) . '">'
            . '<span class="tn-initials" aria-hidden="true">' . $e(crm_initials($username)) . '</span>' . $avatar
            . '</button>'
            . '<div id="profileDropdown" class="profile-dropdown">'
            . '<p class="tn-menu-name">' . $e($username) . '</p>'
            . '<a href="javascript:void(0)" onclick="openProfilePopup()">My profile</a>'
            . '<a href="account_security.php">Sign-in &amp; security</a>'
            . '<a href="logout.php" class="tn-menu-logout">Log out</a>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</header>';
    }
}
