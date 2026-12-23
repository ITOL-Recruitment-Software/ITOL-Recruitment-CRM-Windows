<?php
/**
 * Custom fields: extra details on a student that the boss sets up in
 * Settings → Custom fields, without code changes.
 *
 * - custom_fields:       the field list (label, type, choices, who may edit, order, shown/hidden)
 * - custom_field_values: one value per student and field, with who changed it and when
 *
 * Both tables are created automatically (cf_ensure()); the same SQL is in
 * database/migrations/2026_12_29_custom_fields.sql for a manual run.
 *
 * - custom_field_history: every change to a value (old value, new value, who, when)
 *
 * Types: text (a box), date, select (choices set by the boss) and yesno, and
 * since v1.0.4 also longtext, number, email, phone, url (a web link) and
 * multi (tick several; stored as a JSON list, e.g. ["Remote","London"]).
 * The boss can edit every field; staff can edit a field only when the boss
 * ticked "Staff can edit", and a staff account only on its own students.
 * Hiding a field keeps its values, so showing it again brings them back.
 *
 * Per field, the boss can also set (all off or empty by default, so older
 * fields behave exactly as before):
 * - section:      a heading the field is grouped under in the "More details" card
 * - courses:      show it only for students on these courses (empty = every course)
 * - show_in_list: a column in the Contacts table
 * - on_create:    a box in the New contact popup
 * - on_dashboard: counts per choice on the dashboard (dropdown, tick several, yes/no)
 *
 * Upgrading only ADDS columns and a table (cf_ensure()); no existing column or
 * value is changed. The SQL is also in
 * database/migrations/2026_12_31_custom_fields_more.sql.
 */

const CF_TYPES = [
    'text'     => 'Text box',
    'date'     => 'Date',
    'select'   => 'Dropdown',
    'yesno'    => 'Yes / No',
    'longtext' => 'Long text',
    'number'   => 'Number',
    'email'    => 'Email',
    'phone'    => 'Phone',
    'url'      => 'Web link',
    'multi'    => 'Tick several',
];
/** Types whose values are a fixed set of choices (dashboard counts, exact filter). */
const CF_CHOICE_TYPES = ['select', 'multi', 'yesno'];
/** Types matched anywhere in the value by the Contacts filter. */
const CF_CONTAINS_TYPES = ['text', 'longtext', 'email', 'phone', 'url'];
const CF_MAX_FIELDS  = 50;
const CF_MAX_LABEL   = 80;
const CF_MAX_HELP    = 200;
const CF_MAX_TEXT    = 500;
const CF_MAX_OPTIONS = 30;
const CF_MAX_OPTION  = 80;
const CF_MAX_LONG    = 1000;
const CF_MAX_SECTION = 60;
const CF_MAX_BULK    = 500;
const CF_MAX_LIST_COLUMNS = 6;
/** Columns added after v1.0.3, created by cf_ensure() if missing. */
const CF_NEW_COLUMNS = [
    'section'      => "VARCHAR(60) NOT NULL DEFAULT ''",
    'courses'      => 'TEXT NULL',
    'show_in_list' => 'TINYINT(1) NOT NULL DEFAULT 0',
    'on_create'    => 'TINYINT(1) NOT NULL DEFAULT 0',
    'on_dashboard' => 'TINYINT(1) NOT NULL DEFAULT 0',
];

function cf_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $sql = [
        "CREATE TABLE IF NOT EXISTS custom_fields (
            id             INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
            label          VARCHAR(80)  NOT NULL,
            type           VARCHAR(10)  NOT NULL DEFAULT 'text',
            options        TEXT         NULL,
            help           VARCHAR(200) NOT NULL DEFAULT '',
            staff_can_edit TINYINT(1)   NOT NULL DEFAULT 1,
            sort_order     INT          NOT NULL DEFAULT 0,
            active         TINYINT(1)   NOT NULL DEFAULT 1,
            created_by     VARCHAR(50)  NOT NULL DEFAULT '',
            created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_custom_fields_order (active, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS custom_field_values (
            contact_id INT           NOT NULL,
            field_id   INT           NOT NULL,
            value      VARCHAR(1000) NOT NULL DEFAULT '',
            updated_by VARCHAR(50)   NOT NULL DEFAULT '',
            updated_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (contact_id, field_id),
            KEY idx_custom_field_values_field (field_id, value(100))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS custom_field_history (
            id         INT           NOT NULL AUTO_INCREMENT PRIMARY KEY,
            contact_id INT           NOT NULL,
            field_id   INT           NOT NULL,
            old_value  VARCHAR(1000) NOT NULL DEFAULT '',
            new_value  VARCHAR(1000) NOT NULL DEFAULT '',
            changed_by VARCHAR(50)   NOT NULL DEFAULT '',
            changed_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_custom_field_history (contact_id, field_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($sql as $q) {
        if ($conn->query($q) === false) {
            throw new RuntimeException('custom fields: ' . $conn->error);
        }
    }
    // Newer settings: add any missing column. Existing columns and values are left alone.
    $res = $conn->query('SHOW COLUMNS FROM custom_fields');
    $have = $res ? array_column($res->fetch_all(MYSQLI_ASSOC), 'Field') : [];
    foreach (CF_NEW_COLUMNS as $col => $def) {
        if (!in_array($col, $have, true) && $conn->query("ALTER TABLE custom_fields ADD COLUMN `$col` $def") === false) {
            throw new RuntimeException('custom fields: ' . $conn->error);
        }
    }
    $done = true;
}

/** Run a prepared statement; throws on any error, even where mysqli is set not to. */
function cf_exec(mysqli $conn, string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('custom fields: ' . $conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('custom fields: ' . $error);
    }
    return $stmt;
}

/** A field row with its choices decoded. */
function cf_shape(array $row): array
{
    $options = json_decode((string) ($row['options'] ?? ''), true);
    $row['id'] = (int) $row['id'];
    $row['options'] = is_array($options) ? array_values(array_map('strval', $options)) : [];
    $row['staff_can_edit'] = (bool) (int) $row['staff_can_edit'];
    $row['active'] = (bool) (int) $row['active'];
    $row['sort_order'] = (int) $row['sort_order'];
    $courses = json_decode((string) ($row['courses'] ?? ''), true);
    $row['section'] = (string) ($row['section'] ?? '');
    $row['courses'] = is_array($courses) ? array_values(array_map('strval', $courses)) : [];
    $row['show_in_list'] = (bool) (int) ($row['show_in_list'] ?? 0);
    $row['on_create'] = (bool) (int) ($row['on_create'] ?? 0);
    $row['on_dashboard'] = (bool) (int) ($row['on_dashboard'] ?? 0);
    return $row;
}

/** Does the field show for a student on this course? (No courses set = every course.) */
function cf_applies_to(array $field, ?string $course): bool
{
    if (empty($field['courses'])) {
        return true;
    }
    return in_array((string) $course, $field['courses'], true);
}

/**
 * Fields for one student's card: those for their course, plus any other that
 * already has a value (so nothing filled in disappears).
 */
function cf_fields_for_contact(array $fields, array $values, ?string $course): array
{
    return array_filter($fields, static fn(array $f): bool =>
        cf_applies_to($f, $course) || (($values[$f['id']]['value'] ?? '') !== ''));
}

/**
 * Fields grouped by section, in field order; sections appear where their
 * first field is. Fields without a section are under ''.
 *
 * @return array<string, array<int, array>>
 */
function cf_group_by_section(array $fields): array
{
    $out = [];
    foreach ($fields as $id => $f) {
        $out[$f['section'] ?? ''][$id] = $f;
    }
    return $out;
}

/** Section names in use, for the Settings form's suggestions. */
function cf_sections(array $fields): array
{
    $names = [];
    foreach ($fields as $f) {
        if (($f['section'] ?? '') !== '') {
            $names[$f['section']] = true;
        }
    }
    return array_keys($names);
}

/** The choices of a multi value (stored as a JSON list). */
function cf_multi_values(string $value): array
{
    if ($value === '') {
        return [];
    }
    $list = json_decode($value, true);
    return is_array($list) ? array_values(array_map('strval', $list)) : [$value];
}

/**
 * Fields in their order.
 *
 * @return array<int, array<string, mixed>> keyed by field id
 */
function cf_fields(mysqli $conn, bool $includeHidden = false): array
{
    cf_ensure($conn);
    $res = $conn->query('SELECT * FROM custom_fields' . ($includeHidden ? '' : ' WHERE active = 1') . ' ORDER BY sort_order, id');
    $out = [];
    foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $row) {
        $field = cf_shape($row);
        $out[$field['id']] = $field;
    }
    return $out;
}

function cf_field(mysqli $conn, int $id): ?array
{
    cf_ensure($conn);
    $stmt = cf_exec($conn, 'SELECT * FROM custom_fields WHERE id = ?', 'i', [$id]);
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? cf_shape($row) : null;
}

/**
 * A student's values.
 *
 * @return array<int, array{value: string, updated_by: string, updated_at: string}> keyed by field id
 */
function cf_values_for_contact(mysqli $conn, int $contactId): array
{
    cf_ensure($conn);
    $stmt = cf_exec($conn, 'SELECT field_id, value, updated_by, updated_at FROM custom_field_values WHERE contact_id = ?', 'i', [$contactId]);
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $out[(int) $row['field_id']] = [
            'value'      => (string) $row['value'],
            'updated_by' => (string) $row['updated_by'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
    $stmt->close();
    return $out;
}

/**
 * Values for many students at once (for the export).
 *
 * @param int[] $contactIds
 * @return array<int, array<int, string>> [contact id][field id] => value
 */
function cf_values_for_contacts(mysqli $conn, array $contactIds): array
{
    cf_ensure($conn);
    $out = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $contactIds))), 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = cf_exec($conn, "SELECT contact_id, field_id, value FROM custom_field_values WHERE contact_id IN ($marks)", str_repeat('i', count($chunk)), $chunk);
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $out[(int) $row['contact_id']][(int) $row['field_id']] = (string) $row['value'];
        }
        $stmt->close();
    }
    return $out;
}

/**
 * Check and tidy a value typed for a field.
 *
 * @return array{0: bool, 1: string} [ok, value or error message]
 */
function cf_normalise_value(array $field, $raw): array
{
    if ($field['type'] === 'multi') {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : ($raw === '' ? [] : [$raw]);
        }
        if (!is_array($raw)) {
            return [false, 'Invalid value.'];
        }
        $picked = [];
        foreach ($raw as $choice) {
            if (!is_string($choice) || trim($choice) === '') {
                continue;
            }
            if (!in_array(trim($choice), $field['options'], true)) {
                return [false, 'Please pick from the choices.'];
            }
            $picked[trim($choice)] = true;
        }
        // Stored in the order the choices are listed, so the same picks always read the same.
        $ordered = array_values(array_filter($field['options'], static fn($o) => isset($picked[$o])));
        return [true, $ordered ? json_encode($ordered, JSON_UNESCAPED_UNICODE) : ''];
    }
    if (!is_string($raw)) {
        return [false, 'Invalid value.'];
    }
    $value = trim(str_replace(["\r\n", "\r"], "\n", $raw));
    if ($value === '') {
        return [true, ''];
    }
    switch ($field['type']) {
        case 'date':
            $d = DateTime::createFromFormat('!Y-m-d', $value);
            if (!$d || $d->format('Y-m-d') !== $value) {
                return [false, 'Please enter a valid date.'];
            }
            return [true, $value];
        case 'select':
            return in_array($value, $field['options'], true) ? [true, $value] : [false, 'Please pick one of the choices.'];
        case 'yesno':
            if (!in_array($value, ['1', '0'], true)) {
                return [false, 'Please choose Yes or No.'];
            }
            return [true, $value];
        case 'number':
            $n = str_replace([',', ' '], '', $value);
            if (!preg_match('/^-?\d{1,15}(\.\d{1,6})?$/', $n)) {
                return [false, 'Please enter a number.'];
            }
            // Tidy: no leading zeros or trailing decimal zeros ("007.50" → "7.5").
            $neg = $n[0] === '-';
            [$int, $dec] = array_pad(explode('.', ltrim($n, '-'), 2), 2, '');
            $int = ltrim($int, '0');
            $dec = rtrim($dec, '0');
            $n = ($int === '' ? '0' : $int) . ($dec !== '' ? '.' . $dec : '');
            return [true, ($neg && $n !== '0' ? '-' : '') . $n];
        case 'email':
            if (mb_strlen($value) > 254 || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                return [false, 'Please enter a valid email address.'];
            }
            return [true, $value];
        case 'phone':
            if (!preg_match('/^\+?[0-9 ()\-.]{5,30}$/', $value) || preg_match_all('/\d/', $value) < 5) {
                return [false, 'Please enter a valid phone number.'];
            }
            return [true, preg_replace('/\s+/', ' ', $value)];
        case 'url':
            if (!preg_match('#^[a-z][a-z0-9+.\-]*://#i', $value)) {
                $value = 'https://' . $value;
            }
            if (mb_strlen($value) > CF_MAX_TEXT || !preg_match('#^https?://#i', $value)
                || !filter_var($value, FILTER_VALIDATE_URL) || preg_match('/\s/', $value)) {
                return [false, 'Please enter a web address, for example https://example.com.'];
            }
            return [true, $value];
        case 'longtext':
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
            if (mb_strlen($value) > CF_MAX_LONG) {
                return [false, 'Please keep it to ' . CF_MAX_LONG . ' characters.'];
            }
            return [true, $value];
        default:
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
            if (mb_strlen($value) > CF_MAX_TEXT) {
                return [false, 'Please keep it to ' . CF_MAX_TEXT . ' characters.'];
            }
            return [true, $value];
    }
}

/** How a stored value reads on screen and in the export. */
function cf_display(array $field, string $value): string
{
    if ($value === '') {
        return '';
    }
    if ($field['type'] === 'date') {
        $d = DateTime::createFromFormat('!Y-m-d', $value);
        return $d ? $d->format('j M Y') : $value;
    }
    if ($field['type'] === 'yesno') {
        return $value === '1' ? 'Yes' : 'No';
    }
    if ($field['type'] === 'multi') {
        return implode(', ', cf_multi_values($value));
    }
    return $value;
}

/** Can this user see the student's values (and their history)? */
function cf_can_view(string $role, string $username, array $contact): bool
{
    $role = strtolower($role);
    if (in_array($role, ['boss', 'manager', 'developer'], true)) {
        return true;
    }
    return $role === 'staff' && $username !== '' && (string) ($contact['assigned_user'] ?? '') === $username;
}

/** "changed 12 Jan by katy" */
function cf_changed_line(array $stored): string
{
    $t = strtotime($stored['updated_at'] ?? '');
    if (!$t) {
        return '';
    }
    $when = date('Y', $t) === date('Y') ? date('j M, H:i', $t) : date('j M Y', $t);
    $by = trim((string) ($stored['updated_by'] ?? ''));
    return 'Changed ' . $when . ($by !== '' ? ' by ' . $by : '');
}

/**
 * Who may change a value on this student.
 * Boss: always. Others: only when the field allows staff, and a staff account
 * only on students assigned to it.
 */
function cf_can_edit(array $field, string $role, string $username, array $contact): bool
{
    $role = strtolower($role);
    if ($role === 'boss') {
        return true;
    }
    if (empty($field['staff_can_edit']) || empty($field['active'])) {
        return false;
    }
    if ($role === 'staff') {
        return (string) ($contact['assigned_user'] ?? '') === $username && $username !== '';
    }
    return in_array($role, ['manager', 'developer'], true);
}

/** Save one value. Returns the stored row. */
function cf_set_value(mysqli $conn, int $fieldId, int $contactId, string $value, string $username): array
{
    cf_ensure($conn);
    $old = cf_values_for_contact($conn, $contactId)[$fieldId]['value'] ?? '';
    if ($old !== $value) {
        cf_exec(
            $conn,
            'INSERT INTO custom_field_history (contact_id, field_id, old_value, new_value, changed_by) VALUES (?, ?, ?, ?, ?)',
            'iisss',
            [$contactId, $fieldId, $old, $value, $username]
        )->close();
    }
    cf_exec(
        $conn,
        'INSERT INTO custom_field_values (contact_id, field_id, value, updated_by, updated_at) VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = NOW()',
        'iiss',
        [$contactId, $fieldId, $value, $username]
    )->close();
    return cf_values_for_contact($conn, $contactId)[$fieldId] ?? ['value' => $value, 'updated_by' => $username, 'updated_at' => date('Y-m-d H:i:s')];
}

/**
 * Set one field on many students (bulk edit). Students whose value is already
 * the same are left alone. Runs in one transaction.
 *
 * @param int[] $contactIds
 * @return int how many students changed
 */
function cf_set_value_bulk(mysqli $conn, int $fieldId, array $contactIds, string $value, string $username): int
{
    cf_ensure($conn);
    $ids = array_values(array_unique(array_filter(array_map('intval', $contactIds), static fn($i) => $i > 0)));
    if (!$ids) {
        return 0;
    }
    if (count($ids) > CF_MAX_BULK) {
        throw new LengthException('You can change at most ' . CF_MAX_BULK . ' students at once.');
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = cf_exec($conn, "SELECT id FROM contacts WHERE id IN ($marks)", str_repeat('i', count($ids)), $ids);
    $existing = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_NUM), 0));
    $stmt->close();
    $changed = 0;
    $conn->begin_transaction();
    try {
        foreach ($existing as $id) {
            $old = cf_values_for_contact($conn, $id)[$fieldId]['value'] ?? '';
            if ($old === $value) {
                continue;
            }
            cf_set_value($conn, $fieldId, $id, $value, $username);
            $changed++;
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return $changed;
}

/**
 * Every change to one student's field, newest first.
 *
 * @return array<int, array{old: string, new: string, by: string, at: string}>
 */
function cf_history(mysqli $conn, int $contactId, int $fieldId, int $limit = 50): array
{
    cf_ensure($conn);
    $stmt = cf_exec(
        $conn,
        'SELECT old_value, new_value, changed_by, changed_at FROM custom_field_history
          WHERE contact_id = ? AND field_id = ? ORDER BY id DESC LIMIT ?',
        'iii',
        [$contactId, $fieldId, max(1, min(200, $limit))]
    );
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $out[] = ['old' => (string) $row['old_value'], 'new' => (string) $row['new_value'], 'by' => (string) $row['changed_by'], 'at' => (string) $row['changed_at']];
    }
    $stmt->close();
    return $out;
}

/**
 * Check the custom-field values typed in the New contact popup (cf[field id]).
 * Only fields set to show there are read.
 *
 * @return array{0: array<int, string>, 1: string} [field id => clean value, error message]
 */
function cf_values_from_create_form(array $fields, $posted, ?string $course, array $alsoIds = []): array
{
    $posted = is_array($posted) ? $posted : [];
    $out = [];
    foreach ($fields as $f) {
        if ((empty($f['on_create']) && !in_array((int) $f['id'], $alsoIds, true)) || empty($f['active']) || !array_key_exists((string) $f['id'], $posted) || !cf_applies_to($f, $course)) {
            continue;
        }
        [$ok, $value] = cf_normalise_value($f, $posted[(string) $f['id']]);
        if (!$ok) {
            return [[], $f['label'] . ': ' . $value];
        }
        if ($value !== '') {
            $out[$f['id']] = $value;
        }
    }
    return [$out, ''];
}

/**
 * Dashboard counts: for each field set to show on the dashboard, how many
 * students have each choice. $assignedUser limits it to one advisor's students.
 *
 * @return array<int, array{field: array, counts: array<string, int>, total: int}>
 */
function cf_dashboard_counts(mysqli $conn, array $fields, ?string $assignedUser = null): array
{
    $out = [];
    foreach ($fields as $f) {
        if (empty($f['on_dashboard']) || !in_array($f['type'], CF_CHOICE_TYPES, true)) {
            continue;
        }
        $sql = 'SELECT v.value, COUNT(*) FROM custom_field_values v JOIN contacts c ON c.id = v.contact_id'
             . " WHERE v.field_id = ? AND v.value <> ''";
        $types = 'i';
        $params = [$f['id']];
        if ($assignedUser !== null) {
            $sql .= ' AND c.assigned_user = ?';
            $types .= 's';
            $params[] = $assignedUser;
        }
        $stmt = cf_exec($conn, $sql . ' GROUP BY v.value', $types, $params);
        $choices = $f['type'] === 'yesno' ? ['1', '0'] : $f['options'];
        $counts = array_fill_keys($choices, 0);
        $total = 0;
        foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$value, $n]) {
            $n = (int) $n;
            $total += $n;
            $picked = $f['type'] === 'multi' ? cf_multi_values((string) $value) : [(string) $value];
            foreach ($picked as $choice) {
                if (array_key_exists($choice, $counts)) {
                    $counts[$choice] += $n;
                }
            }
        }
        $stmt->close();
        $out[$f['id']] = ['field' => $f, 'counts' => $counts, 'total' => $total];
    }
    return $out;
}

/**
 * Check a field definition from the Settings form.
 *
 * @return array{0: ?array, 1: string} [clean definition or null, error message]
 */
function cf_clean_definition(array $in, ?array $existing = null): array
{
    $label = trim(preg_replace('/\s+/u', ' ', (string) ($in['label'] ?? '')) ?? '');
    $type = $existing['type'] ?? (string) ($in['type'] ?? '');
    $help = trim(preg_replace('/\s+/u', ' ', (string) ($in['help'] ?? '')) ?? '');
    if ($label === '') {
        return [null, 'Give the field a name.'];
    }
    if (mb_strlen($label) > CF_MAX_LABEL) {
        return [null, 'Keep the name to ' . CF_MAX_LABEL . ' characters.'];
    }
    if (!isset(CF_TYPES[$type])) {
        return [null, 'Choose a field type.'];
    }
    if (mb_strlen($help) > CF_MAX_HELP) {
        return [null, 'Keep the hint to ' . CF_MAX_HELP . ' characters.'];
    }
    $options = [];
    if ($type === 'select' || $type === 'multi') {
        $seen = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) ($in['options'] ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || isset($seen[mb_strtolower($line)])) {
                continue;
            }
            if (mb_strlen($line) > CF_MAX_OPTION) {
                return [null, 'Keep each choice to ' . CF_MAX_OPTION . ' characters.'];
            }
            $seen[mb_strtolower($line)] = true;
            $options[] = $line;
        }
        $kind = $type === 'multi' ? 'A tick-several field' : 'A dropdown';
        if (count($options) < 2) {
            return [null, $kind . ' needs at least two choices, one per line.'];
        }
        if (count($options) > CF_MAX_OPTIONS) {
            return [null, $kind . ' can have at most ' . CF_MAX_OPTIONS . ' choices.'];
        }
    }
    $section = trim(preg_replace('/\s+/u', ' ', (string) ($in['section'] ?? '')) ?? '');
    if (mb_strlen($section) > CF_MAX_SECTION) {
        return [null, 'Keep the section name to ' . CF_MAX_SECTION . ' characters.'];
    }
    $courses = [];
    foreach ((array) ($in['courses'] ?? []) as $course) {
        if (is_string($course) && trim($course) !== '' && mb_strlen(trim($course)) <= 60) {
            $courses[trim($course)] = true;
        }
    }
    return [[
        'label'          => $label,
        'type'           => $type,
        'options'        => $options,
        'help'           => $help,
        'staff_can_edit' => !empty($in['staff_can_edit']),
        'section'        => $section,
        'courses'        => array_keys($courses),
        'show_in_list'   => !empty($in['show_in_list']),
        'on_create'      => !empty($in['on_create']),
        'on_dashboard'   => !empty($in['on_dashboard']) && in_array($type, CF_CHOICE_TYPES, true),
    ], ''];
}

/** Add a field at the end of the list. Returns its id. */
function cf_create_field(mysqli $conn, array $def, string $username): int
{
    cf_ensure($conn);
    $res = $conn->query('SELECT COUNT(*), COALESCE(MAX(sort_order), 0) FROM custom_fields');
    [$count, $max] = $res ? array_map('intval', $res->fetch_row()) : [0, 0];
    if ($count >= CF_MAX_FIELDS) {
        throw new LengthException('You can have at most ' . CF_MAX_FIELDS . ' custom fields.');
    }
    $options = $def['options'] ? json_encode($def['options'], JSON_UNESCAPED_UNICODE) : null;
    $staff = $def['staff_can_edit'] ? 1 : 0;
    $order = $max + 10;
    [$section, $courses, $list, $create, $dash] = cf_extra_columns($def);
    $stmt = cf_exec(
        $conn,
        'INSERT INTO custom_fields (label, type, options, help, staff_can_edit, sort_order, created_by, section, courses, show_in_list, on_create, on_dashboard)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        'ssssiisssiii',
        [$def['label'], $def['type'], $options, $def['help'], $staff, $order, $username, $section, $courses, $list, $create, $dash]
    );
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

/** Change a field's name, choices, hint and staff setting (the type stays). */
function cf_update_field(mysqli $conn, int $id, array $def): void
{
    cf_ensure($conn);
    $options = $def['options'] ? json_encode($def['options'], JSON_UNESCAPED_UNICODE) : null;
    $staff = $def['staff_can_edit'] ? 1 : 0;
    [$section, $courses, $list, $create, $dash] = cf_extra_columns($def);
    cf_exec(
        $conn,
        'UPDATE custom_fields SET label = ?, options = ?, help = ?, staff_can_edit = ?,
                section = ?, courses = ?, show_in_list = ?, on_create = ?, on_dashboard = ? WHERE id = ?',
        'sssissiiii',
        [$def['label'], $options, $def['help'], $staff, $section, $courses, $list, $create, $dash, $id]
    )->close();
}

/** The newer settings of a definition, ready for the database. */
function cf_extra_columns(array $def): array
{
    $courses = $def['courses'] ?? [];
    return [
        (string) ($def['section'] ?? ''),
        $courses ? json_encode(array_values($courses), JSON_UNESCAPED_UNICODE) : null,
        !empty($def['show_in_list']) ? 1 : 0,
        !empty($def['on_create']) ? 1 : 0,
        !empty($def['on_dashboard']) ? 1 : 0,
    ];
}

function cf_set_active(mysqli $conn, int $id, bool $active): void
{
    $flag = $active ? 1 : 0;
    cf_exec($conn, 'UPDATE custom_fields SET active = ? WHERE id = ?', 'ii', [$flag, $id])->close();
}

/** Move a field one place up (-1) or down (+1) in the list. */
function cf_move_field(mysqli $conn, int $id, int $direction): void
{
    $ids = array_keys(cf_fields($conn, true));
    $pos = array_search($id, $ids, true);
    if ($pos === false) {
        return;
    }
    $swap = $pos + ($direction < 0 ? -1 : 1);
    if ($swap < 0 || $swap >= count($ids)) {
        return;
    }
    [$ids[$pos], $ids[$swap]] = [$ids[$swap], $ids[$pos]];
    $conn->begin_transaction();
    try {
        foreach ($ids as $i => $fid) {
            $order = ($i + 1) * 10;
            cf_exec($conn, 'UPDATE custom_fields SET sort_order = ? WHERE id = ?', 'ii', [$order, $fid])->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** How many students have a value for each field. */
function cf_value_counts(mysqli $conn): array
{
    cf_ensure($conn);
    $res = $conn->query("SELECT field_id, COUNT(*) FROM custom_field_values WHERE value <> '' GROUP BY field_id");
    $out = [];
    foreach ($res ? $res->fetch_all(MYSQLI_NUM) : [] as [$fid, $n]) {
        $out[(int) $fid] = (int) $n;
    }
    return $out;
}

/** A typed filter value in stored form ("Yes" → "1" for a Yes/No field). */
function cf_filter_value(?array $field, string $value): string
{
    $value = trim($value);
    if ($field !== null && $field['type'] === 'yesno') {
        $map = ['1' => '1', 'yes' => '1', '0' => '0', 'no' => '0'];
        return $map[strtolower($value)] ?? '';
    }
    return mb_substr($value, 0, CF_MAX_TEXT);
}

/**
 * SQL for the Contacts filter: contacts whose value for the field matches.
 * Text matches anywhere in the value; the other types match exactly.
 *
 * @return array{0: string, 1: string, 2: array} [SQL condition, bind types, params] or ['', '', []]
 */
function cf_filter_sql(?array $field, string $value, string $contactIdColumn = 'contacts.id'): array
{
    $value = cf_filter_value($field, $value);
    if ($field === null || $value === '' || !preg_match('/^[a-z_.]+$/i', $contactIdColumn)) {
        return ['', '', []];
    }
    if ($field['type'] === 'multi') {
        // A student matches when the chosen choice is one of their picks.
        $like = '%' . addcslashes((string) json_encode($value, JSON_UNESCAPED_UNICODE), '%_\\') . '%';
        return [
            "EXISTS (SELECT 1 FROM custom_field_values cfv WHERE cfv.contact_id = $contactIdColumn AND cfv.field_id = ? AND cfv.value LIKE ?)",
            'is',
            [$field['id'], $like],
        ];
    }
    if ($field['type'] === 'number') {
        [$ok, $clean] = cf_normalise_value($field, $value);
        $value = $ok ? $clean : $value;
    }
    if (in_array($field['type'], CF_CONTAINS_TYPES, true)) {
        $like = '%' . addcslashes($value, '%_\\') . '%';
        return [
            "EXISTS (SELECT 1 FROM custom_field_values cfv WHERE cfv.contact_id = $contactIdColumn AND cfv.field_id = ? AND cfv.value LIKE ?)",
            'is',
            [$field['id'], $like],
        ];
    }
    return [
        "EXISTS (SELECT 1 FROM custom_field_values cfv WHERE cfv.contact_id = $contactIdColumn AND cfv.field_id = ? AND cfv.value = ?)",
        'is',
        [$field['id'], $value],
    ];
}
