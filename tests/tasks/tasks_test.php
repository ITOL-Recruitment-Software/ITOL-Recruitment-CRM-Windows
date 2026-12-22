<?php
/**
 * Tests for the pure helpers in includes/tasks.php (no database needed).
 * Run: php tests/tasks/tasks_test.php — exits non-zero on failure.
 */
declare(strict_types=1);
require __DIR__ . '/../../includes/tasks.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) { $failures++; fwrite(STDERR, "FAIL: $what\n"); }
};

// Whitelists and labels

// Usernames: spaces inside a name are allowed (e.g. "Darren van der velde")
$check(tasks_clean_username('Darren van der velde') === 'Darren van der velde', 'username with spaces accepted');
$check(tasks_clean_username('  advisor1 ') === 'advisor1', 'username trimmed');
$check(tasks_clean_username("a\tb") === '' && tasks_clean_username("a\nb") === '' && tasks_clean_username('<x>') === '' && tasks_clean_username(str_repeat('a', 51)) === '', 'bad usernames rejected');
$v = tasks_validate(['title' => 'Test', 'assigned_to' => 'Darren van der velde', 'priority' => 'normal'], 'Darren van der velde');
$check(!isset($v['errors']['assigned_to']) && $v['values']['assigned_to'] === 'Darren van der velde', 'task can be assigned to a username with spaces');

$check(array_keys(tasks_priorities()) === ['low', 'normal', 'high', 'urgent'], 'priorities');
$check(tasks_statuses() === ['todo' => 'To do', 'in_progress' => 'In progress', 'done' => 'Done'], 'statuses and labels');
$check(array_keys(tasks_buckets()) === ['overdue', 'today', 'week', 'later', 'none'], 'bucket order');
$check(array_keys(tasks_sorts()) === ['due', 'priority', 'newest'], 'sorts');
$check(array_keys(tasks_views(true)) === ['mine', 'all', 'done'] && array_keys(tasks_views(false)) === ['mine', 'done'], 'views per role');
$check(tasks_label(tasks_statuses(), 'in_progress') === 'In progress' && tasks_label(tasks_statuses(), 'odd_one') === 'Odd one', 'label lookup and fallback');
$check(tasks_priority_rank('urgent') > tasks_priority_rank('high') && tasks_priority_rank('high') > tasks_priority_rank('normal')
    && tasks_priority_rank('normal') > tasks_priority_rank('low') && tasks_priority_rank('weird') === tasks_priority_rank('normal'), 'priority ranks');

// Validation: valid input
$valid = ['title' => 'Call Amira', 'notes' => 'About exams', 'assigned_to' => 'advisor1', 'contact_id' => '4', 'due_date' => '2026-12-24', 'priority' => 'high'];
$r = tasks_validate($valid, 'boss');
$check($r['errors'] === [], 'valid task has no errors');
$check($r['values'] === ['title' => 'Call Amira', 'notes' => 'About exams', 'assigned_to' => 'advisor1', 'contact_id' => 4, 'due_date' => '2026-12-24', 'priority' => 'high'], 'valid task values');

// Defaults
$r = tasks_validate(['title' => 'Just a title'], 'advisor2');
$check($r['errors'] === [], 'title only is valid');
$check($r['values']['assigned_to'] === 'advisor2', 'assignee defaults to me');
$check($r['values']['priority'] === 'normal' && $r['values']['contact_id'] === null && $r['values']['due_date'] === null && $r['values']['notes'] === null, 'defaults: normal, no student, no date, no notes');

// Title
$check(tasks_validate(['title' => "  Two\n  lines  "], 'a')['values']['title'] === 'Two lines', 'title trimmed to one line');
$check(isset(tasks_validate(['title' => '   '], 'a')['errors']['title']), 'blank title rejected');
$check(isset(tasks_validate([], 'a')['errors']['title']), 'missing title rejected');
$check(isset(tasks_validate(['title' => ['x']], 'a')['errors']['title']), 'array title rejected');
$check(!isset(tasks_validate(['title' => str_repeat('a', 200)], 'a')['errors']['title']), 'title 200 chars ok');
$check(isset(tasks_validate(['title' => str_repeat('a', 201)], 'a')['errors']['title']), 'title 201 chars rejected');
$check(!isset(tasks_validate(['title' => str_repeat('é', 200)], 'a')['errors']['title']), 'title counts characters, not bytes');

// Notes
$check(tasks_validate(['title' => 't', 'notes' => "  a\r\nb  "], 'a')['values']['notes'] === "a\nb", 'notes trimmed, CRLF normalised');
$check(!isset(tasks_validate(['title' => 't', 'notes' => str_repeat('x', 5000)], 'a')['errors']['notes']), 'notes 5000 ok');
$check(isset(tasks_validate(['title' => 't', 'notes' => str_repeat('x', 5001)], 'a')['errors']['notes']), 'notes 5001 rejected');

// Due date
foreach (['2026-02-30', '2026-13-01', '24/12/2026', 'tomorrow', '1999-12-31', '2101-01-01', "2026-12-24' OR 1=1"] as $bad) {
    $check(isset(tasks_validate(['title' => 't', 'due_date' => $bad], 'a')['errors']['due_date']), "bad due date rejected: $bad");
}
$check(isset(tasks_validate(['title' => 't', 'due_date' => ['2026-12-24']], 'a')['errors']['due_date']), 'array due date rejected');
$check(tasks_validate(['title' => 't', 'due_date' => '2028-02-29'], 'a')['values']['due_date'] === '2028-02-29', 'leap day ok');
$check(tasks_validate(['title' => 't', 'due_date' => '  '], 'a')['errors'] === [], 'blank due date is no date');
$check(tasks_parse_date(' 2026-12-24 ') === '2026-12-24' && tasks_parse_date(null) === null, 'parse_date trims and rejects null');

// Priority
$check(isset(tasks_validate(['title' => 't', 'priority' => 'critical'], 'a')['errors']['priority']), 'unknown priority rejected');
$check(isset(tasks_validate(['title' => 't', 'priority' => ['high']], 'a')['errors']['priority']), 'array priority rejected');
$check(isset(tasks_validate(['title' => 't', 'priority' => 'HIGH'], 'a')['errors']['priority']), 'priority is case-sensitive');

// Student
$check(tasks_validate(['title' => 't', 'contact_id' => ''], 'a')['values']['contact_id'] === null, 'empty contact = none');
$check(tasks_validate(['title' => 't', 'contact_id' => '0'], 'a')['values']['contact_id'] === null, 'contact 0 = none');
foreach (['-1', 'abc', '4 OR 1=1', '99999999999'] as $bad) {
    $check(isset(tasks_validate(['title' => 't', 'contact_id' => $bad], 'a')['errors']['contact_id']), "bad contact id rejected: $bad");
}

// Assignee
$check(isset(tasks_validate(['title' => 't', 'assigned_to' => "bad\nname"], 'a')['errors']['assigned_to']), 'assignee with a line break rejected');
$check(isset(tasks_validate(['title' => 't', 'assigned_to' => '<script>'], 'a')['errors']['assigned_to']), 'assignee with markup rejected');
$check(isset(tasks_validate(['title' => 't', 'assigned_to' => str_repeat('a', 51)], 'a')['errors']['assigned_to']), 'assignee too long rejected');
$check(isset(tasks_validate(['title' => 't', 'assigned_to' => ['x']], 'a')['errors']['assigned_to']), 'array assignee rejected');
$check(tasks_validate(['title' => 't', 'assigned_to' => ' advisor1 '], 'a')['values']['assigned_to'] === 'advisor1', 'assignee trimmed');

// Ids and statuses
$check(tasks_id('42') === 42 && tasks_id(7) === 7, 'ids parsed');
$check(tasks_id('0') === 0 && tasks_id('-3') === 0 && tasks_id('4x') === 0 && tasks_id(null) === 0 && tasks_id(['1']) === 0 && tasks_id('99999999999') === 0 && tasks_id(0) === 0, 'bad ids rejected');
foreach (['todo', 'in_progress', 'done'] as $s) {
    $check(tasks_valid_status($s), "status $s valid");
}
$check(!tasks_valid_status('open') && !tasks_valid_status('') && !tasks_valid_status(null) && !tasks_valid_status('DONE'), 'bad statuses rejected');

// Permissions
$check(tasks_is_boss('boss') && tasks_is_boss(' Boss ') && !tasks_is_boss('manager') && !tasks_is_boss('staff') && !tasks_is_boss(null), 'boss detection');
$check(tasks_can_manage('advisor1', 'staff', 'advisor1'), 'staff manages own task');
$check(!tasks_can_manage('advisor1', 'staff', 'advisor2'), 'staff cannot manage others');
$check(!tasks_can_manage('advisor1', 'manager', 'advisor2'), 'manager cannot manage others');
$check(!tasks_can_manage('advisor1', 'staff', 'Advisor1'), 'match is exact');
$check(tasks_can_manage('boss', 'boss', 'advisor2'), 'boss manages any');
$check(!tasks_can_manage('', 'staff', ''), 'empty user manages nothing');
$check(tasks_can_assign('advisor1', 'staff', 'advisor1'), 'staff assigns to self');
$check(!tasks_can_assign('advisor1', 'staff', 'advisor2'), 'staff cannot assign to others');
$check(!tasks_can_assign('advisor1', 'manager', 'advisor2'), 'manager cannot assign to others');
$check(tasks_can_assign('boss', 'boss', 'advisor2'), 'boss assigns to anyone');
$check(!tasks_can_assign('boss', 'boss', ''), 'nobody assigns to blank');
$check(tasks_can_link_contact('advisor1', 'staff', 'advisor1'), 'staff links own student');
$check(!tasks_can_link_contact('advisor1', 'staff', 'advisor2'), 'staff cannot link others’ student');
$check(!tasks_can_link_contact('advisor1', 'staff', null), 'staff cannot link unassigned student');
$check(tasks_can_link_contact('boss', 'boss', 'advisor2') && tasks_can_link_contact('boss', 'boss', null), 'boss links any student');

// completed_at
$now = '2026-12-21 10:00:00';
$check(tasks_completed_at('done', 'todo', null, $now) === $now, 'completing stamps now');
$check(tasks_completed_at('done', 'done', '2026-12-01 09:00:00', $now) === '2026-12-01 09:00:00', 'already done keeps its time');
$check(tasks_completed_at('todo', 'done', '2026-12-01 09:00:00', $now) === null, 'reopening clears');
$check(tasks_completed_at('in_progress', 'todo', null, $now) === null, 'in progress has none');

// Weeks and buckets (2026-12-21 is a Monday)
$check(tasks_week_range('2026-12-21') === ['2026-12-21', '2026-12-27'], 'week range from Monday');
$check(tasks_week_range('2026-12-27') === ['2026-12-21', '2026-12-27'], 'week range from Sunday');
$check(tasks_week_range('2026-12-31') === ['2026-12-28', '2027-01-03'], 'week range over new year');
$today = '2026-12-23'; // Wednesday
$check(tasks_due_bucket('2026-12-22', $today) === 'overdue', 'yesterday overdue');
$check(tasks_due_bucket('2025-01-01', $today) === 'overdue', 'long ago overdue');
$check(tasks_due_bucket('2026-12-23', $today) === 'today', 'today');
$check(tasks_due_bucket('2026-12-24', $today) === 'week', 'tomorrow this week');
$check(tasks_due_bucket('2026-12-27', $today) === 'week', 'Sunday this week');
$check(tasks_due_bucket('2026-12-28', $today) === 'later', 'next Monday later');
$check(tasks_due_bucket(null, $today) === 'none' && tasks_due_bucket('', $today) === 'none', 'no date');
$check(tasks_due_bucket('2026-12-24 00:00:00', $today) === 'week', 'datetime string ok');
$check(tasks_due_bucket('2026-12-28', '2026-12-27') === 'later', 'on Sunday, Monday is later');
$check(tasks_done_bucket('2026-12-23 08:00:00', $today) === 'done_today', 'done today');
$check(tasks_done_bucket('2026-12-21 08:00:00', $today) === 'done_week', 'done earlier this week');
$check(tasks_done_bucket('2026-12-20 23:59:59', $today) === 'done_earlier', 'done last week');
$check(tasks_done_bucket(null, $today) === 'done_earlier', 'done with no time');

// Due labels
$check(tasks_due_label('2026-12-23', $today) === 'Today', 'label today');
$check(tasks_due_label('2026-12-24', $today) === 'Tomorrow', 'label tomorrow');
$check(tasks_due_label('2026-12-22', $today) === 'Yesterday', 'label yesterday');
$check(tasks_due_label('2026-12-20', $today) === '3 days overdue', 'label overdue days');
$check(tasks_due_label('2026-12-26', $today) === 'Sat 26 Dec', 'label this week');
$check(tasks_due_label('2026-12-31', $today) === '31 Dec', 'label same year');
$check(tasks_due_label('2027-01-04', $today) === '4 Jan 2027', 'label next year');
$check(tasks_due_label(null, $today) === 'No date', 'label none');

// Sorting
$tasks = [
    ['id' => 1, 'due_date' => null,         'priority' => 'urgent', 'created_at' => '2026-12-01 10:00:00'],
    ['id' => 2, 'due_date' => '2026-12-25', 'priority' => 'low',    'created_at' => '2026-12-03 10:00:00'],
    ['id' => 3, 'due_date' => '2026-12-25', 'priority' => 'high',   'created_at' => '2026-12-02 10:00:00'],
    ['id' => 4, 'due_date' => '2026-12-20', 'priority' => 'normal', 'created_at' => '2026-12-04 10:00:00'],
];
$ids = static fn(array $list): array => array_column($list, 'id');
$check($ids(tasks_sort($tasks, 'due')) === [4, 3, 2, 1], 'sort by due: soonest, then priority, no date last');
$check($ids(tasks_sort($tasks, 'priority')) === [1, 3, 4, 2], 'sort by priority, then due');
$check($ids(tasks_sort($tasks, 'newest')) === [4, 2, 3, 1], 'sort newest first');
$check($ids(tasks_sort($tasks, 'nonsense')) === [4, 3, 2, 1], 'unknown sort = due');

// Filters
$check(tasks_filters([], true) === ['view' => 'mine', 'assignee' => '', 'priority' => '', 'q' => '', 'sort' => 'due'], 'filter defaults');
$check(tasks_filters(['view' => 'all', 'assignee' => 'advisor1', 'priority' => 'high', 'q' => '  call   ben ', 'sort' => 'priority'], true)
    === ['view' => 'all', 'assignee' => 'advisor1', 'priority' => 'high', 'q' => 'call ben', 'sort' => 'priority'], 'boss filters kept');
$check(tasks_filters(['view' => 'all', 'assignee' => 'advisor2'], false)['view'] === 'mine', 'staff cannot see all');
$check(tasks_filters(['view' => 'done', 'assignee' => 'advisor2'], false)['assignee'] === '', 'staff assignee filter ignored');
$check(tasks_filters(['view' => 'mine', 'assignee' => 'advisor2'], true)['assignee'] === '', 'assignee ignored on my list');
$check(tasks_filters(['view' => "all' --", 'priority' => 'x', 'sort' => 'id; DROP'], true) === ['view' => 'mine', 'assignee' => '', 'priority' => '', 'q' => '', 'sort' => 'due'], 'bad filters reset');
$check(mb_strlen(tasks_filters(['q' => str_repeat('a', 300)], true)['q']) === 100, 'search capped at 100');

// LIKE escaping and names
$check(tasks_like('50%_off\\') === '%50\\%\\_off\\\\%', 'LIKE wildcards escaped');
$check(tasks_contact_name(' Amira ', 'Khan', 4) === 'Amira Khan' && tasks_contact_name('', null, 9) === 'Student #9', 'contact names');

// Output shape
$row = ['id' => '5', 'title' => 'T', 'notes' => null, 'assigned_to' => 'advisor1', 'created_by' => 'boss', 'contact_id' => '4',
        'due_date' => '2026-12-22', 'priority' => 'urgent', 'status' => 'todo', 'completed_at' => null, 'created_at' => '2026-12-20 09:00:00',
        'c_id' => '4', 'c_name' => 'Amira', 'c_surname' => 'Khan', 'c_profile_id' => '101'];
$out = tasks_out($row, $today);
$check($out['id'] === 5 && $out['bucket'] === 'overdue' && $out['due_label'] === 'Yesterday' && $out['priority_label'] === 'Urgent', 'out basics');
$check($out['contact'] === ['id' => 4, 'name' => 'Amira Khan', 'profile_id' => '101'], 'out contact');
$check(tasks_out(['c_id' => null] + $row, $today)['contact'] === null, 'deleted student shows no link');
$check(tasks_out(['status' => 'done', 'completed_at' => '2026-12-23 08:00:00'] + $row, $today)['bucket'] === 'done_today', 'done task bucketed by completion');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
