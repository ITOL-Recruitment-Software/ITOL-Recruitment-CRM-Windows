<?php
/**
 * Date reminders: an alert in the bell some days before a date in a custom
 * field, such as "Visa expiry in 30 days: Amira Khan".
 *
 * Set per date field in Settings → Custom fields (Edit → Reminder): how many
 * days before, and whether bosses are told too. The advisor of each active
 * student gets one alert per student and date (the date changing gives a new
 * one). They arrive with the other reminders (notify_sweep() in
 * includes/notifications.php) and can be turned off under the notification
 * type "Date reminders".
 *
 * Table created automatically (dr_ensure()); same SQL in
 * database/migrations/2027_01_02_workflow_templates_reminders.sql.
 */

require_once __DIR__ . '/custom_fields.php';

const DR_MAX_DAYS = 365;
const DR_MAX_PER_SWEEP = 50;

function dr_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $sql = "CREATE TABLE IF NOT EXISTS custom_field_reminders (
        field_id    INT         NOT NULL PRIMARY KEY,
        days_before INT         NOT NULL,
        notify_boss TINYINT(1)  NOT NULL DEFAULT 0,
        updated_by  VARCHAR(50) NOT NULL DEFAULT '',
        updated_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if ($conn->query($sql) === false) {
        throw new RuntimeException('date reminders: ' . $conn->error);
    }
    $done = true;
}

/** field id => ['days' => int, 'boss' => bool] */
function dr_all(mysqli $conn): array
{
    dr_ensure($conn);
    $out = [];
    $res = $conn->query('SELECT field_id, days_before, notify_boss FROM custom_field_reminders');
    foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $r) {
        $out[(int) $r['field_id']] = ['days' => (int) $r['days_before'], 'boss' => (bool) (int) $r['notify_boss']];
    }
    return $out;
}

/** Read "days before" typed in Settings: null = off, else 1–365; false = invalid. */
function dr_clean_days($raw)
{
    $raw = trim((string) ($raw ?? ''));
    if ($raw === '' || $raw === '0') {
        return null;
    }
    if (!preg_match('/^\d{1,3}$/', $raw) || (int) $raw < 1 || (int) $raw > DR_MAX_DAYS) {
        return false;
    }
    return (int) $raw;
}

/** Turn a field's reminder on (days 1–365) or off (null). */
function dr_save(mysqli $conn, int $fieldId, ?int $days, bool $boss, string $username): void
{
    dr_ensure($conn);
    if ($days === null) {
        $stmt = $conn->prepare('DELETE FROM custom_field_reminders WHERE field_id = ?');
        $stmt->bind_param('i', $fieldId);
    } else {
        $flag = $boss ? 1 : 0;
        $stmt = $conn->prepare('INSERT INTO custom_field_reminders (field_id, days_before, notify_boss, updated_by) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE days_before = VALUES(days_before), notify_boss = VALUES(notify_boss), updated_by = VALUES(updated_by), updated_at = NOW()');
        $stmt->bind_param('iiis', $fieldId, $days, $flag, $username);
    }
    $stmt->execute();
    $stmt->close();
}

/** "today", "tomorrow", "in 12 days". */
function dr_when(string $date, string $today): string
{
    $days = (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable($date))->format('%r%a');
    return $days <= 0 ? 'today' : ($days === 1 ? 'tomorrow' : 'in ' . $days . ' days');
}

/**
 * Students whose date in this field falls between today and $days ahead.
 * Active students only; $advisor limits to one advisor's students.
 */
function dr_due(mysqli $conn, int $fieldId, int $days, string $today, ?string $advisor): array
{
    $until = (new DateTimeImmutable($today))->modify('+' . $days . ' days')->format('Y-m-d');
    $sql = 'SELECT c.id, c.name, c.surname, c.assigned_user, v.value
              FROM custom_field_values v JOIN contacts c ON c.id = v.contact_id
             WHERE v.field_id = ? AND v.value BETWEEN ? AND ? AND c.active = 1'
        . ($advisor !== null ? ' AND c.assigned_user = ?' : '')
        . ' ORDER BY v.value, c.id LIMIT ' . DR_MAX_PER_SWEEP;
    $stmt = $conn->prepare($sql);
    if ($advisor !== null) {
        $stmt->bind_param('isss', $fieldId, $today, $until, $advisor);
    } else {
        $stmt->bind_param('iss', $fieldId, $today, $until);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Create this user's date reminders (called from notify_sweep()). Advisors get
 * their own students; bosses get every student for fields set to tell bosses.
 * Returns how many were created. Never throws.
 */
function dr_sweep(mysqli $conn, string $username, bool $isBoss, string $today): int
{
    $made = 0;
    try {
        if (!function_exists('notify') || !crm_table_exists($conn, 'custom_field_reminders')) {
            return 0;
        }
        $rules = dr_all($conn);
        if (!$rules) {
            return 0;
        }
        $fields = cf_fields($conn);
        foreach ($rules as $fieldId => $rule) {
            $f = $fields[$fieldId] ?? null;
            if (!$f || $f['type'] !== 'date' || $rule['days'] < 1) {
                continue; // hidden or no longer a date field: no reminders
            }
            $rows = dr_due($conn, $fieldId, $rule['days'], $today, $isBoss && $rule['boss'] ? null : $username);
            foreach ($rows as $r) {
                $id = (int) $r['id'];
                $date = substr((string) $r['value'], 0, 10);
                $name = notify_contact_name($r['name'] ?? null, $r['surname'] ?? null, $id);
                $mine = (string) $r['assigned_user'] === $username;
                $made += notify(
                    $conn, $username, 'student_date',
                    $f['label'] . ' ' . dr_when($date, $today) . ': ' . $name,
                    $name . "'s " . $f['label'] . ' is ' . date('l j F Y', strtotime($date)) . '.'
                        . ($mine ? '' : ' Their advisor is ' . ((string) $r['assigned_user'] !== '' ? $r['assigned_user'] : 'not set') . '.'),
                    'contact_preview.php?id=' . $id, $id, null, 'cfdate:' . $fieldId . ':' . $id . ':' . $date
                ) ? 1 : 0;
            }
        }
    } catch (Throwable $e) {
        error_log('date reminders: ' . $e->getMessage());
    }
    return $made;
}
