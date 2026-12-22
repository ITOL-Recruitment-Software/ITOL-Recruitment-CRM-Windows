<?php
/**
 * Tests for the pure helpers in includes/notifications.php (no database needed).
 * Run: php tests/notifications/notifications_test.php — exits non-zero on failure.
 */
declare(strict_types=1);
require __DIR__ . '/../../includes/notifications.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) { $failures++; fwrite(STDERR, "FAIL: $what\n"); }
};

// Types and categories
$types = notify_types();
$cats = notify_categories();
$check(array_keys($cats) === ['students', 'tasks', 'support', 'messages', 'system'], 'category order');
foreach ($types as $type => $meta) {
    $check(strlen($type) <= 30, "type fits the column: $type");
    $check(isset($cats[$meta['category']]), "type has a known category: $type");
    $check(str_starts_with($meta['icon'], 'bi-') && $meta['label'] !== '' && $meta['description'] !== '', "type has icon, label, description: $type");
}
foreach (['task_assigned', 'task_completed', 'task_due', 'task_overdue', 'student_deadline', 'student_placed', 'student_stalled',
          'support_reply', 'support_status', 'system', 'message'] as $t) {
    $check(notify_valid_type($t), "known type: $t");
}
$check(!notify_valid_type('nope') && !notify_valid_type(null) && !notify_valid_type(['task_due']), 'unknown types rejected');
$check($types['message']['available'] === false && $types['message']['category'] === 'messages', 'messages reserved for 2027');
$check(notify_type_meta('future_thing')['icon'] === 'bi-bell' && notify_type_meta('future_thing')['category'] === 'system', 'unknown type falls back');
$check(array_keys(notify_tabs()) === ['all', 'unread', 'students', 'tasks', 'support', 'messages'], 'tab order');
$check(notify_types_in('support') === ['support_reply', 'support_status'], 'types in a category');

// Icons used exist in the icon set
$iconCss = (string) @file_get_contents(__DIR__ . '/../../assets/css/icons.css');
if ($iconCss !== '') {
    $used = array_merge(array_column($types, 'icon'), array_column($cats, 'icon'));
    foreach (array_unique($used) as $i) {
        $check(str_contains($iconCss, '.' . $i . '::before') || str_contains($iconCss, '.' . $i . ':before') || str_contains($iconCss, '.' . $i . ' ') || str_contains($iconCss, '.' . $i . ','), "icon exists: $i");
    }
}

// Text cleaning
$check(notify_clean_text("  Two\n\tlines  ", 50) === 'Two lines', 'text flattened to one line');
$check(notify_clean_text(['x'], 50) === '' && notify_clean_text(null, 50) === '', 'non-strings become empty');
$check(notify_clean_text(42, 50) === '42', 'numbers kept');
$long = notify_clean_text(str_repeat('é', 300), 190);
$check(mb_strlen($long) === 190 && str_ends_with($long, '…'), 'long text cut to the limit with an ellipsis');
$check(notify_clean_text(str_repeat('a', 190), 190) === str_repeat('a', 190), 'text at the limit untouched');
$check(notify_clean_text("bad \xC3\x28 bytes", 50) !== '' && mb_check_encoding(notify_clean_text("bad \xC3\x28 bytes", 50), 'UTF-8'), 'invalid UTF-8 repaired');

// Safe URLs: only pages in the CRM's pages folder
foreach (['tasks.php', 'contact_preview.php?id=4', 'support.php?ticket=12', 'reports.php#attention', 'notifications.php?tab=unread&x=1'] as $ok) {
    $check(notify_safe_url($ok) === $ok, "safe url kept: $ok");
}
foreach (['https://evil.example/x.php', '//evil.example/x.php', 'javascript:alert(1)', '../config/config.php', 'pages/tasks.php',
          '/pages/tasks.php', 'tasks.php?<script>', "tasks.php\nLocation: x", 'tasks.html', '', ' ', 'tasks.php\\x', 'data:text/html,hi'] as $bad) {
    $check(notify_safe_url($bad) === null, 'unsafe url refused: ' . json_encode($bad));
}
$check(notify_safe_url(['tasks.php']) === null && notify_safe_url(null) === null, 'non-string url refused');
$check(notify_safe_url(str_repeat('a', 300) . '.php') === null, 'over-long url refused');

// Ids
$check(notify_id('5') === 5 && notify_id(7) === 7 && notify_id('0') === 0 && notify_id('-1') === 0 && notify_id('1e3') === 0, 'single ids');
$check(notify_id('99999999999') === 0 && notify_id(null) === 0, 'huge and null ids rejected');
$check(notify_ids('3,1,3, 2,x,-4') === [3, 1, 2], 'id list from a string, de-duplicated');
$check(notify_ids(['4', 5, 'nope', ['6']]) === [4, 5], 'id list from an array');
$check(notify_ids(null) === [] && notify_ids('') === [], 'no ids');
$check(count(notify_ids(range(1, 500))) === 100, 'id list capped');

// Usernames
$check(notify_clean_username(' advisor1 ') === 'advisor1', 'username trimmed');
$check(notify_clean_username("a\tb") === '' && notify_clean_username("a\nb") === '' && notify_clean_username('<x>') === '' && notify_clean_username(str_repeat('a', 51)) === '', 'bad usernames rejected');
$check(notify_clean_username('Darren van der velde') === 'Darren van der velde', 'usernames with spaces accepted');

// Preparing a notification
$p = notify_prepare('advisor1', 'task_assigned', ' New task ', ' Do it ', 'tasks.php', 4, 'boss', 'k:1');
$check($p['ok'] && $p['values'] === ['username' => 'advisor1', 'type' => 'task_assigned', 'title' => 'New task', 'body' => 'Do it',
    'url' => 'tasks.php', 'contact_id' => 4, 'actor' => 'boss', 'dedupe_key' => 'k:1'], 'valid notification prepared');
$p = notify_prepare('advisor1', 'system', 'Hello');
$check($p['ok'] && $p['values']['body'] === null && $p['values']['url'] === null && $p['values']['contact_id'] === null
    && $p['values']['actor'] === null && $p['values']['dedupe_key'] === null, 'optional fields default to null');
$check(!notify_prepare('', 'system', 'Hi')['ok'], 'no recipient rejected');
$check(!notify_prepare('advisor1', 'bogus', 'Hi')['ok'], 'unknown type rejected');
$check(!notify_prepare('advisor1', 'system', '   ')['ok'], 'blank title rejected');
$check(!notify_prepare('advisor1', 'system', 'Hi', null, null, null, null, str_repeat('k', 191))['ok'], 'over-long dedupe key rejected');
$check(notify_prepare('advisor1', 'system', 'Hi', null, 'https://evil.example')['values']['url'] === null, 'unsafe url dropped, notification kept');
$check(notify_prepare('advisor1', 'system', 'Hi', null, null, 0)['values']['contact_id'] === null, 'contact 0 is no contact');

// Preferences
$merged = notify_prefs_merge(['task_due' => false, 'unknown' => false]);
$check($merged['task_due'] === false && $merged['task_assigned'] === true && !isset($merged['unknown']), 'prefs merge: default on, unknown ignored');
$check(count($merged) === count($types), 'prefs cover every type');
$in = notify_prefs_from_input(['task_due' => '0', 'task_assigned' => '1', 'student_placed' => 'on', 'message' => '1', 'evil' => '1']);
$check($in === ['student_placed' => true, 'task_assigned' => true, 'task_due' => false], 'prefs from input: only available known types');
$check(notify_prefs_from_input('nope') === [], 'prefs input must be an array');

// Filters
$check(notify_filters([]) === ['tab' => 'all', 'page' => 1, 'limit' => NOTIFY_PAGE_SIZE], 'default filters');
$check(notify_filters(['tab' => 'support', 'page' => '3', 'limit' => '8']) === ['tab' => 'support', 'page' => 3, 'limit' => 8], 'filters kept');
$check(notify_filters(['tab' => 'system'])['tab'] === 'system', 'system tab allowed for the API');
$check(notify_filters(['tab' => "all' OR 1", 'page' => '-2', 'limit' => '999']) === ['tab' => 'all', 'page' => 1, 'limit' => 50], 'bad filters reset or capped');
$check(notify_filters(['tab' => ['x'], 'page' => '99999'])['page'] === 1000, 'page capped');

// Day groups and relative times
$check(notify_day_group('2026-12-22 08:00:00', '2026-12-22') === 'today', 'today');
$check(notify_day_group('2026-12-21 23:59:59', '2026-12-22') === 'yesterday', 'yesterday');
$check(notify_day_group('2026-12-01 10:00:00', '2026-12-22') === 'earlier', 'earlier');
$check(notify_day_group('2026-12-31 23:00:00', '2027-01-01') === 'yesterday', 'yesterday across the year');
$check(array_keys(notify_day_groups()) === ['today', 'yesterday', 'earlier'], 'group order');
$now = '2026-12-22 12:00:00';
$check(notify_relative_time('2026-12-22 11:59:30', $now) === 'Just now', 'just now');
$check(notify_relative_time('2026-12-22 11:55:00', $now) === '5 min ago', 'minutes');
$check(notify_relative_time('2026-12-22 09:00:00', $now) === '3 h ago', 'hours');
$check(notify_relative_time('2026-12-21 10:00:00', $now) === 'Yesterday', 'yesterday label');
$check(notify_relative_time('2026-12-21 20:00:00', $now) === 'Yesterday', 'yesterday evening');
$check(notify_relative_time('2026-12-22 03:00:00', $now) === '9 h ago', 'earlier today');
$check(notify_relative_time('2026-12-21 23:00:00', '2026-12-22 02:00:00') === '3 h ago', 'a few hours ago across midnight');
$check(notify_relative_time('2026-12-19 10:00:00', $now) === 'Sat 19 Dec', 'this week shows the weekday');
$check(notify_relative_time('2026-11-02 10:00:00', $now) === '2 Nov', 'this year');
$check(notify_relative_time('2025-11-02 10:00:00', $now) === '2 Nov 2025', 'other year');
$check(notify_relative_time('2026-12-22 12:05:00', $now) === 'Just now', 'clock skew shows just now');
$check(notify_relative_time(null, $now) === '' && notify_relative_time('rubbish', $now) === '', 'bad dates give no label');

// Sweep throttle
$t = 1_800_000_000;
$check(notify_sweep_due(null, $t), 'never swept: due');
$check(!notify_sweep_due($t - 60, $t), 'swept a minute ago: not due');
$check(!notify_sweep_due($t - 899, $t) && notify_sweep_due($t - 900, $t), 'due after 15 minutes');
$check(notify_sweep_due($t + 100, $t), 'clock went back: due');
$check(notify_sweep_due('123', $t), 'odd session value: due');

// Weekly keys and deadline wording
$check(notify_week_key('2026-12-22') === '2026-W52', 'ISO week key');
$check(notify_week_key('2027-01-01') === '2026-W53', 'ISO week key at new year');
$check(notify_deadline_phrase('2026-12-22', '2026-12-22') === 'Deadline today', 'deadline today');
$check(notify_deadline_phrase('2026-12-23', '2026-12-22') === 'Deadline tomorrow', 'deadline tomorrow');
$check(notify_deadline_phrase('2026-12-29', '2026-12-22') === 'Deadline in 7 days', 'deadline in days');
$check(notify_contact_name(' Amira ', 'Khan', 4) === 'Amira Khan' && notify_contact_name(null, '', 9) === 'Student #9', 'contact names');

// Output shape
$row = ['id' => '12', 'type' => 'support_reply', 'title' => 'boss replied', 'body' => null, 'url' => 'support.php?ticket=3',
        'contact_id' => null, 'actor' => 'boss', 'read_at' => null, 'created_at' => '2026-12-22 11:00:00'];
$out = notify_out($row, $now);
$check($out['id'] === 12 && $out['unread'] === true && $out['category'] === 'support' && $out['icon'] === 'bi-reply', 'out basics');
$check($out['body'] === '' && $out['url'] === 'support.php?ticket=3' && $out['contact_id'] === null && $out['actor'] === 'boss', 'out fields');
$check($out['time'] === '1 h ago' && $out['group'] === 'today' && $out['type_label'] === 'Support replies', 'out time and group');
$out = notify_out(['read_at' => '2026-12-22 11:30:00', 'url' => 'javascript:alert(1)', 'contact_id' => '4', 'actor' => ''] + $row, $now);
$check($out['unread'] === false && $out['url'] === null && $out['contact_id'] === 4 && $out['actor'] === null, 'read, unsafe url dropped');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
