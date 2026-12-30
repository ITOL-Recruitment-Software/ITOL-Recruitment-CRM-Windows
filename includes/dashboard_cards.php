<?php
/**
 * Dashboard layout per role and custom dashboard cards.
 *
 * Settings → Dashboard (boss only):
 * - Layout: for each role (Boss, Manager, Staff, Developer), which blocks of the
 *   Dashboard tab show and in what order. A role with nothing stored sees the
 *   standard dashboard, exactly as before.
 * - Custom cards: a count of students by a custom field, such as
 *   "Visa expiry this month" or "Visa status is Pending", with the first few
 *   names. Each card can be for some roles only. Like the rest of the
 *   dashboard, bosses count every student and everyone else their own.
 *
 * Tables created automatically (dash_ensure()); same SQL in
 * database/migrations/2027_01_03_dashboard_cards.sql.
 */

require_once __DIR__ . '/custom_fields.php';
require_once __DIR__ . '/crm_lists.php';

/** Blocks of the Dashboard tab, in the standard order. 'half' blocks sit side by side when next to each other. */
const DASH_SECTIONS = [
    'numbers' => ['label' => 'Key numbers', 'hint' => 'Active students, placed, deadlines in 14 days, open tasks', 'half' => false],
    'ivy'     => ['label' => 'Ivy: needs attention', 'hint' => 'Students who need a look, why, and a next step (only when Ivy is on in System)', 'half' => false],
    'tasks'   => ['label' => 'My tasks', 'hint' => 'Their next six open tasks', 'half' => true],
    'week'    => ['label' => 'Coming up this week', 'hint' => 'Deadlines, tasks and bank holidays, with the Needs attention links', 'half' => true],
    'cards'   => ['label' => 'Custom cards', 'hint' => 'The custom cards for this role (below)', 'half' => false],
    'details' => ['label' => 'Students by detail', 'hint' => 'Custom fields set to show on the dashboard', 'half' => false],
    'jobs'    => ['label' => 'UK job boards', 'hint' => 'The strip of job sites', 'half' => false],
    'news'    => ['label' => 'Job market headlines', 'hint' => 'Top three stories from News', 'half' => false],
];
const DASH_ROLES = ['boss' => 'Boss', 'manager' => 'Manager', 'staff' => 'Staff', 'developer' => 'Developer'];
const DASH_DATE_RULES = [
    'overdue'    => 'Date has passed',
    'today'      => 'Today',
    'next7'      => 'In the next 7 days',
    'next30'     => 'In the next 30 days',
    'next90'     => 'In the next 90 days',
    'this_month' => 'This month',
    'next_month' => 'Next month',
];
const DASH_ANY_RULES = ['filled' => 'Filled in', 'empty' => 'Not filled in'];
const DASH_MAX_CARDS = 30;
const DASH_LIST_SIZE = 5;

function dash_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $sql = [
        "CREATE TABLE IF NOT EXISTS dashboard_layouts (
            role       VARCHAR(30)   NOT NULL PRIMARY KEY,
            sections   VARCHAR(1000) NOT NULL DEFAULT '',
            updated_by VARCHAR(50)   NOT NULL DEFAULT '',
            updated_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS dashboard_cards (
            id            INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title         VARCHAR(60)  NOT NULL,
            field_id      INT          NOT NULL,
            rule          VARCHAR(20)  NOT NULL,
            value         VARCHAR(200) NOT NULL DEFAULT '',
            include_inactive TINYINT(1) NOT NULL DEFAULT 0,
            colour        VARCHAR(20)  NOT NULL DEFAULT 'teal',
            roles         VARCHAR(300) NOT NULL DEFAULT '',
            sort_order    INT          NOT NULL DEFAULT 0,
            active        TINYINT(1)   NOT NULL DEFAULT 1,
            created_by    VARCHAR(50)  NOT NULL DEFAULT '',
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_by    VARCHAR(50)  NOT NULL DEFAULT '',
            updated_at    DATETIME     NULL DEFAULT NULL,
            KEY idx_dashboard_cards_order (active, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($sql as $q) {
        if ($conn->query($q) === false) {
            throw new RuntimeException('dashboard cards: ' . $conn->error);
        }
    }
    $done = true;
}

function dash_exec(mysqli $conn, string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('dashboard cards: ' . $conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        $e = $stmt->error;
        $stmt->close();
        throw new RuntimeException('dashboard cards: ' . $e);
    }
    return $stmt;
}

/** A role name as stored on users ("Boss " → "boss"). */
function dash_role(?string $role): string
{
    return strtolower(trim((string) $role));
}

// ── Layout ─────────────────────────────────────────────────────

/** The standard layout: every block, in the usual order. */
function dash_default_layout(): array
{
    return array_map(static fn($k) => ['key' => $k, 'show' => true], array_keys(DASH_SECTIONS));
}

/**
 * Tidy a stored layout: unknown blocks dropped, repeats dropped, blocks added
 * since it was saved put back in their standard place, shown.
 */
function dash_normalise_layout($items): array
{
    $out = [];
    $seen = [];
    foreach (is_array($items) ? $items : [] as $it) {
        $k = is_array($it) ? (string) ($it['key'] ?? '') : '';
        if (isset(DASH_SECTIONS[$k]) && !isset($seen[$k])) {
            $seen[$k] = true;
            $out[] = ['key' => $k, 'show' => !empty($it['show'])];
        }
    }
    $keys = array_keys(DASH_SECTIONS);
    foreach ($keys as $i => $k) {
        if (isset($seen[$k])) {
            continue;
        }
        // Insert after the block that comes before it in the standard order.
        $pos = 0;
        for ($j = $i - 1; $j >= 0; $j--) {
            $at = array_search($keys[$j], array_column($out, 'key'), true);
            if ($at !== false) {
                $pos = $at + 1;
                break;
            }
        }
        array_splice($out, $pos, 0, [['key' => $k, 'show' => true]]);
    }
    return $out;
}

/** Is a layout stored for this role? */
function dash_layout_stored(mysqli $conn, string $role): bool
{
    dash_ensure($conn);
    $role = dash_role($role);
    $stmt = dash_exec($conn, 'SELECT COUNT(*) FROM dashboard_layouts WHERE role = ?', 's', [$role]);
    $n = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $n > 0;
}

/** The layout for a role (the standard one when none is stored). */
function dash_layout(mysqli $conn, string $role): array
{
    dash_ensure($conn);
    $role = dash_role($role);
    $stmt = dash_exec($conn, 'SELECT sections FROM dashboard_layouts WHERE role = ?', 's', [$role]);
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    return $row ? dash_normalise_layout(json_decode((string) $row[0], true)) : dash_default_layout();
}

/** Block keys to show for a role, in order. Never throws: the standard dashboard on any problem. */
function dash_sections_for(?mysqli $conn, ?string $role): array
{
    $all = array_keys(DASH_SECTIONS);
    if ($conn === null) {
        return $all;
    }
    try {
        return array_values(array_column(array_filter(dash_layout($conn, (string) $role), static fn($s) => $s['show']), 'key'));
    } catch (Throwable $e) {
        error_log('dashboard layout: ' . $e->getMessage());
        return $all;
    }
}

function dash_layout_save(mysqli $conn, string $role, array $layout, string $username): void
{
    dash_ensure($conn);
    $role = dash_role($role);
    $json = json_encode(dash_normalise_layout($layout));
    dash_exec($conn, 'INSERT INTO dashboard_layouts (role, sections, updated_by) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE sections = VALUES(sections), updated_by = VALUES(updated_by), updated_at = NOW()', 'sss', [$role, $json, $username])->close();
}

/** Back to the standard dashboard for a role. */
function dash_layout_reset(mysqli $conn, string $role): void
{
    dash_ensure($conn);
    $role = dash_role($role);
    dash_exec($conn, 'DELETE FROM dashboard_layouts WHERE role = ?', 's', [$role])->close();
}

/** Show/hide one block, or move it up (-1) / down (+1). */
function dash_layout_change(array $layout, string $key, string $op): array
{
    $layout = dash_normalise_layout($layout);
    $pos = array_search($key, array_column($layout, 'key'), true);
    if ($pos === false) {
        return $layout;
    }
    if ($op === 'toggle') {
        $layout[$pos]['show'] = !$layout[$pos]['show'];
    } elseif ($op === 'up' || $op === 'down') {
        $swap = $pos + ($op === 'up' ? -1 : 1);
        if ($swap >= 0 && $swap < count($layout)) {
            [$layout[$pos], $layout[$swap]] = [$layout[$swap], $layout[$pos]];
        }
    }
    return $layout;
}

/**
 * Group blocks for the page: two 'half' blocks next to each other share a row.
 *
 * @param string[] $keys
 * @return array<int, string[]>
 */
function dash_rows(array $keys): array
{
    $rows = [];
    $n = count($keys);
    for ($i = 0; $i < $n; $i++) {
        $k = $keys[$i];
        $next = $keys[$i + 1] ?? null;
        if (!empty(DASH_SECTIONS[$k]['half']) && $next !== null && !empty(DASH_SECTIONS[$next]['half'])) {
            $rows[] = [$k, $next];
            $i++;
        } else {
            $rows[] = [$k];
        }
    }
    return $rows;
}

/** Blocks that sit in the right-hand rail of the Dashboard tab; the rest go in the main column. */
const DASH_RAIL = ['week', 'jobs', 'news'];

/**
 * Split blocks for the page: Key numbers across the top, then a main column
 * and a right-hand rail. Each keeps the order set for the role.
 *
 * @param string[] $keys
 * @return array{top: string[], main: string[], rail: string[]}
 */
function dash_columns(array $keys): array
{
    $out = ['top' => [], 'main' => [], 'rail' => []];
    foreach ($keys as $k) {
        if ($k === 'numbers') {
            $out['top'][] = $k;
        } elseif (in_array($k, DASH_RAIL, true)) {
            $out['rail'][] = $k;
        } else {
            $out['main'][] = $k;
        }
    }
    return $out;
}

// ── Custom cards ───────────────────────────────────────────────

/** Rules offered for a field type: rule => label. */
function dash_rules_for(string $type): array
{
    $rules = [];
    if ($type === 'date') {
        $rules = DASH_DATE_RULES;
    } elseif (in_array($type, CF_CHOICE_TYPES, true)) {
        $rules = ['is' => 'Is…'];
    }
    return $rules + DASH_ANY_RULES;
}

/** Date range for a date rule: [from, to] as Y-m-d (null = open). */
function dash_date_range(string $rule, string $today): ?array
{
    $t = new DateTimeImmutable($today);
    switch ($rule) {
        case 'overdue':
            return [null, $t->modify('-1 day')->format('Y-m-d')];
        case 'today':
            return [$today, $today];
        case 'next7':
        case 'next30':
        case 'next90':
            return [$today, $t->modify('+' . (int) substr($rule, 4) . ' days')->format('Y-m-d')];
        case 'this_month':
            return [$t->format('Y-m-01'), $t->format('Y-m-t')];
        case 'next_month':
            $m = $t->modify('first day of next month');
            return [$m->format('Y-m-01'), $m->format('Y-m-t')];
    }
    return null;
}

function dash_card_row(array $r): array
{
    $roles = $r['roles'] === '' ? [] : json_decode((string) $r['roles'], true);
    return [
        'id' => (int) $r['id'], 'title' => (string) $r['title'], 'field_id' => (int) $r['field_id'], 'rule' => (string) $r['rule'],
        'value' => (string) $r['value'], 'include_inactive' => (bool) (int) $r['include_inactive'], 'colour' => (string) $r['colour'],
        'roles' => is_array($roles) ? array_values(array_filter($roles, static fn($x) => is_string($x) && isset(DASH_ROLES[$x]))) : [],
        'sort_order' => (int) $r['sort_order'], 'active' => (bool) (int) $r['active'],
    ];
}

function dash_cards(mysqli $conn, bool $includeHidden = false): array
{
    dash_ensure($conn);
    $res = $conn->query('SELECT * FROM dashboard_cards' . ($includeHidden ? '' : ' WHERE active = 1') . ' ORDER BY sort_order, id');
    return $res ? array_map('dash_card_row', $res->fetch_all(MYSQLI_ASSOC)) : [];
}

function dash_card_get(mysqli $conn, int $id): ?array
{
    dash_ensure($conn);
    $stmt = dash_exec($conn, 'SELECT * FROM dashboard_cards WHERE id = ?', 'i', [$id]);
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ? dash_card_row($r) : null;
}

/** Shown cards for a role whose field still exists and is shown. */
function dash_cards_for_role(mysqli $conn, string $role, array $fields): array
{
    $role = dash_role($role);
    return array_values(array_filter(dash_cards($conn), static fn($c) => isset($fields[$c['field_id']]) && (!$c['roles'] || in_array($role, $c['roles'], true))));
}

/**
 * Check a card from the Settings form.
 *
 * @param array $fields cf_fields() (shown fields)
 * @return array{0: ?array, 1: string}
 */
function dash_card_clean(array $in, array $fields): array
{
    $title = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', preg_replace('/\s+/u', ' ', (string) ($in['title'] ?? '')) ?? '') ?? '');
    $field = $fields[(int) ($in['field_id'] ?? 0)] ?? null;
    $rule = (string) ($in['rule'] ?? '');
    $value = '';
    if ($title === '') {
        return [null, 'Give the card a title, such as "Visa expiring this month".'];
    }
    if (mb_strlen($title) > 60) {
        return [null, 'Keep the title to 60 characters.'];
    }
    if ($field === null) {
        return [null, 'Choose the custom field the card counts.'];
    }
    if (!isset(dash_rules_for($field['type'])[$rule])) {
        return [null, 'Choose what to count.'];
    }
    if ($rule === 'is') {
        $choices = $field['type'] === 'yesno' ? ['1', '0'] : $field['options'];
        $value = cf_filter_value($field, (string) ($in['value'] ?? ''));
        if (!in_array($value, $choices, true)) {
            return [null, 'Choose which answer to count.'];
        }
    }
    $colour = (string) ($in['colour'] ?? 'teal');
    $roles = array_values(array_unique(array_filter((array) ($in['roles'] ?? []), static fn($r) => is_string($r) && isset(DASH_ROLES[$r]))));
    return [[
        'title' => $title, 'field_id' => $field['id'], 'rule' => $rule, 'value' => $value,
        'include_inactive' => !empty($in['include_inactive']),
        'colour' => isset(CRM_LIST_COLOURS[$colour]) ? $colour : 'teal', 'roles' => $roles,
    ], ''];
}

/** Add (id 0) or change a card. Returns its id. */
function dash_card_save(mysqli $conn, int $id, array $def, string $username): int
{
    dash_ensure($conn);
    $roles = $def['roles'] ? json_encode($def['roles']) : '';
    $inactive = $def['include_inactive'] ? 1 : 0;
    if ($id > 0) {
        dash_exec($conn, 'UPDATE dashboard_cards SET title = ?, field_id = ?, rule = ?, value = ?, include_inactive = ?, colour = ?, roles = ?, updated_by = ?, updated_at = NOW() WHERE id = ?',
            'sississsi', [$def['title'], $def['field_id'], $def['rule'], $def['value'], $inactive, $def['colour'], $roles, $username, $id])->close();
        return $id;
    }
    [$count, $max] = array_map('intval', $conn->query('SELECT COUNT(*), COALESCE(MAX(sort_order), 0) FROM dashboard_cards')->fetch_row());
    if ($count >= DASH_MAX_CARDS) {
        throw new LengthException('There can be at most ' . DASH_MAX_CARDS . ' cards.');
    }
    $order = $max + 10;
    $stmt = dash_exec($conn, 'INSERT INTO dashboard_cards (title, field_id, rule, value, include_inactive, colour, roles, sort_order, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        'sississis', [$def['title'], $def['field_id'], $def['rule'], $def['value'], $inactive, $def['colour'], $roles, $order, $username]);
    $newId = (int) $stmt->insert_id;
    $stmt->close();
    return $newId;
}

function dash_card_set_active(mysqli $conn, int $id, bool $active): void
{
    $flag = $active ? 1 : 0;
    dash_exec($conn, 'UPDATE dashboard_cards SET active = ? WHERE id = ?', 'ii', [$flag, $id])->close();
}

function dash_card_move(mysqli $conn, int $id, int $direction): void
{
    $ids = array_column(dash_cards($conn, true), 'id');
    $pos = array_search($id, $ids, true);
    $swap = $pos === false ? -1 : $pos + ($direction < 0 ? -1 : 1);
    if ($pos === false || $swap < 0 || $swap >= count($ids)) {
        return;
    }
    [$ids[$pos], $ids[$swap]] = [$ids[$swap], $ids[$pos]];
    $conn->begin_transaction();
    try {
        foreach ($ids as $i => $cid) {
            $order = ($i + 1) * 10;
            dash_exec($conn, 'UPDATE dashboard_cards SET sort_order = ? WHERE id = ?', 'ii', [$order, $cid])->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** "Visa expiry · in the next 30 days" */
function dash_card_summary(array $card, array $field): string
{
    $rules = dash_rules_for($field['type']);
    if ($card['rule'] === 'is') {
        $what = 'is ' . cf_display($field, $field['type'] === 'multi' ? (string) json_encode([$card['value']], JSON_UNESCAPED_UNICODE) : $card['value']);
    } else {
        $what = mb_strtolower($rules[$card['rule']] ?? $card['rule']);
    }
    return $field['label'] . ' · ' . $what;
}

/**
 * The students a card counts.
 *
 * @param ?string $advisor only this advisor's students (null = everyone's)
 * @return array{count: int, rows: array<int, array{id:int, name:string, value:string}>, link: ?string}
 */
function dash_card_data(mysqli $conn, array $card, array $field, ?string $advisor, string $today): array
{
    $where = [];
    $types = '';
    $params = [];
    $join = 'LEFT JOIN custom_field_values v ON v.contact_id = c.id AND v.field_id = ?';
    $joinTypes = 'i';
    $joinParams = [$field['id']];
    $order = 'c.name, c.surname, c.id';
    $link = null;

    if (!$card['include_inactive']) {
        $where[] = 'c.active = 1';
    }
    if ($advisor !== null) {
        $where[] = 'c.assigned_user = ?';
        $types .= 's';
        $params[] = $advisor;
    }
    if ($card['rule'] === 'empty') {
        $where[] = "(v.value IS NULL OR v.value = '')";
        if ($field['courses']) {
            // Only students on a course the field is for.
            $where[] = 'c.course IN (' . implode(',', array_fill(0, count($field['courses']), '?')) . ')';
            $types .= str_repeat('s', count($field['courses']));
            array_push($params, ...$field['courses']);
        }
    } elseif ($card['rule'] === 'filled') {
        $where[] = "v.value <> ''";
    } elseif ($card['rule'] === 'is') {
        [$cond, $t, $p] = cf_filter_sql($field, $card['value'], 'c.id');
        if ($cond === '') {
            return ['count' => 0, 'rows' => [], 'link' => null];
        }
        $where[] = $cond;
        $types .= $t;
        array_push($params, ...$p);
        $link = 'contacts.php?' . http_build_query(['cf_field' => $field['id'], 'cf_value' => $card['value']]);
    } else {
        $range = dash_date_range($card['rule'], $today);
        if ($range === null || $field['type'] !== 'date') {
            return ['count' => 0, 'rows' => [], 'link' => null];
        }
        $where[] = "v.value <> ''";
        if ($range[0] !== null) {
            $where[] = 'v.value >= ?';
            $types .= 's';
            $params[] = $range[0];
        }
        $where[] = 'v.value <= ?';
        $types .= 's';
        $params[] = $range[1];
        $order = $card['rule'] === 'overdue' ? 'v.value DESC, c.id' : 'v.value, c.id';
    }
    $from = ' FROM contacts c ' . $join . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
    $allTypes = $joinTypes . $types;
    $allParams = array_merge($joinParams, $params);

    $stmt = dash_exec($conn, 'SELECT COUNT(*)' . $from, $allTypes, $allParams);
    $count = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    $rows = [];
    if ($count > 0) {
        $stmt = dash_exec($conn, 'SELECT c.id, c.name, c.surname, COALESCE(v.value, \'\') AS value' . $from . ' ORDER BY ' . $order . ' LIMIT ' . DASH_LIST_SIZE, $allTypes, $allParams);
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $name = trim((string) ($r['name'] ?? '') . ' ' . (string) ($r['surname'] ?? ''));
            $rows[] = ['id' => (int) $r['id'], 'name' => $name !== '' ? $name : 'Student #' . (int) $r['id'], 'value' => dash_card_value($field, (string) $r['value'], $today)];
        }
        $stmt->close();
    }
    return ['count' => $count, 'rows' => $rows, 'link' => $link];
}

/** What to show next to a name: a date as "4 Jan" (or "Today"), other values as shown on the student page. */
function dash_card_value(array $field, string $value, string $today): string
{
    if ($value === '') {
        return '';
    }
    if ($field['type'] === 'date') {
        if ($value === $today) {
            return 'Today';
        }
        $ts = strtotime($value);
        return $ts ? date(substr($value, 0, 4) === substr($today, 0, 4) ? 'j M' : 'j M Y', $ts) : $value;
    }
    return mb_strimwidth(cf_display($field, $value), 0, 30, '…');
}

/**
 * Everything the dashboard needs for a user's custom cards. Never throws.
 *
 * @return array<int, array{card: array, field: array, summary: string, data: array}>
 */
function dash_cards_for_user(mysqli $conn, string $role, bool $isBoss, string $username, string $today): array
{
    try {
        $fields = cf_fields($conn);
        $out = [];
        foreach (dash_cards_for_role($conn, $role, $fields) as $card) {
            $field = $fields[$card['field_id']];
            $out[] = [
                'card' => $card, 'field' => $field, 'summary' => dash_card_summary($card, $field),
                'data' => dash_card_data($conn, $card, $field, $isBoss ? null : $username, $today),
            ];
        }
        return $out;
    } catch (Throwable $e) {
        error_log('dashboard cards: ' . $e->getMessage());
        return [];
    }
}
