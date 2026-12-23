<?php
/**
 * Message templates: ready-made emails and messages with fill-ins, such as
 * "Hi {first name}, welcome to the {course} course. I'm {advisor}…".
 *
 * The boss writes them in Settings → Workflow & messages. On the student page,
 * Message picks one, fills in that student's details and offers Copy and Open
 * in email. Nothing is sent by the CRM itself.
 *
 * Fill-ins are written in braces, case and spacing don't matter:
 * {first name}, {surname}, {full name}, {course}, {package}, {company},
 * {profile id}, {email}, {phone}, {start date}, {deadline}, {advisor}, {my name},
 * {today}, and any custom field by its name, e.g. {Visa expiry}.
 * A fill-in with no value for the student is left blank and pointed out;
 * an unknown one is left as typed.
 *
 * Table created automatically (mt_ensure()); same SQL in
 * database/migrations/2027_01_02_workflow_templates_reminders.sql.
 */

require_once __DIR__ . '/custom_fields.php';

const MT_MAX_NAME = 80;
const MT_MAX_SUBJECT = 200;
const MT_MAX_BODY = 4000;
const MT_MAX_TEMPLATES = 100;

/** Fill-in => what it is (shown in Settings). */
const MT_FILLINS = [
    'first name' => 'Student\'s first name',
    'surname'    => 'Student\'s surname',
    'full name'  => 'First name and surname',
    'course'     => 'Their course',
    'package'    => 'Their package',
    'company'    => 'Their company',
    'profile id' => 'Their profile ID',
    'email'      => 'Their email',
    'phone'      => 'Their phone',
    'start date' => 'Start date, e.g. 4 January 2027',
    'deadline'   => 'Deadline date',
    'advisor'    => 'Their advisor',
    'my name'    => 'You (whoever copies the message)',
    'today'      => 'Today\'s date',
];

function mt_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $sql = "CREATE TABLE IF NOT EXISTS message_templates (
        id         INT           NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name       VARCHAR(80)   NOT NULL,
        subject    VARCHAR(200)  NOT NULL DEFAULT '',
        body       TEXT          NOT NULL,
        courses    VARCHAR(1000) NOT NULL DEFAULT '',
        sort_order INT           NOT NULL DEFAULT 0,
        active     TINYINT(1)    NOT NULL DEFAULT 1,
        created_by VARCHAR(50)   NOT NULL DEFAULT '',
        created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_by VARCHAR(50)   NOT NULL DEFAULT '',
        updated_at DATETIME      NULL DEFAULT NULL,
        KEY idx_message_templates_order (active, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if ($conn->query($sql) === false) {
        throw new RuntimeException('message templates: ' . $conn->error);
    }
    $done = true;
}

/** "First  Name" → "first name". */
function mt_key(string $s): string
{
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? ''));
}

/** A date as "4 January 2027" ('' when empty or invalid). */
function mt_date($value): string
{
    $v = substr(trim((string) ($value ?? '')), 0, 10);
    if ($v === '' || str_starts_with($v, '0000')) {
        return '';
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    return $d ? $d->format('j F Y') : '';
}

/**
 * The values for one student: fill-in key => value.
 *
 * @param array $cfFields cf_fields() (shown fields)
 * @param array $cfValues field id => ['value' => …] or plain value
 */
function mt_vars(array $contact, string $me, array $cfFields = [], array $cfValues = [], ?string $today = null): array
{
    $first = trim((string) ($contact['name'] ?? ''));
    $last = trim((string) ($contact['surname'] ?? ''));
    $course = trim((string) ($contact['course'] ?? ''));
    $vars = [
        'first name' => $first,
        'surname'    => $last,
        'full name'  => trim($first . ' ' . $last),
        'course'     => strcasecmp($course, 'None') === 0 ? '' : $course,
        'package'    => trim((string) ($contact['package'] ?? '')),
        'company'    => trim((string) ($contact['company'] ?? '')),
        'profile id' => trim((string) ($contact['profile_id'] ?? '')),
        'email'      => trim((string) ($contact['email'] ?? '')),
        'phone'      => trim((string) ($contact['phone'] ?? '')),
        'start date' => mt_date($contact['start_date'] ?? ''),
        'deadline'   => mt_date($contact['end_date'] ?? ''),
        'advisor'    => trim((string) ($contact['assigned_user'] ?? '')),
        'my name'    => $me,
        'today'      => mt_date($today ?? date('Y-m-d')),
    ];
    foreach ($cfFields as $f) {
        $key = mt_key((string) $f['label']);
        if ($key === '' || array_key_exists($key, $vars)) {
            continue; // a custom field never replaces a built-in fill-in
        }
        $raw = $cfValues[$f['id']] ?? '';
        $raw = is_array($raw) ? (string) ($raw['value'] ?? '') : (string) $raw;
        $vars[$key] = $f['type'] === 'date' ? mt_date($raw) : cf_display($f, $raw);
    }
    return $vars;
}

/**
 * Fill in a text.
 *
 * @return array{0: string, 1: string[], 2: string[]} text, fill-ins with no value, unknown fill-ins
 */
function mt_fill(string $text, array $vars): array
{
    $missing = [];
    $unknown = [];
    $out = preg_replace_callback('/\{([^{}\n]{1,60})\}/u', static function (array $m) use ($vars, &$missing, &$unknown): string {
        $key = mt_key($m[1]);
        if (!array_key_exists($key, $vars)) {
            $unknown[$m[0]] = true;
            return $m[0];
        }
        if ((string) $vars[$key] === '') {
            $missing[$key] = true;
        }
        return (string) $vars[$key];
    }, $text) ?? $text;
    return [$out, array_keys($missing), array_keys($unknown)];
}

/** Fill-ins in a text that aren't known (for a warning in Settings). */
function mt_unknown_fillins(string $text, array $cfFields): array
{
    $known = array_fill_keys(array_keys(MT_FILLINS), true);
    foreach ($cfFields as $f) {
        $known[mt_key((string) $f['label'])] = true;
    }
    preg_match_all('/\{([^{}\n]{1,60})\}/u', $text, $m);
    $out = [];
    foreach ($m[0] as $i => $whole) {
        if (!isset($known[mt_key($m[1][$i])])) {
            $out[$whole] = true;
        }
    }
    return array_keys($out);
}

function mt_row(array $r): array
{
    $courses = $r['courses'] === '' ? [] : json_decode((string) $r['courses'], true);
    return [
        'id' => (int) $r['id'], 'name' => (string) $r['name'], 'subject' => (string) $r['subject'], 'body' => (string) $r['body'],
        'courses' => is_array($courses) ? array_values(array_filter($courses, 'is_string')) : [],
        'sort_order' => (int) $r['sort_order'], 'active' => (bool) (int) $r['active'],
    ];
}

function mt_all(mysqli $conn, bool $includeHidden = false): array
{
    mt_ensure($conn);
    $res = $conn->query('SELECT id, name, subject, body, courses, sort_order, active FROM message_templates'
        . ($includeHidden ? '' : ' WHERE active = 1') . ' ORDER BY sort_order, id');
    return $res ? array_map('mt_row', $res->fetch_all(MYSQLI_ASSOC)) : [];
}

/** Shown templates for a student on this course. */
function mt_for_course(mysqli $conn, ?string $course): array
{
    return array_values(array_filter(mt_all($conn), static fn($t) => !$t['courses'] || in_array((string) $course, $t['courses'], true)));
}

function mt_get(mysqli $conn, int $id): ?array
{
    mt_ensure($conn);
    $stmt = $conn->prepare('SELECT id, name, subject, body, courses, sort_order, active FROM message_templates WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ? mt_row($r) : null;
}

/**
 * Check a template typed in Settings.
 *
 * @return array{0: ?array{name:string, subject:string, body:string, courses:string[]}, 1: string}
 */
function mt_clean(array $in, array $knownCourses): array
{
    $line = static fn($v): string => trim(preg_replace('/[\x00-\x1F\x7F]/u', '', preg_replace('/\s+/u', ' ', (string) $v) ?? '') ?? '');
    $name = $line($in['name'] ?? '');
    $subject = $line($in['subject'] ?? '');
    $body = str_replace(["\r\n", "\r"], "\n", (string) ($in['body'] ?? ''));
    $body = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body) ?? '');
    if ($name === '') {
        return [null, 'Give the template a name.'];
    }
    if (mb_strlen($name) > MT_MAX_NAME) {
        return [null, 'Keep the name to ' . MT_MAX_NAME . ' characters.'];
    }
    if (mb_strlen($subject) > MT_MAX_SUBJECT) {
        return [null, 'Keep the subject to ' . MT_MAX_SUBJECT . ' characters.'];
    }
    if ($body === '') {
        return [null, 'Write the message.'];
    }
    if (mb_strlen($body) > MT_MAX_BODY) {
        return [null, 'Keep the message to ' . MT_MAX_BODY . ' characters.'];
    }
    $courses = array_values(array_unique(array_filter((array) ($in['courses'] ?? []), static fn($c) => is_string($c) && in_array($c, $knownCourses, true))));
    return [['name' => $name, 'subject' => $subject, 'body' => $body, 'courses' => $courses], ''];
}

/** Add (id 0) or change a template. Returns its id. */
function mt_save(mysqli $conn, int $id, array $def, string $username): int
{
    mt_ensure($conn);
    $courses = $def['courses'] ? json_encode($def['courses'], JSON_UNESCAPED_UNICODE) : '';
    if ($id > 0) {
        $stmt = $conn->prepare('UPDATE message_templates SET name = ?, subject = ?, body = ?, courses = ?, updated_by = ?, updated_at = NOW() WHERE id = ?');
        $stmt->bind_param('sssssi', $def['name'], $def['subject'], $def['body'], $courses, $username, $id);
        $stmt->execute();
        $stmt->close();
        return $id;
    }
    [$count, $max] = array_map('intval', $conn->query('SELECT COUNT(*), COALESCE(MAX(sort_order), 0) FROM message_templates')->fetch_row());
    if ($count >= MT_MAX_TEMPLATES) {
        throw new LengthException('There can be at most ' . MT_MAX_TEMPLATES . ' templates.');
    }
    $order = $max + 10;
    $stmt = $conn->prepare('INSERT INTO message_templates (name, subject, body, courses, sort_order, created_by) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('ssssis', $def['name'], $def['subject'], $def['body'], $courses, $order, $username);
    $stmt->execute();
    $newId = (int) $stmt->insert_id;
    $stmt->close();
    return $newId;
}

function mt_set_active(mysqli $conn, int $id, bool $active): void
{
    $flag = $active ? 1 : 0;
    $stmt = $conn->prepare('UPDATE message_templates SET active = ? WHERE id = ?');
    $stmt->bind_param('ii', $flag, $id);
    $stmt->execute();
    $stmt->close();
}

function mt_move(mysqli $conn, int $id, int $direction): void
{
    $ids = array_column(mt_all($conn, true), 'id');
    $pos = array_search($id, $ids, true);
    $swap = $pos === false ? -1 : $pos + ($direction < 0 ? -1 : 1);
    if ($pos === false || $swap < 0 || $swap >= count($ids)) {
        return;
    }
    [$ids[$pos], $ids[$swap]] = [$ids[$swap], $ids[$pos]];
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('UPDATE message_templates SET sort_order = ? WHERE id = ?');
        foreach ($ids as $i => $tid) {
            $order = ($i + 1) * 10;
            $stmt->bind_param('ii', $order, $tid);
            $stmt->execute();
        }
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * Every shown template for this course, filled in for the student
 * (for the Message popup on the student page).
 */
function mt_filled_for_contact(mysqli $conn, array $contact, string $me, array $cfFields, array $cfValues): array
{
    $vars = mt_vars($contact, $me, $cfFields, $cfValues);
    $labels = array_combine(array_keys($vars), array_keys($vars));
    $out = [];
    foreach (mt_for_course($conn, (string) ($contact['course'] ?? '')) as $t) {
        [$subject, $m1, $u1] = mt_fill($t['subject'], $vars);
        [$body, $m2, $u2] = mt_fill($t['body'], $vars);
        $out[] = [
            'id' => $t['id'], 'name' => $t['name'], 'subject' => $subject, 'body' => $body,
            'missing' => array_values(array_map(static fn($k) => $labels[$k] ?? $k, array_unique(array_merge($m1, $m2)))),
            'unknown' => array_values(array_unique(array_merge($u1, $u2))),
        ];
    }
    return $out;
}
