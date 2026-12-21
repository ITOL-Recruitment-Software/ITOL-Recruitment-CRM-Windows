<?php
/**
 * Tests for the pure helpers in includes/reports_data.php (filters, WHERE
 * clause, months, funnel, current stage, sorting). No database needed.
 * Run: php tests/reports/reports_test.php — exits non-zero on failure.
 */
declare(strict_types=1);
require __DIR__ . '/../../includes/departments.php';
require __DIR__ . '/../../includes/reports_data.php';

$failures = 0;
$passed = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$passed): void {
    if ($ok) { $passed++; return; }
    $failures++;
    fwrite(STDERR, "FAIL: $what\n");
};

$all = ['from' => '2026-01-01', 'to' => '2026-06-30', 'staff' => 'advisor2', 'department' => 'mentor',
        'course' => 'Data', 'package' => 'Placement', 'guarantee' => 'no'];

// ---- Filters: boss ----
$f = rp_parse_filters($all, 'Boss', 'boss', true);
$check($f['scope_user'] === null, 'boss is not limited to own contacts');
$check($f['staff'] === 'advisor2' && $f['department'] === 'Mentor', 'boss keeps staff and department (department normalised)');
$check($f['from'] === '2026-01-01' && $f['to'] === '2026-06-30', 'valid dates kept');
$check($f['course'] === 'Data' && $f['package'] === 'Placement' && $f['guarantee'] === 'no', 'course, package, guarantee kept');

// Department column missing: department filter dropped
$f = rp_parse_filters($all, 'boss', 'boss', false);
$check($f['department'] === '', 'department ignored when column is missing');
$check(!str_contains(rp_where($f)['sql'], 'department'), 'no department SQL when column is missing');

// Unknown department dropped
$check(rp_parse_filters(['department' => "Sales' OR 1=1"], 'boss', 'boss', true)['department'] === '', 'unknown department ignored');

// ---- Filters: staff ----
foreach (['staff', 'manager', '', 'BOSSY'] as $role) {
    $f = rp_parse_filters($all, $role, 'advisor1', true);
    $check($f['scope_user'] === 'advisor1', "role '$role' limited to own contacts");
    $check($f['staff'] === '' && $f['department'] === '', "role '$role' cannot filter by staff/department");
    $w = rp_where($f);
    $check($w['params'][0] === 'advisor1' && substr_count($w['sql'], 'assigned_user') === 1, "role '$role' WHERE only uses own username");
    $check(!in_array('advisor2', $w['params'], true), "role '$role' cannot reach advisor2");
}
// Even if scope_user and staff are both set (e.g. a bug upstream), scope wins
$w = rp_where(['scope_user' => 'advisor1', 'staff' => 'advisor2', 'department' => 'Mentor']);
$check($w['sql'] === 'c.assigned_user = ?' && $w['params'] === ['advisor1'], 'scope_user overrides staff and department');

// ---- Dates ----
$f = rp_parse_filters(['from' => '2026-02-30', 'to' => '31/12/2026'], 'boss', 'boss', true);
$check($f['from'] === '' && $f['to'] === '', 'invalid dates dropped');
$f = rp_parse_filters(['from' => '2026-06-01', 'to' => '2026-01-01'], 'boss', 'boss', true);
$check($f['from'] === '2026-01-01' && $f['to'] === '2026-06-01', 'reversed dates swapped');
$f = rp_parse_filters(['from' => ['x'], 'course' => ['a', 'b'], 'staff' => str_repeat('a', 200)], 'boss', 'boss', true);
$check($f['from'] === '' && $f['course'] === '' && $f['staff'] === '', 'arrays and over-long values ignored');
$check(rp_parse_filters(['guarantee' => 'maybe'], 'boss', 'boss', true)['guarantee'] === '', 'unknown guarantee value ignored');

// ---- WHERE clause ----
$check(rp_where([]) === ['sql' => '1=1', 'types' => '', 'params' => []], 'no filters = 1=1');
$f = rp_parse_filters($all, 'boss', 'boss', true);
$w = rp_where($f);
$check($w['types'] === 'ssssss', 'six bound values (staff, dept, course, package, from, to): ' . $w['types']);
$check($w['params'] === ['advisor2', 'Mentor', 'Data', 'Placement', '2026-01-01', '2026-06-30'], 'params in order');
$check(substr_count($w['sql'], '?') === strlen($w['types']), 'placeholders match types');
$check(str_contains($w['sql'], '(c.guaranteed = 0 OR c.guaranteed IS NULL)'), 'no guarantee = 0 or NULL');
$check(str_contains($w['sql'], 'c.enrolled_date >= ?') && str_contains($w['sql'], 'c.enrolled_date <= ?'), 'dates filter enrolled_date');
$wp = rp_where($f, 'c', 'placement');
$check(str_contains($wp['sql'], 'c.placement_date >= ?') && !str_contains($wp['sql'], 'enrolled_date'), 'placement mode filters placement_date');
$wn = rp_where($f, 'c', 'none');
$check(!str_contains($wn['sql'], '_date') && count($wn['params']) === 4, 'none mode ignores dates');
$check(str_contains(rp_where(['guarantee' => 'yes'])['sql'], 'c.guaranteed = 1'), 'guaranteed = 1');
$evil = "x' OR '1'='1";
$w = rp_where(rp_parse_filters(['course' => $evil, 'package' => $evil], 'boss', 'boss', true));
$check(!str_contains($w['sql'], "'1'='1") && $w['params'] === [$evil, $evil], 'user values only ever bound, never in SQL');
$threw = false;
try { rp_where([], 'c; DROP'); } catch (InvalidArgumentException $e) { $threw = true; }
$check($threw, 'bad table alias rejected');
$check(str_starts_with(rp_where(['course' => 'A'], 'x')['sql'], 'x.course'), 'alias used');

// ---- Months ----
$m = rp_month_buckets('', '', '2026-12-21');
$check(count($m) === 12 && $m[0] === '2026-01' && end($m) === '2026-12', 'default = last 12 months');
$m = rp_month_buckets('2025-11-15', '2026-02-03');
$check($m === ['2025-11', '2025-12', '2026-01', '2026-02'], 'range months inclusive');
$m = rp_month_buckets('2026-03-01', '', '2026-05-10');
$check($m === ['2026-03', '2026-04', '2026-05'], 'from only runs to today');
$m = rp_month_buckets('2000-01-01', '2026-12-31');
$check(count($m) === RP_MAX_MONTHS && end($m) === '2026-12', 'long ranges capped, latest months kept');

// ---- Funnel ----
$fun = rp_funnel(['Welcome Email' => 10, 'R&R Received' => 8, 'Intro Call' => 4, 'CV Done' => 0, '2nd Call' => 0], 20);
$check(count($fun) === 10 && $fun[0]['stage'] === 'Welcome Email', 'funnel has every stage in order');
$check($fun[0]['conversion'] === null && $fun[0]['pct_of_total'] === 50.0, 'first stage: no conversion, 50% of total');
$check($fun[1]['conversion'] === 80.0 && $fun[2]['conversion'] === 50.0 && $fun[3]['conversion'] === 0.0, 'conversion from previous stage');
$check($fun[4]['conversion'] === null, 'no conversion after an empty stage');
$check(rp_funnel([], 0)[0]['pct_of_total'] === 0.0, 'empty funnel safe');

// ---- Current stage ----
$check(rp_current_stage([]) === 'Welcome Email', 'nothing done = first stage');
$check(rp_current_stage(['Welcome Email' => 'Complete', 'r&r received' => ' done ', 'Intro Call' => 'in progress']) === 'Intro Call', 'first not-complete stage (case/space-insensitive)');
$done = array_fill_keys(rp_stages(), 'yes');
$check(rp_current_stage($done) === 'All stages complete', 'all complete');
$check(rp_status_bucket('Pending') === 'inprogress' && rp_status_bucket(null) === 'incomplete' && rp_status_bucket('COMPLETED') === 'complete', 'status buckets');

// ---- Sorting, exports, chips ----
$rows = [['user' => 'b', 'contacts' => 2, 'rate' => 50.0], ['user' => 'a', 'contacts' => 5, 'rate' => 10.0], ['user' => 'c', 'contacts' => 2, 'rate' => 90.0]];
$check(array_column(rp_sort_staff($rows, 'contacts'), 'user') === ['a', 'b', 'c'], 'sort by contacts desc, ties by name');
$check(array_column(rp_sort_staff($rows, 'rate', 'asc'), 'user') === ['a', 'b', 'c'], 'sort by rate asc');
$check(array_column(rp_sort_staff($rows, 'user', 'asc'), 'user') === ['a', 'b', 'c'], 'sort by name');
$check(array_column(rp_sort_staff($rows, 'contacts; DROP TABLE'), 'user') === ['a', 'b', 'c'], 'unknown sort key falls back');
$check(array_keys(rp_export_tables()) === ['staff', 'courses', 'deadlines', 'nocontact', 'stuck'], 'export tables whitelist');
$f = rp_parse_filters($all, 'staff', 'advisor1', true);
$qs = rp_query_string($f, ['table' => 'staff']);
$check(!str_contains($qs, 'advisor1') && !str_contains($qs, 'scope') && str_contains($qs, 'table=staff'), 'query string never carries scope user');
$chips = rp_filter_chips(rp_parse_filters($all, 'boss', 'boss', true));
$check(array_keys($chips) === ['from', 'to', 'staff', 'department', 'course', 'package', 'guarantee'] && $chips['from'] === 'From 1 Jan 2026', 'filter chips');
$check(rp_pct(1, 3) === 33.3 && rp_pct(5, 0) === 0.0, 'percent helper');

echo $failures ? "$failures failure(s), $passed passed\n" : "All reports tests passed ($passed checks)\n";
exit($failures ? 1 : 0);
