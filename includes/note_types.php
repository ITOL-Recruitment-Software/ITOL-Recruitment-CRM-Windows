<?php
/**
 * Note types: "Call", "Email sent", "Interview feedback", "Complaint"…
 *
 * The boss sets them in Settings → Lists & tags (crm_list_items, list
 * "note_type", see includes/crm_lists.php), each with a colour. Staff choose
 * one when adding a note (optional). note_type_links stores the type of a
 * note, so the notes table itself is not changed; notes written before, or
 * without a type, simply have none. Reports count notes by type.
 */

require_once __DIR__ . '/crm_lists.php';

function note_types_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    crm_lists_ensure($conn);
    $sql = "CREATE TABLE IF NOT EXISTS note_type_links (
        note_id INT NOT NULL PRIMARY KEY,
        type_id INT NOT NULL,
        KEY idx_note_type_links_type (type_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if ($conn->query($sql) === false) {
        throw new RuntimeException('note types: ' . $conn->error);
    }
    $done = true;
}

/** Note types keyed by id. */
function note_types_all(mysqli $conn, bool $includeHidden = false): array
{
    $out = [];
    foreach (crm_list_items($conn, 'note_type', $includeHidden) as $t) {
        if ($t['id'] > 0) {
            $out[$t['id']] = $t;
        }
    }
    return $out;
}

/** Record a note's type (0 = none). Only shown types are accepted. */
function note_type_set(mysqli $conn, int $noteId, int $typeId): bool
{
    note_types_ensure($conn);
    if ($typeId <= 0) {
        crm_lists_exec($conn, 'DELETE FROM note_type_links WHERE note_id = ?', 'i', [$noteId])->close();
        return true;
    }
    if (!isset(note_types_all($conn)[$typeId])) {
        return false;
    }
    crm_lists_exec($conn, 'INSERT INTO note_type_links (note_id, type_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE type_id = VALUES(type_id)', 'ii', [$noteId, $typeId])->close();
    return true;
}

/**
 * Types of many notes.
 *
 * @param int[] $noteIds
 * @return array<int, int> note id => type id
 */
function note_types_for_notes(mysqli $conn, array $noteIds): array
{
    note_types_ensure($conn);
    $out = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $noteIds))), 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = crm_lists_exec($conn, "SELECT note_id, type_id FROM note_type_links WHERE note_id IN ($marks)", str_repeat('i', count($chunk)), $chunk);
        foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$nid, $tid]) {
            $out[(int) $nid] = (int) $tid;
        }
        $stmt->close();
    }
    return $out;
}

/** Forget a deleted note's type. */
function note_type_forget(mysqli $conn, int $noteId): void
{
    note_types_ensure($conn);
    crm_lists_exec($conn, 'DELETE FROM note_type_links WHERE note_id = ?', 'i', [$noteId])->close();
}

/**
 * Notes by type for Reports, within the report's filters (the students it
 * covers) and an optional date range on the note date.
 *
 * @param array{sql:string,types:string,params:array} $where rp_where(…, 'c', 'none')
 * @return array<int, array{id:int, name:string, colour:string, total:int, month:int}> id 0 = no type
 */
function note_types_report(mysqli $conn, array $where, string $from = '', string $to = '', ?string $today = null): array
{
    note_types_ensure($conn);
    $monthStart = date('Y-m-01', strtotime($today ?? 'today'));
    $sql = "SELECT COALESCE(l.type_id, 0) AS type_id,
                   COUNT(*) AS total,
                   SUM(n.`date` >= ?) AS month
              FROM notes n
              JOIN contacts c ON c.id = n.contact_id
         LEFT JOIN note_type_links l ON l.note_id = n.id
             WHERE {$where['sql']}";
    $types = 's' . $where['types'];
    $params = array_merge([$monthStart], $where['params']);
    if ($from !== '') {
        $sql .= ' AND n.`date` >= ?';
        $types .= 's';
        $params[] = $from . ' 00:00:00';
    }
    if ($to !== '') {
        $sql .= ' AND n.`date` <= ?';
        $types .= 's';
        $params[] = $to . ' 23:59:59';
    }
    $stmt = crm_lists_exec($conn, $sql . ' GROUP BY COALESCE(l.type_id, 0)', $types, $params);
    $counts = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $counts[(int) $r['type_id']] = ['total' => (int) $r['total'], 'month' => (int) $r['month']];
    }
    $stmt->close();
    $out = [];
    foreach (note_types_all($conn, true) as $id => $t) {
        if (!$t['active'] && !isset($counts[$id])) {
            continue;
        }
        $out[] = ['id' => $id, 'name' => $t['value'], 'colour' => $t['colour'], 'total' => $counts[$id]['total'] ?? 0, 'month' => $counts[$id]['month'] ?? 0];
    }
    // Notes whose type was removed count as "No type".
    $other = ['total' => 0, 'month' => 0];
    foreach ($counts as $id => $c) {
        if ($id === 0 || !in_array($id, array_column($out, 'id'), true)) {
            $other['total'] += $c['total'];
            $other['month'] += $c['month'];
        }
    }
    $out[] = ['id' => 0, 'name' => 'No type', 'colour' => '', 'total' => $other['total'], 'month' => $other['month']];
    return $out;
}
