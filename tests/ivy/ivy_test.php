<?php
/**
 * Ivy: learning from placed students and checking students. Pure functions only (no database).
 *   php tests/ivy/ivy_test.php
 */
declare(strict_types=1);

$checks = 0;
$failures = 0;
$check = static function (bool $ok, string $what) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};

require dirname(__DIR__, 2) . '/includes/ivy.php';

// Ivy must never reach the web: no network calls in its code.
$src = file_get_contents(dirname(__DIR__, 2) . '/includes/ivy.php');
$check(!preg_match('/curl_|fsockopen|stream_socket|https?:\/\/|file_get_contents\(\s*[\'"]http/i', $src), 'ivy.php makes no network calls');

// Helpers
$check(ivy_days('2027-01-01', '2027-01-11') === 10, 'days between dates');
$check(ivy_days('2027-01-01 15:00:00', '2027-01-02') === 1, 'days ignore time');
$check(ivy_course_key('  Data   Analyst ') === 'data analyst', 'course key tidies spacing and case');
$check(abs(ivy_percentile([1, 2, 3, 4, 5], 50) - 3.0) < 1e-9, 'median');
$check(abs(ivy_percentile([10, 20], 80) - 18.0) < 1e-9, '80th percentile interpolates');
$check(ivy_percentile([], 50) === 0.0, 'percentile of nothing');
$check(!ivy_valid_date('0000-00-00') && !ivy_valid_date(null) && ivy_valid_date('2027-01-01'), 'valid dates');

// Too little history: standard values, and it says so.
$m = ivy_learn([], '2027-01-01T00:00:00+00:00');
$check($m['quiet_days'] === IVY_QUIET_STANDARD && $m['quiet_source'] === 'standard', 'no history: standard quiet days');
$check($m['pace'] === [] && $m['jobs'] === [] && $m['overall_median_days'] === null, 'no history: nothing learned');

// 12 placed Data Analyst students, notes every 10 days, placed on day 60.
$placed = [];
for ($i = 0; $i < 12; $i++) {
    $start = date('Y-m-d', strtotime("2026-01-01 +$i day"));
    $notes = [];
    for ($d = 10; $d < 60; $d += 10) {
        $notes[] = date('Y-m-d 10:00:00', strtotime("$start +$d day"));
    }
    $notes[] = date('Y-m-d', strtotime("$start -5 day")); // before the start: ignored
    $placed[] = ['course' => $i % 2 ? 'Data Analyst' : 'data analyst ', 'start_date' => $start,
        'placement_date' => date('Y-m-d', strtotime("$start +60 day")), 'job_title' => $i < 8 ? 'Data Analyst' : 'BI Analyst',
        'note_dates' => $notes];
}
$placed[] = ['course' => 'IT', 'start_date' => '2026-01-01', 'placement_date' => '2026-03-01', 'note_dates' => []];
$placed[] = ['course' => 'IT', 'start_date' => '2026-03-01', 'placement_date' => '2026-01-01', 'note_dates' => []]; // bad dates
$m = ivy_learn($placed);
$check($m['quiet_source'] === 'learned' && $m['quiet_days'] === 10, 'learns quiet days from note gaps (10)');
$check($m['quiet_students'] === 12 && $m['quiet_gaps'] === 72, 'counts students and gaps used');
$check(isset($m['pace']['data analyst']) && $m['pace']['data analyst']['median_days'] === 60 && $m['pace']['data analyst']['students'] === 12, 'learns course pace, course names merged');
$check(!isset($m['pace']['it']), 'no pace for a course with too few placed');
$check($m['placed_used'] === 13, 'bad dates are skipped');
$check($m['jobs']['data analyst'][0] === ['title' => 'Data Analyst', 'placed' => 8] && $m['jobs']['data analyst'][1]['placed'] === 4, 'learns roles per course, most common first');
$check(!str_contains(json_encode($m), 'note_dates'), 'nothing about individual students is kept');

// Quiet days are kept within limits.
$slow = array_map(static fn($p) => ['note_dates' => [date('Y-m-d', strtotime($p['start_date'] . ' +100 day')), date('Y-m-d', strtotime($p['start_date'] . ' +150 day'))],
    'placement_date' => date('Y-m-d', strtotime($p['start_date'] . ' +200 day'))] + $p, array_slice($placed, 0, 12));
$check(ivy_learn($slow)['quiet_days'] === IVY_QUIET_MAX, 'quiet days capped at 45');

// Checking a student
$today = '2027-03-01';
$base = ['id' => 1, 'name' => 'Amira Khan', 'course' => 'Data Analyst', 'start_date' => '2027-02-20', 'end_date' => '2027-08-01',
    'guaranteed' => true, 'last_note' => '2027-02-27 09:00:00', 'note_count' => 2, 'has_cv' => true, 'overdue_tasks' => 0,
    'next_step' => 'CV review', 'steps_done' => 1, 'steps_total' => 10, 'no_contact' => false, 'payment_missed' => false, 'failed_exam' => false];
$a = ivy_assess($base, $m, $today);
$check($a['flags'] === [] && $a['score'] === 0, 'a student doing fine has no flags');
$check($a['next'] === 'Next workflow step: "CV review".', 'next step falls back to the workflow');

$a = ivy_assess(['end_date' => '2027-03-05'] + $base, $m, $today);
$check(array_column($a['flags'], 'level', 'key') === ['deadline_soon' => 'high'], 'deadline in 4 days is high');
$check($a['score'] === 30 + 10, 'closer deadline scores higher');
$check(str_contains($a['next'], 'CV review'), 'deadline next step mentions the workflow step');
$a = ivy_assess(['end_date' => '2027-03-12'] + $base, $m, $today);
$check($a['flags'][0]['level'] === 'medium', 'deadline in 11 days is medium');
$a = ivy_assess(['end_date' => '2027-02-20'] + $base, $m, $today);
$check($a['flags'][0]['key'] === 'deadline_passed' && str_contains($a['flags'][0]['text'], '9 days ago') && str_contains($a['flags'][0]['text'], 'guarantee'), 'deadline passed');
$a = ivy_assess(['end_date' => $today] + $base, $m, $today);
$check($a['flags'][0]['text'] === 'The deadline is today.', 'deadline today');

$a = ivy_assess(['last_note' => '2027-02-15'] + $base, $m, $today);
$check(array_keys(array_column($a['flags'], 'level', 'key')) === ['quiet'] && $a['flags'][0]['level'] === 'medium', '14 days silent with learned 10 = quiet');
$check(str_contains($a['flags'][0]['text'], 'rarely left more than 10 days'), 'quiet explains what was learned');
$a = ivy_assess(['last_note' => '2027-02-01'] + $base, $m, $today);
$check($a['flags'][0]['level'] === 'high', 'more than double = high');
$a = ivy_assess(['last_note' => '2027-02-15'] + $base, ivy_learn([]), $today);
$check($a['flags'] === [], '14 days is not quiet with the standard 14');

$a = ivy_assess(['last_note' => null, 'note_count' => 0, 'start_date' => '2027-02-25'] + $base, $m, $today);
$check($a['flags'] === [], 'new student: no "no notes" in the first week');
$a = ivy_assess(['last_note' => null, 'note_count' => 0, 'start_date' => '2027-02-10'] + $base, $m, $today);
$check($a['flags'][0]['key'] === 'never_contacted' && $a['flags'][0]['level'] === 'high', 'no notes after 19 days');

$a = ivy_assess(['start_date' => '2026-11-01'] + $base, $m, $today);
$check(in_array('behind_pace', array_column($a['flags'], 'key'), true), '120 days on a 60-day course is behind');
$a = ivy_assess(['start_date' => '2027-01-01'] + $base, $m, $today);
$check(!in_array('behind_pace', array_column($a['flags'], 'key'), true), '59 days is not behind');
$a = ivy_assess(['start_date' => '2026-11-01', 'course' => 'Cyber'] + $base, $m, $today);
$check(!in_array('behind_pace', array_column($a['flags'], 'key'), true), 'no pace learned for the course: no flag');

$a = ivy_assess(['overdue_tasks' => 2, 'has_cv' => false, 'no_contact' => true, 'payment_missed' => true, 'failed_exam' => true] + $base, $m, $today);
$check(array_column($a['flags'], 'key') === ['overdue_tasks', 'no_contact', 'no_cv', 'payment_missed', 'failed_exam'], 'other flags');
$check($a['flags'][0]['text'] === '2 tasks are overdue.' && $a['next'] === 'Finish the overdue tasks.', 'overdue tasks first');
$check($a['score'] === 15 + 15 + 15 + 5 + 5, 'score adds up');
$a = ivy_assess(['has_cv' => false] + $base, $m, $today);
$check($a['next'] === 'Ask for their CV and upload it.', 'no CV next step');
$noCvKey = $base;
unset($noCvKey['has_cv']);
$check(ivy_assess($noCvKey, $m, $today)['flags'] === [], 'unknown CV is not flagged');

// Summary, job ideas, draft
$sum = ivy_summary($base, $m, $today);
$check(str_contains($sum, 'On Data Analyst, day 9 since the start.') && str_contains($sum, '1 of 10 workflow steps done; next is "CV review".'), 'summary: course, day, steps');
$check(str_contains($sum, 'Last note 2 days ago (2 in all).') && str_contains($sum, 'usually placed by day 60 (12 placed)'), 'summary: notes and pace');
$check(str_contains(ivy_summary(['last_note' => null] + $base, $m, $today), 'No notes yet.'), 'summary: no notes');
$check(ivy_job_ideas($base, $m)[0]['title'] === 'Data Analyst' && ivy_job_ideas(['course' => 'Cyber'] + $base, $m) === [], 'job ideas by course');
$flags = ivy_assess(['last_note' => '2027-02-01', 'has_cv' => false] + $base, $m, $today)['flags'];
$draft = ivy_draft_message($base, $flags);
$check(str_starts_with($draft, "Hi Amira,\n\n") && str_contains($draft, 'little while since we last spoke') && str_contains($draft, 'latest CV'), 'draft check-in message');
$check(str_starts_with(ivy_draft_message(['name' => ''] + $base, []), 'Hi there,'), 'draft without a name');

// Chips are escaped
$chip = ivy_chip(['key' => 'x', 'level' => 'bad', 'label' => '<b>', 'text' => '"q"']);
$check(str_contains($chip, 'ivy-chip--low') && str_contains($chip, '&lt;b&gt;') && str_contains($chip, '&quot;q&quot;'), 'chip escaped');

echo "$checks checks, $failures failed\n";
exit($failures ? 1 : 0);
