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
$check(array_slice(array_keys(CF_TYPES), 0, 4) === ['text', 'date', 'select', 'yesno'], 'the original four types are unchanged and first');
$check(array_slice(array_keys(CF_TYPES), 4) === ['longtext', 'number', 'email', 'phone', 'url', 'multi'], 'new types: long text, number, email, phone, web link, tick several');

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
$check(!str_contains($src('assets/js/contact-bulk-field.js'), 'innerHTML'), 'bulk edit never inserts HTML');

// ── v1.0.4: more types ──────────────────────────────────────────
$work = $field('multi', ['options' => ['Remote', 'London', 'Manchester']]);
$check(cf_normalise_value($work, ['London', 'Remote']) === [true, '["Remote","London"]'], 'tick several: stored as a list in choice order');
$check(cf_normalise_value($work, ['London', 'London']) === [true, '["London"]'], 'tick several: no duplicates');
$check(cf_normalise_value($work, []) === [true, ''] && cf_normalise_value($work, '') === [true, ''], 'tick several: nothing ticked clears it');
$check(cf_normalise_value($work, ['Paris'])[0] === false, 'tick several: unlisted choice refused');
$check(cf_normalise_value($work, '["Manchester"]') === [true, '["Manchester"]'], 'tick several: a stored list is accepted');
$check(cf_display($work, '["Remote","London"]') === 'Remote, London', 'tick several reads as a list');
$check(cf_multi_values('["A","B"]') === ['A', 'B'] && cf_multi_values('') === [], 'tick several: values read back');
$check(cf_normalise_value($field('number'), ' 1,250.50 ') === [true, '1250.5'], 'number: commas and trailing zeros tidied');
$check(cf_normalise_value($field('number'), '007') === [true, '7'] && cf_normalise_value($field('number'), '-0') === [true, '0'], 'number: leading zeros, minus zero');
$check(cf_normalise_value($field('number'), '-3.25') === [true, '-3.25'], 'number: negative decimals');
$check(cf_normalise_value($field('number'), '12abc')[0] === false && cf_normalise_value($field('number'), '1e5')[0] === false, 'number: not a number refused');
$check(cf_normalise_value($field('email'), 'sam@example.com') === [true, 'sam@example.com'], 'email: valid');
$check(cf_normalise_value($field('email'), 'sam@')[0] === false, 'email: invalid refused');
$check(cf_normalise_value($field('phone'), '+44 (0)7700 900123') === [true, '+44 (0)7700 900123'], 'phone: usual formats');
$check(cf_normalise_value($field('phone'), 'call me')[0] === false && cf_normalise_value($field('phone'), '12')[0] === false, 'phone: letters or too short refused');
$check(cf_normalise_value($field('url'), 'github.com/sam') === [true, 'https://github.com/sam'], 'web link: https:// added');
$check(cf_normalise_value($field('url'), 'http://example.com/a?b=1') === [true, 'http://example.com/a?b=1'], 'web link: http kept');
$check(cf_normalise_value($field('url'), 'javascript:alert(1)')[0] === false && cf_normalise_value($field('url'), 'ftp://x.com')[0] === false, 'web link: only http and https');
$check(cf_normalise_value($field('url'), 'exa mple.com')[0] === false, 'web link: spaces refused');
$check(cf_normalise_value($field('longtext'), str_repeat('a', CF_MAX_LONG))[0] === true && cf_normalise_value($field('longtext'), str_repeat('a', CF_MAX_LONG + 1))[0] === false, 'long text: up to ' . CF_MAX_LONG);
$check(cf_normalise_value($field('longtext'), "a\r\nb") === [true, "a\nb"], 'long text keeps lines');

// Filters for the new types
[$sql, $t, $p] = cf_filter_sql($work, 'London');
$check(str_contains($sql, 'LIKE') && $p === [7, '%"London"%'], 'filter: tick several matches one choice');
[$sql, $t, $p] = cf_filter_sql($work, '50%_off');
$check($p[1] === '%"50\\%\\_off"%', 'filter: wildcards in a choice are escaped');
[$sql, $t, $p] = cf_filter_sql($field('email'), 'example');
$check(str_contains($sql, 'LIKE') && $p[1] === '%example%', 'filter: email matches part of the address');
[$sql, $t, $p] = cf_filter_sql($field('number'), '007');
$check(str_contains($sql, 'cfv.value = ?') && $p[1] === '7', 'filter: number matches exactly, tidied');

// Sections and courses
$a = $field('text', ['id' => 1, 'section' => 'Visa']);
$b = $field('text', ['id' => 2, 'section' => '']);
$c = $field('date', ['id' => 3, 'section' => 'Visa', 'courses' => ['Coding', 'Cyber']]);
$check(array_keys(cf_group_by_section([1 => $a, 2 => $b, 3 => $c])) === ['Visa', ''], 'sections in the order of their first field');
$check(array_keys(cf_group_by_section([1 => $a, 2 => $b, 3 => $c])['Visa']) === [1, 3], 'fields of a section stay in order');
$check(cf_sections([1 => $a, 2 => $b, 3 => $c]) === ['Visa'], 'section suggestions');
$check(cf_applies_to($a, 'PM') && cf_applies_to($c, 'Coding') && !cf_applies_to($c, 'PM') && !cf_applies_to($c, null), 'courses: empty means every course');
$shown = cf_fields_for_contact([1 => $a, 3 => $c], [], 'PM');
$check(array_keys($shown) === [1], 'a course-only field is hidden on other courses');
$shown = cf_fields_for_contact([1 => $a, 3 => $c], [3 => ['value' => '2027-01-01']], 'PM');
$check(array_keys($shown) === [1, 3], '...but always shown once it has a value');

// Field definitions: older fields keep today's behaviour
$old = cf_shape(['id' => '5', 'label' => 'Old', 'type' => 'text', 'options' => null, 'help' => '', 'staff_can_edit' => '1', 'sort_order' => '10', 'active' => '1']);
$check($old['section'] === '' && $old['courses'] === [] && !$old['show_in_list'] && !$old['on_create'] && !$old['on_dashboard'], 'a field from before v1.0.4 reads with everything new off');
[$def] = cf_clean_definition(['label' => 'Work', 'type' => 'multi', 'options' => "Remote\nLondon", 'section' => '  Job   wishes ', 'courses' => ['Coding', '', 'Coding'], 'show_in_list' => '1', 'on_create' => '1', 'on_dashboard' => '1']);
$check($def !== null && $def['options'] === ['Remote', 'London'] && $def['section'] === 'Job wishes' && $def['courses'] === ['Coding'], 'definition: tick several with section and courses');
$check($def['show_in_list'] && $def['on_create'] && $def['on_dashboard'], 'definition: where it shows');
[$def] = cf_clean_definition(['label' => 'Note', 'type' => 'longtext', 'on_dashboard' => '1']);
$check($def !== null && $def['on_dashboard'] === false, 'dashboard counts only for choice fields');
[$def, $err] = cf_clean_definition(['label' => 'Work', 'type' => 'multi', 'options' => 'Only one']);
$check($def === null && str_contains($err, 'two choices'), 'tick several needs two choices');
[$def, $err] = cf_clean_definition(['label' => 'X', 'type' => 'text', 'section' => str_repeat('s', CF_MAX_SECTION + 1)]);
$check($def === null, 'section name too long refused');
[$def] = cf_clean_definition(['label' => 'X', 'type' => 'text']);
$check($def['section'] === '' && $def['courses'] === [] && !$def['show_in_list'] && !$def['on_create'], 'definition: new settings default off');
$check(cf_extra_columns(['courses' => []])[1] === null, 'no courses stored as NULL (every course)');

// New contact popup values
$fields = [
    1 => $field('text', ['id' => 1, 'on_create' => true]),
    2 => $field('yesno', ['id' => 2, 'on_create' => true]),
    3 => $field('text', ['id' => 3, 'on_create' => false]),
    4 => $field('date', ['id' => 4, 'on_create' => true, 'courses' => ['Coding']]),
    5 => $field('multi', ['id' => 5, 'on_create' => true, 'options' => ['A', 'B']]),
];
[$vals, $err] = cf_values_from_create_form($fields, ['1' => ' Leeds ', '2' => '1', '3' => 'ignored', '4' => '2027-01-01', '5' => ['B']], 'PM');
$check($err === '' && $vals === [1 => 'Leeds', 2 => '1', 5 => '["B"]'], 'new contact: only fields set to show, and for the course');
[$vals, $err] = cf_values_from_create_form($fields, ['4' => '2027-13-01'], 'Coding');
$check($vals === [] && str_contains($err, 'Test: '), 'new contact: a bad value names the field');
[$vals, $err] = cf_values_from_create_form($fields, 'nope', 'PM');
$check($vals === [] && $err === '', 'new contact: nothing posted, nothing saved');

// Who can see a student (history)
$check(cf_can_view('boss', 'b', ['assigned_user' => 'x']) && cf_can_view('manager', 'm', ['assigned_user' => 'x']), 'boss and manager see every student');
$check(cf_can_view('staff', 'katy', ['assigned_user' => 'katy']) && !cf_can_view('staff', 'katy', ['assigned_user' => 'tom']), 'staff see only their own');
$check(!cf_can_view('staff', '', ['assigned_user' => '']), 'no username, no access');

// Wiring
$action = $src('actions/custom_fields.php');
$check(str_contains($action, "'history'") && str_contains($action, 'cf_can_view('), 'action: history checks who can see the student');
$check(str_contains($action, "'bulk'") && str_contains($action, "\$role !== 'boss'") && str_contains($action, "'field.bulk'"), 'action: bulk edit is boss only and audit-logged');
$check(str_contains($action, "if (\$op !== 'history')") && str_contains($action, 'CsrfToken::verify'), 'action: every change needs the CSRF token');
$contacts = $src('pages/contacts.php');
$check(str_contains($contacts, 'cf_list_fields') && str_contains($contacts, 'cf_render_create_inputs(') && str_contains($contacts, 'setFieldModal'), 'contacts: columns, New contact boxes, Set field');
$check(str_contains($src('actions/save_contact.php'), 'cf_values_from_create_form('), 'new contact saves its custom fields');
$check(str_contains($src('pages/Boss_dashboard.php'), 'cf_dashboard_counts('), 'dashboard counts');
$check(in_array('custom_field_history', CONTACT_DELETE_CHILD_TABLES, true), 'history goes to the recycle bin with the student');
require_once $root . '/includes/contact_duplicates.php';
$check(in_array('custom_field_history', DUP_MOVE_TABLES, true), 'history moves to the kept record on a merge');
$mig = $src('database/migrations/2026_12_31_custom_fields_more.sql');
$check(!preg_match('/\b(DROP|MODIFY|CHANGE|UPDATE|DELETE)\b(?![^\n]*--)/', preg_replace('/^--.*$/m', '', $mig)), 'migration only adds: no DROP, MODIFY, UPDATE or DELETE');
foreach (array_keys(CF_NEW_COLUMNS) as $col) {
    $check(str_contains($mig, "COLUMN_NAME = '$col'"), "migration adds $col only if missing");
}
$ensure = $src('includes/custom_fields.php');
$check(str_contains($ensure, 'ALTER TABLE custom_fields ADD COLUMN') && !preg_match('/ALTER TABLE custom_fields (MODIFY|CHANGE|DROP)/', $ensure), 'automatic upgrade only adds columns');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
