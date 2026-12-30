<?php
/** Lists, tags, note types and required details. Run: php tests/lists-tags/lists_tags_test.php */
declare(strict_types=1);

if (!defined('CRM_ROOT')) {
    define('CRM_ROOT', dirname(__DIR__, 2));
}
require __DIR__ . '/../../includes/crm_lists.php';
require __DIR__ . '/../../includes/tags.php';
require __DIR__ . '/../../includes/note_types.php';
require __DIR__ . '/../../includes/required_fields.php';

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

// ── Lists: with nothing stored, exactly today's lists ──────────
$check(CRM_DEFAULT_COURSES === ['BA', 'CIPD', 'Coding', 'CSS', 'Cyber', 'Data', 'DMI', 'IT', 'AI_Engineer', 'NEBOSH', 'PFQ PM', 'PM', 'PM Workshop', 'PRINCE2', 'CYSA', 'WSD'], 'default courses unchanged, same order');
$check(CRM_DEFAULT_PACKAGES === ['Placement', 'Amazon', 'WorkShop', 'CV'], 'default packages unchanged');
$check(CRM_DEFAULT_COMPANIES === ['Career Smarter', 'ITOL Recruit', 'ITonlinelearning'], 'default companies unchanged');
$check(crm_courses(null) === CRM_DEFAULT_COURSES, 'no database: the usual courses');
$check(crm_list_values(null, 'package') === CRM_DEFAULT_PACKAGES, 'no database: the usual packages');
$check(crm_list_values(null, 'company') === CRM_DEFAULT_COMPANIES, 'no database: the usual companies');
$check(crm_list_values(null, 'tag') === [] && crm_list_values(null, 'note_type') === [], 'tags and note types start empty');
$check(crm_list_values(null, 'nonsense') === [], 'unknown list is empty');
$check(crm_list_colours(null, 'course') === [], 'no colours until the boss sets one');
$check(array_keys(CRM_LISTS) === ['course', 'package', 'company', 'tag', 'note_type'], 'five lists');
$check(!CRM_LISTS['course']['rename'] && !CRM_LISTS['package']['rename'] && !CRM_LISTS['company']['rename'], 'course, package, company names can\'t be renamed (students store the name)');
$check(CRM_LISTS['tag']['rename'] && CRM_LISTS['note_type']['rename'], 'tags and note types can be renamed');

// Choices for Edit contact keep the current value
$c = crm_list_choices_with(null, 'course', 'Data Analyst');
$check(end($c) === ['value' => 'Data Analyst', 'label' => 'Data Analyst (no longer in the list)'], 'a course not in the list is still offered, marked');
$check(count(crm_list_choices_with(null, 'course', 'Data')) === count(CRM_DEFAULT_COURSES), 'a listed course is not added twice');
$check(count(crm_list_choices_with(null, 'package', '')) === count(CRM_DEFAULT_PACKAGES), 'empty current value adds nothing');

// Cleaning names typed in Settings
$check(crm_list_clean('tag', ['value' => '  VIP   client ', 'colour' => 'pink']) === [['value' => 'VIP client', 'colour' => 'pink'], ''], 'spaces tidied, colour kept');
$check(crm_list_clean('tag', ['value' => "A\x07B", 'colour' => ''])[0]['value'] === 'AB', 'control characters removed');
$check(crm_list_clean('tag', ['value' => '', 'colour' => ''])[0] === null, 'empty name refused');
$check(crm_list_clean('tag', ['value' => str_repeat('a', 41), 'colour' => ''])[0] === null, 'tag name over 40 refused');
$check(crm_list_clean('course', ['value' => str_repeat('é', 60), 'colour' => ''])[0] !== null, 'course name up to 60 (multibyte) fine');
$check(crm_list_clean('tag', ['value' => 'X', 'colour' => 'chartreuse'])[0] === null, 'unknown colour refused');
$check(crm_list_clean('bogus', ['value' => 'X'])[0] === null, 'unknown list refused');

// Chips
$check(crm_chip('VIP', 'pink') === '<span class="crm-chip crm-chip--pink">VIP</span>', 'chip markup');
$check(crm_chip('<b>', 'nope') === '<span class="crm-chip crm-chip--slate">&lt;b&gt;</span>', 'chip escapes text, unknown colour falls back to grey');
$css = $src('assets/css/crm-lists.css');
foreach (array_keys(CRM_LIST_COLOURS) as $colour) {
    $check(str_contains($css, ".crm-chip--$colour ") && str_contains($css, "html[data-theme=\"dark\"] .crm-chip--$colour ") && str_contains($css, "tr.row-tint--$colour > td"), "colour $colour styled for light, dark and rows");
}
$check(str_contains($src('includes/ui.php'), "css/crm-lists.css"), 'chip styles load on every page');

// ── Tags ─────────────────────────────────────────────────────
$tags = [3 => ['id' => 3, 'value' => 'VIP', 'colour' => 'pink'], 1 => ['id' => 1, 'value' => 'Referral', 'colour' => '']];
$check(tags_chips([1, 3], $tags) === crm_chip('VIP', 'pink', 'crm-chip--tag') . crm_chip('Referral', '', 'crm-chip--tag'), 'chips in list order, not tick order');
$check(tags_chips([99], $tags) === '', 'hidden or removed tags not shown');
$check(tags_can_edit('boss', 'b', ['assigned_user' => 'x']) && tags_can_edit('Manager', 'm', []) && tags_can_edit('developer', 'd', []), 'boss, manager, developer tag anyone');
$check(tags_can_edit('staff', 'katy', ['assigned_user' => 'katy']), 'staff tag their own');
$check(!tags_can_edit('staff', 'katy', ['assigned_user' => 'sam']), 'staff can\'t tag someone else\'s student');
$check(!tags_can_edit('staff', '', ['assigned_user' => '']), 'no username, no tagging');
$check(!tags_can_edit('', 'x', ['assigned_user' => 'x']), 'no role, no tagging');
[$sql, $types, $params] = tags_filter_sql(5, 'contacts.id');
$check(str_contains($sql, 'ct.contact_id = contacts.id') && $types === 'i' && $params === [5], 'tag filter SQL');
$check(tags_filter_sql(0)[0] === '', 'no tag, no filter');
$check(tags_filter_sql(5, 'x; DROP')[0] === '', 'odd column refused');

// ── Required details ─────────────────────────────────────────
$check(array_keys(REQ_STAGES) === ['save', 'placed'], 'two stages');
$check(req_valid_key('contact:email') && req_valid_key('cf:12'), 'valid keys');
$check(!req_valid_key('contact:password') && !req_valid_key('contact:name') && !req_valid_key('cf:0') && !req_valid_key('cf:abc') && !req_valid_key('email'), 'invalid keys refused');
$check(req_is_empty('email', '  ') && req_is_empty('email', null) && !req_is_empty('email', 'a@b.c'), 'empty means blank');
$check(req_is_empty('course', 'None') && req_is_empty('course', 'none') && !req_is_empty('package', 'None'), '"None" counts as no course only');
$check(req_is_empty('start_date', '0000-00-00'), 'zero date counts as empty');

$cfFields = [
    5 => ['id' => 5, 'label' => 'Visa status', 'active' => true, 'courses' => []],
    6 => ['id' => 6, 'label' => 'Data portfolio', 'active' => true, 'courses' => ['Data']],
    7 => ['id' => 7, 'label' => 'Old field', 'active' => false, 'courses' => []],
];
$none = ['save' => [], 'placed' => []];
$check(req_missing($none, 'save', [], [], $cfFields) === [] && req_missing($none, 'placed', [], [], $cfFields) === [], 'nothing ticked: nothing missing, ever');
$rules = ['save' => ['contact:email', 'cf:5'], 'placed' => ['contact:job_title', 'cf:6', 'cf:7']];
$check(req_missing($rules, 'save', ['email' => ''], [], $cfFields) === ['Email', 'Visa status'], 'save: missing listed in order');
$check(req_missing($rules, 'save', ['email' => 'a@b.c'], [5 => ['value' => 'Granted']], $cfFields) === [], 'save: all filled (value rows)');
$check(req_missing($rules, 'save', ['email' => 'a@b.c'], [5 => 'Granted'], $cfFields) === [], 'save: all filled (plain values)');
$check(req_missing($rules, 'placed', ['email' => 'a@b.c', 'course' => 'BA'], [5 => 'x'], $cfFields) === ['Job title'], 'placed includes save rules; course-only field skipped for other courses');
$check(req_missing($rules, 'placed', ['email' => 'a@b.c', 'course' => 'Data', 'job_title' => 'Analyst'], [5 => 'x'], $cfFields) === ['Data portfolio'], 'course-only field required on its course');
$check(!in_array('Old field', req_missing($rules, 'placed', [], [], $cfFields), true), 'hidden custom fields never required');
$check(req_missing($rules, 'save', ['email' => ''], [], $cfFields, ['contact:email']) === ['Email'], 'only: checks just the given keys');
$check(req_message(['Email']) === 'Please fill in Email.', 'message, one');
$check(req_message(['Email', 'Phone', 'Visa status'], 'Fill in') === 'Fill in Email, Phone and Visa status.', 'message, several');
$check(req_message([]) === '', 'no message when nothing missing');
$check(req_required_cf_ids($rules) === [5] && req_required_cf_ids($rules, 'placed') === [6, 7], 'required custom field ids');

// ── Migration: additive only ────────────────────────────────
$mig = $src('database/migrations/2027_01_01_lists_tags_required.sql');
$code = preg_replace('/^\s*--.*$/m', '', $mig);
$check(substr_count($code, 'CREATE TABLE IF NOT EXISTS') === 4, 'migration creates four tables');
$check(!preg_match('/\b(ALTER|DROP|UPDATE|DELETE|RENAME|TRUNCATE|INSERT)\b/i', $code), 'migration changes nothing existing');
foreach (['crm_list_items', 'contact_tags', 'note_type_links', 'crm_required_fields'] as $t) {
    $check(str_contains($code, "CREATE TABLE IF NOT EXISTS $t ("), "migration table $t");
}
foreach (['includes/crm_lists.php', 'includes/tags.php', 'includes/note_types.php', 'includes/required_fields.php'] as $f) {
    $body = $src($f);
    $check(!preg_match('/ALTER TABLE|DROP TABLE|UPDATE contacts|UPDATE notes|DELETE FROM contacts|DELETE FROM notes\b/i', $body), "$f never changes contacts or notes");
}

// ── Page wiring ─────────────────────────────────────────────
$settings = $src('pages/settings.php');
$check(str_contains($settings, "'lists'") && str_contains($settings, 'Lists &amp; tags'), 'Settings has a Lists & tags tab');
foreach (['list_add', 'list_update', 'list_toggle', 'list_move', 'req_save'] as $a) {
    $check(str_contains($settings, "'$a'"), "Settings handles $a");
}
$check(str_contains($settings, "settings_audit(\$conn, \$hasAudit, \$username, 'required.update'") && str_contains($settings, "'list.add'"), 'list and rule changes are audited');

$contacts = $src('pages/contacts.php');
$check(str_contains($contacts, "crm_list_values(\$conn, 'course')") && str_contains($contacts, "crm_list_values(\$conn, 'package')") && str_contains($contacts, "crm_list_values(\$conn, 'company')"), 'Contacts uses the managed lists');
$check(!str_contains($contacts, "\$courses  = ['BA'"), 'hard-coded course list gone from Contacts');
$check(str_contains($contacts, 'tags_filter_sql($tag_filter') && str_contains($contacts, 'name="tag_filter"'), 'Contacts tag filter');
$check(str_contains($contacts, 'id="selTag"') && str_contains($contacts, 'id="bulkTagModal"'), 'Contacts bulk tag');
$check(str_contains($contacts, 'crmCourseRowClass(') && str_contains($contacts, 'getCourseColorClass($course)'), 'course colours fall back to the usual row colours');
$check(str_contains($contacts, 'req_required_cf_ids($req_rules)'), 'required custom fields show on New contact');

$edit = $src('pages/editContact.php');
$check(str_contains($edit, "crm_list_choices_with(\$conn, 'course'") && str_contains($edit, "crm_list_choices_with(\$conn, 'company'"), 'Edit contact keeps the current course/company');
$check(str_contains($edit, "req_missing(\$reqRules, 'save'"), 'Edit contact checks required details');

$save = $src('actions/save_contact.php');
$check(str_contains($save, "req_missing(\$reqRules, 'save'") && str_contains($save, 'if ($reqRules[\'save\'])'), 'New contact checks required details only when some are ticked');

$field = $src('actions/update_contact_field.php');
$check(str_contains($field, "req_missing(\$rules, 'placed'") && str_contains($field, 'Before marking as placed'), 'Placed checks required details');
$check(str_contains($field, "in_array('contact:' . \$field, req_rules(\$conn)['save']"), 'inline edits can\'t empty a required detail');
$check(str_contains($src('actions/custom_fields.php'), "is required, so it can\\'t be cleared"), 'custom fields can\'t clear a required field');

$preview = $src('pages/contact_preview.php');
$check(str_contains($preview, 'data-tag-chips') && str_contains($preview, 'id="tagEditModal"'), 'student page tags');
$check(str_contains($preview, 'id="noteType"') && str_contains($preview, 'note_type=${encodeURIComponent(noteType)}'), 'note popup sends a type');
$check(str_contains($preview, 'data-placed-missing'), 'placed popup lists what is missing');

$note = $src('actions/update_note.php');
$check(str_contains($note, "note_type_set(\$conn, \$noteId, (int) (\$_POST['note_type'] ?? 0))"), 'note type saved with the note');
$check(!str_contains($note, 'ALTER') && str_contains($note, 'INSERT INTO notes (contact_id, title, content, created_by)'), 'notes insert unchanged');
$check(str_contains($src('actions/delete_note.php'), 'note_type_forget($conn, $noteId)'), 'deleting a note forgets its type');
$check(str_contains($src('actions/delete_note.php'), "strtolower(trim((string) (\$_SESSION['role'] ?? 'staff')))"), 'note delete: staff check ignores capitals in the role');
$dashSrc = $src('pages/Boss_dashboard.php');
$check(str_contains($dashSrc, 'data-note-del=') && str_contains($dashSrc, "fetch('../actions/delete_note.php'") && str_contains($dashSrc, 'SELECT n.id, n.content'), 'dashboard notes feed has a Delete button that uses delete_note.php');

$tagAction = $src('actions/contact_tags.php');
$check(str_contains($tagAction, 'CsrfToken::verify') && str_contains($tagAction, "\$role !== 'boss'") && str_contains($tagAction, 'tags_can_edit('), 'tag action: CSRF, boss-only bulk, staff own only');

$check(str_contains($src('includes/contact_delete.php'), "'contact_tags'"), 'tags go to the recycle bin with the student');
$check(str_contains($src('includes/contact_duplicates.php'), 'INSERT IGNORE INTO contact_tags'), 'merging keeps every tag');
$check(str_contains($src('pages/reports.php'), 'note_types_report($conn, rp_where($f, \'c\', \'none\')'), 'Reports: notes by type, within the filters');
$check(str_contains($src('pages/ExportContacts.php'), "\$_GET['tag_filter']"), 'export follows the tag filter');

$js = $src('assets/js/contact-tags.js');
$check(!str_contains($js, 'innerHTML'), 'tags script builds the page without innerHTML');

echo $failures === 0 ? "OK ($checks checks)\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
