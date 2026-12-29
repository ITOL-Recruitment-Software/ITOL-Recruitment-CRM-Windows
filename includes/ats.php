<?php

declare(strict_types=1);

/**
 * Shared helpers for the ATS endpoints (actions/ats_*.php).
 *
 * Access rules match pages/contacts.php: staff only see contacts assigned
 * to them; boss, manager and developer see all contacts.
 */

if (!defined('CRM_ROOT')) {
    require_once dirname(__DIR__) . '/config/config.php';
}
require_once dirname(__DIR__) . '/middleware/CsrfToken.php';

const ATS_ENGINE_VERSION = '2.0';

/** Send a JSON response and stop. */
function ats_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Start the session and require a logged-in user. Returns [username, role]. */
function ats_require_login($conn): array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (!isset($_SESSION['username'])) {
        ats_json(['success' => false, 'error' => 'Not logged in'], 401);
    }
    if (function_exists('crm_session_guard')) {
        crm_session_guard($conn); // this script started the session after loading the config
    }
    $username = (string) $_SESSION['username'];

    // Read the role from the database, like the CRM pages do.
    $stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
    if (!$stmt) {
        error_log('ATS: role lookup failed: ' . $conn->error);
        ats_json(['success' => false, 'error' => 'Database error'], 500);
    }
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $role = strtolower((string) ($row['role'] ?? 'staff'));
    return [$username, $role];
}

/** Require POST with a valid CSRF token (JSON error otherwise). */
function ats_require_post_csrf(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        ats_json(['success' => false, 'error' => 'Method not allowed'], 405);
    }
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!CsrfToken::validate(is_string($token) ? $token : null)) {
        ats_json(['success' => false, 'error' => 'Invalid or missing CSRF token'], 403);
    }
}

/**
 * Load a contact the user may see, or null.
 * Staff may only open contacts assigned to them.
 *
 * Uses SELECT * like pages/contact_preview.php, so it never depends on an
 * optional column (the contacts table has no job_title column, for example).
 * $reason is set to 'not_found', 'not_assigned' or 'error' when null is returned.
 */
function ats_load_contact($conn, int $contactId, string $username, string $role, ?string &$reason = null): ?array
{
    $reason = 'not_found';
    if ($contactId <= 0) {
        return null;
    }
    $stmt = $conn->prepare('SELECT * FROM contacts WHERE id = ?');
    if (!$stmt) {
        error_log('ATS: contact lookup failed: ' . $conn->error);
        $reason = 'error';
        return null;
    }
    $stmt->bind_param('i', $contactId);
    $stmt->execute();
    $contact = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();

    if ($contact === null) {
        return null;
    }
    if ($role === 'staff' && (string) ($contact['assigned_user'] ?? '') !== $username) {
        $reason = 'not_assigned';
        return null;
    }
    $reason = null;
    return $contact;
}

/** User-facing message for a failed contact lookup. */
function ats_contact_error(?string $reason): array
{
    return match ($reason) {
        'not_assigned' => ['This candidate is not assigned to you, so you cannot run or view ATS checks for them.', 403],
        'error'        => ['The candidate could not be loaded because of a database error. Please contact support.', 500],
        default        => ['Contact not found', 404],
    };
}

/** Contact's display name. */
function ats_contact_name(array $contact): string
{
    return trim(((string) ($contact['name'] ?? '')) . ' ' . ((string) ($contact['surname'] ?? '')));
}

/** True if the ats_reports table exists (the migration has been run). */
function ats_reports_table_exists($conn): bool
{
    $result = $conn->query("SHOW TABLES LIKE 'ats_reports'");
    return $result !== false && $result->num_rows > 0;
}
