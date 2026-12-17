<?php
/**
 * ATS: load a saved report.  GET ?id=N
 */
require_once __DIR__ . '/../includes/ats.php';

[$username, $role] = ats_require_login($conn);
session_write_close();

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0 || !ats_reports_table_exists($conn)) {
    ats_json(['success' => false, 'error' => 'Report not found'], 404);
}

$stmt = $conn->prepare(
    'SELECT id, contact_id, job_title, employer, overall_score, verdict, ai_used, engine_version,
            report_json, created_by, created_at
       FROM ats_reports WHERE id = ?'
);
if (!$stmt) {
    error_log('ats_report_get: prepare failed: ' . $conn->error);
    ats_json(['success' => false, 'error' => 'Database error'], 500);
}
$stmt->bind_param('i', $id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Same access rule as the contact itself.
if (!$row || ats_load_contact($conn, (int) $row['contact_id'], $username, $role) === null) {
    ats_json(['success' => false, 'error' => 'Report not found'], 404);
}

ats_json([
    'success' => true,
    'meta' => [
        'id'             => (int) $row['id'],
        'contact_id'     => (int) $row['contact_id'],
        'job_title'      => $row['job_title'],
        'employer'       => $row['employer'],
        'overall_score'  => (int) $row['overall_score'],
        'verdict'        => $row['verdict'],
        'ai_used'        => (bool) $row['ai_used'],
        'engine_version' => $row['engine_version'],
        'created_by'     => $row['created_by'],
        'created_at'     => $row['created_at'],
    ],
    'report' => json_decode((string) $row['report_json'], true),
]);
