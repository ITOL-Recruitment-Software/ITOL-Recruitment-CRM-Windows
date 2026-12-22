<?php
/**
 * Deleting contacts (boss only), used by actions/delete_contacts.php.
 *
 * A contact's own records go with it: notes, calls, emails, links, workflow
 * steps, ATS reports, alerts about it, and uploaded files (rows and the files
 * on disk). Tasks are kept for the staff who own them; they just stop
 * pointing at the deleted student.
 */

require_once __DIR__ . '/uploads.php';

const CONTACT_DELETE_MAX = 500;

/** Tables whose rows belong to one contact through a contact_id column. */
const CONTACT_DELETE_CHILD_TABLES = ['notes', 'calls', 'emails', 'links', 'workflow', 'ats_reports', 'notifications'];

/**
 * Clean list of contact ids from user input: positive integers, no repeats.
 *
 * @param mixed $raw
 * @return int[]
 */
function contact_delete_ids($raw): array
{
    if (!is_array($raw)) {
        $raw = is_string($raw) ? explode(',', $raw) : [];
    }
    $ids = [];
    foreach ($raw as $value) {
        if (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) {
            $id = (int) $value;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
    }
    return array_values($ids);
}

function contact_delete_table_exists(mysqli $conn, string $table): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $found = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $found;
}

/** Run a statement with one "IN (?, ?, …)" list of ids. */
function contact_delete_exec(mysqli $conn, string $sqlWithIn, array $ids): mysqli_stmt
{
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare(str_replace('{in}', $marks, $sqlWithIn));
    // Errors must stop the delete even where mysqli is set not to throw.
    if ($stmt === false) {
        throw new RuntimeException('prepare failed: ' . $conn->error);
    }
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('query failed: ' . $error);
    }
    return $stmt;
}

/**
 * Delete the contacts. Returns ['deleted' => n, 'names' => [...]] and throws on
 * a database error (nothing is deleted then).
 *
 * @param int[] $ids
 */
function contact_delete_many(mysqli $conn, array $ids): array
{
    $ids = contact_delete_ids($ids);
    if ($ids === []) {
        return ['deleted' => 0, 'names' => []];
    }

    $stmt = contact_delete_exec($conn, 'SELECT id, TRIM(CONCAT(COALESCE(name, ""), " ", COALESCE(surname, ""))) AS full_name FROM contacts WHERE id IN ({in})', $ids);
    $names = [];
    $found = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $found[] = (int) $row['id'];
        $names[] = (string) $row['full_name'];
    }
    $stmt->close();
    if ($found === []) {
        return ['deleted' => 0, 'names' => []];
    }

    $paths = [];
    $conn->begin_transaction();
    try {
        if (contact_delete_table_exists($conn, 'files')) {
            $stmt = contact_delete_exec($conn, 'SELECT file_path FROM files WHERE contact_id IN ({in})', $found);
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $paths[] = (string) $row['file_path'];
            }
            $stmt->close();
            contact_delete_exec($conn, 'DELETE FROM files WHERE contact_id IN ({in})', $found)->close();
        }
        foreach (CONTACT_DELETE_CHILD_TABLES as $table) {
            if (contact_delete_table_exists($conn, $table)) {
                contact_delete_exec($conn, "DELETE FROM `$table` WHERE contact_id IN ({in})", $found)->close();
            }
        }
        if (contact_delete_table_exists($conn, 'tasks')) {
            contact_delete_exec($conn, 'UPDATE tasks SET contact_id = NULL WHERE contact_id IN ({in})', $found)->close();
        }
        $stmt = contact_delete_exec($conn, 'DELETE FROM contacts WHERE id IN ({in})', $found);
        $deleted = $stmt->affected_rows;
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    // Files on disk go only once the database change has been saved.
    foreach ($paths as $stored) {
        $physical = crm_upload_physical_path($stored);
        if ($physical !== null && !@unlink($physical)) {
            error_log('delete_contacts: could not remove ' . $physical);
        }
    }

    return ['deleted' => $deleted, 'names' => $names];
}
