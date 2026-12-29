<?php
/**
 * Files attached to support tickets: screen recordings from the Windows app
 * (Help → Record a problem), and the app's recent log as a text file. Stored privately like candidate files, in
 * actions/uploads/support/ (no direct URL: actions/uploads/.htaccess denies
 * everything), and only served by actions/support_attachment.php to the
 * ticket's owner and bosses.
 *
 * Uploaded in pieces (process_support.php attach_start / attach_chunk /
 * attach_finish), so the server's upload size limit doesn't matter.
 * Table support_attachments, created when first needed (or by
 * database/migrations/2027_01_06_support_attachments.sql).
 */
declare(strict_types=1);

const SA_MAX_BYTES = 60 * 1024 * 1024;   // one recording, about 2 minutes
const SA_CHUNK_MAX = 2 * 1024 * 1024;    // one piece
const SA_LOG_MAX_BYTES = 512 * 1024;     // the app log sent with a recording
const SA_TYPES = [                       // mime => file extension
    'video/webm' => 'webm',
    'video/mp4'  => 'mp4',
    'text/plain' => 'txt',
];
const SA_NAME_MAX = 120;

function sa_dir(): string
{
    return dirname(__DIR__) . '/actions/uploads/support';
}

function sa_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->query("CREATE TABLE IF NOT EXISTS support_attachments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ticket_id INT NOT NULL,
        username VARCHAR(50) NOT NULL,
        file_name VARCHAR(150) NOT NULL,
        stored_name VARCHAR(80) NOT NULL,
        mime VARCHAR(40) NOT NULL,
        size_bytes INT NOT NULL DEFAULT 0,
        expected_bytes INT NOT NULL DEFAULT 0,
        duration_sec INT NULL DEFAULT NULL,
        complete TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_support_attachments_ticket (ticket_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function sa_table_ready(mysqli $conn): bool
{
    $r = $conn->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'support_attachments'");
    return $r && $r->num_rows > 0;
}

/** Plain, safe file name for showing and downloading. */
function sa_clean_name(string $name, string $ext): string
{
    $base = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', basename(str_replace('\\', '/', $name)));
    $base = preg_replace('/[^A-Za-z0-9 _.\-()]+/', '', (string) $base);
    $base = trim(preg_replace('/\s+/', ' ', (string) $base), ' .-');
    if ($base === '') {
        $base = $ext === 'txt' ? 'App log' : 'Screen recording';
    }
    return mb_substr($base, 0, SA_NAME_MAX - 6) . '.' . $ext;
}

/**
 * Check a new upload. Returns [values, error]: values has mime, ext, file_name, expected, duration.
 */
function sa_validate_start(array $in): array
{
    $mime = strtolower(trim((string) ($in['mime'] ?? '')));
    $mime = explode(';', $mime)[0];
    if (!isset(SA_TYPES[$mime])) {
        return [null, 'Only screen recordings (WebM or MP4 video) and app logs can be attached.'];
    }
    $size = (int) ($in['size'] ?? 0);
    if ($size <= 0) {
        return [null, 'The recording is empty.'];
    }
    if ($mime === 'text/plain' && $size > SA_LOG_MAX_BYTES) {
        return [null, 'The app log is too large.'];
    }
    if ($size > SA_MAX_BYTES) {
        return [null, 'The recording is too large (the limit is ' . (int) (SA_MAX_BYTES / 1048576) . ' MB).'];
    }
    $duration = isset($in['duration']) && $in['duration'] !== '' ? max(0, min(3600, (int) $in['duration'])) : null;
    $ext = SA_TYPES[$mime];
    return [['mime' => $mime, 'ext' => $ext, 'file_name' => sa_clean_name((string) ($in['file_name'] ?? ''), $ext), 'expected' => $size, 'duration' => $duration], null];
}

/** The file is what it says: a WebM / MP4 video, or plain UTF-8 text. */
function sa_magic_ok(string $head, string $mime): bool
{
    if ($mime === 'text/plain') {
        return !str_contains($head, "\0") && mb_check_encoding($head, 'UTF-8');
    }
    if ($mime === 'video/webm') {
        return strncmp($head, "\x1A\x45\xDF\xA3", 4) === 0;
    }
    if ($mime === 'video/mp4') {
        return strlen($head) >= 8 && substr($head, 4, 4) === 'ftyp';
    }
    return false;
}

function sa_get(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare('SELECT * FROM support_attachments WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function sa_path(array $row): string
{
    return sa_dir() . '/' . basename((string) $row['stored_name']);
}

/** Start an upload: a row and an empty file. Returns the attachment id. */
function sa_start(mysqli $conn, int $ticketId, string $username, array $v): int
{
    sa_ensure($conn);
    sa_cleanup($conn);
    $dir = sa_dir();
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('support attachments: cannot create folder');
    }
    $stored = 't' . $ticketId . '_' . bin2hex(random_bytes(12)) . '.' . $v['ext'];
    if (file_put_contents($dir . '/' . $stored, '') === false) {
        throw new RuntimeException('support attachments: cannot write');
    }
    $stmt = $conn->prepare('INSERT INTO support_attachments (ticket_id, username, file_name, stored_name, mime, expected_bytes, duration_sec) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('issssii', $ticketId, $username, $v['file_name'], $stored, $v['mime'], $v['expected'], $v['duration']);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

/**
 * Add the next piece. $offset must be where the file ends now. Returns the new size.
 * @throws DomainException for anything the uploader got wrong
 */
function sa_append(mysqli $conn, array $row, int $offset, string $tmpFile): int
{
    if ((int) $row['complete'] === 1) {
        throw new DomainException('This recording has already been sent.');
    }
    $path = sa_path($row);
    clearstatcache(true, $path);
    $now = is_file($path) ? (int) filesize($path) : -1;
    if ($now < 0) {
        throw new DomainException('The upload was cancelled. Please send it again.');
    }
    if ($offset !== $now) {
        throw new DomainException('A piece of the recording went missing. Please send it again.');
    }
    $piece = (int) @filesize($tmpFile);
    if ($piece <= 0 || $piece > SA_CHUNK_MAX) {
        throw new DomainException('A piece of the recording was the wrong size.');
    }
    if ($now + $piece > (int) $row['expected_bytes']) {
        throw new DomainException('The recording is bigger than expected.');
    }
    $data = file_get_contents($tmpFile);
    if ($data === false || file_put_contents($path, $data, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('support attachments: append failed');
    }
    $size = $now + $piece;
    $id = (int) $row['id'];
    $stmt = $conn->prepare('UPDATE support_attachments SET size_bytes = ? WHERE id = ?');
    $stmt->bind_param('ii', $size, $id);
    $stmt->execute();
    $stmt->close();
    return $size;
}

/** Check the whole file arrived and is a video, then make it visible on the ticket. */
function sa_finish(mysqli $conn, array $row): void
{
    $path = sa_path($row);
    clearstatcache(true, $path);
    $size = is_file($path) ? (int) filesize($path) : 0;
    if ($size !== (int) $row['expected_bytes']) {
        throw new DomainException('Part of the recording is missing. Please send it again.');
    }
    // A log is checked whole; a video by its first bytes.
    $head = (string) file_get_contents($path, false, null, 0, $row['mime'] === 'text/plain' ? null : 16);
    if (!sa_magic_ok($head, (string) $row['mime'])) {
        sa_delete($conn, $row);
        throw new DomainException('That file is not a video.');
    }
    $id = (int) $row['id'];
    $stmt = $conn->prepare('UPDATE support_attachments SET complete = 1, size_bytes = ? WHERE id = ?');
    $stmt->bind_param('ii', $size, $id);
    $stmt->execute();
    $stmt->close();
}

function sa_delete(mysqli $conn, array $row): void
{
    @unlink(sa_path($row));
    $id = (int) $row['id'];
    $stmt = $conn->prepare('DELETE FROM support_attachments WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
}

/** Remove uploads that were never finished (older than a day). */
function sa_cleanup(mysqli $conn): void
{
    try {
        $rows = $conn->query('SELECT * FROM support_attachments WHERE complete = 0 AND created_at < NOW() - INTERVAL 1 DAY LIMIT 20');
        foreach ($rows ? $rows->fetch_all(MYSQLI_ASSOC) : [] as $row) {
            sa_delete($conn, $row);
        }
    } catch (Throwable $e) {
        error_log('support attachments: cleanup: ' . $e->getMessage());
    }
}

/** Finished attachments of a ticket, for the ticket view. */
function sa_list(mysqli $conn, int $ticketId): array
{
    if (!sa_table_ready($conn)) {
        return [];
    }
    $stmt = $conn->prepare('SELECT id, username, file_name, mime, size_bytes, duration_sec, created_at FROM support_attachments WHERE ticket_id = ? AND complete = 1 ORDER BY id');
    $stmt->bind_param('i', $ticketId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return array_map(static fn(array $r): array => [
        'id'        => (int) $r['id'],
        'username'  => (string) $r['username'],
        'file_name' => (string) $r['file_name'],
        'mime'      => (string) $r['mime'],
        'size'      => (int) $r['size_bytes'],
        'duration'  => $r['duration_sec'] !== null ? (int) $r['duration_sec'] : null,
        'created_at' => (string) $r['created_at'],
        'url'       => '../actions/support_attachment.php?id=' . (int) $r['id'],
    ], $rows);
}

/** Parse a Range header ("bytes=a-b") for a file of $size bytes: [start, end] or null. */
function sa_range(?string $header, int $size): ?array
{
    if ($header === null || !preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || $size <= 0) {
        return null;
    }
    if ($m[1] === '' && $m[2] === '') {
        return null;
    }
    if ($m[1] === '') {
        $len = min((int) $m[2], $size);
        return $len > 0 ? [$size - $len, $size - 1] : null;
    }
    $start = (int) $m[1];
    $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
    return $start <= $end && $start < $size ? [$start, $end] : null;
}
