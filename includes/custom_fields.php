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
 * Types: text (a box), date, select (choices set by the boss) and yesno.
 * The boss can edit every field; staff can edit a field only when the boss
 * ticked "Staff can edit", and a staff account only on its own students.
 * Hiding a field keeps its values, so showing it again brings them back.
 */

const CF_TYPES = [
    'text'   => 'Text box',
    'date'   => 'Date',
    'select' => 'Dropdown',
    'yesno'  => 'Yes / No',
];
const CF_MAX_FIELDS  = 50;
const CF_MAX_LABEL   = 80;
const CF_MAX_HELP    = 200;
const CF_MAX_TEXT    = 500;
const CF_MAX_OPTIONS = 30;
const CF_MAX_OPTION  = 80;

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
    ];
    foreach ($sql as $q) {
        if ($conn->query($q) === false) {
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
    return $row;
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
    return $value;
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
    if ($type === 'select') {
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
        if (count($options) < 2) {
            return [null, 'A dropdown needs at least two choices, one per line.'];
        }
        if (count($options) > CF_MAX_OPTIONS) {
            return [null, 'A dropdown can have at most ' . CF_MAX_OPTIONS . ' choices.'];
        }
    }
    return [[
        'label'          => $label,
        'type'           => $type,
        'options'        => $options,
        'help'           => $help,
        'staff_can_edit' => !empty($in['staff_can_edit']),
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
    $stmt = cf_exec(
        $conn,
        'INSERT INTO custom_fields (label, type, options, help, staff_can_edit, sort_order, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
        'ssssiis',
        [$def['label'], $def['type'], $options, $def['help'], $staff, $order, $username]
    );
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

/** Change a field's name, choices, hint and staff setting (the type stays). */
function cf_update_field(mysqli $conn, int $id, array $def): void
{
    $options = $def['options'] ? json_encode($def['options'], JSON_UNESCAPED_UNICODE) : null;
    $staff = $def['staff_can_edit'] ? 1 : 0;
    cf_exec(
        $conn,
        'UPDATE custom_fields SET label = ?, options = ?, help = ?, staff_can_edit = ? WHERE id = ?',
        'sssii',
        [$def['label'], $options, $def['help'], $staff, $id]
    )->close();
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
    if ($field['type'] === 'text') {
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
