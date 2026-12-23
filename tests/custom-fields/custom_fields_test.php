<?php
/** Custom fields: includes/custom_fields.php and the page wiring. Run: php tests/custom-fields/custom_fields_test.php */
declare(strict_types=1);

// Stand-in so contact_delete.php (via uploads.php) doesn't load the database config.
if (!defined('CRM_ROOT')) {
    define('CRM_ROOT', dirname(__DIR__, 2));
}
require __DIR__ . '/../../includes/custom_fields.php';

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

$field = static fn(string $type, array $extra = []): array => array_merge([
    'id' => 7, 'label' => 'Test', 'type' => $type, 'options' => [], 'help' => '',
    'staff_can_edit' => true, 'active' => true, 'sort_order' => 10,
], $extra);
$visa = $field('select', ['options' => ['Not needed', 'Applied', 'Granted']]);

// Types
$check(array_keys(CF_TYPES) === ['text', 'date', 'select', 'yesno'], 'text box, date, dropdown and yes/no');

// Checking values
$check(cf_normalise_value($field('text'), '  London  ') === [true, 'London'], 'text is trimmed');
$check(cf_normalise_value($field('text'), '') === [true, ''], 'empty clears a value');
$check(cf_normalise_value($field('text'), "a\x00b\x07c") === [true, 'abc'], 'control characters removed');
$check(cf_normalise_value($field('text'), "line 1\r\nline 2") === [true, "line 1\nline 2"], 'line breaks kept, made consistent');
$check(cf_normalise_value($field('text'), str_repeat('é', CF_MAX_TEXT))[0] === true, 'up to the limit (multibyte) is fine');
$check(cf_normalise_value($field('text'), str_repeat('a', CF_MAX_TEXT + 1))[0] === false, 'too long refused');
$check(cf_normalise_value($field('text'), ['x'])[0] === false, 'arrays refused');
$check(cf_normalise_value($field('date'), '2027-03-31') === [true, '2027-03-31'], 'valid date');
$check(cf_normalise_value($field('date'), '2027-02-30')[0] === false, 'impossible date refused');
$check(cf_normalise_value($field('date'), '31/03/2027')[0] === false, 'other date formats refused');
$check(cf_normalise_value($field('date'), '2027-3-1')[0] === false, 'date must be YYYY-MM-DD');
$check(cf_normalise_value($visa, 'Applied') === [true, 'Applied'], 'a listed choice');
$check(cf_normalise_value($visa, 'applied')[0] === false, 'choices match exactly');
$check(cf_normalise_value($visa, 'Maybe')[0] === false, 'unlisted choice refused');
$check(cf_normalise_value($field('yesno'), '1') === [true, '1'] && cf_normalise_value($field('yesno'), '0') === [true, '0'], 'yes/no stored as 1/0');
$check(cf_normalise_value($field('yesno'), 'yes')[0] === false, 'yes/no takes only 1 or 0');

// Showing values
$check(cf_display($field('date'), '2027-03-31') === '31 Mar 2027', 'dates read as 31 Mar 2027');
$check(cf_display($field('yesno'), '1') === 'Yes' && cf_display($field('yesno'), '0') === 'No', 'yes/no read as Yes/No');
$check(cf_display($field('text'), '') === '', 'empty stays empty');
$check(cf_display($visa, 'Applied') === 'Applied', 'dropdown value as chosen');
$line = cf_changed_line(['updated_at' => date('Y') . '-01-05 09:30:00', 'updated_by' => 'katy']);
$check($line === 'Changed 5 Jan, 09:30 by katy', 'changed line this year: ' . $line);
$check(cf_changed_line(['updated_at' => '2024-06-01 10:00:00', 'updated_by' => 'boss']) === 'Changed 1 Jun 2024 by boss', 'changed line shows the year when not this year');
$check(cf_changed_line(['updated_at' => '', 'updated_by' => 'x']) === '', 'no date, no line');

// Who can edit
$own = ['assigned_user' => 'advisor1'];
$theirs = ['assigned_user' => 'advisor2'];
$bossOnly = $field('text', ['staff_can_edit' => false]);
$check(cf_can_edit($bossOnly, 'boss', 'boss', $theirs), 'boss can edit boss-only fields');
$check(cf_can_edit($field('text'), 'BOSS', 'boss', $theirs), 'role check ignores case');
$check(cf_can_edit($field('text'), 'staff', 'advisor1', $own), 'staff can edit on their own student');
$check(!cf_can_edit($field('text'), 'staff', 'advisor1', $theirs), "staff can't edit someone else's student");
$check(!cf_can_edit($bossOnly, 'staff', 'advisor1', $own), "staff can't edit boss-only fields");
$check(!cf_can_edit($field('text', ['active' => false]), 'staff', 'advisor1', $own), "staff can't edit hidden fields");
$check(!cf_can_edit($field('text'), 'staff', '', ['assigned_user' => '']), 'unassigned student is not "own" for a blank username');
$check(cf_can_edit($field('text'), 'manager', 'm1', $theirs), 'managers can edit staff-editable fields');
$check(!cf_can_edit($bossOnly, 'manager', 'm1', $theirs), "managers can't edit boss-only fields");
$check(!cf_can_edit($field('text'), 'guest', 'g', $own), 'unknown roles cannot edit');

// Checking a field definition (Settings form)
[$def] = cf_clean_definition(['label' => '  Visa   status ', 'type' => 'select', 'options' => "Applied\n\n Granted \napplied\nRefused", 'staff_can_edit' => '1']);
$check($def !== null && $def['label'] === 'Visa status', 'name tidied');
$check($def !== null && $def['options'] === ['Applied', 'Granted', 'Refused'], 'choices trimmed, blanks and repeats dropped');
$check($def !== null && $def['staff_can_edit'] === true, 'staff can edit ticked');
[$def] = cf_clean_definition(['label' => 'Expiry', 'type' => 'date']);
$check($def !== null && $def['staff_can_edit'] === false && $def['options'] === [], 'unticked box means boss only; dates have no choices');
$check(cf_clean_definition(['label' => '', 'type' => 'text'])[0] === null, 'a name is required');
$check(cf_clean_definition(['label' => str_repeat('x', CF_MAX_LABEL + 1), 'type' => 'text'])[0] === null, 'name length limit');
$check(cf_clean_definition(['label' => 'X', 'type' => 'html'])[0] === null, 'unknown type refused');
$check(cf_clean_definition(['label' => 'X', 'type' => 'select', 'options' => 'Only one'])[0] === null, 'a dropdown needs two choices');
$check(cf_clean_definition(['label' => 'X', 'type' => 'select', 'options' => implode("\n", range(1, CF_MAX_OPTIONS + 1))])[0] === null, 'choice count limit');
$check(cf_clean_definition(['label' => 'X', 'type' => 'text', 'help' => str_repeat('h', CF_MAX_HELP + 1)])[0] === null, 'hint length limit');
[$def] = cf_clean_definition(['label' => 'Renamed', 'type' => 'date'], $field('text'));
$check($def !== null && $def['type'] === 'text', "the type can't be changed once a field exists");

// Contacts filter
$check(cf_filter_value($field('yesno'), 'Yes') === '1' && cf_filter_value($field('yesno'), 'no') === '0', 'yes/no filter accepts Yes/No');
$check(cf_filter_value($field('yesno'), 'maybe') === '', 'bad yes/no filter ignored');
$check(cf_filter_sql(null, 'x') === ['', '', []], 'no field, no filter');
$check(cf_filter_sql($field('text'), '  ') === ['', '', []], 'blank value, no filter');
[$sql, $types, $params] = cf_filter_sql($field('text'), '50%_off');
$check(str_contains($sql, 'LIKE ?') && $types === 'is' && $params === [7, '%50\%\_off%'], 'text filter: contains, with % and _ escaped');
[$sql, , $params] = cf_filter_sql($visa, 'Applied');
$check(str_contains($sql, 'cfv.value = ?') && $params === [7, 'Applied'], 'dropdown filter matches exactly');
$check(cf_filter_sql($visa, 'Applied', 'contacts.id; DROP TABLE x')[0] === '', 'column name is checked');
$check(!str_contains(cf_filter_sql($visa, "x' OR '1'='1")[0], "OR '1'"), 'values are bound, never put in the SQL');

// Wiring
$action = $src('actions/custom_fields.php');
$check(str_contains($action, "REQUEST_METHOD'] !== 'POST'"), 'save: POST only');
$check(str_contains($action, 'CsrfToken::verify'), 'save: CSRF checked');
$check(str_contains($action, "SELECT role FROM users WHERE username = ?"), 'save: role read from the database');
$check(str_contains($action, 'cf_can_edit(') && str_contains($action, "!\$field['active']"), 'save: access and hidden fields checked');
$check(str_contains($action, 'cf_normalise_value('), 'save: value checked');

$settings = $src('pages/settings.php');
$check(str_contains($settings, "'fields'") && str_contains($settings, 'tab=fields'), 'settings: Custom fields tab');
$check(str_contains($settings, "abort(403, 'Boss access only"), 'settings stays boss only');
foreach (['cf_save', 'cf_move', 'cf_toggle'] as $op) {
    $check(str_contains($settings, "'$op'"), "settings: $op handled");
}
$check(str_contains($settings, "'field.create'") && str_contains($settings, "'field.hide'"), 'settings: field changes audit-logged');

foreach (['pages/contact_preview.php', 'pages/editContact.php'] as $page) {
    $p = $src($page);
    $check(str_contains($p, 'cf_render_card(') && str_contains($p, 'custom-fields.js') && str_contains($p, 'custom-fields.css'), "$page shows the More details card");
}
$check(str_contains($src('pages/contacts.php'), 'cf_filter_sql('), 'contacts: custom field filter');
$export = $src('pages/ExportContacts.php');
$check(str_contains($export, 'cf_values_for_contacts(') && str_contains($export, "cf_field"), 'export: custom field columns and filter');

require_once $root . '/includes/contact_delete.php';
$check(in_array('custom_field_values', CONTACT_DELETE_CHILD_TABLES, true), 'values go to the recycle bin with the student');

$migration = $src('database/migrations/2026_12_29_custom_fields.sql');
$check(str_contains($migration, 'CREATE TABLE IF NOT EXISTS custom_fields') && str_contains($migration, 'CREATE TABLE IF NOT EXISTS custom_field_values'), 'migration creates both tables');
$check(str_contains($migration, 'PRIMARY KEY (contact_id, field_id)'), 'one value per student and field');

$js = $src('assets/js/custom-fields.js');
$check(str_contains($js, "e.key === 'Enter'") && str_contains($js, 'preventDefault'), "Enter saves the field, not the Edit contact form");
$check(!str_contains($js, 'innerHTML'), 'values are shown as text, never as HTML');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
