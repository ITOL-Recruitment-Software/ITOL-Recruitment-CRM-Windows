<?php
/** Duplicate finder: includes/contact_duplicates.php and the page wiring. Run: php tests/contacts/contact_duplicates_test.php */
declare(strict_types=1);

// Stand-in so uploads.php doesn't load the database config.
if (!defined('CRM_ROOT')) {
    define('CRM_ROOT', dirname(__DIR__, 2));
}
require __DIR__ . '/../../includes/contact_duplicates.php';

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

// Matching keys
$check(dup_norm_email(' Priya.Shah@Example.COM ') === 'priya.shah@example.com', 'email: case and spaces ignored');
$check(dup_norm_email('not an email') === '' && dup_norm_email('') === '', 'email: invalid or blank never matches');
$check(dup_norm_phone('+44 7700 900123') === dup_norm_phone('07700 900123'), 'phone: +44 and 0 are the same number');
$check(dup_norm_phone('0044 (7700) 900-123') === dup_norm_phone('07700900123'), 'phone: 0044, brackets and dashes ignored');
$check(dup_norm_phone('123') === '' && dup_norm_phone('') === '', 'phone: too short never matches');
$check(dup_norm_phone('0000000000') === '', 'phone: all one digit is a placeholder');
$check(dup_norm_phone('07111 222333') !== dup_norm_phone('07111 222334'), 'phone: different numbers differ');
$check(dup_norm_profile(' p 100 ') === 'p100', 'profile ID: case and spaces ignored');
foreach (['n/a', 'N/A', '-', '0', 'none', 'TBC', ''] as $placeholder) {
    $check(dup_norm_profile($placeholder) === '', "profile ID placeholder '$placeholder' never matches");
}
$check(dup_norm_name(' John ', 'SMITH') === 'john smith', 'name: case and spaces ignored');
$check(dup_norm_name('John', '') === '', 'name: first name alone never matches');

// Grouping
$c = static fn(int $id, array $f = []): array => array_merge(['id' => $id, 'name' => 'N' . $id, 'surname' => 'S' . $id, 'email' => "u$id@example.com", 'phone' => sprintf('07000%05d', $id), 'profile_id' => 'P' . $id], $f);
$groups = dup_find_groups([
    $c(1, ['email' => 'same@example.com']),
    $c(2, ['email' => 'SAME@example.com']),
    $c(3, ['phone' => '07123 456789']),
    $c(4, ['phone' => '+447123456789']),
    $c(5, ['name' => 'John', 'surname' => 'Smith']),
    $c(6, ['name' => 'john', 'surname' => 'smith']),
    $c(7),
]);
$byIds = array_column(array_map(static fn($g) => [implode(',', $g['ids']), $g], $groups), 1, 0);
$check(count($groups) === 3, 'three groups found');
$check(isset($byIds['1,2']) && array_keys($byIds['1,2']['reasons']) === ['email'] && $byIds['1,2']['strong'], 'same email: likely');
$check(isset($byIds['3,4']) && isset($byIds['3,4']['reasons']['phone']), 'same phone in two formats');
$check(isset($byIds['5,6']) && !$byIds['5,6']['strong'], 'same name only: possible');
$check($groups[count($groups) - 1]['strong'] === false, 'possible duplicates are listed after likely ones');
$check(!array_filter($groups, static fn($g) => in_array(7, $g['ids'], true)), 'a contact with nothing in common is not listed');

// Chains: 1-2 by email, 2-3 by phone → one group
$chain = dup_find_groups([$c(1, ['email' => 'a@x.com']), $c(2, ['email' => 'a@x.com', 'phone' => '07999 111222']), $c(3, ['phone' => '07999111222'])]);
$check(count($chain) === 1 && $chain[0]['ids'] === [1, 2, 3] && array_keys($chain[0]['reasons']) === ['email', 'phone'], 'contacts linked through different details form one group');

// "Not duplicates"
$check(dup_pair_key(9, 3) === '3-9' && dup_pair_key(3, 9) === '3-9', 'pair key is order-free');
$check(dup_find_groups([$c(1, ['email' => 'a@x.com']), $c(2, ['email' => 'a@x.com'])], ['1-2' => true]) === [], 'a pair marked "not duplicates" is hidden');
$three = dup_find_groups([$c(1, ['email' => 'a@x.com']), $c(2, ['email' => 'a@x.com']), $c(3, ['email' => 'a@x.com'])], ['1-2' => true]);
$check(count($three) === 1 && $three[0]['ids'] === [1, 2, 3], 'a third matching contact still shows with the other two');

// Placeholders shared by many contacts aren't matches
$many = [];
for ($i = 1; $i <= DUP_MAX_BUCKET + 1; $i++) {
    $many[] = $c($i, ['email' => 'office@example.com']);
}
$check(dup_find_groups($many) === [], 'an email shared by more than ' . DUP_MAX_BUCKET . ' contacts is treated as a placeholder');

// Default choices when merging
$fields = ['company' => 'Company', 'course' => 'Course', 'guaranteed' => 'Guaranteed', 'active' => 'Active', 'start_date' => 'Start date'];
$rows = [
    10 => ['id' => 10, 'company' => '', 'course' => 'Data', 'guaranteed' => 0, 'active' => 1, 'start_date' => '0000-00-00'],
    11 => ['id' => 11, 'company' => 'Acme', 'course' => 'Cyber', 'guaranteed' => 1, 'active' => 0, 'start_date' => '2026-09-01'],
];
$d = dup_default_choices($rows, 10, $fields);
$check($d['course'] === 10, 'the kept record\'s value is used');
$check($d['company'] === 11, 'a blank is filled from the other record');
$check($d['start_date'] === 11, '0000-00-00 dates count as blank');
$check($d['guaranteed'] === 11, 'a Yes on any record wins for yes/no details');
$check($d['active'] === 10, 'Active follows the kept record');
$d = dup_default_choices($rows, 11, $fields);
$check($d['company'] === 11 && $d['course'] === 11 && $d['active'] === 11, 'defaults follow the record chosen to keep');

// Display
$check(dup_display('start_date', '2026-09-01') === '1 Sep 2026', 'dates read as 1 Sep 2026');
$check(dup_display('guaranteed', '1') === 'Yes' && dup_display('opted_out', 0) === 'No', 'flags read as Yes/No');
$check(dup_display('company', null) === '' && dup_display('placement_date', '0000-00-00') === '', 'blanks read as empty');
$check(dup_linked_label(['notes' => 2, 'files' => 1, 'tasks' => 0]) === '2 notes, 1 file', 'linked items summary');
$check(dup_linked_label([]) === 'Nothing linked', 'nothing linked');

// Merge payload: only differing details, defaults per possible kept record
$group = ['ids' => [10, 11], 'reasons' => [], 'strong' => true, 'contacts' => [
    10 => $rows[10] + ['name' => 'A', 'surname' => 'B', 'created_at' => '2026-01-01 00:00:00', '_linked' => ['notes' => 1]],
    11 => array_merge($rows[11], ['course' => 'data']) + ['name' => 'A', 'surname' => 'B', 'created_at' => '2026-02-01 00:00:00', '_linked' => ['notes' => 3]],
]];
$payload = dup_merge_payload($group, $fields);
$check($payload['keep'] === 11, 'the record with the most linked is kept by default');
$check(!in_array('course', array_column($payload['rows'], 'col'), true), 'details that only differ in capitals count as the same');
$check(in_array('company', array_column($payload['rows'], 'col'), true) && $payload['same'] === 1, 'differing details listed, the rest counted');
$check(isset($payload['defaults']['10'], $payload['defaults']['11']), 'defaults for each possible kept record');

// Constants
$check(DUP_MAX_MERGE === 10, 'at most 10 contacts merged at once');
foreach (['notes', 'calls', 'emails', 'links', 'files', 'tasks', 'ats_reports'] as $t) {
    $check(in_array($t, DUP_MOVE_TABLES, true), "$t move to the kept contact");
}
$check(!isset(DUP_FIELDS['id']) && !isset(DUP_FIELDS['created_at']), 'id and created date are never copied');

// Wiring
$action = $src('actions/contact_duplicates.php');
$check(str_contains($action, "REQUEST_METHOD'] !== 'POST'") && str_contains($action, 'CsrfToken::verify'), 'action: POST and CSRF');
$check(str_contains($action, "SELECT role FROM users WHERE username = ?") && str_contains($action, "\$role !== 'boss'"), 'action: boss only, role from the database');
$check(str_contains($action, "'merge_contacts'") && str_contains($action, "'ignore_duplicates'"), 'action: audit-logged');
$lib = $src('includes/contact_duplicates.php');
$check(str_contains($lib, "['merged_into' => \$keepId]"), 'merged records go to the recycle bin marked as merged');
$check(str_contains($lib, 'FOR UPDATE') && str_contains($lib, 'begin_transaction') && str_contains($lib, 'rollback'), 'merge runs in one transaction');
$page = $src('pages/contacts.php');
$check(str_contains($page, "\$active_tab === 'duplicates' && \$current_role === 'boss'"), 'Duplicates tab is boss only');
$check(str_contains($page, 'contact-duplicates.js') && str_contains($page, 'merged_into'), 'page: merge popup and bin note');
$js = $src('assets/js/contact-duplicates.js');
$check(!str_contains($js, 'innerHTML'), 'popup shows values as text, never HTML');
$check(str_contains($src('database/migrations/2026_12_30_contact_duplicate_ignores.sql'), 'CREATE TABLE IF NOT EXISTS contact_duplicate_ignores'), 'migration');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
