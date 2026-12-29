<?php
/**
 * ATS: find candidates and load a candidate's CV files and saved reports.
 *
 * GET ?q=term          -> up to 20 matching contacts
 * GET ?contact_id=N    -> contact, CV files, previous ATS reports
 *
 * Staff only see contacts assigned to them (same rule as contacts.php).
 */
require_once __DIR__ . '/../includes/ats.php';
require_once __DIR__ . '/../includes/cv_versions.php';

[$username, $role] = ats_require_login($conn);
session_write_close();

const ATS_CV_EXTENSIONS = ['pdf', 'docx', 'doc', 'txt'];

if (isset($_GET['contact_id'])) {
    $contact = ats_load_contact($conn, (int) $_GET['contact_id'], $username, $role, $reason);
    if ($contact === null) {
        [$message, $status] = ats_contact_error($reason);
        ats_json(['success' => false, 'error' => $message], $status);
    }
    $contactId = (int) $contact['id'];

    // Uploaded files that can be read as a CV, with their CV version (includes/cv_versions.php).
    $cvOf = cv_map($conn, $contactId);
    $files = [];
    $stmt = $conn->prepare('SELECT id, file_name, uploaded_at FROM files WHERE contact_id = ? ORDER BY uploaded_at DESC, id DESC');
    if ($stmt) {
        $stmt->bind_param('i', $contactId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $ext = strtolower(pathinfo((string) $row['file_name'], PATHINFO_EXTENSION));
            if (in_array($ext, ATS_CV_EXTENSIONS, true)) {
                $files[] = [
                    'id'          => (int) $row['id'],
                    'name'        => (string) $row['file_name'],
                    'uploaded_at' => $row['uploaded_at'],
                    'looks_like_cv' => (bool) preg_match('/\bcv\b|resume|curriculum/i', str_replace(['_', '-'], ' ', (string) $row['file_name'])),
                    'cv_version'  => $cvOf[(int) $row['id']]['version'] ?? null,
                    'is_current'  => $cvOf[(int) $row['id']]['is_current'] ?? false,
                ];
            }
        }
        $stmt->close();
    }

    // Previous ATS reports (only once the migration has been run).
    $reports = [];
    $reportsAvailable = ats_reports_table_exists($conn);
    if ($reportsAvailable) {
        $stmt = $conn->prepare(
            'SELECT id, job_title, employer, overall_score, verdict, ai_used, created_by, created_at
               FROM ats_reports WHERE contact_id = ? ORDER BY created_at DESC, id DESC LIMIT 20'
        );
        if ($stmt) {
            $stmt->bind_param('i', $contactId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $row['id'] = (int) $row['id'];
                $row['overall_score'] = (int) $row['overall_score'];
                $row['ai_used'] = (bool) $row['ai_used'];
                $reports[] = $row;
            }
            $stmt->close();
        }
        // Which CV version each report scored (only for reports saved since CV versions).
        $reportCv = cv_report_versions($conn, array_column($reports, 'id'));
        foreach ($reports as &$r) {
            $r['cv_version'] = $reportCv[$r['id']]['version'] ?? null;
        }
        unset($r);
    }

    ats_json([
        'success' => true,
        'contact' => [
            'id'        => $contactId,
            'name'      => ats_contact_name($contact),
            'email'     => (string) ($contact['email'] ?? ''),
            'phone'     => (string) ($contact['phone'] ?? ''),
            'course'    => (string) ($contact['course'] ?? ''),
            'job_title' => (string) ($contact['job_title'] ?? ''),
        ],
        'files'             => $files,
        'reports'           => $reports,
        'reports_available' => $reportsAvailable,
    ]);
}

// Search
$q = trim((string) ($_GET['q'] ?? ''));
if (mb_strlen($q) < 2) {
    ats_json(['success' => true, 'contacts' => []]);
}
$like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';

$sql = "SELECT id, name, surname, email, course FROM contacts
         WHERE (name LIKE ? OR surname LIKE ? OR email LIKE ? OR CONCAT(name, ' ', surname) LIKE ?)";
$types = 'ssss';
$params = [$like, $like, $like, $like];
if ($role === 'staff') {
    $sql .= ' AND assigned_user = ?';
    $types .= 's';
    $params[] = $username;
}
$sql .= ' ORDER BY name, surname LIMIT 20';

$stmt = $conn->prepare($sql);
if (!$stmt) {
    error_log('ats_contacts: search failed: ' . $conn->error);
    ats_json(['success' => false, 'error' => 'Database error'], 500);
}
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();
$contacts = [];
while ($row = $result->fetch_assoc()) {
    $contacts[] = [
        'id'     => (int) $row['id'],
        'name'   => ats_contact_name($row),
        'email'  => (string) ($row['email'] ?? ''),
        'course' => (string) ($row['course'] ?? ''),
    ];
}
$stmt->close();

ats_json(['success' => true, 'contacts' => $contacts]);
