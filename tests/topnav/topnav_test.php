<?php
/** Shared top bar: includes/topnav.php. Run: php tests/topnav/topnav_test.php */
declare(strict_types=1);

// The bar prints the Alerts button; a stand-in keeps this test free of the database.
function crm_notification_bell(): string
{
    return '<div class="nb"><button id="nbButton"><span class="nb-label">Alerts</span></button></div>';
}

require __DIR__ . '/../../includes/topnav.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};

// Initials
$check(crm_initials('Darren van der velde') === 'DV', 'first and last word');
$check(crm_initials('boss') === 'BO', 'one word: first two letters');
$check(crm_initials('advisor.one') === 'AO', 'dots split words');
$check(crm_initials('  ') === '?', 'empty name');
$check(crm_initials('élodie martin') === 'ÉM', 'accents kept and upper-cased');

// Photo or initials
$check(!crm_has_own_photo('../assets/img/ProfileLogo.jpg'), 'stock picture means initials');
$check(!crm_has_own_photo('https://ui-avatars.com/api/?name=x'), 'generated avatar means initials');
$check(!crm_has_own_photo(''), 'no picture means initials');
$check(crm_has_own_photo('../uploads/profile/7.jpg'), 'uploaded photo is shown');

// The bar on the calendar page
$_SERVER['SCRIPT_NAME'] = '/pages/calendar.php';
$html = crm_top_nav(['username' => 'Darren van der velde', 'profile_pic' => '../assets/img/ProfileLogo.jpg']);
$check(str_contains($html, 'class="top-nav crm-topnav"'), 'shared bar class');
$check((bool) preg_match('#<a href="calendar.php" class="tn-link is-current" aria-current="page">Calendar</a>#', $html), 'current page underlined');
$check(substr_count($html, 'is-current') === 1, 'only one current link');
foreach (['Dashboard', 'ATS check', 'Calendar', 'New contact'] as $label) {
    $check(str_contains($html, '>' . $label . '</a>'), "link: $label");
}
$check(!str_contains($html, 'New task'), 'no New task button');
$check(!str_contains($html, 'welcome-text'), 'no welcome text');
$check(str_contains($html, 'Alerts'), 'Alerts in the bar');
$check(str_contains($html, '>DV</span>'), 'initials shown');
$check(!str_contains($html, '<img src="../assets/img/ProfileLogo.jpg"'), 'stock picture not shown');
$check(str_contains($html, 'id="menuToggle"'), 'small-screen menu button by default');
$check(preg_match_all('/class="bi /', $html) === 1, 'the only icon is the menu button');
$check(str_contains($html, 'href="logout.php"') && str_contains($html, 'My profile'), 'account menu items');

// Escaping, a photo and no menu button
$_SERVER['SCRIPT_NAME'] = '/pages/Boss_dashboard.php';
$html = crm_top_nav(['username' => '<b>x</b>', 'profile_pic' => '../uploads/a".jpg', 'menu' => false]);
$check(!str_contains($html, '<b>x</b>') && str_contains($html, '&lt;b&gt;x&lt;/b&gt;'), 'name escaped');
$check(str_contains($html, 'src="../uploads/a&quot;.jpg"'), 'photo path escaped');
$check(!str_contains($html, 'menuToggle'), 'menu button can be left out');
$check(str_contains($html, 'class="tn-link is-current" aria-current="page">Dashboard'), 'dashboard current on the dashboard');

if ($failures) {
    echo "$failures of $checks checks failed\n";
    exit(1);
}
echo "OK: $checks checks passed\n";
