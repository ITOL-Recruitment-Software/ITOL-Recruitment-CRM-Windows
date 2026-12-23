<?php
/**
 * Deleting contacts, with a recycle bin (boss only). Used by
 * actions/delete_contacts.php and actions/contact_bin.php.
 *
 * Deleting a contact moves it to the bin (table contact_bin):
 *  - the contact's row and its own records (notes, calls, emails, links,
 *    workflow steps, ATS reports, file records) are saved in the bin entry
 *    as JSON and removed from their tables, so no other page shows them;
 *  - its uploaded files are moved to actions/uploads/.bin/<key>/ (the
 *    uploads folder's .htaccess keeps them private);
 *  - tasks about it are kept and lose the link; restoring links them again;
 *  - alerts about it are deleted and don't come back.
 *
 * Restoring puts everything back with the same contact id. Entries older than
 * CONTACT_BIN_DAYS are removed for good the next time the bin is used
 * (contact_bin_purge_expired()).
 */

require_once __DIR__ . '/uploads.php';

const CONTACT_DELETE_MAX = 500;
const CONTACT_BIN_DAYS = 30;

/** Tables whose rows belong to one contact (contact_id) and come back on restore. */
const CONTACT_DELETE_CHILD_TABLES = ['notes', 'calls', 'emails', 'links', 'workflow', 'ats_reports', 'custom_field_values', 'custom_field_history', 'contact_tags'];

/** Tables whose rows about a contact are simply deleted. */
const CONTACT_DELETE_DROP_TABLES = ['notifications'];

/**
 * Clean list of ids from user input: positive integers, no repeats.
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

/** @return string[] the table's column names */
function contact_delete_columns(mysqli $conn, string $table): array
{
    $stmt = $conn->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $cols = array_column($stmt->get_result()->fetch_all(MYSQLI_NUM), 0);
    $stmt->close();
    return $cols;
}

/** Run a statement; "{in}" is replaced by one "?" per id. Throws on any error. */
function contact_delete_exec(mysqli $conn, string $sql, array $ids = [], string $types = '', array $params = []): mysqli_stmt
{
    if (str_contains($sql, '{in}')) {
        $sql = str_replace('{in}', implode(',', array_fill(0, count($ids), '?')), $sql);
        $types .= str_repeat('i', count($ids));
        $params = array_merge($params, $ids);
    }
    $stmt = $conn->prepare($sql);
    // Errors must stop the change even where mysqli is set not to throw.
    if ($stmt === false) {
        throw new RuntimeException('prepare failed: ' . $conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('query failed: ' . $error);
    }
    return $stmt;
}

/** Insert one row, keeping only the columns the table has now. */
function contact_delete_insert(mysqli $conn, string $table, array $row, array $columns): void
{
    $row = array_intersect_key($row, array_flip($columns));
    if ($row === []) {
        return;
    }
    $names = '`' . implode('`,`', array_keys($row)) . '`';
    $marks = implode(',', array_fill(0, count($row), '?'));
    contact_delete_exec($conn, "INSERT INTO `$table` ($names) VALUES ($marks)", [], str_repeat('s', count($row)), array_map(
        static fn($v) => $v === null ? null : (string) $v,
        array_values($row)
    ))->close();
}

function contact_bin_ensure(mysqli $conn): void
{
    $ok = $conn->query("CREATE TABLE IF NOT EXISTS contact_bin (
        id            INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
        contact_id    INT          NOT NULL,
        full_name     VARCHAR(255) NOT NULL DEFAULT '',
        profile_id    VARCHAR(100) NOT NULL DEFAULT '',
        course        VARCHAR(100) NOT NULL DEFAULT '',
        assigned_user VARCHAR(100) NOT NULL DEFAULT '',
        deleted_by    VARCHAR(50)  NOT NULL DEFAULT '',
        deleted_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        files_key     CHAR(16)     NOT NULL,
        data          LONGTEXT     NOT NULL,
        KEY idx_contact_bin_deleted (deleted_at),
        KEY idx_contact_bin_contact (contact_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ($ok === false) {
        throw new RuntimeException('could not create contact_bin: ' . $conn->error);
    }
}

/** Folder for one bin entry's files, inside the private uploads folder. */
function contact_bin_dir(string $key): string
{
    if (!preg_match('/^[0-9a-f]{16}$/', $key)) {
        throw new InvalidArgumentException('bad bin key');
    }
    return CRM_ROOT . '/actions/uploads/.bin/' . $key;
}

/** Path relative to CRM_ROOT, or null if it isn't inside it. */
function contact_bin_rel(string $absolute): ?string
{
    $root = rtrim((string) realpath(CRM_ROOT), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    return str_starts_with($absolute, $root) ? str_replace('\\', '/', substr($absolute, strlen($root))) : null;
}

/** Absolute path for a stored relative path, only inside the uploads folders. */
function contact_bin_abs(?string $rel): ?string
{
    if ($rel === null || $rel === '' || str_contains($rel, "\0") || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
        return null;
    }
    if (!str_starts_with($rel, 'actions/uploads/') && !str_starts_with($rel, 'uploads/')) {
        return null;
    }
    return CRM_ROOT . '/' . $rel;
}

function contact_bin_remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . '/' . $name;
        is_dir($path) && !is_link($path) ? contact_bin_remove_dir($path) : @unlink($path);
    }
    @rmdir($dir);
}

/**
 * Move contacts to the recycle bin. Returns ['deleted' => n, 'names' => [...]]
 * and throws on a database error (nothing changes then).
 *
 * @param int[] $ids
 */
function contact_delete_many(mysqli $conn, array $ids, string $deletedBy = ''): array
{
    $ids = contact_delete_ids($ids);
    if ($ids === []) {
        return ['deleted' => 0, 'names' => []];
    }
    contact_bin_ensure($conn);

    $stmt = contact_delete_exec($conn, 'SELECT * FROM contacts WHERE id IN ({in})', $ids);
    $contacts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if ($contacts === []) {
        return ['deleted' => 0, 'names' => []];
    }

    $moves = []; // [from, to] once the database change is saved
    $conn->begin_transaction();
    try {
        $names = contact_delete_rows($conn, $contacts, $deletedBy, $moves);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    contact_bin_move_files($moves);

    return ['deleted' => count($names), 'names' => $names];
}

/**
 * Save each contact (with its child rows, files and task links) to the bin and
 * delete it. Runs inside the caller's transaction; the files to move are added
 * to $moves, for contact_bin_move_files() once the transaction is committed.
 * $extra is stored with each bin entry (e.g. ['merged_into' => 12]).
 *
 * @param array<int, array> $contacts full contacts rows
 * @return string[] names
 */
function contact_delete_rows(mysqli $conn, array $contacts, string $deletedBy, array &$moves, array $extra = []): array
{
    contact_bin_ensure($conn);
    $childTables = array_values(array_filter(CONTACT_DELETE_CHILD_TABLES, static fn($t) => contact_delete_table_exists($conn, $t)));
    $dropTables  = array_values(array_filter(CONTACT_DELETE_DROP_TABLES, static fn($t) => contact_delete_table_exists($conn, $t)));
    $hasFiles    = contact_delete_table_exists($conn, 'files');
    $hasTasks    = contact_delete_table_exists($conn, 'tasks');

    $names = [];
    foreach ($contacts as $contact) {
        $id = (int) $contact['id'];
        $key = bin2hex(random_bytes(8));
        $data = ['contact' => $contact, 'children' => [], 'files' => [], 'tasks' => []] + $extra;

        foreach ($childTables as $table) {
            $s = contact_delete_exec($conn, "SELECT * FROM `$table` WHERE contact_id = ?", [], 'i', [$id]);
            $data['children'][$table] = $s->get_result()->fetch_all(MYSQLI_ASSOC);
            $s->close();
            contact_delete_exec($conn, "DELETE FROM `$table` WHERE contact_id = ?", [], 'i', [$id])->close();
        }
        if ($hasFiles) {
            $s = contact_delete_exec($conn, 'SELECT * FROM files WHERE contact_id = ?', [], 'i', [$id]);
            foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $n => $file) {
                $physical = crm_upload_physical_path((string) ($file['file_path'] ?? ''));
                $from = $physical !== null ? contact_bin_rel($physical) : null;
                $to = null;
                if ($from !== null) {
                    $to = 'actions/uploads/.bin/' . $key . '/' . $n . '-' . basename($physical);
                    $moves[] = [$physical, CRM_ROOT . '/' . $to];
                }
                $data['files'][] = ['row' => $file, 'from' => $from, 'to' => $to];
            }
            $s->close();
            contact_delete_exec($conn, 'DELETE FROM files WHERE contact_id = ?', [], 'i', [$id])->close();
        }
        if ($hasTasks) {
            $s = contact_delete_exec($conn, 'SELECT id FROM tasks WHERE contact_id = ?', [], 'i', [$id]);
            $data['tasks'] = array_map('intval', array_column($s->get_result()->fetch_all(MYSQLI_NUM), 0));
            $s->close();
            contact_delete_exec($conn, 'UPDATE tasks SET contact_id = NULL WHERE contact_id = ?', [], 'i', [$id])->close();
        }
        foreach ($dropTables as $table) {
            contact_delete_exec($conn, "DELETE FROM `$table` WHERE contact_id = ?", [], 'i', [$id])->close();
        }

        $json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('could not save contact ' . $id . ' to the bin');
        }
        $name = trim(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? ''));
        contact_delete_exec(
            $conn,
            'INSERT INTO contact_bin (contact_id, full_name, profile_id, course, assigned_user, deleted_by, files_key, data) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [],
            'isssssss',
            [$id, $name, (string) ($contact['profile_id'] ?? ''), (string) ($contact['course'] ?? ''),
             (string) ($contact['assigned_user'] ?? ''), $deletedBy, $key, $json]
        )->close();
        contact_delete_exec($conn, 'DELETE FROM contacts WHERE id = ?', [], 'i', [$id])->close();
        $names[] = $name;
    }
    return $names;
}

/** Move deleted contacts' files into the bin, once the database change is saved. */
function contact_bin_move_files(array $moves): void
{
    foreach ($moves as [$from, $to]) {
        if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0750, true) || !@rename($from, $to)) {
            error_log('contact bin: could not move ' . $from . ' into the bin');
        }
    }
}

/**
 * Entries in the bin, newest first.
 *
 * @return array<int, array<string, mixed>>
 */
function contact_bin_list(mysqli $conn): array
{
    contact_bin_ensure($conn);
    // merged_into: set when the contact was merged into another (includes/contact_duplicates.php).
    $res = $conn->query('SELECT id, contact_id, full_name, profile_id, course, assigned_user, deleted_by, deleted_at,
            CAST(JSON_UNQUOTE(JSON_EXTRACT(data, \'$.merged_into\')) AS UNSIGNED) AS merged_into,
            GREATEST(0, ' . CONTACT_BIN_DAYS . ' - DATEDIFF(NOW(), deleted_at)) AS days_left
        FROM contact_bin ORDER BY deleted_at DESC, id DESC');
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function contact_bin_count(mysqli $conn): int
{
    contact_bin_ensure($conn);
    $res = $conn->query('SELECT COUNT(*) FROM contact_bin');
    return $res ? (int) $res->fetch_row()[0] : 0;
}

/**
 * Restore bin entries. Returns ['restored' => n, 'names' => [...], 'skipped' => [...]].
 * An entry is skipped (and stays in the bin) if its contact id is in use again.
 *
 * @param int[] $binIds
 */
function contact_bin_restore(mysqli $conn, array $binIds): array
{
    $binIds = contact_delete_ids($binIds);
    $out = ['restored' => 0, 'names' => [], 'skipped' => []];
    if ($binIds === []) {
        return $out;
    }
    contact_bin_ensure($conn);
    $stmt = contact_delete_exec($conn, 'SELECT * FROM contact_bin WHERE id IN ({in})', $binIds);
    $entries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $contactCols = contact_delete_columns($conn, 'contacts');
    $columns = [];
    $moves = [];
    $emptyDirs = [];
    $conn->begin_transaction();
    try {
        foreach ($entries as $entry) {
            $data = json_decode((string) $entry['data'], true);
            $contactId = (int) $entry['contact_id'];
            $s = contact_delete_exec($conn, 'SELECT 1 FROM contacts WHERE id = ?', [], 'i', [$contactId]);
            $taken = (bool) $s->get_result()->fetch_row();
            $s->close();
            if (!is_array($data) || !is_array($data['contact'] ?? null) || $taken) {
                $out['skipped'][] = (string) $entry['full_name'];
                continue;
            }

            contact_delete_insert($conn, 'contacts', $data['contact'], $contactCols);
            foreach (($data['children'] ?? []) as $table => $rows) {
                if (!in_array($table, CONTACT_DELETE_CHILD_TABLES, true) || !contact_delete_table_exists($conn, $table)) {
                    continue;
                }
                $columns[$table] ??= contact_delete_columns($conn, $table);
                foreach ((array) $rows as $row) {
                    unset($row['id']); // new row ids; nothing else points at them
                    $row['contact_id'] = $contactId;
                    contact_delete_insert($conn, $table, $row, $columns[$table]);
                }
            }
            if (($data['files'] ?? []) !== [] && contact_delete_table_exists($conn, 'files')) {
                $columns['files'] ??= contact_delete_columns($conn, 'files');
                foreach ($data['files'] as $file) {
                    $row = (array) ($file['row'] ?? []);
                    unset($row['id']);
                    $row['contact_id'] = $contactId;
                    contact_delete_insert($conn, 'files', $row, $columns['files']);
                    $from = contact_bin_abs($file['to'] ?? null);
                    $to = contact_bin_abs($file['from'] ?? null);
                    if ($from !== null && $to !== null) {
                        $moves[] = [$from, $to];
                    }
                }
            }
            $taskIds = contact_delete_ids($data['tasks'] ?? []);
            if ($taskIds !== [] && contact_delete_table_exists($conn, 'tasks')) {
                contact_delete_exec($conn, 'UPDATE tasks SET contact_id = ? WHERE contact_id IS NULL AND id IN ({in})', $taskIds, 'i', [$contactId])->close();
            }
            contact_delete_exec($conn, 'DELETE FROM contact_bin WHERE id = ?', [], 'i', [(int) $entry['id']])->close();
            $emptyDirs[] = (string) $entry['files_key'];
            $out['restored']++;
            $out['names'][] = (string) $entry['full_name'];
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    foreach ($moves as [$from, $to]) {
        if (!is_file($from)) {
            continue;
        }
        if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0750, true) || !@rename($from, $to)) {
            error_log('contact bin: could not move ' . $from . ' back');
        }
    }
    foreach ($emptyDirs as $key) {
        if (preg_match('/^[0-9a-f]{16}$/', $key)) {
            @rmdir(contact_bin_dir($key));
        }
    }
    return $out;
}

/**
 * Remove bin entries for good, with their files. Returns how many.
 *
 * @param int[] $binIds
 */
function contact_bin_purge(mysqli $conn, array $binIds): int
{
    $binIds = contact_delete_ids($binIds);
    if ($binIds === []) {
        return 0;
    }
    contact_bin_ensure($conn);
    $stmt = contact_delete_exec($conn, 'SELECT id, files_key FROM contact_bin WHERE id IN ({in})', $binIds);
    $entries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if ($entries === []) {
        return 0;
    }
    $stmt = contact_delete_exec($conn, 'DELETE FROM contact_bin WHERE id IN ({in})', array_map('intval', array_column($entries, 'id')));
    $removed = $stmt->affected_rows;
    $stmt->close();
    foreach ($entries as $entry) {
        if (preg_match('/^[0-9a-f]{16}$/', (string) $entry['files_key'])) {
            contact_bin_remove_dir(contact_bin_dir((string) $entry['files_key']));
        }
    }
    return $removed;
}

/** Remove entries that have been in the bin longer than CONTACT_BIN_DAYS. */
function contact_bin_purge_expired(mysqli $conn): int
{
    contact_bin_ensure($conn);
    $res = $conn->query('SELECT id FROM contact_bin WHERE deleted_at < NOW() - INTERVAL ' . CONTACT_BIN_DAYS . ' DAY');
    $ids = $res ? array_map('intval', array_column($res->fetch_all(MYSQLI_NUM), 0)) : [];
    return contact_bin_purge($conn, $ids);
}
