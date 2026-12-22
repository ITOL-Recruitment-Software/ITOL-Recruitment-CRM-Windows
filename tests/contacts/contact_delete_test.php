<?php
/** Deleting contacts: includes/contact_delete.php and the page wiring. Run: php tests/contacts/contact_delete_test.php */
declare(strict_types=1);

// Stand-in so uploads.php doesn't load the database config.
if (!defined('CRM_ROOT')) {
    define('CRM_ROOT', dirname(__DIR__, 2));
}
require __DIR__ . '/../../includes/contact_delete.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};

// Cleaning the selected ids
$check(contact_delete_ids(['3', '1', '3', 2]) === [3, 1, 2], 'numbers kept once, in order');
$check(contact_delete_ids(['0', '-4', 'abc', '1.5', '7 ', ['x'], null]) === [7], 'only positive whole numbers');
$check(contact_delete_ids('5,6,,x,5') === [5, 6], 'comma list accepted');
$check(contact_delete_ids(null) === [], 'nothing selected');
$check(contact_delete_ids(['1 OR 1=1']) === [], 'no SQL text gets through');
$check(CONTACT_DELETE_MAX === 500, 'at most 500 at a time');
$check(!in_array('tasks', CONTACT_DELETE_CHILD_TABLES, true), 'tasks are kept, not deleted');
$check(in_array('notes', CONTACT_DELETE_CHILD_TABLES, true) && in_array('notifications', CONTACT_DELETE_CHILD_TABLES, true), 'notes and alerts go with the contact');
foreach (CONTACT_DELETE_CHILD_TABLES as $table) {
    $check((bool) preg_match('/^[a-z_]+$/', $table), "table name $table is a plain word");
}

// The action: boss only (role read from the database), CSRF, POST only
$action = (string) file_get_contents(__DIR__ . '/../../actions/delete_contacts.php');
$check(str_contains($action, "SELECT role FROM users WHERE username = ?"), 'role comes from the database');
$check(str_contains($action, "\$role !== 'boss'"), 'only boss accounts');
$check(str_contains($action, 'CsrfToken::verify('), 'CSRF token checked');
$check(str_contains($action, "!== 'POST'"), 'POST only');
$check(str_contains($action, 'INSERT INTO audit_log'), 'deletes are written to the audit log');

// The page: checkboxes and delete buttons only for boss accounts
$page = (string) file_get_contents(__DIR__ . '/../../pages/contacts.php');
$check(substr_count($page, 'class="sel-all"') === 3, 'select-all on the three contact tables');
$check(substr_count($page, 'class="sel-row"') === 3, 'row checkboxes on the three contact tables');
$check(substr_count($page, 'data-delete-one=') === 3, 'Delete button on each row');
$check((bool) preg_match("/<\?php if \(\\\$current_role === 'boss'\): \?>\s*<!-- Selected contacts/", $page), 'selection bar only for boss');
$check(str_contains($page, "<?php if (\$current_role === 'boss'): ?><td class=\"sel-col\""), 'row checkbox only for boss');

// New contact popup: shared popup, black text on white fields in both themes
$check(str_contains($page, 'id="contactModal" class="crm-modal ac-modal" hidden'), 'new contact uses the shared popup');
$check(str_contains($page, 'color: #0f172a !important; -webkit-text-fill-color: #0f172a;'), 'typed text is black');
$check(str_contains($page, 'background: #ffffff !important;'), 'fields are white');
foreach (['name', 'surname', 'profile_id', 'company', 'phone', 'email', 'start_date', 'end_date', 'guaranteed', 'certificate', 'course', 'package', 'assigned_user', 'linkedin', 'github', 'portfolio', 'exams_passed_date', 'payment_missed', 'failed_exam', 'guarantee_other_reason', 'csrf_token'] as $field) {
    $check(str_contains($page, 'name="' . $field . '"'), "new contact form still sends $field");
}

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
