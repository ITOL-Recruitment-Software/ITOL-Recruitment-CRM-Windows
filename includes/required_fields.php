<?php
/**
 * Required details: what must be filled in before a student can be saved,
 * and before they can be marked Placed. Set by the boss in Settings →
 * Lists & tags → Required details. Nothing is required until the boss
 * ticks something (name, surname, profile ID, assigned user, start and
 * deadline dates stay required in New contact as before).
 *
 * - "To save": checked when adding a student (New contact) and when saving
 *   Edit contact or changing a detail in place on the student page.
 *   Required custom fields appear in the New contact popup by themselves.
 * - "Before Placed": checked when marking a student Placed, together with
 *   everything required to save.
 *
 * Keys: 'contact:<column>' for a contacts column (REQ_CONTACT_FIELDS),
 * 'cf:<id>' for a custom field. A custom field for some courses only is
 * required only for students on those courses.
 */

require_once __DIR__ . '/custom_fields.php';

const REQ_STAGES = ['save' => 'To save a student', 'placed' => 'Before marking Placed'];
const REQ_CONTACT_FIELDS = [
    'email'      => 'Email',
    'phone'      => 'Phone',
    'course'     => 'Course',
    'package'    => 'Package',
    'company'    => 'Company',
    'start_date' => 'Start date',
    'end_date'   => 'Deadline date',
    'job_title'  => 'Job title',
    'address'    => 'Address',
    'linkedin'   => 'LinkedIn',
    'github'     => 'GitHub',
    'portfolio'  => 'Portfolio',
];

function req_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $sql = "CREATE TABLE IF NOT EXISTS crm_required_fields (
        field_key  VARCHAR(40) NOT NULL,
        stage      VARCHAR(10) NOT NULL,
        updated_by VARCHAR(50) NOT NULL DEFAULT '',
        updated_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (field_key, stage)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if ($conn->query($sql) === false) {
        throw new RuntimeException('required fields: ' . $conn->error);
    }
    $done = true;
}

/**
 * The rules. Never throws: if they can't be read, nothing extra is required.
 *
 * @return array{save: string[], placed: string[]}
 */
function req_rules(mysqli $conn): array
{
    $out = ['save' => [], 'placed' => []];
    try {
        req_ensure($conn);
        $res = $conn->query('SELECT field_key, stage FROM crm_required_fields');
        foreach ($res ? $res->fetch_all(MYSQLI_NUM) : [] as [$key, $stage]) {
            if (isset($out[$stage]) && req_valid_key((string) $key)) {
                $out[$stage][] = (string) $key;
            }
        }
    } catch (Throwable $e) {
        error_log('required fields: ' . $e->getMessage());
    }
    return $out;
}

function req_valid_key(string $key): bool
{
    return (str_starts_with($key, 'contact:') && isset(REQ_CONTACT_FIELDS[substr($key, 8)]))
        || preg_match('/^cf:[1-9]\d{0,9}$/', $key) === 1;
}

/** Replace the rules with what was ticked in Settings. */
function req_save(mysqli $conn, array $save, array $placed, string $username): void
{
    req_ensure($conn);
    $conn->begin_transaction();
    try {
        $conn->query('DELETE FROM crm_required_fields');
        foreach (['save' => $save, 'placed' => $placed] as $stage => $keys) {
            foreach (array_unique(array_filter(array_map('strval', $keys), 'req_valid_key')) as $key) {
                cf_exec($conn, 'INSERT INTO crm_required_fields (field_key, stage, updated_by) VALUES (?, ?, ?)', 'sss', [$key, $stage, $username])->close();
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** Is a contacts value empty? ("None" counts as no course.) */
function req_is_empty(string $column, $value): bool
{
    $value = trim((string) ($value ?? ''));
    return $value === '' || ($column === 'course' && strcasecmp($value, 'None') === 0) || $value === '0000-00-00';
}

/**
 * What's missing for a stage, as labels in a fixed order.
 *
 * @param array $contact   the student's contacts row (or what was typed)
 * @param array $cfValues  field id => value (cf_values_for_contact() shape or plain strings)
 * @param array $cfFields  cf_fields()
 * @param string[]|null $only  check only these keys (e.g. the fields on a form)
 * @return string[]
 */
function req_missing(array $rules, string $stage, array $contact, array $cfValues, array $cfFields, ?array $only = null): array
{
    $keys = $stage === 'placed' ? array_unique(array_merge($rules['save'], $rules['placed'])) : $rules['save'];
    if ($only !== null) {
        $keys = array_values(array_intersect($keys, $only));
    }
    $missing = [];
    foreach (REQ_CONTACT_FIELDS as $col => $label) {
        if (in_array('contact:' . $col, $keys, true) && req_is_empty($col, $contact[$col] ?? null)) {
            $missing[] = $label;
        }
    }
    foreach ($cfFields as $f) {
        if (!in_array('cf:' . $f['id'], $keys, true) || empty($f['active']) || !cf_applies_to($f, isset($contact['course']) ? (string) $contact['course'] : null)) {
            continue;
        }
        $v = $cfValues[$f['id']] ?? '';
        $v = is_array($v) ? (string) ($v['value'] ?? '') : (string) $v;
        if (trim($v) === '') {
            $missing[] = $f['label'];
        }
    }
    return $missing;
}

/** "Fill in Email and Visa status first." */
function req_message(array $missing, string $intro = 'Please fill in'): string
{
    if (!$missing) {
        return '';
    }
    $last = array_pop($missing);
    $list = $missing ? implode(', ', $missing) . ' and ' . $last : $last;
    return $intro . ' ' . $list . '.';
}

/** Custom field ids required to save (they get a box in New contact). */
function req_required_cf_ids(array $rules, string $stage = 'save'): array
{
    $ids = [];
    foreach ($rules[$stage] as $key) {
        if (str_starts_with($key, 'cf:')) {
            $ids[] = (int) substr($key, 3);
        }
    }
    return $ids;
}
