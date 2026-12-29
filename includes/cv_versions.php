<?php
/**
 * CV versions: which of a student's uploaded files are CVs, their version
 * numbers, which one is current, and which CV each ATS check scored.
 *
 * - Uploads stay in the existing `files` table, unchanged. Marking a file as a
 *   CV adds a row to `cv_versions` with the next version number for that
 *   student (v1, v2…). One CV per student is "current"; the ATS check loads it
 *   by default.
 * - `ats_report_cv` records which file an ATS report scored. Reports saved
 *   before this feature have no row, so they show no version.
 * - Removing the CV mark, or deleting the file, never touches ATS reports.
 *
 * Tables created automatically (cv_ensure()); same SQL in
 * database/migrations/2027_01_04_cv_versions.sql.
 */

const CV_EXTENSIONS = ['pdf', 'docx', 'doc', 'txt'];
/** Text that can be compared in the browser (old .doc can't be read). */
const CV_COMPARE_EXTENSIONS = ['pdf', 'docx', 'txt'];

function cv_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $sql = [
        "CREATE TABLE IF NOT EXISTS cv_versions (
            file_id    INT         NOT NULL PRIMARY KEY,
            contact_id INT         NOT NULL,
            version    INT         NOT NULL,
            is_current TINYINT(1)  NOT NULL DEFAULT 0,
            added_by   VARCHAR(50) NOT NULL DEFAULT '',
            added_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_cv_versions_contact (contact_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS ats_report_cv (
            report_id INT NOT NULL PRIMARY KEY,
            file_id   INT NOT NULL,
            KEY idx_ats_report_cv_file (file_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($sql as $q) {
        if ($conn->query($q) === false) {
            throw new RuntimeException('cv versions: ' . $conn->error);
        }
    }
    $done = true;
}

function cv_exec(mysqli $conn, string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('cv versions: ' . $conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        $e = $stmt->error;
        $stmt->close();
        throw new RuntimeException('cv versions: ' . $e);
    }
    return $stmt;
}

/** Can this file be a CV (by its name)? */
function cv_is_cv_name(string $fileName): bool
{
    return in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), CV_EXTENSIONS, true);
}

/** Does the name look like a CV ("Amira_CV_2027.pdf", "resume.docx")? Used to pre-tick "This is a CV". */
function cv_looks_like_cv(string $fileName): bool
{
    return cv_is_cv_name($fileName) && (bool) preg_match('/\bcv\b|resume|curriculum/i', str_replace(['_', '-', '.'], ' ', $fileName));
}

/** Can this file be compared in the browser? */
function cv_can_compare(string $fileName): bool
{
    return in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), CV_COMPARE_EXTENSIONS, true);
}

/**
 * A student's CVs, newest version first. Only files that still exist and
 * still belong to the student are listed.
 *
 * @return array<int, array{file_id:int, version:int, is_current:bool, name:string, uploaded_at:?string, added_by:string, added_at:string, best_score:?int, checks:int}>
 */
function cv_list(mysqli $conn, int $contactId): array
{
    cv_ensure($conn);
    $hasReports = crm_cv_table_exists($conn, 'ats_reports');
    $sql = 'SELECT v.file_id, v.version, v.is_current, v.added_by, v.added_at, f.file_name, f.uploaded_at'
        . ($hasReports ? ', (SELECT MAX(r.overall_score) FROM ats_report_cv l JOIN ats_reports r ON r.id = l.report_id WHERE l.file_id = v.file_id) AS best_score,
              (SELECT COUNT(*) FROM ats_report_cv l JOIN ats_reports r ON r.id = l.report_id WHERE l.file_id = v.file_id) AS checks'
                       : ', NULL AS best_score, 0 AS checks')
        . ' FROM cv_versions v JOIN files f ON f.id = v.file_id WHERE f.contact_id = ? ORDER BY v.version DESC, v.file_id DESC';
    $stmt = cv_exec($conn, $sql, 'i', [$contactId]);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $out = [];
    $hasCurrent = false;
    foreach ($rows as $r) {
        $cur = (bool) (int) $r['is_current'];
        $hasCurrent = $hasCurrent || $cur;
        $out[] = [
            'file_id' => (int) $r['file_id'], 'version' => (int) $r['version'], 'is_current' => $cur,
            'name' => (string) $r['file_name'], 'uploaded_at' => $r['uploaded_at'] !== null ? (string) $r['uploaded_at'] : null,
            'added_by' => (string) $r['added_by'], 'added_at' => (string) $r['added_at'],
            'best_score' => $r['best_score'] !== null ? (int) $r['best_score'] : null, 'checks' => (int) $r['checks'],
        ];
    }
    // No current CV marked (e.g. it was deleted): the newest version counts as current.
    if ($out && !$hasCurrent) {
        $out[0]['is_current'] = true;
    }
    return $out;
}

/** Does a table exist? (kept local so this file has no other dependencies) */
function crm_cv_table_exists(mysqli $conn, string $table): bool
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $stmt = $conn->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->bind_param('s', $table);
        $stmt->execute();
        $cache[$table] = (int) $stmt->get_result()->fetch_row()[0] > 0;
        $stmt->close();
    }
    return $cache[$table];
}

/** file id => ['version' => int, 'is_current' => bool] for a student. Never throws. */
function cv_map(mysqli $conn, int $contactId): array
{
    try {
        $out = [];
        foreach (cv_list($conn, $contactId) as $cv) {
            $out[$cv['file_id']] = ['version' => $cv['version'], 'is_current' => $cv['is_current']];
        }
        return $out;
    } catch (Throwable $e) {
        error_log('cv versions: ' . $e->getMessage());
        return [];
    }
}

/** The student's file row, or null when the file isn't theirs. */
function cv_file(mysqli $conn, int $contactId, int $fileId): ?array
{
    $stmt = cv_exec($conn, 'SELECT id, contact_id, file_name FROM files WHERE id = ? AND contact_id = ?', 'ii', [$fileId, $contactId]);
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
}

/**
 * Mark a file as the student's newest CV version and make it current.
 * Returns the version number. Already a CV: returns its version unchanged.
 */
function cv_mark(mysqli $conn, int $contactId, int $fileId, string $username): int
{
    cv_ensure($conn);
    $file = cv_file($conn, $contactId, $fileId);
    if (!$file) {
        throw new DomainException('That file is not on this student.');
    }
    if (!cv_is_cv_name((string) $file['file_name'])) {
        throw new DomainException('Only PDF, Word or text files can be CVs.');
    }
    $stmt = cv_exec($conn, 'SELECT version FROM cv_versions WHERE file_id = ?', 'i', [$fileId]);
    $existing = $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($existing) {
        return (int) $existing[0];
    }
    $stmt = cv_exec($conn, 'SELECT COALESCE(MAX(v.version), 0) FROM cv_versions v JOIN files f ON f.id = v.file_id WHERE f.contact_id = ?', 'i', [$contactId]);
    $version = (int) $stmt->get_result()->fetch_row()[0] + 1;
    $stmt->close();
    $conn->begin_transaction();
    try {
        cv_clear_current($conn, $contactId);
        cv_exec($conn, 'INSERT INTO cv_versions (file_id, contact_id, version, is_current, added_by) VALUES (?, ?, ?, 1, ?)', 'iiis', [$fileId, $contactId, $version, $username])->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return $version;
}

function cv_clear_current(mysqli $conn, int $contactId): void
{
    cv_exec($conn, 'UPDATE cv_versions v JOIN files f ON f.id = v.file_id SET v.is_current = 0 WHERE f.contact_id = ?', 'i', [$contactId])->close();
}

/** Make one of the student's CVs the current one. */
function cv_set_current(mysqli $conn, int $contactId, int $fileId): void
{
    cv_ensure($conn);
    if (!cv_file($conn, $contactId, $fileId) || !isset(cv_map($conn, $contactId)[$fileId])) {
        throw new DomainException('That file is not one of this student\'s CVs.');
    }
    $conn->begin_transaction();
    try {
        cv_clear_current($conn, $contactId);
        cv_exec($conn, 'UPDATE cv_versions SET is_current = 1 WHERE file_id = ?', 'i', [$fileId])->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** Stop treating a file as a CV (the file itself stays). */
function cv_unmark(mysqli $conn, int $contactId, int $fileId): void
{
    cv_ensure($conn);
    if (!cv_file($conn, $contactId, $fileId)) {
        throw new DomainException('That file is not on this student.');
    }
    cv_exec($conn, 'DELETE FROM cv_versions WHERE file_id = ?', 'i', [$fileId])->close();
}

/** Forget a deleted file (called when a file is deleted). Never throws. */
function cv_forget_file(mysqli $conn, int $fileId): void
{
    try {
        if (crm_cv_table_exists($conn, 'cv_versions')) {
            cv_exec($conn, 'DELETE FROM cv_versions WHERE file_id = ?', 'i', [$fileId])->close();
        }
    } catch (Throwable $e) {
        error_log('cv versions: ' . $e->getMessage());
    }
}

/** The file the ATS check should load first: the current CV, if any. */
function cv_current_file_id(mysqli $conn, int $contactId): ?int
{
    foreach (cv_map($conn, $contactId) as $fileId => $cv) {
        if ($cv['is_current']) {
            return $fileId;
        }
    }
    return null;
}

/** Record which file an ATS report scored. Only a file on the same student. Never throws. */
function cv_link_report(mysqli $conn, int $reportId, int $fileId, int $contactId): bool
{
    try {
        cv_ensure($conn);
        if ($fileId <= 0 || !cv_file($conn, $contactId, $fileId)) {
            return false;
        }
        cv_exec($conn, 'INSERT INTO ats_report_cv (report_id, file_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE file_id = VALUES(file_id)', 'ii', [$reportId, $fileId])->close();
        return true;
    } catch (Throwable $e) {
        error_log('cv versions: ' . $e->getMessage());
        return false;
    }
}

/** report id => CV version (for the ATS history). Never throws. */
function cv_report_versions(mysqli $conn, array $reportIds): array
{
    $reportIds = array_values(array_unique(array_filter(array_map('intval', $reportIds))));
    if (!$reportIds) {
        return [];
    }
    try {
        if (!crm_cv_table_exists($conn, 'ats_report_cv')) {
            return [];
        }
        $in = implode(',', array_fill(0, count($reportIds), '?'));
        $stmt = cv_exec($conn, "SELECT l.report_id, v.version, l.file_id FROM ats_report_cv l LEFT JOIN cv_versions v ON v.file_id = l.file_id WHERE l.report_id IN ($in)",
            str_repeat('i', count($reportIds)), $reportIds);
        $out = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $out[(int) $r['report_id']] = ['version' => $r['version'] !== null ? (int) $r['version'] : null, 'file_id' => (int) $r['file_id']];
        }
        $stmt->close();
        return $out;
    } catch (Throwable $e) {
        error_log('cv versions: ' . $e->getMessage());
        return [];
    }
}

/**
 * Compare two texts line by line (for tests and as the reference for
 * assets/js/cv-compare.js). Lines are trimmed and blank lines ignored.
 *
 * @return array<int, array{0: string, 1: string}> [op ('same'|'add'|'del'), line]
 */
function cv_diff_lines(string $old, string $new): array
{
    $norm = static fn(string $t): array => array_values(array_filter(array_map(
        static fn($l) => trim(preg_replace('/\s+/u', ' ', $l) ?? ''),
        preg_split('/\R/u', $t) ?: []
    ), static fn($l) => $l !== ''));
    $a = $norm($old);
    $b = $norm($new);
    $n = count($a);
    $m = count($b);
    $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
        }
    }
    $out = [];
    $i = 0;
    $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j]) {
            $out[] = ['same', $a[$i]];
            $i++;
            $j++;
        } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
            $out[] = ['del', $a[$i++]];
        } else {
            $out[] = ['add', $b[$j++]];
        }
    }
    while ($i < $n) {
        $out[] = ['del', $a[$i++]];
    }
    while ($j < $m) {
        $out[] = ['add', $b[$j++]];
    }
    return $out;
}
