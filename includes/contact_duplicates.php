<?php
/**
 * Duplicate finder: spots contacts that look like the same student and merges
 * them, keeping every note, call, email, job link, file, task, ATS report,
 * alert and custom field value.
 *
 * - Matches: the same email, phone number or profile ID ("likely"), or only the
 *   same full name ("possible"). Contacts linked by any match form one group.
 * - "Not duplicates" remembers a pair (contact_duplicate_ignores) so it isn't
 *   shown again.
 * - Merging: the boss picks the record to keep and, for each detail that
 *   differs, which value to keep. Everything linked to the other records moves
 *   to the kept one, and the other records go to the recycle bin (marked as
 *   merged), so their original details can still be looked at for 30 days.
 *
 * Boss only: pages/contacts.php?tab=duplicates and actions/contact_duplicates.php.
 */

require_once __DIR__ . '/contact_delete.php';

const DUP_MAX_BUCKET = 25;   // a value shared by more contacts than this is a placeholder (e.g. "n/a"), not a match
const DUP_MAX_MERGE  = 10;   // contacts merged at once
const DUP_STRONG     = ['email', 'phone', 'profile_id'];
const DUP_REASONS    = ['email' => 'Same email', 'phone' => 'Same phone', 'profile_id' => 'Same profile ID', 'name' => 'Same name'];

/** Tables whose rows move to the kept contact (contact_id column). */
const DUP_MOVE_TABLES = ['notes', 'calls', 'emails', 'links', 'files', 'ats_reports', 'tasks', 'notifications', 'custom_field_history'];

/**
 * Contact details that can be chosen when merging, in the order shown.
 * Columns missing from the live table are skipped.
 */
const DUP_FIELDS = [
    'name' => 'First name', 'surname' => 'Surname', 'profile_id' => 'Profile ID', 'email' => 'Email', 'phone' => 'Phone',
    'company' => 'Company', 'job_title' => 'Job title', 'address' => 'Address',
    'course' => 'Course', 'package' => 'Package', 'certificate' => 'Certificate', 'assigned_user' => 'Assigned user',
    'enrolled_date' => 'Enrolled date', 'start_date' => 'Start date', 'end_date' => 'Deadline',
    'guaranteed' => 'Guaranteed', 'placed_transitioned' => 'Placed', 'placement_date' => 'Placement date',
    'placed_company' => 'Placed company', 'placed_job_title' => 'Placed job title',
    'linkedin' => 'LinkedIn', 'github' => 'GitHub', 'portfolio' => 'Portfolio',
    'active' => 'Active', 'rr_received' => 'R&R received', 'opted_out' => 'Opted out', 'defaulter' => 'Defaulter',
    'NoContact' => 'No contact', 'refund_given' => 'Refund given', 'deadline_reached' => 'Deadline reached',
    'first_notice' => '1st notice', 'second_notice' => '2nd notice', 'third_notice' => '3rd notice',
    'Exams_Passed_Date' => 'Exam passed date', 'Payment_Missed' => 'Payment missed', 'Faild_Exam' => 'Failed exam',
    'Guarantee_Other_Reason' => 'Other reason',
];
const DUP_DATE_FIELDS = ['enrolled_date', 'start_date', 'end_date', 'placement_date', 'Exams_Passed_Date'];
const DUP_FLAG_FIELDS = ['guaranteed', 'active', 'rr_received', 'opted_out', 'defaulter', 'NoContact', 'refund_given',
    'deadline_reached', 'first_notice', 'second_notice', 'third_notice', 'Payment_Missed', 'Faild_Exam'];

function dup_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $ok = $conn->query("CREATE TABLE IF NOT EXISTS contact_duplicate_ignores (
        contact_a  INT         NOT NULL,
        contact_b  INT         NOT NULL,
        ignored_by VARCHAR(50) NOT NULL DEFAULT '',
        ignored_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (contact_a, contact_b)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ($ok === false) {
        throw new RuntimeException('duplicates: ' . $conn->error);
    }
    $done = true;
}

// ── Matching keys ─────────────────────────────────────────────

function dup_norm_email(?string $v): string
{
    $v = strtolower(trim((string) $v));
    return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : '';
}

/** Digits only, UK +44 / 0044 written as 0, at least 7 digits; compares the last 10. */
function dup_norm_phone(?string $v): string
{
    $d = preg_replace('/\D+/', '', (string) $v) ?? '';
    if (str_starts_with($d, '0044')) {
        $d = '0' . substr($d, 4);
    } elseif (str_starts_with($d, '44') && strlen($d) >= 12) {
        $d = '0' . substr($d, 2);
    }
    if (strlen($d) < 7 || preg_match('/^(\d)\1+$/', $d)) {
        return '';
    }
    return substr($d, -10);
}

function dup_norm_profile(?string $v): string
{
    $v = strtolower(preg_replace('/\s+/', '', (string) $v) ?? '');
    return in_array($v, ['', '-', '0', 'na', 'n/a', 'none', 'null', 'tbc', 'unknown'], true) ? '' : $v;
}

function dup_norm_name(?string $first, ?string $last): string
{
    $first = trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $first)) ?? '');
    $last = trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $last)) ?? '');
    return ($first === '' || $last === '') ? '' : $first . ' ' . $last;
}

/** @return array<string, string> key type => normalised value (only non-empty) */
function dup_keys(array $c): array
{
    return array_filter([
        'email'      => dup_norm_email($c['email'] ?? null),
        'phone'      => dup_norm_phone($c['phone'] ?? null),
        'profile_id' => dup_norm_profile($c['profile_id'] ?? null),
        'name'       => dup_norm_name($c['name'] ?? null, $c['surname'] ?? null),
    ], static fn($v) => $v !== '');
}

function dup_pair_key(int $a, int $b): string
{
    return min($a, $b) . '-' . max($a, $b);
}

/**
 * Group contacts that match. Pure function (tested without a database).
 *
 * @param array<int, array> $contacts rows with id, name, surname, email, phone, profile_id
 * @param array<string, true> $ignored pair keys (dup_pair_key) marked "not duplicates"
 * @return array<int, array{ids: int[], reasons: array<string, string[]>, strong: bool}>
 *         reasons: key type => the shared values; strong: matched on email, phone or profile ID
 */
function dup_find_groups(array $contacts, array $ignored = []): array
{
    $buckets = [];
    foreach ($contacts as $c) {
        foreach (dup_keys($c) as $type => $value) {
            $buckets[$type][$value][] = (int) $c['id'];
        }
    }

    $parent = [];
    $find = static function (int $x) use (&$parent, &$find): int {
        if (!isset($parent[$x]) || $parent[$x] === $x) {
            return $parent[$x] = $x;
        }
        return $parent[$x] = $find($parent[$x]);
    };
    $edges = []; // root-independent: [a, b, type, value]
    foreach ($buckets as $type => $values) {
        foreach ($values as $value => $ids) {
            $ids = array_values(array_unique($ids));
            $n = count($ids);
            if ($n < 2 || $n > DUP_MAX_BUCKET) {
                continue;
            }
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if (isset($ignored[dup_pair_key($ids[$i], $ids[$j])])) {
                        continue;
                    }
                    $edges[] = [$ids[$i], $ids[$j], $type, (string) $value];
                    $parent[$find($ids[$i])] = $find($ids[$j]);
                }
            }
        }
    }

    $groups = [];
    foreach ($edges as [$a, $b, $type, $value]) {
        $root = $find($a);
        $groups[$root]['ids'][$a] = $a;
        $groups[$root]['ids'][$b] = $b;
        $groups[$root]['reasons'][$type][$value] = $value;
    }
    $out = [];
    foreach ($groups as $g) {
        $ids = array_values($g['ids']);
        sort($ids);
        $reasons = [];
        foreach (array_keys(DUP_REASONS) as $type) {
            if (!empty($g['reasons'][$type])) {
                $reasons[$type] = array_values($g['reasons'][$type]);
            }
        }
        $out[] = [
            'ids'     => $ids,
            'reasons' => $reasons,
            'strong'  => (bool) array_intersect(array_keys($reasons), DUP_STRONG),
        ];
    }
    // Likely duplicates first, then the newest contacts first.
    usort($out, static fn($x, $y) => [$y['strong'], max($y['ids'])] <=> [$x['strong'], max($x['ids'])]);
    return $out;
}

/** @return array<string, true> */
function dup_ignored_pairs(mysqli $conn): array
{
    dup_ensure($conn);
    $res = $conn->query('SELECT contact_a, contact_b FROM contact_duplicate_ignores');
    $out = [];
    foreach ($res ? $res->fetch_all(MYSQLI_NUM) : [] as [$a, $b]) {
        $out[dup_pair_key((int) $a, (int) $b)] = true;
    }
    return $out;
}

/**
 * Duplicate groups with each contact's details and how much is linked to it.
 *
 * @return array<int, array{ids: int[], reasons: array, strong: bool, contacts: array<int, array>}>
 */
function dup_groups(mysqli $conn): array
{
    $res = $conn->query('SELECT * FROM contacts');
    $contacts = [];
    foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $row) {
        $contacts[(int) $row['id']] = $row;
    }
    $groups = dup_find_groups($contacts, dup_ignored_pairs($conn));
    if (!$groups) {
        return [];
    }
    $ids = array_merge(...array_column($groups, 'ids'));
    $counts = dup_linked_counts($conn, $ids);
    foreach ($groups as &$g) {
        foreach ($g['ids'] as $id) {
            $g['contacts'][$id] = $contacts[$id] + ['_linked' => $counts[$id] ?? []];
        }
    }
    unset($g);
    return $groups;
}

/**
 * How many notes, files, etc. each contact has.
 *
 * @param int[] $ids
 * @return array<int, array<string, int>> [contact id][table] => count
 */
function dup_linked_counts(mysqli $conn, array $ids): array
{
    $ids = contact_delete_ids($ids);
    $out = [];
    if (!$ids) {
        return $out;
    }
    foreach (['notes', 'files', 'calls', 'emails', 'links', 'tasks', 'ats_reports'] as $table) {
        if (!contact_delete_table_exists($conn, $table)) {
            continue;
        }
        $s = contact_delete_exec($conn, "SELECT contact_id, COUNT(*) FROM `$table` WHERE contact_id IN ({in}) GROUP BY contact_id", $ids);
        foreach ($s->get_result()->fetch_all(MYSQLI_NUM) as [$cid, $n]) {
            $out[(int) $cid][$table] = (int) $n;
        }
        $s->close();
    }
    return $out;
}

function dup_ignore(mysqli $conn, array $ids, string $username): int
{
    dup_ensure($conn);
    $ids = contact_delete_ids($ids);
    $n = 0;
    foreach ($ids as $i => $a) {
        foreach (array_slice($ids, $i + 1) as $b) {
            $lo = min($a, $b);
            $hi = max($a, $b);
            $s = contact_delete_exec($conn, 'INSERT IGNORE INTO contact_duplicate_ignores (contact_a, contact_b, ignored_by) VALUES (?, ?, ?)', [], 'iis', [$lo, $hi, $username]);
            $n += max(0, $s->affected_rows);
            $s->close();
        }
    }
    return $n;
}

// ── Merging ───────────────────────────────────────────────────

/** Merge-able columns that exist in the contacts table. */
function dup_fields(mysqli $conn): array
{
    $cols = contact_delete_columns($conn, 'contacts');
    return array_filter(DUP_FIELDS, static fn($col) => in_array($col, $cols, true), ARRAY_FILTER_USE_KEY);
}

function dup_blank($v): bool
{
    return $v === null || trim((string) $v) === '' || str_starts_with((string) $v, '0000-00-00');
}

/**
 * The value each detail gets when merging, before the boss changes anything:
 * the kept record's value, or the first other record's value when the kept one
 * is blank; for yes/no flags, Yes if any record says Yes.
 *
 * @param array<int, array> $contacts id => row, all in the group
 * @return array<string, int> column => contact id whose value is used
 */
function dup_default_choices(array $contacts, int $keepId, array $fields): array
{
    $choices = [];
    foreach (array_keys($fields) as $col) {
        $choices[$col] = $keepId;
        if (in_array($col, DUP_FLAG_FIELDS, true) && $col !== 'active') {
            if ((int) ($contacts[$keepId][$col] ?? 0) !== 1) {
                foreach ($contacts as $id => $c) {
                    if ((int) ($c[$col] ?? 0) === 1) {
                        $choices[$col] = (int) $id;
                        break;
                    }
                }
            }
            continue;
        }
        if (dup_blank($contacts[$keepId][$col] ?? null)) {
            foreach ($contacts as $id => $c) {
                if (!dup_blank($c[$col] ?? null)) {
                    $choices[$col] = (int) $id;
                    break;
                }
            }
        }
    }
    return $choices;
}

/**
 * Merge contacts into one.
 *
 * @param int[] $ids all contacts in the merge, including $keepId
 * @param array<string, int|string> $choices column => contact id whose value to keep (others: dup_default_choices)
 * @return array{kept: int, merged: int, names: string[]}
 */
function dup_merge(mysqli $conn, array $ids, int $keepId, array $choices, string $username): array
{
    $ids = contact_delete_ids($ids);
    if (!in_array($keepId, $ids, true) || count($ids) < 2) {
        throw new InvalidArgumentException('Choose the record to keep and at least one other.');
    }
    if (count($ids) > DUP_MAX_MERGE) {
        throw new InvalidArgumentException('Merge at most ' . DUP_MAX_MERGE . ' contacts at a time.');
    }
    $fields = dup_fields($conn);
    $moves = [];

    $conn->begin_transaction();
    try {
        $s = contact_delete_exec($conn, 'SELECT * FROM contacts WHERE id IN ({in}) FOR UPDATE', $ids);
        $contacts = [];
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $contacts[(int) $row['id']] = $row;
        }
        $s->close();
        if (count($contacts) !== count($ids)) {
            throw new InvalidArgumentException('One of these contacts no longer exists. Refresh the page.');
        }
        $others = array_values(array_diff($ids, [$keepId]));

        // 1. The kept record gets the chosen details.
        $use = dup_default_choices($contacts, $keepId, $fields);
        foreach ($choices as $col => $from) {
            if (isset($fields[$col]) && isset($contacts[(int) $from])) {
                $use[$col] = (int) $from;
            }
        }
        $set = [];
        $types = '';
        $params = [];
        foreach ($use as $col => $from) {
            if ($from === $keepId) {
                continue;
            }
            $set[] = "`$col` = ?";
            $types .= 's';
            $params[] = $contacts[$from][$col];
        }
        if ($set) {
            $types .= 'i';
            $params[] = $keepId;
            contact_delete_exec($conn, 'UPDATE contacts SET ' . implode(', ', $set) . ' WHERE id = ?', [], $types, $params)->close();
        }

        // 2. Everything linked to the other records moves to the kept one.
        foreach (DUP_MOVE_TABLES as $table) {
            if (contact_delete_table_exists($conn, $table)) {
                contact_delete_exec($conn, "UPDATE `$table` SET contact_id = ? WHERE contact_id IN ({in})", $others, 'i', [$keepId])->close();
            }
        }

        // 3. Workflow: a step done on any record is done on the kept one.
        if (contact_delete_table_exists($conn, 'workflow')) {
            $s = contact_delete_exec($conn, "SELECT DISTINCT step_name FROM workflow WHERE contact_id IN ({in}) AND status = 'complete'", $others);
            foreach (array_column($s->get_result()->fetch_all(MYSQLI_NUM), 0) as $step) {
                $u = contact_delete_exec($conn, "UPDATE workflow SET status = 'complete' WHERE contact_id = ? AND step_name = ?", [], 'is', [$keepId, $step]);
                $updated = $u->affected_rows;
                $u->close();
                if ($updated === 0) {
                    $c = contact_delete_exec($conn, 'SELECT COUNT(*) FROM workflow WHERE contact_id = ? AND step_name = ?', [], 'is', [$keepId, $step]);
                    $exists = (int) $c->get_result()->fetch_row()[0];
                    $c->close();
                    if ($exists === 0) {
                        contact_delete_exec($conn, "INSERT INTO workflow (contact_id, step_name, status) VALUES (?, ?, 'complete')", [], 'is', [$keepId, $step])->close();
                    }
                }
            }
            $s->close();
        }

        // 4. Custom fields: fill the kept record's blanks with the newest value from the others.
        if (contact_delete_table_exists($conn, 'custom_field_values')) {
            $s = contact_delete_exec($conn, "SELECT field_id, value, updated_by, updated_at FROM custom_field_values WHERE contact_id IN ({in}) AND value <> '' ORDER BY updated_at DESC", $others);
            $newest = [];
            foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $newest[(int) $row['field_id']] ??= $row;
            }
            $s->close();
            foreach ($newest as $fid => $row) {
                contact_delete_exec(
                    $conn,
                    "INSERT INTO custom_field_values (contact_id, field_id, value, updated_by, updated_at) VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        updated_by = IF(value = '', VALUES(updated_by), updated_by),
                        updated_at = IF(value = '', VALUES(updated_at), updated_at),
                        value      = IF(value = '', VALUES(value), value)",
                    [],
                    'iisss',
                    [$keepId, $fid, $row['value'], $row['updated_by'], $row['updated_at']]
                )->close();
            }
        }

        // 4b. Tags: the kept record gets every tag the others had (each tag once).
        if (contact_delete_table_exists($conn, 'contact_tags')) {
            contact_delete_exec(
                $conn,
                'INSERT IGNORE INTO contact_tags (contact_id, tag_id, added_by, added_at) SELECT ?, tag_id, added_by, added_at FROM contact_tags WHERE contact_id IN ({in})',
                $others,
                'i',
                [$keepId]
            )->close();
        }

        // 5. The other records (now with nothing linked) go to the recycle bin, marked as merged.
        $otherRows = array_map(static fn($id) => $contacts[$id], $others);
        $names = contact_delete_rows($conn, $otherRows, $username, $moves, ['merged_into' => $keepId]);

        // 6. Forget "not duplicates" choices about records that no longer exist.
        dup_ensure($conn);
        contact_delete_exec($conn, 'DELETE FROM contact_duplicate_ignores WHERE contact_a IN ({in})', $others)->close();
        contact_delete_exec($conn, 'DELETE FROM contact_duplicate_ignores WHERE contact_b IN ({in})', $others)->close();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    contact_bin_move_files($moves);

    return ['kept' => $keepId, 'merged' => count($names), 'names' => $names];
}

/** How a detail reads in the comparison. */
function dup_display(string $col, $value): string
{
    if (dup_blank($value)) {
        return '';
    }
    if (in_array($col, DUP_FLAG_FIELDS, true)) {
        return (int) $value === 1 ? 'Yes' : 'No';
    }
    if (in_array($col, DUP_DATE_FIELDS, true)) {
        $t = strtotime((string) $value);
        return $t ? date('j M Y', $t) : (string) $value;
    }
    return (string) $value;
}

// ── Page data ─────────────────────────────────────────────────

/** The record kept by default: the one with the most linked to it, then the oldest. */
function dup_default_keep(array $group): int
{
    $best = null;
    foreach ($group['contacts'] as $id => $c) {
        $score = array_sum($c['_linked'] ?? []);
        if ($best === null || $score > $best[1] || ($score === $best[1] && $id < $best[0])) {
            $best = [(int) $id, $score];
        }
    }
    return $best[0];
}

/** "3 notes, 1 file" */
function dup_linked_label(array $linked): string
{
    $words = ['notes' => ['note', 'notes'], 'files' => ['file', 'files'], 'calls' => ['call', 'calls'], 'emails' => ['email', 'emails'],
        'links' => ['job link', 'job links'], 'tasks' => ['task', 'tasks'], 'ats_reports' => ['ATS report', 'ATS reports']];
    $parts = [];
    foreach ($words as $table => [$one, $many]) {
        $n = (int) ($linked[$table] ?? 0);
        if ($n > 0) {
            $parts[] = $n . ' ' . ($n === 1 ? $one : $many);
        }
    }
    return $parts ? implode(', ', $parts) : 'Nothing linked';
}

/**
 * What the merge popup needs for one group (sent to assets/js/contact-duplicates.js).
 */
function dup_merge_payload(array $group, array $fields): array
{
    $contacts = $group['contacts'];
    $rows = [];
    $same = 0;
    foreach ($fields as $col => $label) {
        $values = [];
        foreach ($contacts as $id => $c) {
            $values[(int) $id] = dup_blank($c[$col] ?? null) ? '' : trim((string) $c[$col]);
        }
        if (count(array_unique(array_map('mb_strtolower', $values))) === 1) {
            $same++;
            continue;
        }
        $shown = [];
        foreach ($contacts as $id => $c) {
            $shown[(string) $id] = dup_display($col, $c[$col] ?? null);
        }
        $rows[] = ['col' => $col, 'label' => $label, 'values' => $shown];
    }
    $defaults = [];
    foreach (array_keys($contacts) as $keep) {
        $all = dup_default_choices($contacts, (int) $keep, $fields);
        $defaults[(string) $keep] = array_intersect_key($all, array_flip(array_column($rows, 'col')));
    }
    $people = [];
    foreach ($contacts as $id => $c) {
        $people[] = [
            'id'      => (int) $id,
            'name'    => trim(($c['name'] ?? '') . ' ' . ($c['surname'] ?? '')) ?: 'Contact #' . $id,
            'added'   => !empty($c['created_at']) ? date('j M Y', strtotime((string) $c['created_at'])) : '',
            'linked'  => dup_linked_label($c['_linked'] ?? []),
        ];
    }
    return [
        'ids'      => array_map('intval', $group['ids']),
        'keep'     => dup_default_keep($group),
        'people'   => $people,
        'rows'     => $rows,
        'same'     => $same,
        'defaults' => $defaults,
    ];
}
