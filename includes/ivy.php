<?php
/**
 * Ivy: the CRM's assistant. Step 1: who needs attention, why, and the next step.
 *
 * Ivy only uses this CRM's own database. It never connects to the web.
 * - It learns from your history (ivy_learn()): what "gone quiet" means for
 *   your team (the gaps between notes of students who were later placed) and
 *   how long placement usually takes per course. Too little history means
 *   standard values, and Ivy says so.
 * - It checks each student against those (ivy_assess()) and suggests one
 *   next step.
 * What it learned is kept as a few numbers in config/data/ivy_learned.json
 * (server only, never in git); no student details are stored there.
 *
 * Off until a boss turns on Settings → System → Ivy (crm_setting('ivy_enabled')).
 * No database changes: it only reads existing tables.
 */

require_once __DIR__ . '/app_settings.php';

const IVY_QUIET_STANDARD   = 14;   // days without a note before "gone quiet", until Ivy has learned its own
const IVY_QUIET_MIN        = 7;
const IVY_QUIET_MAX        = 45;
const IVY_MIN_GAPS         = 30;   // note gaps needed to learn "gone quiet"
const IVY_MIN_STUDENTS     = 10;   // placed students needed to learn "gone quiet"
const IVY_MIN_COURSE       = 5;    // placed students on a course needed to learn its pace
const IVY_PACE_FACTOR      = 1.25; // "behind" when this much slower than usual
const IVY_DEADLINE_SOON    = 14;   // days
const IVY_DEADLINE_URGENT  = 7;
const IVY_NEW_GRACE        = 7;    // days after the start before "no notes yet" counts
const IVY_RELEARN_SECONDS  = 6 * 3600;
const IVY_JOBS_PER_COURSE  = 5;

const IVY_LEVEL_POINTS = ['high' => 30, 'medium' => 15, 'low' => 5];

const IVY_FLAG_LABELS = [
    'deadline_passed' => 'Deadline passed',
    'deadline_soon'   => 'Deadline soon',
    'overdue_tasks'   => 'Overdue tasks',
    'quiet'           => 'Gone quiet',
    'never_contacted' => 'No notes yet',
    'no_contact'      => 'Marked No contact',
    'behind_pace'     => 'Behind usual pace',
    'no_cv'           => 'No CV',
    'payment_missed'  => 'Missed payment',
    'failed_exam'     => 'Failed exam',
];

function ivy_enabled(): bool
{
    return function_exists('crm_setting') && crm_setting('ivy_enabled');
}

/** Whole days from $from to $to (Y-m-d or datetime strings). */
function ivy_days(string $from, string $to): int
{
    $a = strtotime(substr($from, 0, 10));
    $b = strtotime(substr($to, 0, 10));
    return ($a === false || $b === false) ? 0 : (int) round(($b - $a) / 86400);
}

function ivy_valid_date($d): bool
{
    return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}/', $d) === 1 && substr($d, 0, 10) !== '0000-00-00';
}

/** Course names as people type them ("Data Analyst ", "data analyst") count as one. */
function ivy_course_key(?string $course): string
{
    return strtolower(trim(preg_replace('/\s+/', ' ', (string) $course)));
}

/** Value at percentile $p (0–100) of a list of numbers, interpolated. */
function ivy_percentile(array $values, float $p): float
{
    sort($values);
    $n = count($values);
    if ($n === 0) {
        return 0.0;
    }
    $pos = ($p / 100) * ($n - 1);
    $lo = (int) floor($pos);
    $hi = (int) ceil($pos);
    return $values[$lo] + ($values[$hi] - $values[$lo]) * ($pos - $lo);
}

// ── Learning ───────────────────────────────────────────────────

/**
 * Learn from placed students. Each: ['course' => ?string, 'start_date' => Y-m-d,
 * 'placement_date' => Y-m-d, 'job_title' => ?string, 'note_dates' => [dates]].
 *
 * - quiet_days: 80% of the gaps between contacts (start, notes, placement) of
 *   students who were placed were this long or shorter, so a longer silence
 *   is unusual for this team. Kept between 7 and 45 days.
 * - pace: per course, the median days from start to placement (5+ placed).
 * - jobs: per course, the roles students were placed in, most common first.
 */
function ivy_learn(array $placed, ?string $now = null): array
{
    $gaps = [];
    $students = 0;
    $byCourse = [];
    $jobs = [];
    $all = [];
    foreach ($placed as $s) {
        $start = $s['start_date'] ?? null;
        $end = $s['placement_date'] ?? null;
        if (!ivy_valid_date($start) || !ivy_valid_date($end) || ivy_days($start, $end) <= 0) {
            continue;
        }
        $days = ivy_days($start, $end);
        $all[] = $days;
        $key = ivy_course_key($s['course'] ?? '');
        if ($key !== '') {
            $byCourse[$key][] = $days;
            $title = trim(preg_replace('/\s+/', ' ', (string) ($s['job_title'] ?? '')));
            if ($title !== '') {
                $jobKey = strtolower($title);
                $jobs[$key][$jobKey] ??= ['title' => $title, 'placed' => 0];
                $jobs[$key][$jobKey]['placed']++;
            }
        }
        // Contact points between the start and the placement, in order.
        $points = [substr($start, 0, 10)];
        foreach ($s['note_dates'] ?? [] as $d) {
            if (ivy_valid_date($d) && substr($d, 0, 10) > $points[0] && substr($d, 0, 10) <= substr($end, 0, 10)) {
                $points[] = substr($d, 0, 10);
            }
        }
        if (count($points) < 2) {
            continue; // placed with no notes in between: says nothing about contact gaps
        }
        $points[] = substr($end, 0, 10);
        $points = array_values(array_unique($points));
        sort($points);
        for ($i = 1, $n = count($points); $i < $n; $i++) {
            $gaps[] = ivy_days($points[$i - 1], $points[$i]);
        }
        $students++;
    }

    $learnedQuiet = count($gaps) >= IVY_MIN_GAPS && $students >= IVY_MIN_STUDENTS;
    $quiet = $learnedQuiet
        ? (int) max(IVY_QUIET_MIN, min(IVY_QUIET_MAX, round(ivy_percentile($gaps, 80))))
        : IVY_QUIET_STANDARD;

    $pace = [];
    foreach ($byCourse as $key => $list) {
        if (count($list) >= IVY_MIN_COURSE) {
            $pace[$key] = ['median_days' => (int) round(ivy_percentile($list, 50)), 'students' => count($list)];
        }
    }
    ksort($pace);

    // Roles students on each course were placed in (titles and counts only), most common first.
    $jobsOut = [];
    foreach ($jobs as $key => $list) {
        $list = array_values($list);
        usort($list, static fn($a, $b) => [$b['placed'], $a['title']] <=> [$a['placed'], $b['title']]);
        $jobsOut[$key] = array_slice($list, 0, IVY_JOBS_PER_COURSE);
    }
    ksort($jobsOut);

    return [
        'version'        => 1,
        'learned_at'     => $now ?? date('c'),
        'placed_used'    => count($all),
        'quiet_days'     => $quiet,
        'quiet_source'   => $learnedQuiet ? 'learned' : 'standard',
        'quiet_students' => $students,
        'quiet_gaps'     => count($gaps),
        'pace'           => $pace,
        'jobs'           => $jobsOut,
        'overall_median_days' => count($all) >= IVY_MIN_STUDENTS ? (int) round(ivy_percentile($all, 50)) : null,
    ];
}

// ── Checking a student ─────────────────────────────────────────

/**
 * Flags, a priority score and one next step for a student. $s keys (missing = unknown):
 * course, start_date, end_date, guaranteed, last_note, note_count, has_cv,
 * next_step, steps_done, steps_total, overdue_tasks, no_contact, payment_missed, failed_exam.
 *
 * @return array{flags: array<int, array{key:string, level:string, label:string, text:string}>, score:int, next:?string}
 */
function ivy_assess(array $s, array $model, string $today): array
{
    $flags = [];
    $add = static function (string $key, string $level, string $text) use (&$flags): void {
        $flags[] = ['key' => $key, 'level' => $level, 'label' => IVY_FLAG_LABELS[$key], 'text' => $text];
    };
    $plural = static fn(int $n, string $one, string $many) => $n . ' ' . ($n === 1 ? $one : $many);

    $deadlineIn = ivy_valid_date($s['end_date'] ?? null) ? ivy_days($today, $s['end_date']) : null;
    if ($deadlineIn !== null && $deadlineIn < 0) {
        $add('deadline_passed', 'high', 'The deadline passed ' . $plural(-$deadlineIn, 'day', 'days') . ' ago'
            . (!empty($s['guaranteed']) ? ' (guarantee student)' : '') . '.');
    } elseif ($deadlineIn !== null && $deadlineIn <= IVY_DEADLINE_SOON) {
        $add('deadline_soon', $deadlineIn <= IVY_DEADLINE_URGENT ? 'high' : 'medium',
            $deadlineIn === 0 ? 'The deadline is today.' : 'The deadline is in ' . $plural($deadlineIn, 'day', 'days') . '.');
    }

    $overdue = (int) ($s['overdue_tasks'] ?? 0);
    if ($overdue > 0) {
        $add('overdue_tasks', 'medium', $plural($overdue, 'task is', 'tasks are') . ' overdue.');
    }

    $quietDays = (int) ($model['quiet_days'] ?? IVY_QUIET_STANDARD);
    $learned = ($model['quiet_source'] ?? '') === 'learned';
    $sinceStart = ivy_valid_date($s['start_date'] ?? null) ? ivy_days($s['start_date'], $today) : null;
    if (ivy_valid_date($s['last_note'] ?? null)) {
        $silent = ivy_days($s['last_note'], $today);
        if ($silent > $quietDays) {
            $add('quiet', $silent > 2 * $quietDays ? 'high' : 'medium',
                'No notes for ' . $plural($silent, 'day', 'days') . ' (' . ($learned
                    ? 'students your team placed were rarely left more than ' . $quietDays . ' days'
                    : 'more than ' . $quietDays . ' days') . ').');
        }
    } elseif ((int) ($s['note_count'] ?? 0) === 0 && $sinceStart !== null && $sinceStart > IVY_NEW_GRACE) {
        $add('never_contacted', $sinceStart > $quietDays ? 'high' : 'medium',
            'No notes since they started ' . $plural($sinceStart, 'day', 'days') . ' ago.');
    }

    if (!empty($s['no_contact'])) {
        $add('no_contact', 'medium', 'Marked No contact: try another way to reach them.');
    }

    $pace = $model['pace'][ivy_course_key($s['course'] ?? '')] ?? null;
    if ($pace && $sinceStart !== null && $sinceStart > $pace['median_days'] * IVY_PACE_FACTOR) {
        $add('behind_pace', 'medium', 'Day ' . $sinceStart . ' since the start; your ' . trim((string) $s['course'])
            . ' students are usually placed by day ' . $pace['median_days'] . '.');
    }

    if (array_key_exists('has_cv', $s) && !$s['has_cv']) {
        $add('no_cv', 'medium', 'No CV on their record yet.');
    }
    if (!empty($s['payment_missed'])) {
        $add('payment_missed', 'low', 'A payment was missed.');
    }
    if (!empty($s['failed_exam'])) {
        $add('failed_exam', 'low', 'An exam was failed.');
    }

    $score = 0;
    foreach ($flags as $f) {
        $score += IVY_LEVEL_POINTS[$f['level']];
    }
    if ($deadlineIn !== null && $deadlineIn >= 0 && $deadlineIn <= IVY_DEADLINE_SOON) {
        $score += IVY_DEADLINE_SOON - $deadlineIn; // the closer, the higher
    }

    return ['flags' => $flags, 'score' => $score, 'next' => ivy_next_step($s, $flags)];
}

/** One plain next step, from the most pressing flag, else the next workflow step. */
function ivy_next_step(array $s, array $flags): ?string
{
    $has = array_column($flags, null, 'key');
    $step = trim((string) ($s['next_step'] ?? ''));
    if (isset($has['deadline_passed'])) {
        return 'Agree what happens now the deadline has passed, and note it.';
    }
    if (isset($has['deadline_soon'])) {
        return 'Make the most of the time left: line up applications' . ($step !== '' ? ' and finish "' . $step . '"' : '') . '.';
    }
    if (isset($has['overdue_tasks'])) {
        return 'Finish the overdue ' . ((int) $s['overdue_tasks'] === 1 ? 'task' : 'tasks') . '.';
    }
    if (isset($has['no_contact'])) {
        return 'Try another way to reach them (another number, email or LinkedIn).';
    }
    if (isset($has['quiet']) || isset($has['never_contacted'])) {
        return 'Get in touch and add a note' . ($step !== '' ? ', then move on to "' . $step . '"' : '') . '.';
    }
    if (isset($has['no_cv'])) {
        return 'Ask for their CV and upload it.';
    }
    if (isset($has['behind_pace'])) {
        return $step !== '' ? 'Move on to "' . $step . '".' : 'Review their plan to speed things up.';
    }
    return $step !== '' ? 'Next workflow step: "' . $step . '".' : null;
}

// ── Database ───────────────────────────────────────────────────

function ivy_learned_file(): string
{
    return dirname(__DIR__) . '/config/data/ivy_learned.json';
}

/** What Ivy has learned, relearned from the database when older than 6 hours (or when $force). */
function ivy_model(mysqli $conn, bool $force = false): array
{
    $file = ivy_learned_file();
    if (!$force && is_file($file) && (time() - (int) @filemtime($file)) < IVY_RELEARN_SECONDS) {
        $m = json_decode((string) @file_get_contents($file), true);
        if (is_array($m) && ($m['version'] ?? 0) === 1) {
            return $m;
        }
    }
    try {
        $m = ivy_learn(ivy_placed_history($conn));
    } catch (Throwable $e) {
        error_log('ivy: learn: ' . $e->getMessage());
        return ivy_learn([]);
    }
    $dir = dirname($file);
    if (is_dir($dir) && is_writable($dir)) {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($m, JSON_PRETTY_PRINT)) !== false) {
            @rename($tmp, $file);
        }
        @unlink($tmp);
    }
    return $m;
}

/** Placed students with their note dates (only dates: no note text is read). */
function ivy_placed_history(mysqli $conn): array
{
    $rows = [];
    $res = $conn->query("SELECT id, course, start_date, placement_date, placed_job_title FROM contacts
        WHERE placed_transitioned = 'Placed' AND start_date IS NOT NULL AND placement_date IS NOT NULL");
    while ($r = $res->fetch_assoc()) {
        $rows[(int) $r['id']] = [
            'course' => $r['course'], 'start_date' => (string) $r['start_date'],
            'placement_date' => (string) $r['placement_date'], 'job_title' => $r['placed_job_title'], 'note_dates' => [],
        ];
    }
    if ($rows) {
        $res = $conn->query('SELECT contact_id, date FROM notes WHERE date IS NOT NULL AND contact_id IN ('
            . implode(',', array_keys($rows)) . ')');
        while ($r = $res->fetch_assoc()) {
            $rows[(int) $r['contact_id']]['note_dates'][] = (string) $r['date'];
        }
    }
    return array_values($rows);
}

function ivy_table_exists(mysqli $conn, string $table): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $ok = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $ok;
}

/**
 * Students Ivy looks at, with everything ivy_assess() needs: not placed, not
 * opted out, and still active or past their deadline in the last 30 days.
 * $advisor = '' for everyone (bosses), else only theirs. $contactId limits to one student.
 */
function ivy_students(mysqli $conn, string $advisor = '', int $contactId = 0): array
{
    $where = "COALESCE(c.placed_transitioned, '') <> 'Placed' AND COALESCE(c.opted_out, 0) = 0
        AND (c.active = 1 OR (c.end_date IS NOT NULL AND c.end_date >= CURDATE() - INTERVAL 30 DAY))";
    $types = '';
    $params = [];
    if ($advisor !== '') {
        $where .= ' AND c.assigned_user = ?';
        $types .= 's';
        $params[] = $advisor;
    }
    if ($contactId > 0) {
        $where .= ' AND c.id = ?';
        $types .= 'i';
        $params[] = $contactId;
    }
    $stmt = $conn->prepare("SELECT c.* FROM contacts c WHERE $where ORDER BY c.id");
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($c = $res->fetch_assoc()) {
        $out[(int) $c['id']] = [
            'id' => (int) $c['id'],
            'name' => trim(($c['name'] ?? '') . ' ' . ($c['surname'] ?? '')),
            'advisor' => (string) ($c['assigned_user'] ?? ''),
            'course' => $c['course'] ?? null,
            'start_date' => $c['start_date'] ?? null,
            'end_date' => $c['end_date'] ?? null,
            'guaranteed' => !empty($c['guaranteed']),
            'no_contact' => !empty($c['NoContact']),
            'payment_missed' => !empty($c['Payment_Missed']),
            'failed_exam' => !empty($c['Faild_Exam']),
            'last_note' => null, 'note_count' => 0, 'has_cv' => false,
            'overdue_tasks' => 0, 'next_step' => null, 'steps_done' => 0, 'steps_total' => 0,
        ];
    }
    $stmt->close();
    if (!$out) {
        return [];
    }
    $ids = implode(',', array_keys($out));

    $res = $conn->query("SELECT contact_id, MAX(date) AS last_note, COUNT(*) AS n FROM notes WHERE contact_id IN ($ids) GROUP BY contact_id");
    while ($r = $res->fetch_assoc()) {
        $out[(int) $r['contact_id']]['last_note'] = $r['last_note'];
        $out[(int) $r['contact_id']]['note_count'] = (int) $r['n'];
    }

    require_once __DIR__ . '/cv_versions.php';
    $res = $conn->query("SELECT contact_id, file_name FROM files WHERE contact_id IN ($ids)");
    while ($r = $res->fetch_assoc()) {
        if (cv_looks_like_cv((string) $r['file_name'])) {
            $out[(int) $r['contact_id']]['has_cv'] = true;
        }
    }
    if (ivy_table_exists($conn, 'cv_versions')) {
        $res = $conn->query("SELECT DISTINCT contact_id FROM cv_versions WHERE contact_id IN ($ids)");
        while ($r = $res->fetch_row()) {
            $out[(int) $r[0]]['has_cv'] = true;
        }
    }

    if (ivy_table_exists($conn, 'tasks')) {
        $res = $conn->query("SELECT contact_id, COUNT(*) FROM tasks WHERE contact_id IN ($ids)
            AND status <> 'done' AND due_date IS NOT NULL AND due_date < CURDATE() GROUP BY contact_id");
        while ($r = $res->fetch_row()) {
            $out[(int) $r[0]]['overdue_tasks'] = (int) $r[1];
        }
    }

    // Workflow: the first step for their course that isn't complete.
    $done = [];
    $res = $conn->query("SELECT contact_id, step_name, status FROM workflow WHERE contact_id IN ($ids)");
    while ($r = $res->fetch_assoc()) {
        $st = strtolower(trim((string) $r['status']));
        $done[(int) $r['contact_id']][strtolower(trim((string) $r['step_name']))] = in_array($st, ['complete', 'completed', 'done', 'yes'], true);
    }
    require_once __DIR__ . '/workflow_steps.php';
    $stepsByCourse = [];
    foreach ($out as $id => &$s) {
        $key = (string) $s['course'];
        if (!array_key_exists($key, $stepsByCourse)) {
            try {
                $stepsByCourse[$key] = wf_step_names_for($conn, $s['course']);
            } catch (Throwable $e) {
                $stepsByCourse[$key] = [];
            }
        }
        $steps = $stepsByCourse[$key];
        $s['steps_total'] = count($steps);
        foreach ($steps as $name) {
            if (!empty($done[$id][strtolower(trim($name))])) {
                $s['steps_done']++;
            } elseif ($s['next_step'] === null) {
                $s['next_step'] = $name;
            }
        }
    }
    unset($s);
    return $out;
}

/**
 * Students needing attention, most pressing first. Each: the student row plus
 * flags, score and next. Students with no flags are left out.
 */
function ivy_attention(mysqli $conn, string $advisor = '', ?array $model = null, ?string $today = null): array
{
    $model ??= ivy_model($conn);
    $today ??= date('Y-m-d');
    $list = [];
    foreach (ivy_students($conn, $advisor) as $s) {
        $a = ivy_assess($s, $model, $today);
        if ($a['flags']) {
            $list[] = $s + $a;
        }
    }
    usort($list, static fn($x, $y) => [$y['score'], $x['name']] <=> [$x['score'], $y['name']]);
    return $list;
}

/** One student's Ivy check (for the student page), or null when Ivy doesn't look at them. */
function ivy_for_contact(mysqli $conn, int $contactId): ?array
{
    $rows = ivy_students($conn, '', $contactId);
    if (!$rows) {
        return null;
    }
    $s = reset($rows);
    $model = ivy_model($conn);
    $today = date('Y-m-d');
    $a = ivy_assess($s, $model, $today);
    return $s + $a + [
        'summary' => ivy_summary($s, $model, $today),
        'jobs'    => ivy_job_ideas($s, $model),
        'draft'   => ivy_draft_message($s, $a['flags']),
        'model'   => $model,
    ];
}

// ── Summary, job ideas and a draft message ─────────────────────

/** Roles past students on this course were placed in (learned). */
function ivy_job_ideas(array $s, array $model): array
{
    return $model['jobs'][ivy_course_key($s['course'] ?? '')] ?? [];
}

/** A short plain-English summary of where a student is, from their record. */
function ivy_summary(array $s, array $model, string $today): string
{
    $parts = [];
    $course = trim((string) ($s['course'] ?? ''));
    $sinceStart = ivy_valid_date($s['start_date'] ?? null) ? ivy_days($s['start_date'], $today) : null;
    if ($sinceStart !== null && $sinceStart >= 0) {
        $parts[] = ($course !== '' ? 'On ' . $course . ', ' : '') . 'day ' . $sinceStart . ' since the start.';
    } elseif ($course !== '') {
        $parts[] = 'On ' . $course . '.';
    }
    if (!empty($s['steps_total'])) {
        $parts[] = (int) $s['steps_done'] . ' of ' . (int) $s['steps_total'] . ' workflow steps done'
            . (!empty($s['next_step']) ? '; next is "' . $s['next_step'] . '".' : '.');
    }
    if (ivy_valid_date($s['last_note'] ?? null)) {
        $d = ivy_days($s['last_note'], $today);
        $parts[] = 'Last note ' . ($d <= 0 ? 'today' : ($d === 1 ? 'yesterday' : $d . ' days ago'))
            . ' (' . (int) $s['note_count'] . ' in all).';
    } else {
        $parts[] = 'No notes yet.';
    }
    if (ivy_valid_date($s['end_date'] ?? null)) {
        $d = ivy_days($today, $s['end_date']);
        $parts[] = $d < 0 ? 'Deadline passed ' . (-$d) . ' days ago.' : ($d === 0 ? 'Deadline today.' : 'Deadline in ' . $d . ' days.');
    }
    $pace = $model['pace'][ivy_course_key($course)] ?? null;
    if ($pace) {
        $parts[] = 'Your ' . $course . ' students are usually placed by day ' . $pace['median_days'] . ' (' . $pace['students'] . ' placed).';
    }
    return implode(' ', $parts);
}

/** A friendly check-in message to adapt, based on what Ivy found. Never sent by Ivy. */
function ivy_draft_message(array $s, array $flags): string
{
    $first = trim((string) strtok(trim((string) ($s['name'] ?? '')), ' ')) ?: 'there';
    $has = array_column($flags, null, 'key');
    $step = trim((string) ($s['next_step'] ?? ''));
    $lines = ['Hi ' . $first . ','];
    if (isset($has['deadline_soon'])) {
        $lines[] = "I wanted to check in as we're getting close to the end of your placement support. Let's make the most of the time left: could we book a call this week to go through your applications?";
    } elseif (isset($has['deadline_passed'])) {
        $lines[] = 'I wanted to check in now that your placement support period has ended, and talk through where things are and what happens next. When would suit you for a quick call?';
    } elseif (isset($has['quiet']) || isset($has['never_contacted']) || isset($has['no_contact'])) {
        $lines[] = "It's been a little while since we last spoke, so I wanted to check in. How are things going, and is there anything I can help with?";
    } else {
        $lines[] = 'Just checking in to see how things are going.';
    }
    if (isset($has['no_cv'])) {
        $lines[] = "Could you send me your latest CV? I'll look it over and match it to roles.";
    } elseif ($step !== '') {
        $lines[] = 'Our next step together is: ' . $step . '.';
    }
    $lines[] = 'Just reply to this message or give me a call.';
    $lines[] = 'Best wishes,';
    return implode("\n\n", $lines);
}

/** HTML for a flag chip. */
function ivy_chip(array $flag): string
{
    $level = in_array($flag['level'], ['high', 'medium', 'low'], true) ? $flag['level'] : 'low';
    return '<span class="ivy-chip ivy-chip--' . $level . '" title="' . htmlspecialchars($flag['text'], ENT_QUOTES, 'UTF-8') . '">'
        . htmlspecialchars($flag['label'], ENT_QUOTES, 'UTF-8') . '</span>';
}
