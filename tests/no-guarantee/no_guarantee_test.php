<?php
/**
 * Tests for includes/no_guarantee.php. Run: php tests/no-guarantee/no_guarantee_test.php
 * Exits non-zero on failure. The duration cases are shared with
 * tests/no-guarantee/duration.test.js so the browser and server agree.
 */
declare(strict_types=1);
require __DIR__ . '/../../includes/no_guarantee.php';

$failures = 0;
$check = static function (bool $ok, string $what) use (&$failures): void {
    if (!$ok) { $failures++; fwrite(STDERR, "FAIL: $what\n"); }
};

// Course duration
foreach (json_decode((string) file_get_contents(__DIR__ . '/durations.json'), true) as $c) {
    $got = ng_course_duration($c['enrolled'] === '' ? null : $c['enrolled'], $c['passed']);
    $want = $c['days'] === null ? null : ['days' => $c['days'], 'label' => $c['label']];
    $check($got === $want, "duration {$c['enrolled']} -> {$c['passed']}: got " . json_encode($got));
}
$check(ng_course_duration('2026-01-15 00:00:00', '2026-02-15') === ['days' => 31, 'label' => '1 month'], 'datetime strings from MySQL');
$check(ng_course_duration(null, '2026-01-01') === null, 'missing enrolled date');

// Guaranteed contacts: every no-guarantee column is NULL, whatever was sent
$r = ng_values_from_input(true, '2026-01-01', ['exams_passed_date' => '2026-02-01', 'payment_missed' => '1', 'failed_exam' => '1', 'guarantee_other_reason' => 'x']);
$check($r['error'] === null && $r['values'] === [NG_COL_EXAM_PASSED => null, NG_COL_PAY_MISSED => null, NG_COL_FAILED_EXAM => null, NG_COL_OTHER_REASON => null], 'guaranteed clears values');

// No guarantee: valid input is saved
$r = ng_values_from_input(false, '2026-01-01', ['exams_passed_date' => '2026-02-01', 'payment_missed' => '1', 'failed_exam' => '0', 'guarantee_other_reason' => '  Moved abroad ']);
$check($r['error'] === null && $r['values'] === [NG_COL_EXAM_PASSED => '2026-02-01', NG_COL_PAY_MISSED => 1, NG_COL_FAILED_EXAM => 0, NG_COL_OTHER_REASON => 'Moved abroad'], 'valid no-guarantee input');

// No guarantee: optional fields may be left empty
$r = ng_values_from_input(false, '2026-01-01', []);
$check($r['error'] === null && $r['values'] === [NG_COL_EXAM_PASSED => null, NG_COL_PAY_MISSED => 0, NG_COL_FAILED_EXAM => 0, NG_COL_OTHER_REASON => null], 'empty no-guarantee input');

// Rejected input
$bad = [
    'exam before enrolment' => ['2026-03-01', ['exams_passed_date' => '2026-02-01']],
    'impossible date'       => ['2026-01-01', ['exams_passed_date' => '2026-02-30']],
    'wrong date format'     => ['2026-01-01', ['exams_passed_date' => '01/02/2026']],
    'future exam date'      => ['2026-01-01', ['exams_passed_date' => date('Y-m-d', strtotime('+2 days'))]],
    'flag not 0/1'          => ['2026-01-01', ['payment_missed' => 'yes']],
    'reason too long'       => ['2026-01-01', ['guarantee_other_reason' => str_repeat('a', 51)]],
];
foreach ($bad as $what => [$enrolled, $input]) {
    $check(ng_values_from_input(false, $enrolled, $input)['error'] !== null, "rejects $what");
}

// Reading a column whatever its letter case
$check(ng_row_value(['faild_exam' => 1], NG_COL_FAILED_EXAM) === 1, 'case-insensitive column read');
$check(ng_row_value([], NG_COL_FAILED_EXAM) === null, 'missing column reads as null');

echo $failures ? "$failures failure(s)\n" : "All no-guarantee tests passed\n";
exit($failures ? 1 : 0);
