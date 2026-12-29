<?php
/**
 * ATS: save a report to a candidate's contact record.
 *
 * POST contact_id, job_title, employer, report (JSON), csrf_token
 */
require_once __DIR__ . '/../includes/ats.php';
require_once __DIR__ . '/../includes/cv_versions.php';

[$username, $role] = ats_require_login($conn);
ats_require_post_csrf();
session_write_close();

const ATS_VERDICTS = ['shortlist', 'coach', 'not_ready'];
const ATS_MAX_REPORT_BYTES = 1_000_000;

$contact = ats_load_contact($conn, (int) ($_POST['contact_id'] ?? 0), $username, $role, $reason);
if ($contact === null) {
    [$message, $status] = ats_contact_error($reason);
    ats_json(['success' => false, 'error' => $message], $status);
}

$jobTitle = trim((string) ($_POST['job_title'] ?? ''));
$employer = trim((string) ($_POST['employer'] ?? ''));
$reportRaw = $_POST['report'] ?? '';

if ($jobTitle === '') {
    ats_json(['success' => false, 'error' => 'Job title is required'], 400);
}
if (!is_string($reportRaw) || $reportRaw === '' || strlen($reportRaw) > ATS_MAX_REPORT_BYTES) {
    ats_json(['success' => false, 'error' => 'Report is missing or too large'], 400);
}
$report = json_decode($reportRaw, true);
if (!is_array($report) || !isset($report['score']['overall'], $report['verdict']['key'])) {
    ats_json(['success' => false, 'error' => 'Report is not valid'], 400);
}

$score   = max(0, min(100, (int) $report['score']['overall']));
$verdict = in_array($report['verdict']['key'], ATS_VERDICTS, true) ? $report['verdict']['key'] : 'coach';
$aiUsed  = !empty($report['ai']) ? 1 : 0;
$jobTitle = mb_substr($jobTitle, 0, 255);
$employer = $employer === '' ? null : mb_substr($employer, 0, 255);
$reportJson = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$contactId = (int) $contact['id'];
$engineVersion = ATS_ENGINE_VERSION;

if (!ats_reports_table_exists($conn)) {
    ats_json([
        'success' => false,
        'error'   => 'Saving is not set up yet: the ats_reports table has not been created. '
                   . 'Ask an administrator to run database/migrations/2026_12_17_create_ats_reports.sql.',
    ], 503);
}

$stmt = $conn->prepare(
    'INSERT INTO ats_reports
        (contact_id, job_title, employer, overall_score, verdict, ai_used, engine_version, report_json, created_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
if (!$stmt) {
    error_log('ats_report_save: prepare failed: ' . $conn->error);
    ats_json(['success' => false, 'error' => 'Database error'], 500);
}
$stmt->bind_param('issisisss', $contactId, $jobTitle, $employer, $score, $verdict, $aiUsed, $engineVersion, $reportJson, $username);
if (!$stmt->execute()) {
    error_log('ats_report_save: insert failed: ' . $stmt->error);
    ats_json(['success' => false, 'error' => 'Database error'], 500);
}
$id = (int) $conn->insert_id;
$stmt->close();

// Record which of the student's files was scored, when the CV came from one (CV versions).
$fileId = (int) ($_POST['file_id'] ?? 0);
if ($fileId > 0) {
    cv_link_report($conn, $id, $fileId, $contactId);
}

ats_json(['success' => true, 'id' => $id]);
