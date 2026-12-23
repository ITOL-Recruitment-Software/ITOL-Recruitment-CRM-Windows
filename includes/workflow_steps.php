<?php
/**
 * Workflow steps: the progress steps on the student page (Welcome Email, Intro
 * Call, CV Done…), managed by the boss in Settings → Workflow & messages.
 *
 * - Until the boss changes them, every student has exactly the CRM's usual 10
 *   steps (CRM_DEFAULT_WORKFLOW_STEPS), read from code. The first change copies
 *   them into workflow_step_templates and then applies it.
 * - A step can be for some courses only; students on other courses don't see it.
 * - Progress is stored per student and step name in the existing workflow
 *   table, which is never changed here. So steps can be added, reordered and
 *   hidden, and students keep their progress: a hidden step's progress comes
 *   back if it is shown again. Steps can't be renamed (the progress is stored
 *   by name); hide the old one and add the new one.
 * - Reports' pipeline and the dashboard keep counting the usual 10 steps.
 *
 * Table created automatically (wf_ensure()); same SQL in
 * database/migrations/2027_01_02_workflow_templates_reminders.sql.
 */

require_once __DIR__ . '/crm_lists.php';

const CRM_DEFAULT_WORKFLOW_STEPS = [
    'Welcome Email', 'R&R Received', 'Intro Call', 'CV Done',
    '2nd Call', 'CV Tailoring Call', '3rd Call', 'LinkedIn',
    'Job Links', 'Mock Interview',
];
const WF_MAX_NAME = 60;
const WF_MAX_STEPS = 40;

function wf_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $sql = "CREATE TABLE IF NOT EXISTS workflow_step_templates (
        id         INT           NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name       VARCHAR(60)   NOT NULL,
        courses    VARCHAR(1000) NOT NULL DEFAULT '',
        sort_order INT           NOT NULL DEFAULT 0,
        active     TINYINT(1)    NOT NULL DEFAULT 1,
        created_by VARCHAR(50)   NOT NULL DEFAULT '',
        created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_workflow_step_templates_name (name),
        KEY idx_workflow_step_templates_order (active, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if ($conn->query($sql) === false) {
        throw new RuntimeException('workflow steps: ' . $conn->error);
    }
    $done = true;
}

/** Course list stored as JSON (empty = every course). */
function wf_decode_courses(string $raw): array
{
    $list = $raw === '' ? [] : json_decode($raw, true);
    return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
}

function wf_row(array $r): array
{
    return [
        'id' => (int) $r['id'], 'name' => (string) $r['name'], 'courses' => wf_decode_courses((string) $r['courses']),
        'sort_order' => (int) $r['sort_order'], 'active' => (bool) (int) $r['active'],
    ];
}

/** The usual 10 steps, shaped like stored ones (id 0). */
function wf_defaults(): array
{
    $out = [];
    foreach (CRM_DEFAULT_WORKFLOW_STEPS as $i => $name) {
        $out[] = ['id' => 0, 'name' => $name, 'courses' => [], 'sort_order' => ($i + 1) * 10, 'active' => true];
    }
    return $out;
}

/** All steps in order (the defaults while nothing is stored). */
function wf_steps(mysqli $conn, bool $includeHidden = false): array
{
    wf_ensure($conn);
    $res = $conn->query('SELECT id, name, courses, sort_order, active FROM workflow_step_templates ORDER BY sort_order, id');
    $rows = $res ? array_map('wf_row', $res->fetch_all(MYSQLI_ASSOC)) : [];
    if (!$rows) {
        $rows = wf_defaults();
    }
    return $includeHidden ? $rows : array_values(array_filter($rows, static fn($s) => $s['active']));
}

/** Does a step apply to this course? */
function wf_applies_to(array $step, ?string $course): bool
{
    return !$step['courses'] || in_array((string) $course, $step['courses'], true);
}

/**
 * Step names a student on this course sees, in order. Never throws: on any
 * problem it is the usual 10 steps, as before.
 *
 * @return string[]
 */
function wf_step_names_for(?mysqli $conn, ?string $course): array
{
    if ($conn === null) {
        return CRM_DEFAULT_WORKFLOW_STEPS;
    }
    try {
        $names = [];
        foreach (wf_steps($conn) as $s) {
            if (wf_applies_to($s, $course)) {
                $names[] = $s['name'];
            }
        }
        return $names;
    } catch (Throwable $e) {
        error_log('workflow steps: ' . $e->getMessage());
        return CRM_DEFAULT_WORKFLOW_STEPS;
    }
}

/** Is this a shown step for this course (so progress on it may be recorded)? */
function wf_is_step_for(mysqli $conn, string $name, ?string $course): bool
{
    return in_array($name, wf_step_names_for($conn, $course), true);
}

function wf_exec(mysqli $conn, string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('workflow steps: ' . $conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        $e = $stmt->error;
        $stmt->close();
        throw new RuntimeException('workflow steps: ' . $e);
    }
    return $stmt;
}

/** Copy the usual steps into the table the first time the boss changes them. */
function wf_seed(mysqli $conn, string $username): void
{
    wf_ensure($conn);
    if ((int) $conn->query('SELECT COUNT(*) FROM workflow_step_templates')->fetch_row()[0] > 0) {
        return;
    }
    foreach (wf_defaults() as $s) {
        wf_exec($conn, 'INSERT IGNORE INTO workflow_step_templates (name, sort_order, created_by) VALUES (?, ?, ?)', 'sis', [$s['name'], $s['sort_order'], $username])->close();
    }
}

/**
 * Check a step typed in Settings.
 *
 * @param string[] $knownCourses courses that may be ticked
 * @return array{0: ?array{name:string, courses:string[]}, 1: string}
 */
function wf_clean(array $in, array $knownCourses): array
{
    $name = trim(preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')) ?? '');
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    if ($name === '') {
        return [null, 'Type a name for the step.'];
    }
    if (mb_strlen($name) > WF_MAX_NAME) {
        return [null, 'Keep the step name to ' . WF_MAX_NAME . ' characters.'];
    }
    $courses = array_values(array_unique(array_filter((array) ($in['courses'] ?? []), static fn($c) => is_string($c) && in_array($c, $knownCourses, true))));
    return [['name' => $name, 'courses' => $courses], ''];
}

function wf_find(mysqli $conn, string $name): ?array
{
    $stmt = wf_exec($conn, 'SELECT id, name, courses, sort_order, active FROM workflow_step_templates WHERE name = ?', 's', [$name]);
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ? wf_row($r) : null;
}

function wf_get(mysqli $conn, int $id): ?array
{
    wf_ensure($conn);
    $stmt = wf_exec($conn, 'SELECT id, name, courses, sort_order, active FROM workflow_step_templates WHERE id = ?', 'i', [$id]);
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ? wf_row($r) : null;
}

/** Add a step at the end; a hidden step with the same name is shown again instead. */
function wf_add(mysqli $conn, string $name, array $courses, string $username): int
{
    wf_seed($conn, $username);
    $json = $courses ? json_encode(array_values($courses), JSON_UNESCAPED_UNICODE) : '';
    $existing = wf_find($conn, $name);
    if ($existing) {
        if ($existing['active']) {
            throw new DomainException('"' . $existing['name'] . '" is already a step.');
        }
        wf_exec($conn, 'UPDATE workflow_step_templates SET active = 1, courses = ? WHERE id = ?', 'si', [$json, $existing['id']])->close();
        return $existing['id'];
    }
    [$count, $max] = array_map('intval', $conn->query('SELECT COUNT(*), COALESCE(MAX(sort_order), 0) FROM workflow_step_templates')->fetch_row());
    if ($count >= WF_MAX_STEPS) {
        throw new LengthException('There can be at most ' . WF_MAX_STEPS . ' steps.');
    }
    $order = $max + 10;
    $stmt = wf_exec($conn, 'INSERT INTO workflow_step_templates (name, courses, sort_order, created_by) VALUES (?, ?, ?, ?)', 'ssis', [$name, $json, $order, $username]);
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

/** Change which courses a step is for (names can't change). */
function wf_set_courses(mysqli $conn, int $id, array $courses): void
{
    $json = $courses ? json_encode(array_values($courses), JSON_UNESCAPED_UNICODE) : '';
    wf_exec($conn, 'UPDATE workflow_step_templates SET courses = ? WHERE id = ?', 'si', [$json, $id])->close();
}

function wf_set_active(mysqli $conn, int $id, bool $active): void
{
    $flag = $active ? 1 : 0;
    wf_exec($conn, 'UPDATE workflow_step_templates SET active = ? WHERE id = ?', 'ii', [$flag, $id])->close();
}

/** Move a step one place up (-1) or down (+1). */
function wf_move(mysqli $conn, int $id, int $direction): void
{
    $ids = array_column(wf_steps($conn, true), 'id');
    $pos = array_search($id, $ids, true);
    $swap = $pos === false ? -1 : $pos + ($direction < 0 ? -1 : 1);
    if ($pos === false || $swap < 0 || $swap >= count($ids)) {
        return;
    }
    [$ids[$pos], $ids[$swap]] = [$ids[$swap], $ids[$pos]];
    $conn->begin_transaction();
    try {
        foreach ($ids as $i => $sid) {
            $order = ($i + 1) * 10;
            wf_exec($conn, 'UPDATE workflow_step_templates SET sort_order = ? WHERE id = ?', 'ii', [$order, $sid])->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** How many students have each step done. */
function wf_done_counts(mysqli $conn): array
{
    $res = $conn->query("SELECT step_name, COUNT(*) FROM workflow WHERE status = 'complete' GROUP BY step_name");
    $out = [];
    foreach ($res ? $res->fetch_all(MYSQLI_NUM) : [] as [$name, $n]) {
        $out[(string) $name] = (int) $n;
    }
    return $out;
}
