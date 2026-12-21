<?php
/**
 * Reports page data (pages/reports.php and pages/ReportsExport.php).
 *
 * Two parts:
 *  1. Pure helpers (no database): read and check the filters, build the
 *     WHERE clause with its bind types and values, month buckets, funnel
 *     conversion, the current workflow stage. Tested by
 *     tests/reports/reports_test.php.
 *  2. Queries: each takes a mysqli connection and the checked filters and
 *     returns plain arrays. Every user-supplied value goes through a
 *     prepared statement; table, column and sort names come from fixed lists.
 *
 * Filters (from the query string):
 *  - from, to    YYYY-MM-DD. Contacts are filtered by enrolled_date;
 *                placements (trend chart and "placed in period") by placement_date.
 *  - staff       a username — bosses only
 *  - department  Management / Recruitment / Mentor / Developer — bosses only,
 *                and only when users.department exists
 *  - course, package
 *  - guarantee   yes (guaranteed = 1) / no (0 or NULL)
 * Anyone who is not a boss only ever sees contacts assigned to them.
 */

declare(strict_types=1);

const RP_STUCK_DAYS    = 21;  // no workflow update for this many days = stuck
const RP_DEADLINE_DAYS = 14;  // deadline list looks this many days ahead
const RP_LIST_LIMIT    = 200; // rows shown per list on the page (exports have no limit)
const RP_MAX_MONTHS    = 60;  // trend chart never draws more months than this

/* =====================================================
   1. PURE HELPERS
===================================================== */

/** Workflow stages in order. */
function rp_stages(): array
{
    return ['Welcome Email', 'R&R Received', 'Intro Call', 'CV Done', '2nd Call',
            'CV Tailoring Call', '3rd Call', 'LinkedIn', 'Job Links', 'Mock Interview'];
}

function rp_complete_statuses(): array
{
    return ['complete', 'completed', 'done', 'yes'];
}

function rp_inprogress_statuses(): array
{
    return ['inprogress', 'in progress', 'pending', 'started'];
}

/** complete / inprogress / incomplete for a workflow.status value. */
function rp_status_bucket(?string $status): string
{
    $s = strtolower(trim((string) $status));
    if (in_array($s, rp_complete_statuses(), true)) return 'complete';
    if (in_array($s, rp_inprogress_statuses(), true)) return 'inprogress';
    return 'incomplete';
}

/** True if $value is a real calendar date written as YYYY-MM-DD. */
function rp_valid_date(string $value): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

/** Is this role allowed to see every contact? */
function rp_is_boss(string $role): bool
{
    return strtolower(trim($role)) === 'boss';
}

/**
 * Read the filters from $_GET.
 *
 * @param array  $get           the query string values
 * @param string $role          the signed-in user's role
 * @param string $username      the signed-in user's username
 * @param bool   $deptAvailable users.department exists
 * @return array{from:string,to:string,staff:string,department:string,course:string,
 *               package:string,guarantee:string,scope_user:?string}
 *         scope_user is set for everyone but bosses: only their contacts are shown.
 */
function rp_parse_filters(array $get, string $role, string $username, bool $deptAvailable): array
{
    $str = static function ($key, int $max = 100) use ($get): string {
        $v = $get[$key] ?? '';
        if (!is_string($v)) return '';
        $v = trim($v);
        return mb_strlen($v) > $max ? '' : $v;
    };

    $from = $str('from', 10);
    $to   = $str('to', 10);
    if ($from !== '' && !rp_valid_date($from)) $from = '';
    if ($to !== '' && !rp_valid_date($to)) $to = '';
    if ($from !== '' && $to !== '' && $from > $to) {
        [$from, $to] = [$to, $from];
    }

    $guarantee = $str('guarantee', 3);
    if (!in_array($guarantee, ['yes', 'no'], true)) $guarantee = '';

    $boss = rp_is_boss($role);
    $department = '';
    if ($boss && $deptAvailable) {
        $want = $str('department', 50);
        foreach (rp_departments() as $d) {
            if (strcasecmp($d, $want) === 0) { $department = $d; break; }
        }
    }

    return [
        'from'       => $from,
        'to'         => $to,
        'staff'      => $boss ? $str('staff', 50) : '',
        'department' => $department,
        'course'     => $str('course', 50),
        'package'    => $str('package', 50),
        'guarantee'  => $guarantee,
        'scope_user' => $boss ? null : $username,
    ];
}

/** Departments (includes/departments.php when loaded, the same list otherwise). */
function rp_departments(): array
{
    return function_exists('crm_departments') ? crm_departments()
        : ['Management', 'Recruitment', 'Mentor', 'Developer'];
}

/**
 * WHERE clause for the contacts table (alias $a).
 *
 * @param string $dates 'enrolled' filters enrolled_date by from/to,
 *                      'placement' filters placement_date, 'none' ignores the dates
 * @return array{sql:string,types:string,params:array} sql is never empty ("1=1" at least)
 */
function rp_where(array $f, string $a = 'c', string $dates = 'enrolled'): array
{
    if (!preg_match('/^[a-z]{1,3}$/', $a)) {
        throw new InvalidArgumentException('Bad table alias');
    }
    $parts = [];
    $types = '';
    $params = [];
    $add = static function (string $clause, string $type = '', $value = null) use (&$parts, &$types, &$params): void {
        $parts[] = $clause;
        if ($type !== '') { $types .= $type; $params[] = $value; }
    };

    if (($f['scope_user'] ?? null) !== null) {
        // Not a boss: only their own contacts, whatever else was asked for.
        $add("$a.assigned_user = ?", 's', (string) $f['scope_user']);
    } else {
        if (($f['staff'] ?? '') !== '')      $add("$a.assigned_user = ?", 's', $f['staff']);
        if (($f['department'] ?? '') !== '') $add("$a.assigned_user IN (SELECT u.username FROM users u WHERE u.department = ?)", 's', $f['department']);
    }
    if (($f['course'] ?? '') !== '')  $add("$a.course = ?", 's', $f['course']);
    if (($f['package'] ?? '') !== '') $add("$a.package = ?", 's', $f['package']);
    if (($f['guarantee'] ?? '') === 'yes') $add("$a.guaranteed = 1");
    if (($f['guarantee'] ?? '') === 'no')  $add("($a.guaranteed = 0 OR $a.guaranteed IS NULL)");

    $col = ['enrolled' => 'enrolled_date', 'placement' => 'placement_date'][$dates] ?? null;
    if ($col !== null) {
        if (($f['from'] ?? '') !== '') $add("$a.$col >= ?", 's', $f['from']);
        if (($f['to'] ?? '') !== '')   $add("$a.$col <= ?", 's', $f['to']);
    }

    return ['sql' => $parts ? implode(' AND ', $parts) : '1=1', 'types' => $types, 'params' => $params];
}

/** SQL list of the complete statuses, for LOWER(TRIM(status)) IN (...). Fixed values only. */
function rp_sql_in(array $values): string
{
    return implode(',', array_map(static fn ($v) => "'" . str_replace("'", "''", $v) . "'", $values));
}

/**
 * Months (YYYY-MM) from $from to $to inclusive. With no dates: the last 12
 * months to $today. Capped at RP_MAX_MONTHS (the latest months are kept).
 */
function rp_month_buckets(string $from, string $to, ?string $today = null): array
{
    $today = $today ?? date('Y-m-d');
    $end   = new DateTimeImmutable(substr($to !== '' ? $to : $today, 0, 7) . '-01');
    $start = $from !== ''
        ? new DateTimeImmutable(substr($from, 0, 7) . '-01')
        : $end->modify('-11 months');
    if ($start > $end) $start = $end;
    $months = [];
    for ($m = $start; $m <= $end; $m = $m->modify('+1 month')) {
        $months[] = $m->format('Y-m');
    }
    return array_slice($months, -RP_MAX_MONTHS);
}

/**
 * Funnel rows from completed counts per stage, in stage order.
 *
 * @param array<string,int> $done stage => contacts that completed it
 * @param int               $base contacts in the funnel (the starting 100%)
 * @return list<array{stage:string,count:int,pct_of_total:float,conversion:?float}>
 *         conversion: % of the previous stage that also completed this one
 *         (null for the first stage, or when the previous stage had none)
 */
function rp_funnel(array $done, int $base): array
{
    $rows = [];
    $prev = null;
    foreach (rp_stages() as $i => $stage) {
        $n = (int) ($done[$stage] ?? 0);
        $rows[] = [
            'stage'        => $stage,
            'count'        => $n,
            'pct_of_total' => $base > 0 ? round($n / $base * 100, 1) : 0.0,
            'conversion'   => ($i === 0 || !$prev) ? null : round($n / $prev * 100, 1),
        ];
        $prev = $n;
    }
    return $rows;
}

/**
 * The stage a contact is on: the first stage (in order) that isn't complete.
 *
 * @param array<string,string|null> $statuses step_name => status
 * @return string the stage name, or 'All stages complete'
 */
function rp_current_stage(array $statuses): string
{
    $byStage = [];
    foreach ($statuses as $step => $status) {
        $byStage[strtolower(trim((string) $step))] = $status;
    }
    foreach (rp_stages() as $stage) {
        if (rp_status_bucket($byStage[strtolower($stage)] ?? null) !== 'complete') {
            return $stage;
        }
    }
    return 'All stages complete';
}

/** Percentage, one decimal, 0 when nothing to divide by. */
function rp_pct(int|float $part, int|float $whole): float
{
    return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
}

/** Tables that can be exported, with their titles. */
function rp_export_tables(): array
{
    return [
        'staff'     => 'Staff performance',
        'courses'   => 'Course breakdown',
        'deadlines' => 'Deadlines in the next ' . RP_DEADLINE_DAYS . ' days',
        'nocontact' => 'No contact',
        'stuck'     => 'Stuck at a stage',
    ];
}

/** Staff table columns that can be sorted, and the default. */
function rp_staff_sorts(): array
{
    return ['user', 'department', 'contacts', 'active', 'placed', 'rate', 'opted_out', 'progress'];
}

/** Sort staff rows by a whitelisted key; unknown keys sort by contacts. */
function rp_sort_staff(array $rows, string $key, string $dir = 'desc'): array
{
    if (!in_array($key, rp_staff_sorts(), true)) $key = 'contacts';
    $mul = strtolower($dir) === 'asc' ? 1 : -1;
    usort($rows, static function ($x, $y) use ($key, $mul): int {
        $a = $x[$key] ?? null;
        $b = $y[$key] ?? null;
        $c = (is_string($a) || is_string($b))
            ? strcasecmp((string) $a, (string) $b)
            : ($a <=> $b);
        return $c !== 0 ? $c * $mul : strcasecmp((string) $x['user'], (string) $y['user']);
    });
    return $rows;
}

/** Query string for the given filters (only the ones set; never scope_user). */
function rp_query_string(array $f, array $extra = []): string
{
    $q = [];
    foreach (['from', 'to', 'staff', 'department', 'course', 'package', 'guarantee'] as $k) {
        if (($f[$k] ?? '') !== '') $q[$k] = $f[$k];
    }
    return http_build_query($q + $extra);
}

/**
 * The active filters as chips: key => label. Removing a chip = the same
 * query string without that key.
 */
function rp_filter_chips(array $f): array
{
    $chips = [];
    $fmt = static fn (string $d): string => (new DateTimeImmutable($d))->format('j M Y');
    if (($f['from'] ?? '') !== '') $chips['from'] = 'From ' . $fmt($f['from']);
    if (($f['to'] ?? '') !== '')   $chips['to']   = 'To ' . $fmt($f['to']);
    if (($f['staff'] ?? '') !== '')      $chips['staff'] = 'Staff: ' . $f['staff'];
    if (($f['department'] ?? '') !== '') $chips['department'] = 'Department: ' . $f['department'];
    if (($f['course'] ?? '') !== '')     $chips['course'] = 'Course: ' . $f['course'];
    if (($f['package'] ?? '') !== '')    $chips['package'] = 'Package: ' . $f['package'];
    if (($f['guarantee'] ?? '') !== '')  $chips['guarantee'] = $f['guarantee'] === 'yes' ? 'Guaranteed' : 'No guarantee';
    return $chips;
}

/* =====================================================
   2. QUERIES
===================================================== */

/** Run a prepared SELECT and return every row. */
function rp_fetch_all(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Reports query failed to prepare');
    }
    if ($params) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

/** Values for the filter drop-downs (only what this user may see). */
function rp_filter_options(mysqli $conn, array $f, bool $deptAvailable): array
{
    $scope = ($f['scope_user'] ?? null) !== null;
    $w  = $scope ? 'assigned_user = ?' : '1=1';
    $t  = $scope ? 's' : '';
    $p  = $scope ? [$f['scope_user']] : [];

    $distinct = static function (string $col) use ($conn, $w, $t, $p): array {
        $rows = rp_fetch_all($conn, "SELECT DISTINCT $col AS v FROM contacts WHERE $w AND $col IS NOT NULL AND $col <> '' ORDER BY $col", $t, $p);
        return array_column($rows, 'v');
    };

    $staff = [];
    if (!$scope) {
        $cols = $deptAvailable ? 'username, department' : 'username, NULL AS department';
        $staff = rp_fetch_all($conn, "SELECT $cols FROM users ORDER BY username");
    }
    return [
        'courses'     => $distinct('course'),
        'packages'    => $distinct('package'),
        'staff'       => $staff,
        'departments' => $deptAvailable && !$scope ? rp_departments() : [],
    ];
}

/** Headline numbers. */
function rp_kpis(mysqli $conn, array $f): array
{
    $w = rp_where($f, 'c', 'enrolled');
    $days = RP_DEADLINE_DAYS;
    $row = rp_fetch_all($conn, "
        SELECT COUNT(*) AS total,
               COALESCE(SUM(c.active = 1), 0) AS active,
               COALESCE(SUM(c.placed_transitioned = 'Placed'), 0) AS placed,
               COALESCE(SUM(c.opted_out = 1), 0) AS opted_out,
               COALESCE(SUM(c.active = 1 AND c.NoContact = 1), 0) AS no_contact,
               COALESCE(SUM(c.defaulter = 1), 0) AS defaulters,
               COALESCE(SUM(c.active = 1 AND c.end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $days DAY)
                            AND (c.placed_transitioned IS NULL OR c.placed_transitioned <> 'Placed')), 0) AS deadlines
          FROM contacts c
         WHERE {$w['sql']}", $w['types'], $w['params'])[0] ?? [];

    $k = array_map('intval', $row + ['total' => 0, 'active' => 0, 'placed' => 0, 'opted_out' => 0,
                                      'no_contact' => 0, 'defaulters' => 0, 'deadlines' => 0]);
    $k['rate'] = rp_pct($k['placed'], $k['total']);

    // Placements dated inside the period (by placement_date), whoever enrolled when.
    $k['placed_in_period'] = null;
    if (($f['from'] ?? '') !== '' || ($f['to'] ?? '') !== '') {
        $wp = rp_where($f, 'c', 'placement');
        $k['placed_in_period'] = (int) (rp_fetch_all($conn,
            "SELECT COUNT(*) AS n FROM contacts c WHERE {$wp['sql']} AND c.placed_transitioned = 'Placed' AND c.placement_date IS NOT NULL",
            $wp['types'], $wp['params'])[0]['n'] ?? 0);
    }
    return $k;
}

/** Enrolments (by enrolled_date) and placements (by placement_date) per month. */
function rp_monthly(mysqli $conn, array $f): array
{
    $months = rp_month_buckets($f['from'] ?? '', $f['to'] ?? '');
    $first = $months[0] . '-01';
    $last  = (new DateTimeImmutable(end($months) . '-01'))->format('Y-m-t');

    $series = ['enrolled' => array_fill_keys($months, 0), 'placed' => array_fill_keys($months, 0)];
    foreach (['enrolled' => 'enrolled_date', 'placed' => 'placement_date'] as $key => $col) {
        $w = rp_where($f, 'c', 'none');
        $extra = $key === 'placed' ? " AND c.placed_transitioned = 'Placed'" : '';
        $rows = rp_fetch_all($conn, "
            SELECT DATE_FORMAT(c.$col, '%Y-%m') AS ym, COUNT(*) AS n
              FROM contacts c
             WHERE {$w['sql']} AND c.$col BETWEEN ? AND ?$extra
             GROUP BY ym", $w['types'] . 'ss', array_merge($w['params'], [$first, $last]));
        foreach ($rows as $r) {
            if (isset($series[$key][$r['ym']])) $series[$key][$r['ym']] = (int) $r['n'];
        }
    }
    $labels = array_map(static fn ($m) => (new DateTimeImmutable($m . '-01'))->format('M y'), $months);
    return ['months' => $months, 'labels' => $labels,
            'enrolled' => array_values($series['enrolled']), 'placed' => array_values($series['placed'])];
}

/**
 * Pipeline for contacts in the filter who are still in the programme
 * (not opted out, active or unknown): per stage complete / in progress / not
 * started, and the funnel with conversion between stages.
 */
function rp_pipeline(mysqli $conn, array $f): array
{
    $w = rp_where($f, 'c', 'enrolled');
    $base = "FROM contacts c WHERE {$w['sql']} AND (c.opted_out = 0 OR c.opted_out IS NULL) AND (c.active = 1 OR c.active IS NULL)";
    $total = (int) (rp_fetch_all($conn, "SELECT COUNT(*) AS n $base", $w['types'], $w['params'])[0]['n'] ?? 0);

    $rows = rp_fetch_all($conn, "
        SELECT w.contact_id, w.step_name, w.status
          FROM workflow w
          JOIN contacts c ON c.id = w.contact_id
         WHERE {$w['sql']} AND (c.opted_out = 0 OR c.opted_out IS NULL) AND (c.active = 1 OR c.active IS NULL)",
        $w['types'], $w['params']);

    // One status per contact and stage (the best one if there are duplicates).
    $rank = ['incomplete' => 0, 'inprogress' => 1, 'complete' => 2];
    $stageKey = [];
    foreach (rp_stages() as $s) $stageKey[strtolower($s)] = $s;
    $per = [];
    foreach ($rows as $r) {
        $stage = $stageKey[strtolower(trim((string) $r['step_name']))] ?? null;
        if ($stage === null) continue;
        $b = rp_status_bucket($r['status']);
        $cur = $per[$r['contact_id']][$stage] ?? 'incomplete';
        if ($rank[$b] >= $rank[$cur]) $per[$r['contact_id']][$stage] = $b;
    }
    $counts = [];
    foreach (rp_stages() as $s) $counts[$s] = ['complete' => 0, 'inprogress' => 0];
    foreach ($per as $stages) {
        foreach ($stages as $s => $b) {
            if ($b !== 'incomplete') $counts[$s][$b]++;
        }
    }
    $stagesOut = [];
    foreach ($counts as $s => $c) {
        $stagesOut[$s] = $c + ['incomplete' => max(0, $total - $c['complete'] - $c['inprogress'])];
    }
    return [
        'total'  => $total,
        'stages' => $stagesOut,
        'funnel' => rp_funnel(array_map(static fn ($c) => $c['complete'], $counts), $total),
    ];
}

/** Per course: contacts, active, placed, placement rate. */
function rp_courses(mysqli $conn, array $f): array
{
    $w = rp_where($f, 'c', 'enrolled');
    $rows = rp_fetch_all($conn, "
        SELECT COALESCE(NULLIF(TRIM(c.course), ''), 'Not set') AS course,
               COUNT(*) AS contacts,
               COALESCE(SUM(c.active = 1), 0) AS active,
               COALESCE(SUM(c.placed_transitioned = 'Placed'), 0) AS placed,
               COALESCE(SUM(c.opted_out = 1), 0) AS opted_out
          FROM contacts c
         WHERE {$w['sql']}
         GROUP BY COALESCE(NULLIF(TRIM(c.course), ''), 'Not set')
         ORDER BY contacts DESC, course ASC", $w['types'], $w['params']);
    foreach ($rows as &$r) {
        foreach (['contacts', 'active', 'placed', 'opted_out'] as $k) $r[$k] = (int) $r[$k];
        $r['rate'] = rp_pct($r['placed'], $r['contacts']);
    }
    return $rows;
}

/** Per staff member (assigned_user). Average progress = completed stages / 10. */
function rp_staff(mysqli $conn, array $f, bool $deptAvailable): array
{
    $w = rp_where($f, 'c', 'enrolled');
    $stagesIn = rp_sql_in(array_map('strtolower', rp_stages()));
    $doneIn   = rp_sql_in(rp_complete_statuses());
    $nStages  = count(rp_stages());
    $dept     = $deptAvailable ? 'MAX(u.department)' : 'NULL';
    $rows = rp_fetch_all($conn, "
        SELECT COALESCE(NULLIF(c.assigned_user, ''), 'Unassigned') AS user,
               $dept AS department,
               COUNT(*) AS contacts,
               COALESCE(SUM(c.active = 1), 0) AS active,
               COALESCE(SUM(c.placed_transitioned = 'Placed'), 0) AS placed,
               COALESCE(SUM(c.opted_out = 1), 0) AS opted_out,
               COALESCE(AVG(COALESCE(wp.done, 0)), 0) / $nStages * 100 AS progress
          FROM contacts c
          LEFT JOIN users u ON u.username = c.assigned_user
          LEFT JOIN (
                SELECT contact_id, COUNT(DISTINCT LOWER(TRIM(step_name))) AS done
                  FROM workflow
                 WHERE LOWER(TRIM(step_name)) IN ($stagesIn)
                   AND LOWER(TRIM(status)) IN ($doneIn)
                 GROUP BY contact_id
          ) wp ON wp.contact_id = c.id
         WHERE {$w['sql']}
         GROUP BY COALESCE(NULLIF(c.assigned_user, ''), 'Unassigned')", $w['types'], $w['params']);
    foreach ($rows as &$r) {
        foreach (['contacts', 'active', 'placed', 'opted_out'] as $k) $r[$k] = (int) $r[$k];
        $r['department'] = $r['department'] ?? '';
        $r['rate'] = rp_pct($r['placed'], $r['contacts']);
        $r['progress'] = round((float) $r['progress'], 1);
    }
    unset($r);
    return rp_sort_staff($rows, 'contacts', 'desc');
}

/** Columns shared by the action lists. */
function rp_list_columns(): string
{
    return 'c.id, c.profile_id, c.name, c.surname, c.email, c.phone, c.course, c.package,
            c.assigned_user, c.enrolled_date, c.end_date';
}

/** Active, not placed contacts whose deadline (end_date) is within the next 14 days. */
function rp_deadlines(mysqli $conn, array $f, ?int $limit = RP_LIST_LIMIT): array
{
    $w = rp_where($f, 'c', 'enrolled');
    $days = RP_DEADLINE_DAYS;
    $sql = "SELECT " . rp_list_columns() . ", DATEDIFF(c.end_date, CURDATE()) AS days_left
              FROM contacts c
             WHERE {$w['sql']} AND c.active = 1
               AND c.end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $days DAY)
               AND (c.placed_transitioned IS NULL OR c.placed_transitioned <> 'Placed')
             ORDER BY c.end_date ASC, c.id ASC";
    return rp_fetch_all($conn, $sql . rp_limit($limit), $w['types'], $w['params']);
}

/** Active contacts marked "No contact". */
function rp_nocontact(mysqli $conn, array $f, ?int $limit = RP_LIST_LIMIT): array
{
    $w = rp_where($f, 'c', 'enrolled');
    $sql = "SELECT " . rp_list_columns() . "
              FROM contacts c
             WHERE {$w['sql']} AND c.active = 1 AND c.NoContact = 1
             ORDER BY c.enrolled_date ASC, c.id ASC";
    return rp_fetch_all($conn, $sql . rp_limit($limit), $w['types'], $w['params']);
}

/**
 * Active, not opted out, not placed contacts with no workflow update in the
 * last 21 days (or none at all), with the stage they are on.
 */
function rp_stuck(mysqli $conn, array $f, ?int $limit = RP_LIST_LIMIT): array
{
    $w = rp_where($f, 'c', 'enrolled');
    $days = RP_STUCK_DAYS;
    $sql = "SELECT " . rp_list_columns() . ", lw.last_update,
                   DATEDIFF(CURDATE(), DATE(COALESCE(lw.last_update, c.created_at))) AS idle_days
              FROM contacts c
              LEFT JOIN (SELECT contact_id, MAX(updated_at) AS last_update FROM workflow GROUP BY contact_id) lw
                     ON lw.contact_id = c.id
             WHERE {$w['sql']} AND c.active = 1
               AND (c.opted_out = 0 OR c.opted_out IS NULL)
               AND (c.placed_transitioned IS NULL OR c.placed_transitioned <> 'Placed')
               AND (lw.last_update IS NULL OR lw.last_update < DATE_SUB(NOW(), INTERVAL $days DAY))
             ORDER BY lw.last_update IS NOT NULL, lw.last_update ASC, c.id ASC";
    $rows = rp_fetch_all($conn, $sql . rp_limit($limit), $w['types'], $w['params']);
    if (!$rows) return [];

    // Current stage for each contact.
    $ids = array_map('intval', array_column($rows, 'id'));
    $statuses = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        foreach (rp_fetch_all($conn, "SELECT contact_id, step_name, status FROM workflow WHERE contact_id IN ($marks) ORDER BY id",
                              str_repeat('i', count($chunk)), $chunk) as $r) {
            $prev = $statuses[$r['contact_id']][$r['step_name']] ?? null;
            // Keep a complete status if a duplicate row is less complete.
            if ($prev === null || rp_status_bucket($prev) !== 'complete') {
                $statuses[$r['contact_id']][$r['step_name']] = $r['status'];
            }
        }
    }
    foreach ($rows as &$r) {
        $r['stage'] = rp_current_stage($statuses[$r['id']] ?? []);
    }
    return $rows;
}

function rp_limit(?int $limit): string
{
    return $limit !== null && $limit > 0 ? ' LIMIT ' . (int) $limit : '';
}
