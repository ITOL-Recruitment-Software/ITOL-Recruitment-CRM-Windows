<?php
/**
 * Tests for the pure helpers in includes/calendar.php.
 * Run: php tests/calendar/calendar_test.php — exits non-zero on failure.
 */
declare(strict_types=1);
require __DIR__ . '/../../includes/calendar.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) { $failures++; fwrite(STDERR, "FAIL: $what\n"); }
};

$today = '2026-12-21';

// Event types
$check(array_keys(cal_event_types()) === ['holiday', 'deadline', 'task', 'start', 'placement'], 'event types in display order');
foreach (cal_event_types() as $t => $info) {
    $check(isset($info['label'], $info['icon'], $info['plural']) && str_starts_with($info['icon'], 'bi-'), "type $t has label, icon, plural");
}

// Dates
$check(cal_is_date('2026-02-28') && !cal_is_date('2026-02-30') && !cal_is_date('2026-2-1') && !cal_is_date(null) && !cal_is_date(''), 'cal_is_date');
$check(cal_is_date('2028-02-29') && !cal_is_date('2026-02-29'), 'leap years');

// Query string
$check(cal_parse_month('2027-03', $today) === '2027-03', 'valid month');
foreach ([null, '', '2026-13', '2026-00', '1999-12', '2101-01', '2026-1', "2026-12'", '2026-12-01', ['2026-12'], 202612] as $bad) {
    $check(cal_parse_month($bad, $today) === '2026-12', 'bad month falls back: ' . json_encode($bad));
}
$check(cal_parse_view('month') === 'month' && cal_parse_view('agenda') === 'agenda', 'valid views');
$check(cal_parse_view('week') === null && cal_parse_view(null) === null && cal_parse_view(['month']) === null, 'bad views');
$check(cal_parse_staff('advisor1') === 'advisor1' && cal_parse_staff(' jo.smith@x ') === 'jo.smith@x', 'valid staff');
$check(cal_parse_staff("a' OR 1=1") === '' && cal_parse_staff(str_repeat('a', 51)) === '' && cal_parse_staff(['x']) === '' && cal_parse_staff(null) === '', 'bad staff');
$check(cal_parse_staff('Darren van der velde') === 'Darren van der velde' && cal_parse_staff("a\nb") === '' && cal_parse_staff('<x>') === '', 'staff names with spaces accepted');

// Month navigation and labels
$check(cal_shift_month('2026-12', 1) === '2027-01' && cal_shift_month('2026-01', -1) === '2025-12', 'shift across years');
$check(cal_shift_month('2026-01', 1) === '2026-02' && cal_shift_month('2026-03', -1) === '2026-02', 'shift from months with 31 days');
$check(cal_shift_month('2026-05', 0) === '2026-05' && cal_shift_month('2026-05', 12) === '2027-05', 'shift 0 and 12');
$check(cal_month_label('2026-12') === 'December 2026', 'month label');

// Month grid (Monday first)
$g = cal_month_grid('2026-12', $today);
$check(count($g) === 5 && count($g[0]) === 7 && count($g[4]) === 7, 'Dec 2026 has 5 full weeks');
$check($g[0][0]['date'] === '2026-11-30' && $g[0][0]['in_month'] === false && $g[0][1]['date'] === '2026-12-01', 'Dec 2026 starts Mon 30 Nov (leading day)');
$check($g[4][6]['date'] === '2027-01-03' && $g[4][6]['in_month'] === false && $g[4][3]['date'] === '2026-12-31', 'Dec 2026 ends Sun 3 Jan (trailing days)');
$check($g[3][0]['date'] === '2026-12-21' && $g[3][0]['is_today'] === true && $g[3][0]['day'] === 21, 'today flagged');
$todayCount = 0;
$weekendOk = true;
foreach ($g as $w) {
    foreach ($w as $i => $d) {
        $todayCount += $d['is_today'] ? 1 : 0;
        $weekendOk = $weekendOk && ($d['is_weekend'] === ($i >= 5));
    }
}
$check($todayCount === 1 && $weekendOk, 'exactly one today; Sat/Sun are the weekend columns');
$g = cal_month_grid('2027-02', $today);
$check(count($g) === 4 && $g[0][0]['date'] === '2027-02-01' && $g[3][6]['date'] === '2027-02-28', 'Feb 2027 is exactly 4 weeks, no padding');
$g = cal_month_grid('2026-02', $today);
$check(count($g) === 5 && $g[0][0]['date'] === '2026-01-26' && $g[0][6]['date'] === '2026-02-01' && $g[4][6]['date'] === '2026-03-01', 'Feb 2026 starts on a Sunday: 6 leading days');
$check(cal_grid_range(cal_month_grid('2026-03', $today)) === ['2026-02-23', '2026-04-05'], 'March 2026 grid range (6 weeks)');
$check(count(cal_month_grid('2026-03', $today)) === 6, 'March 2026 needs 6 weeks');
$check(cal_grid_range([]) === ['', ''], 'empty grid range');
$g = cal_month_grid('2028-02', $today);
$check($g[count($g) - 1][1]['date'] === '2028-02-29' || in_array('2028-02-29', array_column(array_merge(...$g), 'date'), true), 'leap day in grid');
foreach (['2026-01', '2026-06', '2027-08', '2030-12'] as $ym) {
    $days = array_merge(...cal_month_grid($ym, $today));
    $in = array_filter($days, static fn($d) => $d['in_month']);
    $check(count($days) % 7 === 0 && count($in) === (int) date('t', strtotime("$ym-01")) && (int) date('N', strtotime($days[0]['date'])) === 1, "grid $ym: whole weeks, every day of the month, starts Monday");
}

// Days between and tones
$check(cal_days_between($today, '2026-12-21') === 0 && cal_days_between($today, '2026-12-28') === 7 && cal_days_between($today, '2026-12-20') === -1, 'days between');
$check(cal_days_between('2026-03-28', '2026-03-30') === 2, 'days between across clock change');
$check(cal_deadline_tone('2026-12-20', $today) === 'overdue', 'yesterday is overdue');
$check(cal_deadline_tone('2026-12-21', $today) === 'soon' && cal_deadline_tone('2026-12-28', $today) === 'soon', '0-7 days is soon');
$check(cal_deadline_tone('2026-12-29', $today) === 'near' && cal_deadline_tone('2027-01-04', $today) === 'near', '8-14 days is near');
$check(cal_deadline_tone('2027-01-05', $today) === 'later', '15+ days is later');
$check(cal_task_tone('2026-12-01', 'done', 'urgent', $today) === 'done', 'done beats overdue');
$check(cal_task_tone('2026-12-20', 'todo', 'low', $today) === 'overdue', 'past due task is overdue');
$check(cal_task_tone('2026-12-21', 'in_progress', 'urgent', $today) === 'urgent' && cal_task_tone('2026-12-30', 'todo', 'high', $today) === 'urgent', 'high/urgent');
$check(cal_task_tone('2026-12-21', 'todo', 'normal', $today) === 'normal', 'normal task due today');

// Event normalisation
$ev = cal_event('2026-12-24', 'deadline', "  Alice \n Smith ", 'contact_preview.php?id=5', 'Data · advisor1', 'soon');
$check($ev === ['date' => '2026-12-24', 'type' => 'deadline', 'title' => 'Alice Smith', 'url' => 'contact_preview.php?id=5', 'meta' => 'Data · advisor1', 'tone' => 'soon'], 'event normalised');
$check(cal_event('2026-02-30', 'task', 'x') === null && cal_event('2026-12-01', 'party', 'x') === null, 'bad date or type rejected');
$check(cal_event('2026-12-01', 'task', '   ')['title'] === 'Task due', 'empty title gets the type label');
$check(mb_strlen(cal_event('2026-12-01', 'task', str_repeat('é', 300))['title']) === 120, 'title capped at 120 characters');
foreach (['javascript:alert(1)', 'https://evil.example/x', '//evil.example', '../x.php', 'tasks.php?a=<b>', 'tasks.php#x'] as $badUrl) {
    $check(cal_event('2026-12-01', 'task', 'x', $badUrl)['url'] === '', 'unsafe url dropped: ' . $badUrl);
}
$check(cal_event('2026-12-01', 'task', 'x', 'tasks.php')['url'] === 'tasks.php', 'page link kept');
$check(cal_event('2026-12-01', 'task', 'x', '', '', 'bad tone!')['tone'] === '', 'bad tone dropped');

// Holidays, filtering, grouping, counting
$hols = ['2026-12-25' => 'Christmas Day', '2026-12-28' => 'Boxing Day (substitute)', '2027-01-01' => "New Year's Day"];
$he = cal_holiday_events($hols, '2026-12-01', '2026-12-31');
$check(count($he) === 2 && $he[0]['type'] === 'holiday' && $he[0]['title'] === 'Christmas Day' && $he[1]['date'] === '2026-12-28', 'holidays in range only');
$events = array_merge($he, [
    cal_event('2026-12-25', 'task', 'b task'),
    cal_event('2026-12-25', 'deadline', 'Zed'),
    cal_event('2026-12-22', 'start', 'Eve'),
    cal_event('2027-01-10', 'placement', 'Cara'),
    cal_event('2026-12-25', 'task', 'A task'),
]);
$check(count(cal_filter_types($events, ['task'])) === 2, 'filter to tasks');
$check(count(cal_filter_types($events, ['holiday', 'start', 'nonsense'])) === 3, 'filter several, unknown ignored');
$check(cal_filter_types($events, []) === [], 'no types, no events');
$byDate = cal_group_by_date($events);
$check(array_keys($byDate) === ['2026-12-22', '2026-12-25', '2026-12-28', '2027-01-10'], 'grouped and sorted by date');
$check(array_column($byDate['2026-12-25'], 'title') === ['Christmas Day', 'Zed', 'A task', 'b task'], 'same day: holiday, deadline, then tasks A-Z');
$c = cal_count_by_type($events, '2026-12-21', '2026-12-31');
$check($c === ['holiday' => 2, 'deadline' => 1, 'task' => 2, 'start' => 1, 'placement' => 0], 'counts by type in range');
$check(cal_count_by_type([], $today, $today) === ['holiday' => 0, 'deadline' => 0, 'task' => 0, 'start' => 0, 'placement' => 0], 'zero counts');
$m = cal_merge_events($events, [$events[0], cal_event('2026-12-30', 'task', 'New')]);
$check(count($m) === count($events) + 1, 'merge drops duplicates');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
