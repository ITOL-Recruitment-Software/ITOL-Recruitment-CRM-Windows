<?php
/** Dashboard layout per role and custom cards. Run: php tests/dashboard-cards/dashboard_cards_test.php */
declare(strict_types=1);

if (!defined('CRM_ROOT')) {
    define('CRM_ROOT', dirname(__DIR__, 2));
}
require __DIR__ . '/../../includes/dashboard_cards.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};
$root = dirname(__DIR__, 2);
$src = static fn(string $rel): string => (string) file_get_contents($root . '/' . $rel);

// ── Layout ──────────────────────────────────────────────────────
$std = ['numbers', 'ivy', 'tasks', 'week', 'cards', 'details', 'jobs', 'news'];
$check(array_keys(DASH_SECTIONS) === $std, 'blocks in the standard order');
$check(dash_sections_for(null, 'staff') === $std, 'no database: the standard dashboard');
$check(array_column(dash_default_layout(), 'key') === $std && !in_array(false, array_column(dash_default_layout(), 'show'), true), 'default layout shows everything');
$n = dash_normalise_layout([['key' => 'news', 'show' => 0], ['key' => 'bogus', 'show' => 1], ['key' => 'news', 'show' => 1], ['key' => 'numbers', 'show' => 1]]);
$check(array_column($n, 'key') === ['news', 'numbers', 'ivy', 'tasks', 'week', 'cards', 'details', 'jobs'] && $n[0]['show'] === false, 'normalise: unknown and repeats dropped, missing blocks added in place');
$check(array_column(dash_normalise_layout('junk'), 'key') === $std, 'bad stored layout: standard');
$check(array_column(dash_normalise_layout([['key' => 'jobs', 'show' => 1]]), 'key') === ['numbers', 'ivy', 'tasks', 'week', 'cards', 'details', 'jobs', 'news'], 'blocks added later go to their standard place');
$l = dash_layout_change(dash_default_layout(), 'cards', 'up');
$check(array_column($l, 'key') === ['numbers', 'ivy', 'tasks', 'cards', 'week', 'details', 'jobs', 'news'], 'move up');
$check(array_column(dash_layout_change(dash_default_layout(), 'numbers', 'up'), 'key') === $std, 'first stays first');
$check(array_column(dash_layout_change(dash_default_layout(), 'news', 'down'), 'key') === $std, 'last stays last');
$t = dash_layout_change(dash_default_layout(), 'news', 'toggle');
$check($t[7]['show'] === false && dash_layout_change($t, 'news', 'toggle')[7]['show'] === true, 'toggle');
$check(dash_layout_change(dash_default_layout(), 'nope', 'up') === dash_default_layout(), 'unknown block ignored');
$check(dash_rows($std) === [['numbers'], ['ivy'], ['tasks', 'week'], ['cards'], ['details'], ['jobs'], ['news']], 'standard rows: tasks and week side by side, as before');
$check(dash_columns($std) === ['top' => ['numbers'], 'main' => ['ivy', 'tasks', 'cards', 'details'], 'rail' => ['week', 'jobs', 'news']], 'columns: numbers on top, main column, rail');
$check(dash_columns(['news', 'tasks', 'week']) === ['top' => [], 'main' => ['tasks'], 'rail' => ['news', 'week']], 'columns keep the role order');
$check(dash_rows(['tasks', 'numbers', 'week']) === [['tasks'], ['numbers'], ['week']], 'apart: full width');
$check(dash_role(' Staff ') === 'staff', 'role names');

// ── Cards ───────────────────────────────────────────────────────
$fields = [
    1 => ['id' => 1, 'label' => 'Visa status', 'type' => 'select', 'options' => ['Pending', 'Granted'], 'courses' => []],
    2 => ['id' => 2, 'label' => 'Visa expiry', 'type' => 'date', 'options' => [], 'courses' => []],
    3 => ['id' => 3, 'label' => 'Ready', 'type' => 'yesno', 'options' => [], 'courses' => []],
    4 => ['id' => 4, 'label' => 'Notes', 'type' => 'text', 'options' => [], 'courses' => []],
];
$check(array_keys(dash_rules_for('date')) === ['overdue', 'today', 'next7', 'next30', 'next90', 'this_month', 'next_month', 'filled', 'empty'], 'date rules');
$check(array_keys(dash_rules_for('select')) === ['is', 'filled', 'empty'] && array_keys(dash_rules_for('text')) === ['filled', 'empty'], 'other rules');
$check(dash_date_range('this_month', '2027-02-10') === ['2027-02-01', '2027-02-28'], 'this month');
$check(dash_date_range('next_month', '2027-01-31') === ['2027-02-01', '2027-02-28'], 'next month from the 31st');
$check(dash_date_range('next30', '2027-01-10') === ['2027-01-10', '2027-02-09'], 'next 30 days');
$check(dash_date_range('overdue', '2027-01-10') === [null, '2027-01-09'] && dash_date_range('today', '2027-01-10') === ['2027-01-10', '2027-01-10'], 'overdue and today');
$check(dash_date_range('is', '2027-01-10') === null, 'not a date rule');
[$c] = dash_card_clean(['title' => '  Visa   this month ', 'field_id' => 2, 'rule' => 'this_month', 'colour' => 'red', 'roles' => ['staff', 'x', 'staff'], 'include_inactive' => '1'], $fields);
$check($c === ['title' => 'Visa this month', 'field_id' => 2, 'rule' => 'this_month', 'value' => '', 'include_inactive' => true, 'colour' => 'red', 'roles' => ['staff']], 'card cleaned');
$check(dash_card_clean(['title' => 'x', 'field_id' => 1, 'rule' => 'is', 'value' => 'Pending'], $fields)[0]['value'] === 'Pending', 'is: answer kept');
$check(dash_card_clean(['title' => 'x', 'field_id' => 3, 'rule' => 'is', 'value' => 'yes'], $fields)[0]['value'] === '1', 'yes/no answer');
$check(dash_card_clean(['title' => 'x', 'field_id' => 1, 'rule' => 'is', 'value' => 'Nope'], $fields)[0] === null, 'unknown answer refused');
$check(dash_card_clean(['title' => 'x', 'field_id' => 4, 'rule' => 'next7'], $fields)[0] === null, 'date rule on a text field refused');
$check(dash_card_clean(['title' => 'x', 'field_id' => 99, 'rule' => 'empty'], $fields)[0] === null, 'unknown field refused');
$check(dash_card_clean(['title' => '', 'field_id' => 4, 'rule' => 'empty'], $fields)[0] === null, 'title needed');
$check(dash_card_clean(['title' => 'x', 'field_id' => 4, 'rule' => 'empty', 'colour' => '<b>'], $fields)[0]['colour'] === 'teal', 'unknown colour: teal');
$check(dash_card_summary(['rule' => 'next30', 'value' => ''], $fields[2]) === 'Visa expiry · in the next 30 days', 'summary date');
$check(dash_card_summary(['rule' => 'is', 'value' => '1'], $fields[3]) === 'Ready · is Yes', 'summary yes/no');
$check(dash_card_value($fields[2], '2027-01-10', '2027-01-10') === 'Today' && dash_card_value($fields[2], '2027-03-04', '2027-01-10') === '4 Mar' && dash_card_value($fields[2], '2028-03-04', '2027-01-10') === '4 Mar 2028', 'date shown');

// ── Wiring ──────────────────────────────────────────────────────
$dash = $src('pages/Boss_dashboard.php');
$check(str_contains($dash, "dash_sections_for(\$conn, (string) \$current_role)") && str_contains($dash, 'dash_columns('), 'dashboard follows the role layout');
foreach (['numbers', 'ivy', 'tasks', 'week', 'cards', 'details', 'jobs', 'news'] as $k) {
    $check(str_contains($dash, "\$dashBlocks['$k'] = ob_get_clean()"), "block $k captured");
}
$check(str_contains($dash, "\$isBoss ? null : (string) \$username"), 'cards: bosses everyone, others their own');
$set = $src('pages/settings.php');
foreach (['dl_change', 'dl_reset', 'dc_save', 'dc_toggle', 'dc_move'] as $a) {
    $check(str_contains($set, "'$a'"), "settings handles $a");
}
$check(str_contains($set, "settings.php?tab=dashboard"), 'Dashboard tab');
$mig = $src('database/migrations/2027_01_03_dashboard_cards.sql');
$check(str_contains($mig, 'CREATE TABLE IF NOT EXISTS dashboard_layouts') && str_contains($mig, 'CREATE TABLE IF NOT EXISTS dashboard_cards'), 'migration tables');
$check(!preg_match('/\b(ALTER|DROP|UPDATE|DELETE|RENAME|TRUNCATE)\b/i', preg_replace('/^--.*$/m', '', $mig)), 'migration only creates tables');
$lib = $src('includes/dashboard_cards.php');
$check(!preg_match('/\b(UPDATE|DELETE\s+FROM|INSERT\s+INTO)\s+(contacts|custom_field_values|users)\b/i', $lib), 'cards never change students or fields');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
