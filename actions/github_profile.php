<?php
/**
 * GitHub activity JSON API (used by the "GitHub students" tab on pages/contacts.php
 * and the GitHub card on pages/contact_preview.php).
 *
 * GET ?contact_id=N                → {success, state, contact_id, data: summary}
 * GET ?contact_id=N&compact=1      → the same with data = github_compact(summary) (student cards)
 * GET ?contact_id=N&refresh=1      → fetch again from GitHub; needs the X-CSRF-Token header.
 *                                    At most once per 10 minutes per GitHub user (429 + retry_after + cached data).
 * GET ?contact_ids=1,2,3           → cache only, never waits on GitHub (max 20 ids):
 *                                    {success, items: {id: {state, data?}}} with state
 *                                    cached | missing | no_link | invalid_link | forbidden
 *
 * state for one contact: ok | not_found (no such GitHub user) | error.
 * Errors (JSON {success:false, message, code?}): 401 signed out, 403 not your student / bad
 * CSRF token, 404 no such contact, 405 wrong method, 422 bad id or no/invalid GitHub link
 * (code no_link / invalid_link), 429 refresh too soon, 503 GitHub or the database unavailable.
 *
 * Who can see what (checked here, never trusted from the browser): the role is read from
 * the users table; staff only their own students (contacts.assigned_user), like the lists
 * on pages/contacts.php; everyone else any contact.
 */

declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/github.php';

function gh_respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function gh_fail(int $code, string $message, array $extra = []): never
{
    gh_respond($code, ['success' => false, 'message' => $message] + $extra);
}

/** The summary without internal fields. */
function gh_public(array $s): array
{
    unset($s['v'], $s['attempted_at']);
    $s['exact_languages'] = ($s['languages_source'] ?? '') === 'bytes';
    unset($s['token_used']);
    return $s;
}

// 1. Signed in
if (!isset($_SESSION['username']) || !is_string($_SESSION['username']) || $_SESSION['username'] === '') {
    gh_fail(401, 'Your session has ended. Please sign in again.');
}
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - (int) $_SESSION['LAST_ACTIVITY']) > 7200) {
    gh_fail(401, 'Your session has ended. Please sign in again.');
}

// 2. GET (POST accepted for refresh from forms)
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    gh_fail(405, 'Method not allowed.');
}
$in = $method === 'POST' ? $_POST + $_GET : $_GET;

// 3. CSRF for anything that makes us call GitHub on demand
$refresh = ($in['refresh'] ?? '') === '1';
if ($refresh || $method === 'POST') {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    if (!CsrfToken::validate(is_string($token) ? $token : null)) {
        gh_fail(403, 'Your session token has expired. Refresh the page and try again.');
    }
}

$username = (string) $_SESSION['username'];
// Nothing below writes to the session; release the lock so the page's other requests aren't held up.
session_write_close();

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_errno) {
    gh_fail(503, 'The database is unavailable. Please try again shortly.');
}

// 4. Role from the database
$stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
if (!$stmt) {
    gh_fail(503, 'The database is unavailable. Please try again shortly.');
}
$stmt->bind_param('s', $username);
$stmt->execute();
$roleRow = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$roleRow) {
    gh_fail(401, 'Your account could not be found. Please sign in again.');
}
$isStaff = strtolower((string) ($roleRow['role'] ?? 'staff')) === 'staff';

$canSee = static function (array $contact) use ($isStaff, $username): bool {
    return !$isStaff || hash_equals($username, (string) ($contact['assigned_user'] ?? ''));
};

// 5a. Several contacts, cache only (student cards on the contacts page)
if (isset($in['contact_ids'])) {
    $raw = is_string($in['contact_ids']) ? $in['contact_ids'] : '';
    $ids = [];
    foreach (explode(',', $raw) as $part) {
        $part = trim($part);
        if ($part === '') continue;
        if (!ctype_digit($part) || (int) $part <= 0) {
            gh_fail(422, 'contact_ids must be a comma-separated list of contact numbers.');
        }
        $ids[(int) $part] = true;
    }
    $ids = array_keys($ids);
    if (!$ids || count($ids) > 20) {
        gh_fail(422, 'Ask for between 1 and 20 contacts at a time.');
    }
    $place = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("SELECT id, github, assigned_user FROM contacts WHERE id IN ($place)");
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $items = [];
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        if (!$canSee($row)) {
            $items[$id] = ['state' => 'forbidden'];
            continue;
        }
        $gh = trim((string) ($row['github'] ?? ''));
        $user = github_username_from_url($gh);
        if ($user === null) {
            $items[$id] = ['state' => $gh === '' ? 'no_link' : 'invalid_link'];
            continue;
        }
        $cached = github_profile_cached($user);
        $items[$id] = $cached === null
            ? ['state' => 'missing', 'username' => $user]
            : ['state' => 'cached', 'stale' => !empty($cached['stale']), 'data' => github_compact($cached)];
    }
    gh_respond(200, ['success' => true, 'items' => (object) $items, 'now' => time()]);
}

// 5b. One contact
$rawId = $in['contact_id'] ?? '';
if (!is_string($rawId) || !ctype_digit($rawId) || (int) $rawId <= 0) {
    gh_fail(422, 'A valid contact_id is required.');
}
$contactId = (int) $rawId;
$stmt = $conn->prepare('SELECT id, github, assigned_user FROM contacts WHERE id = ?');
$stmt->bind_param('i', $contactId);
$stmt->execute();
$contact = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$contact) {
    gh_fail(404, 'Contact not found.');
}
if (!$canSee($contact)) {
    gh_fail(403, "GitHub activity is only available for your own students.", ['code' => 'forbidden']);
}

$gh = trim((string) ($contact['github'] ?? ''));
$ghUser = github_username_from_url($gh);
if ($ghUser === null) {
    if ($gh === '') {
        gh_fail(422, 'This contact has no GitHub link.', ['code' => 'no_link']);
    }
    gh_fail(422, "The GitHub link on this profile isn't a GitHub profile address.", ['code' => 'invalid_link']);
}

$compact = ($in['compact'] ?? '') === '1';
$shape = static fn (array $s): array => $compact ? github_compact($s) : gh_public($s);

if ($refresh) {
    $cached = github_cache_read($ghUser);
    $wait = github_refresh_wait($cached, time());
    if ($wait > 0) {
        header('Retry-After: ' . $wait);
        $extra = ['retry_after' => $wait, 'code' => 'refresh_limited', 'now' => time()];
        if ($cached !== null) {
            $extra['data'] = $shape($cached + ['from_cache' => true, 'stale' => !github_cache_is_fresh($cached, time())]);
            $extra['state'] = $cached['status'] ?? 'error';
        }
        $mins = (int) ceil($wait / 60);
        gh_fail(429, 'GitHub was checked moments ago. You can refresh again in ' . $mins . ' minute' . ($mins === 1 ? '' : 's') . '.', $extra);
    }
}

$summary = github_profile_summary($ghUser, $refresh);
$state = (string) ($summary['status'] ?? 'error');
if ($state === 'error') {
    gh_fail(503, (string) ($summary['error'] ?? 'GitHub is unavailable right now.'), [
        'code' => !empty($summary['rate_limited']) ? 'rate_limited' : 'unavailable',
        'rate_limited' => !empty($summary['rate_limited']),
        'retry_after' => (int) ($summary['refresh_wait'] ?? 0),
        'username' => $ghUser,
    ]);
}
gh_respond(200, [
    'success' => true,
    'state' => $state,
    'contact_id' => $contactId,
    'username' => $ghUser,
    'now' => time(),
    'data' => $shape($summary),
]);
