<?php
/**
 * Tags: coloured labels on students ("VIP", "Needs CV help", "Referral").
 *
 * The boss creates them in Settings → Lists & tags (crm_list_items, list
 * "tag", see includes/crm_lists.php). contact_tags links students to tags.
 * Tags show on the student page and in the Contacts table, and Contacts can
 * be filtered by one. A hidden tag stays on students but isn't shown or
 * offered until shown again.
 *
 * Who can tag: the boss, managers and developers on any student; staff on
 * their own students. Bulk add/remove from Contacts is boss only.
 */

require_once __DIR__ . '/crm_lists.php';

function tags_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    crm_lists_ensure($conn);
    $sql = "CREATE TABLE IF NOT EXISTS contact_tags (
        contact_id INT         NOT NULL,
        tag_id     INT         NOT NULL,
        added_by   VARCHAR(50) NOT NULL DEFAULT '',
        added_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (contact_id, tag_id),
        KEY idx_contact_tags_tag (tag_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if ($conn->query($sql) === false) {
        throw new RuntimeException('tags: ' . $conn->error);
    }
    $done = true;
}

/** Shown tags, keyed by id. */
function tags_all(mysqli $conn, bool $includeHidden = false): array
{
    $out = [];
    foreach (crm_list_items($conn, 'tag', $includeHidden) as $t) {
        if ($t['id'] > 0) {
            $out[$t['id']] = $t;
        }
    }
    return $out;
}

/**
 * Tag ids per student.
 *
 * @param int[] $contactIds
 * @return array<int, int[]>
 */
function tags_for_contacts(mysqli $conn, array $contactIds): array
{
    tags_ensure($conn);
    $out = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $contactIds))), 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = crm_lists_exec($conn, "SELECT contact_id, tag_id FROM contact_tags WHERE contact_id IN ($marks)", str_repeat('i', count($chunk)), $chunk);
        foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$cid, $tid]) {
            $out[(int) $cid][] = (int) $tid;
        }
        $stmt->close();
    }
    return $out;
}

/** Can this user change a student's tags? */
function tags_can_edit(string $role, string $username, array $contact): bool
{
    $role = strtolower($role);
    if (in_array($role, ['boss', 'manager', 'developer'], true)) {
        return true;
    }
    return $role === 'staff' && $username !== '' && (string) ($contact['assigned_user'] ?? '') === $username;
}

/**
 * Set a student's shown tags to exactly $tagIds. Hidden tags already on the
 * student are kept (they can't be seen or changed here).
 *
 * @return array{added: int[], removed: int[]}
 */
function tags_set_for_contact(mysqli $conn, int $contactId, array $tagIds, string $username): array
{
    tags_ensure($conn);
    $shown = tags_all($conn);
    $want = array_values(array_unique(array_filter(array_map('intval', $tagIds), static fn($id) => isset($shown[$id]))));
    $have = array_values(array_filter(tags_for_contacts($conn, [$contactId])[$contactId] ?? [], static fn($id) => isset($shown[$id])));
    $add = array_values(array_diff($want, $have));
    $remove = array_values(array_diff($have, $want));
    $conn->begin_transaction();
    try {
        foreach ($add as $tid) {
            crm_lists_exec($conn, 'INSERT IGNORE INTO contact_tags (contact_id, tag_id, added_by) VALUES (?, ?, ?)', 'iis', [$contactId, $tid, $username])->close();
        }
        foreach ($remove as $tid) {
            crm_lists_exec($conn, 'DELETE FROM contact_tags WHERE contact_id = ? AND tag_id = ?', 'ii', [$contactId, $tid])->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return ['added' => $add, 'removed' => $remove];
}

/**
 * Add or remove one tag on many students (boss, from Contacts).
 *
 * @return int how many students changed
 */
function tags_bulk(mysqli $conn, int $tagId, array $contactIds, bool $add, string $username): int
{
    tags_ensure($conn);
    $ids = array_values(array_unique(array_filter(array_map('intval', $contactIds), static fn($i) => $i > 0)));
    if (count($ids) > 500) {
        throw new LengthException('You can change at most 500 students at once.');
    }
    $changed = 0;
    $conn->begin_transaction();
    try {
        foreach ($ids as $cid) {
            $stmt = $add
                ? crm_lists_exec($conn, 'INSERT IGNORE INTO contact_tags (contact_id, tag_id, added_by) SELECT id, ?, ? FROM contacts WHERE id = ?', 'isi', [$tagId, $username, $cid])
                : crm_lists_exec($conn, 'DELETE FROM contact_tags WHERE contact_id = ? AND tag_id = ?', 'ii', [$cid, $tagId]);
            $changed += max(0, $stmt->affected_rows);
            $stmt->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return $changed;
}

/** How many students have each tag. */
function tags_usage(mysqli $conn): array
{
    tags_ensure($conn);
    $res = $conn->query('SELECT tag_id, COUNT(*) FROM contact_tags GROUP BY tag_id');
    $out = [];
    foreach ($res ? $res->fetch_all(MYSQLI_NUM) : [] as [$tid, $n]) {
        $out[(int) $tid] = (int) $n;
    }
    return $out;
}

/** Chips for a student's tags (shown tags only, in list order). */
function tags_chips(array $tagIds, array $tags): string
{
    $out = '';
    foreach ($tags as $id => $t) {
        if (in_array($id, $tagIds, true)) {
            $out .= crm_chip($t['value'], $t['colour'], 'crm-chip--tag');
        }
    }
    return $out;
}

/** SQL for the Contacts filter: students with this tag. */
function tags_filter_sql(int $tagId, string $contactIdColumn = 'contacts.id'): array
{
    if ($tagId <= 0 || !preg_match('/^[a-z_.]+$/i', $contactIdColumn)) {
        return ['', '', []];
    }
    return ["EXISTS (SELECT 1 FROM contact_tags ct WHERE ct.contact_id = $contactIdColumn AND ct.tag_id = ?)", 'i', [$tagId]];
}
