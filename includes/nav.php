<?php
/**
 * The left-hand menu, shared by every page so a new page only needs adding here.
 *
 *   <?php crm_sidebar(); ?>
 *
 * Settings is shown to bosses only (the page itself also refuses everyone else).
 * Pages that belong to a section (a contact's preview or edit page) highlight it.
 */

if (!function_exists('crm_sidebar')) {

    /** [file, icon, label, bossOnly] in menu order */
    function crm_nav_items(): array
    {
        return [
            ['Boss_dashboard.php', 'bi-speedometer2', 'Dashboard', false],
            ['tasks.php', 'bi-check2-square', 'Tasks', false],
            ['calendar.php', 'bi-calendar3', 'Calendar', false],
            ['contacts.php', 'bi-person-rolodex', 'Contacts', false],
            ['ATS_dashboard.php', 'bi-kanban', 'ATS System', false],
            ['reports.php', 'bi-bar-chart-line', 'Reports', false],
            ['news.php', 'bi-newspaper', 'News', false],
            ['notifications.php', 'bi-bell', 'Notifications', false],
            ['settings.php', 'bi-gear', 'Settings', true],
        ];
    }

    /** Which menu item a page belongs to. */
    function crm_nav_active(string $page): string
    {
        $sections = [
            'contact_preview.php' => 'contacts.php',
            'editContact.php' => 'contacts.php',
        ];
        return $sections[$page] ?? $page;
    }

    function crm_sidebar(?string $role = null): void
    {
        $role = strtolower((string) ($role ?? ($_SESSION['role'] ?? 'staff')));
        $active = crm_nav_active(basename((string) ($_SERVER['PHP_SELF'] ?? '')));
        $h = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

        echo '<aside class="sidebar" aria-label="Main menu">' . "\n";
        foreach (crm_nav_items() as [$href, $icon, $label, $bossOnly]) {
            if ($bossOnly && $role !== 'boss') {
                continue;
            }
            $isActive = $active === $href;
            echo '    <a href="' . $h($href) . '" class="sidebar-item' . ($isActive ? ' active' : '') . '"'
                . ($isActive ? ' aria-current="page"' : '') . '>'
                . '<i class="bi ' . $h($icon) . '" aria-hidden="true"></i><span>' . $h($label) . '</span>'
                // Unread count, filled in by assets/js/notifications.js
                . ($href === 'notifications.php' ? '<span class="sidebar-badge" data-notify-count hidden></span>' : '')
                . '</a>' . "\n";
        }
        echo '    <div class="sidebar-support">' . "\n"
            . '        <h6>Need Help?</h6>' . "\n"
            . '        <p>Contact support team</p>' . "\n"
            . '        <a href="support.php" class="support-btn">Contact Support</a>' . "\n"
            . '    </div>' . "\n"
            . '</aside>' . "\n";
    }
}
