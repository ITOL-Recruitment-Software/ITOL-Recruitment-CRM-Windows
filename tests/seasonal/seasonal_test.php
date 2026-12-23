<?php
/** Festive themes: pure helpers in includes/seasonal.php. Run: php tests/seasonal/seasonal_test.php */
declare(strict_types=1);

require __DIR__ . '/../../includes/seasonal.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};

// Seasons
$check(crm_season_for('2026-11-30') === '', '30 Nov: none');
$check(crm_season_for('2026-12-01') === 'christmas', '1 Dec: christmas');
$check(crm_season_for('2026-12-25') === 'christmas', '25 Dec: christmas');
$check(crm_season_for('2026-12-27') === 'christmas', '27 Dec: christmas');
$check(crm_season_for('2026-12-28') === 'newyear', '28 Dec: newyear');
$check(crm_season_for('2026-12-31') === 'newyear', '31 Dec: newyear');
$check(crm_season_for('2027-01-01') === 'newyear', '1 Jan: newyear');
$check(crm_season_for('2027-01-03') === 'newyear', '3 Jan: newyear');
$check(crm_season_for('2027-01-04') === '', '4 Jan: none');
$check(crm_season_for('2027-07-15') === '', 'July: none');
$check(crm_season_for('nonsense') === '', 'bad date: none');
$check(crm_season_for('2027-02-06') === '', '6 Feb: none');
$check(crm_season_for('2027-02-07') === 'valentine', '7 Feb: valentine');
$check(crm_season_for('2027-02-14') === 'valentine', '14 Feb: valentine');
$check(crm_season_for('2027-02-15') === '', '15 Feb: none');

// Greetings
$check(crm_festive_greeting('2026-12-23') === null, '23 Dec: normal greeting');
$check(crm_festive_greeting('2026-12-24') === 'Happy Christmas Eve', 'Christmas Eve');
$check(crm_festive_greeting('2026-12-25') === 'Merry Christmas', 'Christmas Day');
$check(crm_festive_greeting('2026-12-26') === 'Merry Christmas', 'Boxing Day');
$check(crm_festive_greeting('2026-12-27') === null, '27 Dec: normal greeting');
$check(crm_festive_greeting('2026-12-31') === "Happy New Year's Eve", "New Year's Eve");
$check(crm_festive_greeting('2027-01-01') === 'Happy New Year', 'New Year\'s Day');
$check(crm_festive_greeting('2027-01-02') === 'Happy New Year', '2 Jan');
$check(crm_festive_greeting('2027-01-03') === null, '3 Jan: normal greeting');
$check(crm_festive_greeting('2027-02-13') === null, '13 Feb: normal greeting');
$check(crm_festive_greeting('2027-02-14') === "Happy Valentine's Day", "Valentine's Day");

// Countdown
$check(crm_christmas_countdown('2026-12-01') === '24 days until Christmas', '1 Dec countdown');
$check(crm_christmas_countdown('2026-12-22') === '3 days until Christmas', '22 Dec countdown');
$check(crm_christmas_countdown('2026-12-24') === 'Christmas is tomorrow', '24 Dec countdown');
$check(crm_christmas_countdown('2026-12-25') === null, 'no countdown on the day');
$check(crm_christmas_countdown('2026-11-30') === null, 'no countdown in November');
$check(crm_valentine_countdown('2027-02-07') === "7 days until Valentine's Day", '7 Feb countdown');
$check(crm_valentine_countdown('2027-02-13') === "Valentine's Day is tomorrow", '13 Feb countdown');
$check(crm_valentine_countdown('2027-02-14') === null, 'no Valentine countdown on the day');
$check(crm_valentine_countdown('2027-02-06') === null, 'no Valentine countdown before the 7th');
$check(crm_festive_countdown('2026-12-20') === '5 days until Christmas', 'festive countdown: Christmas');
$check(crm_festive_countdown('2027-02-10') === "4 days until Valentine's Day", "festive countdown: Valentine's");
$check(crm_festive_countdown('2027-06-01') === null, 'festive countdown: none in June');

// Preview and the Settings switch
$_GET['season'] = 'newyear';
$check(crm_season() === 'newyear', '?season=newyear previews');
$_GET['season'] = 'valentine';
$check(crm_season() === 'valentine', '?season=valentine previews');
$_GET['season'] = '<script>';
$check(in_array(crm_season(), ['', 'christmas', 'newyear', 'valentine'], true), 'bad ?season= ignored');
unset($_GET['season']);
$check(crm_settings_defaults()['festive_theme'] === true, 'festive themes on by default');

// The look
$js = (string) file_get_contents(__DIR__ . '/../../assets/js/seasonal.js');
$css = (string) file_get_contents(__DIR__ . '/../../assets/css/seasonal.css');
$check(str_contains($js, "season !== 'valentine'") && str_contains($js, 'heartbeatLine(') && str_contains($js, 'burstHearts('), "Valentine's: heartbeat line, hearts and burst");
$check(str_contains($css, '.season-pulse') && str_contains($css, 'html[data-season="valentine"]'), "Valentine's styles");
$check(str_contains($css, '.season-pulse path') && str_contains($css, 'prefers-reduced-motion'), 'heartbeat stays still for reduced motion');
$check(str_contains((string) file_get_contents(__DIR__ . '/../../assets/css/icons.css'), '.bi-heart '), 'heart icon');

if ($failures) {
    echo "$failures of $checks checks failed\n";
    exit(1);
}
echo "OK: $checks checks passed\n";
