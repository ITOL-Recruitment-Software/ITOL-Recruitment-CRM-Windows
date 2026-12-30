<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/uploads.php';
require_once __DIR__ . '/../includes/no_guarantee.php';
require_once __DIR__ . '/../includes/github.php';
require_once __DIR__ . '/../includes/custom_fields_ui.php';
require_once __DIR__ . '/../includes/tags.php';
require_once __DIR__ . '/../includes/note_types.php';
require_once __DIR__ . '/../includes/required_fields.php';
require_once __DIR__ . '/../includes/workflow_steps.php';
require_once __DIR__ . '/../includes/message_templates.php';
require_once __DIR__ . '/../includes/cv_versions.php';

$csrfToken = CsrfToken::generate();
$timeout   = 7200;

if (!isset($_SESSION['username'])) {
    header("Location: Login.php");
    exit();
}

if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    header("Location: Login.php");
    exit();
}
$_SESSION['LAST_ACTIVITY'] = time();

$username = $_SESSION['username'];

/* 
 Rate Limiting to 10 per 60 seconds
*/

$limit = 100 ; // limiting to only 10 / 60 seconds
$timeWindow = 60;

// Check current signed in user
$userId = $username ?? session_id();

$key = 'rate_limit_' . $userId;
$currentTime = time();

// Starting the Request Counter for Rate Limit :)
if (!isset($_SESSION[$key])) {
    $_SESSION[$key] = [
        'count' => 0,
        'start_time' => $currentTime
    ];
}

$rateLimit = &$_SESSION[$key];

// RESETING the Counter after the time window expires
if (($currentTime - $rateLimit['start_time']) >= $timeWindow) {
    $rateLimit['count'] = 0;
    $rateLimit['start_time'] = $currentTime;
}

// Checking Whether the limit has been over 10 in the last 60 Seconds
if ($rateLimit['count'] >= $limit) {
    http_response_code(429);

    header('Content-type: application/json');
    header('Retry-After: ' . (
        $timeWindow - ($currentTime - $rateLimit['start_time'])
    ));
    header('Location: ../404.php');

    /*
    echo json_encode([
        'success' => false, 
        'message' => 'Too many requests have been sent Weirdo!!! What 2 minutes then try again!!! :)'
    ]);
    */  

    exit;
}

// Count this Request
$rateLimit['count']++;
/*
// Continue processing the request in json
header('Content-Type: application/json');

echo json_encode([
    'success' => true, 
    'message' => 'Request accepted Nerd!!', 
    'requests_remaining' => $limit - $rateLimit['count']
]);

/*
This is the end of the rate limiting Hopefully it works :) and does not crash the server.
 */


if (!isset($_GET['id'])) die("No contact selected.");
$id = intval($_GET['id']);

// Auto-mark deadline reached
$today   = date('Y-m-d');
$dl_stmt = $conn->prepare(
    "UPDATE contacts SET deadline_reached = 1, active = 0
     WHERE id = ? AND end_date = ? AND active = 1"
);
$dl_stmt->bind_param("is", $id, $today);
$dl_stmt->execute();
$dl_stmt->close();

// User profile
$role_stmt = $conn->prepare("SELECT username, email, profile_pic, role FROM users WHERE username = ?");
$role_stmt->bind_param("s", $username);
$role_stmt->execute();
$userData     = $role_stmt->get_result()->fetch_assoc();
$role_stmt->close();
$current_role = $userData['role']        ?? 'staff';
$profile_pic  = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';

// Contact
$stmt = $conn->prepare("SELECT * FROM contacts WHERE id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();
$contact = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$contact) die("Contact not found.");

// Ivy (Settings → System → Ivy): summary, flags, next step, job ideas, draft message.
require_once __DIR__ . '/../includes/ivy.php';
$ivyPv = null;
$ivyPvOn = ivy_enabled();
if ($ivyPvOn) {
    try {
        $ivyPv = ivy_for_contact($conn, (int) $id);
    } catch (Throwable $e) {
        error_log('contact preview: ivy: ' . $e->getMessage());
        $ivyPvOn = false;
    }
}

// Workflow steps for this student's course (Settings → Workflow & messages).
// Until the boss changes them these are the usual 10 steps, as before.
$default_steps = wf_step_names_for($conn, (string) ($contact['course'] ?? ''));

$workflow_steps = [];
$stmt = $conn->prepare("SELECT * FROM workflow WHERE contact_id = ? ORDER BY id ASC");
$stmt->bind_param("i", $id);
$stmt->execute();
$workflow_result = $stmt->get_result();
while ($row = $workflow_result->fetch_assoc()) $workflow_steps[] = $row;
$stmt->close();

if (empty($workflow_steps)) {
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("INSERT INTO workflow (contact_id, step_name, status) VALUES (?, ?, 'incomplete')");
        foreach ($default_steps as $step_name) {
            $stmt->bind_param("is", $id, $step_name);
            $stmt->execute();
        }
        $stmt->close();
        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        die("Error initializing workflow: " . $e->getMessage());
    }
    $stmt = $conn->prepare("SELECT * FROM workflow WHERE contact_id = ? ORDER BY id ASC");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $workflow_steps = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

function fetchAll($conn, $table, $contact_id) {
    $arr  = [];
    $stmt = $conn->prepare("SELECT * FROM `$table` WHERE contact_id = ? ORDER BY id DESC");
    $stmt->bind_param("i", $contact_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) $arr[] = $row;
    $stmt->close();
    return $arr;
}

$emails = fetchAll($conn, 'emails', $id);
$calls  = fetchAll($conn, 'calls',  $id);
$links  = fetchAll($conn, 'links',  $id);
$files  = fetchAll($conn, 'files',  $id);
$notes  = fetchAll($conn, 'notes',  $id);

// Tags, note types and required details (Settings → Lists & tags). Any
// problem here leaves the page as it was without them.
$pvTags = [];
$pvContactTags = [];
$pvNoteTypes = [];
$pvNoteTypeOf = [];
$pvPlacedMissing = [];
try {
    $pvTags = tags_all($conn);
    $pvContactTags = $pvTags ? (tags_for_contacts($conn, [(int) $id])[(int) $id] ?? []) : [];
    $pvNoteTypes = note_types_all($conn, true);
    $pvNoteTypeOf = $pvNoteTypes && $notes ? note_types_for_notes($conn, array_column($notes, 'id')) : [];
    $pvRules = req_rules($conn);
    if ($pvRules['save'] || $pvRules['placed']) {
        $pvPlacedMissing = req_missing($pvRules, 'placed', $contact, cf_values_for_contact($conn, (int) $id), cf_fields($conn));
    }
} catch (Throwable $e) {
    error_log('contact preview: tags / note types: ' . $e->getMessage());
}
$pvCanTag = $pvTags && tags_can_edit((string) $current_role, (string) $username, $contact);

// CV versions (includes/cv_versions.php). Changing them follows the same rule as files.
$pvCvs = [];
try {
    $pvCvs = cv_list($conn, (int) $id);
} catch (Throwable $e) {
    error_log('contact preview: cv versions: ' . $e->getMessage());
}
$pvCvOf = [];
foreach ($pvCvs as $cv) {
    $pvCvOf[$cv['file_id']] = $cv;
}
$pvCanFiles = strtolower(trim((string) $current_role)) !== 'staff' || (string) ($contact['assigned_user'] ?? '') === (string) $username;
$pvCvComparable = count(array_filter($pvCvs, static fn($cv) => cv_can_compare($cv['name'])));

// Message templates (Settings → Workflow & messages), filled in for this student.
$pvMessages = [];
try {
    $pvMessages = mt_filled_for_contact($conn, $contact, (string) $username, cf_fields($conn), cf_values_for_contact($conn, (int) $id));
} catch (Throwable $e) {
    error_log('contact preview: message templates: ' . $e->getMessage());
}

// Auto-inactive if flags set
$isPlacedFlag = ($contact['placed_transitioned'] === 'Placed');

$shouldBeInactive =
    $isPlacedFlag ||
    (!empty($contact['opted_out']) && (int)$contact['opted_out'] === 1) ||
    (!empty($contact['defaulter']) && (int)$contact['defaulter'] === 1) ||
    (!empty($contact['NoContact']) && (int)$contact['NoContact'] === 1);

if ($shouldBeInactive && (int)$contact['active'] !== 0) {
    $upd = $conn->prepare("UPDATE contacts SET active = 0 WHERE id = ?");
    $upd->bind_param("i", $id);
    $upd->execute();
    $upd->close();
    $contact['active'] = 0;
}

$isPlaced     = ($contact['placed_transitioned'] === 'Placed');
$isGuaranteed = ((int)($contact['guaranteed'] ?? 0) === 1);
$isRefunded   = ((int)($contact['refund_given'] ?? 0) === 1);

// Deadline helpers
$endDate      = $contact['end_date'] ?? null;
$daysLeft     = null;
$deadlineLabel = 'No deadline';
$deadlineClass = 'badge-neutral';

if ($endDate) {
    $todayObj = new DateTime('today');
    $endObj   = new DateTime($endDate);
    $diff     = (int)$todayObj->diff($endObj)->format('%r%a');
    $daysLeft = $diff;

    if ($diff < 0) {
        $deadlineLabel = abs($diff) . ' day' . (abs($diff) !== 1 ? 's' : '') . ' overdue';
        $deadlineClass = 'badge-danger';
    } elseif ($diff === 0) {
        $deadlineLabel = 'Due today';
        $deadlineClass = 'badge-warning';
    } elseif ($diff <= 30) {
        $deadlineLabel = $diff . ' day' . ($diff !== 1 ? 's' : '') . ' left';
        $deadlineClass = 'badge-warning';
    } else {
        $deadlineLabel = $diff . ' days left';
        $deadlineClass = 'badge-success';
    }
}

// Guarantee eligibility
$guaranteeLabel = 'Not guaranteed';
$guaranteeClass = 'badge-neutral';
if ($isGuaranteed) {
    $start = $contact['start_date'] ?? null;
    if ($start) {
        $startObj = new DateTime($start);
        $nowObj   = new DateTime();
        $months   = (($nowObj->diff($startObj)->y) * 12) + $nowObj->diff($startObj)->m;
        if ($isPlaced) {
            $guaranteeLabel = 'Placed – No refund';
            $guaranteeClass = 'badge-success';
        } elseif ($months >= 12) {
            $guaranteeLabel = $isRefunded ? 'Refund given' : 'Eligible for refund';
            $guaranteeClass = $isRefunded ? 'badge-success' : 'badge-warning';
        } else {
            $remaining = 12 - $months;
            $guaranteeLabel = $remaining . ' month' . ($remaining !== 1 ? 's' : '') . ' remaining';
            $guaranteeClass = 'badge-info';
        }
    } else {
        $guaranteeLabel = 'Guaranteed';
        $guaranteeClass = 'badge-info';
    }
}

// No-guarantee details (issues #10, #14, #15): shown for Guarantee = No.
$ngExamPassed = ng_row_value($contact, NG_COL_EXAM_PASSED);
$ngExamPassed = ($ngExamPassed === null || $ngExamPassed === '' || str_starts_with((string) $ngExamPassed, '0000')) ? null : substr((string) $ngExamPassed, 0, 10);
$ngDuration   = ng_course_duration($contact['enrolled_date'] ?? null, $ngExamPassed);
$ngFlag = static function ($value): string {
    if ($value === null || $value === '') return 'Not recorded';
    return ((int) $value === 1) ? 'Yes' : 'No';
};
$ngPaymentMissed = $ngFlag(ng_row_value($contact, NG_COL_PAY_MISSED));
$ngFailedExam    = $ngFlag(ng_row_value($contact, NG_COL_FAILED_EXAM));
$ngOtherReason   = trim((string) (ng_row_value($contact, NG_COL_OTHER_REASON) ?? ''));
$ngFormatDate = static function (?string $date): string {
    if ($date === null || $date === '' || str_starts_with($date, '0000')) return 'Not recorded';
    $t = strtotime($date);
    return $t ? date('d M Y', $t) : $date;
};

// Build simple activity timeline
$timeline = [];

foreach ($notes as $n) {
    $timeline[] = [
        'date'  => $n['date'] ?? null,
        'type'  => 'note',
        'title' => $n['title'] ?? 'Note',
        'body'  => $n['content'] ?? '',
        'id'    => $n['id'] ?? null,
    ];
}
foreach ($calls as $c) {
    $timeline[] = [
        'date'  => $c['call_date'] ?? $c['date'] ?? null,
        'type'  => 'call',
        'title' => 'Call',
        'body'  => $c['notes'] ?? $c['outcome'] ?? $c['content'] ?? '',
        'id'    => $c['id'] ?? null,
    ];
}
foreach ($emails as $e) {
    $timeline[] = [
        'date'  => $e['email_date'] ?? $e['date'] ?? null,
        'type'  => 'email',
        'title' => $e['subject'] ?? 'Email',
        'body'  => $e['body'] ?? $e['content'] ?? '',
        'id'    => $e['id'] ?? null,
    ];
}
foreach ($links as $l) {
    $timeline[] = [
        'date'  => $l['created_at'] ?? $l['date'] ?? null,
        'type'  => 'link',
        'title' => 'Job Link',
        'body'  => $l['url'] ?? $l['link'] ?? $l['title'] ?? '',
        'id'    => $l['id'] ?? null,
    ];
}

usort($timeline, function ($a, $b) {
    $ta = $a['date'] ? strtotime($a['date']) : 0;
    $tb = $b['date'] ? strtotime($b['date']) : 0;
    return $tb <=> $ta;
});
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? '')) ?> | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/contact.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/contact.css'); ?>">
    <link rel="stylesheet" href="<?= crm_asset_url('css/github.css') ?>">
    <link rel="stylesheet" href="<?= crm_asset_url('css/custom-fields.css') ?>">
    <?php if ($ivyPvOn): ?><link rel="stylesheet" href="<?= crm_asset_url('css/ivy.css') ?>"><?php endif; ?>
    <style>
/* Tags, note types and required-before-Placed (Settings → Lists & tags) */
.pv-tags { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 8px; }
.pv-tags__empty { font-size: .78rem; color: #94a3b8; }
.pv-tags__edit { border: 1px dashed rgba(0, 178, 169, .55); background: transparent; color: var(--color-vibrant-teal, #00b2a9); font-size: .74rem; font-weight: 700; border-radius: 999px; padding: 2px 10px; cursor: pointer; width: auto; }
.pv-tags__edit:hover { background: rgba(0, 178, 169, .08); }
.pv-tags__edit:focus-visible { outline: 2px solid var(--color-vibrant-teal, #00b2a9); outline-offset: 2px; }
.pv-note-type { margin-left: 6px; font-size: .66rem; vertical-align: 1px; }
.pv-missing { margin: 0 0 14px; padding: 10px 14px; border-radius: 10px; background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; font-size: .84rem; }
.pv-missing strong { display: block; margin-bottom: 2px; }
.pv-missing ul { margin: 6px 0 0; padding-left: 18px; }
html[data-theme="dark"] .pv-missing { background: rgba(251, 146, 60, .12); border-color: rgba(251, 146, 60, .35); color: #fdba74; }
.cv-card { margin-bottom: 20px; }
.cv-card__head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.cv-card__head h3 { margin: 0; }
.cv-card__head .edit-btn:disabled { opacity: .45; cursor: not-allowed; }
.cv-empty, .cv-hint { margin: 8px 0 0; font-size: .84rem; color: #64748b; }
.cv-list { list-style: none; margin: 10px 0 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
.cv-row { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; padding: 8px 10px; border-radius: 12px; border: 1px solid rgba(15, 23, 42, .07); }
.cv-row.is-current { border-color: rgba(0, 178, 169, .45); background: rgba(0, 178, 169, .06); }
.cv-row .cv-pick { width: 16px !important; height: 16px; flex: none; margin: 0; accent-color: #00b2a9; }
.cv-ver { flex: none; min-width: 34px; text-align: center; font-weight: 800; font-size: .8rem; padding: 3px 6px; border-radius: 8px; background: rgba(15, 23, 42, .06); }
.cv-row.is-current .cv-ver { background: #00b2a9; color: #fff; }
.cv-main { flex: 1 1 0; min-width: 0; display: flex; flex-direction: column; }
.cv-name { color: inherit; font-weight: 600; font-size: .88rem; text-decoration: none; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cv-name:hover { text-decoration: underline; }
.cv-meta { font-size: .76rem; color: #64748b; }
.cv-current { display: inline-block; font-weight: 700; color: #0f766e; margin-right: 4px; }
.cv-score { font-weight: 700; color: #1d4ed8; }
.cv-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 4px; flex: 1 0 100%; }
.cv-action { width: auto; border: 1px solid rgba(15, 23, 42, .12); background: transparent; color: inherit; border-radius: 8px; padding: 4px 8px; font-size: .74rem; font-weight: 600; cursor: pointer; text-decoration: none; font-family: inherit; white-space: nowrap; }
.cv-action:hover { border-color: #00b2a9; color: #0f766e; }
.cv-action--quiet { border-color: transparent; color: #64748b; }
.cv-status { margin: 8px 0 0; font-size: .82rem; font-weight: 600; color: #047857; }
.cv-status.is-error { color: #b91c1c; }
.cv-tag { flex: none; margin-right: 8px; font-size: .7rem; font-weight: 700; padding: 2px 7px; border-radius: 999px; background: rgba(0, 178, 169, .12); color: #0f766e; }
.cv-mark-btn { width: auto; flex: none; margin-right: 6px; border: 1px dashed rgba(0, 178, 169, .6); background: transparent; color: #0f766e; border-radius: 999px; padding: 2px 8px; font-size: .7rem; font-weight: 600; cursor: pointer; font-family: inherit; }
.cv-upload-check { display: flex; align-items: flex-start; gap: 10px; margin-top: 14px; font-size: .86rem; cursor: pointer; }
.cv-upload-check input { width: 16px !important; height: 16px; margin-top: 2px; flex: none; accent-color: #00b2a9; }
.cv-upload-check strong { display: block; }
.cv-upload-check span { color: #64748b; }
.cv-upload-check strong { color: inherit; }
html[data-theme="dark"] .cv-row { border-color: rgba(255, 255, 255, .1); }
html[data-theme="dark"] .cv-row.is-current { background: rgba(45, 212, 191, .08); border-color: rgba(45, 212, 191, .4); }
html[data-theme="dark"] .cv-ver { background: rgba(255, 255, 255, .08); }
html[data-theme="dark"] .cv-row.is-current .cv-ver { background: #2dd4bf; color: #04201e; }
html[data-theme="dark"] .cv-empty, html[data-theme="dark"] .cv-hint, html[data-theme="dark"] .cv-meta, html[data-theme="dark"] .cv-action--quiet, html[data-theme="dark"] .cv-upload-check span { color: #94a3b8; }
html[data-theme="dark"] .cv-current, html[data-theme="dark"] .cv-tag, html[data-theme="dark"] .cv-mark-btn { color: #5eead4; }
html[data-theme="dark"] .cv-score { color: #93c5fd; }
html[data-theme="dark"] .cv-action { border-color: rgba(255, 255, 255, .16); }
html[data-theme="dark"] .cv-status { color: #6ee7b7; }
html[data-theme="dark"] .cv-status.is-error { color: #fca5a5; }
.msg-warn { margin: 0 0 12px; padding: 8px 12px; border-radius: 10px; background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; font-size: .82rem; }
.msg-done { margin: 4px 0 0; font-size: .82rem; font-weight: 600; color: #047857; }
#msgBody { font-family: inherit; line-height: 1.5; resize: vertical; min-height: 200px; }
html[data-theme="dark"] .msg-warn { background: rgba(251, 146, 60, .12); border-color: rgba(251, 146, 60, .35); color: #fdba74; }
html[data-theme="dark"] .msg-done { color: #6ee7b7; }
html[data-theme="dark"] .pv-tags__edit { color: #5eead4; border-color: rgba(94, 234, 212, .5); }
.tag-pick { border: 0; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
.tag-pick__opt { display: inline-flex; align-items: center; gap: 7px; padding: 6px 10px; border: 1px solid rgba(15, 23, 42, .12); border-radius: 10px; cursor: pointer; font-size: .88rem; }
.tag-pick__opt input { width: 15px !important; height: 15px; margin: 0; padding: 0; accent-color: var(--color-vibrant-teal, #00b2a9); }
.tag-pick__opt:has(input:checked) { border-color: var(--color-vibrant-teal, #00b2a9); background: rgba(0, 178, 169, .08); }
html[data-theme="dark"] .tag-pick__opt { border-color: rgba(255, 255, 255, .14); }
        .info-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 0.78rem;
            font-weight: 700;
            white-space: nowrap;
        }
        .badge-success { background: #d1fae5; color: #065f46; }
        .badge-warning { background: #fef3c7; color: #92400e; }
        .badge-danger  { background: #fee2e2; color: #991b1b; }
        .badge-info    { background: #e0f2fe; color: #0369a1; }
        .badge-neutral { background: #f3f4f6; color: #4b5563; }
        .badge-purple  { background: #f3e8ff; color: #6b21a8; }

        .top-meta-row {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
            margin-bottom: 16px;
        }

        .section-title {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 14px;
        }
        .section-title h3 {
            margin: 0;
            font-size: 1.05rem;
            font-weight: 700;
        }

        .timeline-item {
            display: flex;
            gap: 12px;
            padding: 12px 0;
            border-bottom: 1px solid rgba(0,0,0,0.06);
        }
        .timeline-item:last-child { border-bottom: none; }
        .timeline-icon {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 0.9rem;
        }
        .timeline-icon.note  { background: #e0f2fe; color: #0369a1; }
        .timeline-icon.call  { background: #d1fae5; color: #065f46; }
        .timeline-icon.email { background: #fef3c7; color: #92400e; }
        .timeline-icon.link  { background: #f3e8ff; color: #6b21a8; }
        .timeline-body { flex: 1; min-width: 0; }
        .timeline-meta {
            font-size: 0.75rem;
            color: #888;
            margin-bottom: 2px;
        }
        .timeline-title {
            font-weight: 700;
            font-size: 0.9rem;
            color: #222;
            margin-bottom: 3px;
        }
        .timeline-text {
            font-size: 0.85rem;
            color: #555;
            word-break: break-word;
        }

        .empty-state {
            color: #888;
            font-size: 0.9rem;
            padding: 8px 0;
        }

        .link-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 8px 0;
            border-bottom: 1px solid #f0f0f0;
        }
        .link-row:last-child { border-bottom: none; }
        .link-row a {
            color: var(--color-vibrant-teal, #00b2a9);
            text-decoration: none;
            font-weight: 600;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            flex: 1;
        }
        .link-row a:hover { text-decoration: underline; }

        /* Page header card (name, badges, actions, notes + status switches) */
        .glass-card.contact-header-card {
            background: #ffffff !important;
            padding: 20px 24px;
            margin-bottom: 20px;
            overflow: visible;
        }
        .contact-header__top { margin-bottom: 0 !important; align-items: flex-start; }
        .contact-header__who { min-width: 0; flex: 1 1 auto; }
        .contact-header__who h1 { overflow-wrap: anywhere; }
        .contact-header__who .top-meta-row { margin-bottom: 0; }
        .contact-header__actions { display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; }
        .contact-header__controls {
            margin-top: 16px; padding-top: 16px;
            border-top: 1px solid rgba(15, 23, 42, 0.08);
            row-gap: 10px;
        }
        html[data-theme="dark"] .glass-card.contact-header-card { background: #111827 !important; }
        .merge-notice { margin-bottom: 16px; padding: 12px 16px; border-radius: 14px; background: #e6f7f6; border: 1px solid rgba(0, 178, 169, .45); color: #0f172a; font-size: .9rem; }
        html[data-theme="dark"] .merge-notice { background: #0f2b2c; color: #e2e8f0; }
        .merge-notice a { color: var(--color-vibrant-teal, #00b2a9); font-weight: 700; }
        html[data-theme="dark"] .contact-header__controls { border-top-color: rgba(255, 255, 255, 0.08); }
        @media (max-width: 900px) {
            .contact-header__actions { justify-content: flex-start; width: 100%; }
        }
        @media (max-width: 600px) {
            .glass-card.contact-header-card { padding: 16px; }
        }

        .placement-card {
            border: 1px solid rgba(26,127,90,0.25);
            background: linear-gradient(135deg, rgba(26,127,90,0.06), rgba(37,176,125,0.08));
        }
    </style>
<?= crm_head_assets() ?>
</head>
<body style="scrollbar-width: none; -ms-overflow-style: none;">

<!-- HEADER -->
<?= crm_top_nav(['username' => $username ?? '', 'profile_pic' => $profile_pic ?? '', 'menu' => false]) ?>
<?php render_profile_modal($userData ?? []); ?>

<?php if ($isPlaced): ?>
<div id="placedBanner" style="
    position: fixed; top: 0; left: 0; right: 0; z-index: 9999;
    display: flex; align-items: center; justify-content: center; gap: 18px;
    background: linear-gradient(135deg, #1a7f5a 0%, #25b07d 50%, #1a7f5a 100%);
    background-size: 200% 200%; animation: bannerShimmer 3s ease infinite;
    padding: 18px 40px; box-shadow: 0 4px 24px rgba(26,127,90,0.45); cursor: pointer;
" onclick="document.getElementById('placedBanner').style.display='none'">
    <div style="text-align:center;line-height:1.25;">
        <div style="font-family:'Inter',sans-serif;font-size:1.55rem;font-weight:800;color:#fff;letter-spacing:.03em;text-shadow:0 2px 8px rgba(0,0,0,.18);">
            🎉 <?php echo htmlspecialchars($contact['name'] . ' ' . $contact['surname']); ?> has been Placed!
        </div>
        <?php if (!empty($contact['placement_date'])): ?>
        <div style="font-size:.88rem;color:rgba(255,255,255,.82);margin-top:3px;font-weight:500;">
            Placed on <?php echo date('d F Y', strtotime($contact['placement_date'])); ?>
        </div>
        <?php endif; ?>
        <div style="font-size:.75rem;color:rgba(255,255,255,.55);margin-top:4px;">Click to dismiss</div>
    </div>
</div>
<style>
@keyframes bannerShimmer {
    0%   { background-position: 0% 50%; }
    50%  { background-position: 100% 50%; }
    100% { background-position: 0% 50%; }
}
</style>
<?php endif; ?>

<!-- SIDEBAR -->
<?php crm_sidebar(); ?>

<!-- MAIN -->
<main class="dashboard-container">
    <div class="main-content">
        <?php $mergedCount = (int) ($_GET['merged'] ?? 0); if ($mergedCount > 0): ?>
        <div class="merge-notice" role="status">
            Merged <?= $mergedCount ?> other record<?= $mergedCount === 1 ? '' : 's' ?> into this contact. Their notes, files and tasks are here now; the old record<?= $mergedCount === 1 ? ' is' : 's are' ?> in the <a href="contacts.php?tab=bin">recycle bin</a> for 30 days.
        </div>
        <?php endif; ?>

        <!-- Page header card: name + badges, actions, then notes and status switches -->
        <div class="glass-card contact-header-card">
        <div class="header-row contact-header__top">
            <div class="contact-header__who">
                <h1 style="margin:0;font-size:1.5rem;font-weight:800;">
                    <?= htmlspecialchars(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? '')) ?>
                </h1>
                <div class="top-meta-row" style="margin-top:8px;margin-bottom:0;">
                    <?php if (!empty($contact['package'])): ?>
                        <span class="info-badge badge-purple"><?= htmlspecialchars($contact['package']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($contact['assigned_user'])): ?>
                        <span class="info-badge badge-info"><?= htmlspecialchars($contact['assigned_user']) ?></span>
                    <?php endif; ?>
                    <span class="info-badge <?= $guaranteeClass ?>"><?= htmlspecialchars($guaranteeLabel) ?></span>
                    <span class="info-badge <?= $deadlineClass ?>"><?= htmlspecialchars($deadlineLabel) ?></span>
                    <?php if ($isPlaced): ?>
                        <span class="info-badge badge-success">Placed</span>
                    <?php endif; ?>
                </div>
                <?php if ($pvTags): ?>
                <div class="pv-tags">
                    <span class="crm-chips" data-tag-chips><?= tags_chips($pvContactTags, $pvTags) ?></span>
                    <span class="pv-tags__empty" data-tag-empty<?= $pvContactTags ? ' hidden' : '' ?>>No tags</span>
                    <?php if ($pvCanTag): ?><button type="button" class="pv-tags__edit" data-tag-edit>Tags</button><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="contact-header__actions">
                <a href="contacts.php" class="edit-btn">
                    Back
                </a>
                <a href="ATS_dashboard.php?contact_id=<?= (int)$id ?>" class="edit-btn" title="Check this candidate's CV against a job">
                    ATS check
                </a>
                <?php if ($pvMessages): ?>
                <button type="button" class="edit-btn" data-msg-open title="A ready-made message filled in for this student">
                    Message
                </button>
                <?php endif; ?>
                <?php if ($current_role === 'boss'): ?>
                <a href="editContact.php?id=<?= (int)$id ?>" class="edit-btn">
                    Edit
                </a>
                <?php endif; ?>
            </div>
        </div>

            <div class="top-bar-buttons contact-header__controls">
                <button class="btn glass-btn" onclick="openForm('note')">
                    Notes
                </button>
                <?php
                function renderToggle($label, $className, $contactId, $isActive, $trackClass) {
                    $state = $isActive ? 1 : 0;
                    return '
                    <div class="' . $className . ' toggle-wrapper"
                         data-contact-id="' . $contactId . '"
                         data-state="' . $state . '">
                        <div class="toggle-track ' . ($isActive ? $trackClass : 'not-' . $trackClass) . '">
                            <div class="toggle-circle"></div>
                        </div>
                        <span class="toggle-label">' . $label . '</span>
                    </div>';
                }
                echo renderToggle('Active',    'active-toggle-wrapper', $contact['id'], !empty($contact['active']),     'active');
                echo renderToggle('Opted Out', 'opted-out-toggle',      $contact['id'], !empty($contact['opted_out']),  'opted-out');
                echo renderToggle('Placed',    'placed-toggle',         $contact['id'], $isPlaced,                      'placed');
                ?>
                <?php
                echo renderToggle('Defaulter',  'defaulter-toggle',  $contact['id'], !empty($contact['defaulter']),  'defaulter');
                echo renderToggle('No Contact', 'NoContact-toggle',  $contact['id'], !empty($contact['NoContact']),  'NoContact');
                ?>
            </div>
        </div>

        <?php if ($ivyPvOn): ?>
        <!-- Ivy -->
        <section class="glass-card ivy-panel" id="ivy" aria-labelledby="ivy-pv-title">
            <header class="ivy-panel__head">
                <h3 id="ivy-pv-title" class="ivy-title"><img src="../assets/img/ivy/ivy-icon.svg" alt="" width="24" height="24"> Ivy</h3>
                <span class="ivy-panel__note">Suggestions from your CRM's own history. Check before acting.</span>
            </header>
            <?php if (!$ivyPv): ?>
                <p class="ivy-panel__empty">Ivy only looks at students still being worked with. <?= $isPlaced ? 'This student is placed.' : 'This student is opted out or no longer active.' ?></p>
            <?php else: ?>
                <p class="ivy-panel__summary"><?= htmlspecialchars($ivyPv['summary']) ?></p>
                <div class="ivy-panel__grid">
                    <div>
                        <h4>Needs attention</h4>
                        <?php if (!$ivyPv['flags']): ?>
                            <p class="ivy-panel__ok">Nothing flagged. On track.</p>
                        <?php else: ?>
                            <ul class="ivy-flags">
                                <?php foreach ($ivyPv['flags'] as $f): ?>
                                <li><?= ivy_chip($f) ?> <span><?= htmlspecialchars($f['text']) ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                        <?php if ($ivyPv['next']): ?>
                            <h4>Next step</h4>
                            <p class="ivy-panel__next"><?= htmlspecialchars($ivyPv['next']) ?></p>
                        <?php endif; ?>
                    </div>
                    <div>
                        <h4>Roles to look at</h4>
                        <?php if ($ivyPv['jobs']): ?>
                            <ul class="ivy-jobs">
                                <?php foreach ($ivyPv['jobs'] as $j): ?>
                                <li><span><?= htmlspecialchars($j['title']) ?></span><small><?= (int) $j['placed'] ?> placed</small></li>
                                <?php endforeach; ?>
                            </ul>
                            <p class="ivy-panel__hint">Roles past <?= htmlspecialchars(trim((string) $contact['course'])) ?> students were placed in.</p>
                        <?php else: ?>
                            <p class="ivy-panel__hint">Ivy hasn't seen placements with a job title on this course yet.</p>
                        <?php endif; ?>
                    </div>
                </div>
                <details class="ivy-draft">
                    <summary>Draft a check-in message</summary>
                    <p class="ivy-panel__hint">A starting point to adapt. Ivy never sends anything.</p>
                    <textarea id="ivy-draft-text" rows="8" aria-label="Draft check-in message"><?= htmlspecialchars($ivyPv['draft'] . "\n" . ($userData['username'] ?? '')) ?></textarea>
                    <button type="button" class="edit-btn" data-ivy-copy="ivy-draft-text">Copy</button>
                </details>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <div class="dashboard-main-grid">

            <!-- LEFT COLUMN -->
            <div class="col-left">

                <!-- Contact Information -->
                <div class="glass-card">
                    <div class="section-title">
                        <h3>Contact Information</h3>
                    </div>
                    <div class="form-grid">
                        <?php
                        $fields = [
                            'Name'      => $contact['name']      ?? 'N/A',
                            'Surname'   => $contact['surname']   ?? 'N/A',
                            'Course'    => $contact['course']    ?? 'N/A',
                            'Email'     => $contact['email']     ?? 'N/A',
                            'Phone'     => $contact['phone']     ?? 'N/A',
                            'Company'   => $contact['company']   ?? 'N/A',
                            'Job Title' => $contact['job_title'] ?? 'N/A',
                            'Address'   => $contact['address']   ?? 'N/A',
                        ];
                        foreach ($fields as $lbl => $val): ?>
                        <div class="form-group">
                            <label><?php echo $lbl; ?></label>
                            <p><?php echo htmlspecialchars((string)$val); ?></p>
                        </div>
                        <?php endforeach; ?>

                        <div class="form-group">
                            <label>Profile ID</label>
                            <p>
                                <?php if (!empty($contact['profile_id'])): ?>
                                    <a href="https://app.hubspot.com/contacts/7967303/record/0-1/<?php echo urlencode($contact['profile_id']); ?>"
                                       target="_blank" rel="noopener noreferrer">
                                        <?php echo htmlspecialchars($contact['profile_id']); ?>
                                    </a>
                                <?php else: ?>N/A<?php endif; ?>
                            </p>
                        </div>

                        <div class="form-group" style="grid-column:span 2;">
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                                <label style="margin:0;font-weight:bold;width:130px;">Social Profiles</label>
                                <button class="btn glass-btn" onclick="openSocialModal()" style="padding:5px 10px;font-size:0.8em;">
                                    Edit
                                </button>
                            </div>
                            <div style="display:flex;gap:20px;align-items:center;padding-top:5px;">
                                <?php if (!empty($contact['linkedin'])): ?>
                                    <a href="<?php echo htmlspecialchars($contact['linkedin']); ?>" target="_blank" rel="noopener noreferrer" style="color:#0077b5;font-size:24px;" title="LinkedIn" aria-label="LinkedIn"><i class="bi bi-linkedin"></i></a>
                                <?php endif; ?>
                                <?php if (!empty($contact['github'])): ?>
                                    <a href="<?php echo htmlspecialchars($contact['github']); ?>" target="_blank" rel="noopener noreferrer" class="social-github" style="font-size:24px;" title="GitHub" aria-label="GitHub"><i class="bi bi-github"></i></a>
                                <?php endif; ?>
                                <?php if (!empty($contact['portfolio'])): ?>
                                    <a href="<?php echo htmlspecialchars($contact['portfolio']); ?>" target="_blank" rel="noopener noreferrer" style="color:#ff5722;font-size:24px;" title="Portfolio" aria-label="Portfolio"><i class="bi bi-globe"></i></a>
                                <?php endif; ?>
                                <?php if (empty($contact['linkedin']) && empty($contact['github']) && empty($contact['portfolio'])): ?>
                                    <p style="margin:0;color:#888;">N/A</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- More details: custom fields set up in Settings → Custom fields -->
                <?php
                try {
                    echo cf_render_card(cf_fields($conn), cf_values_for_contact($conn, (int) $id), $contact, (string) $current_role, (string) $username, $csrfToken);
                } catch (Throwable $e) {
                    error_log('contact_preview: custom fields: ' . $e->getMessage());
                }
                ?>

                <!-- GitHub (tech students, or anyone with a GitHub link) -->
                <?php
                $ghLink = trim((string) ($contact['github'] ?? ''));
                $ghUser = github_username_from_url($ghLink);
                if ($ghLink !== '' || github_is_tech_course($contact['course'] ?? null)):
                ?>
                <div class="glass-card gh-panel gh-scope" id="github"<?php if ($ghUser !== null): ?> data-gh-preview data-contact-id="<?= (int) $id ?>" data-gh-user="<?= htmlspecialchars($ghUser) ?>" data-csrf="<?= htmlspecialchars($csrfToken) ?>"<?php endif; ?>>
                    <div class="section-title">
                        <h3>GitHub</h3>
                        <?php if ($ghUser !== null): ?>
                        <div class="gh-panel__actions">
                            <span class="gh-updated" data-gh-updated aria-live="polite"></span>
                            <button type="button" class="gh-btn" data-gh-refresh>Refresh</button>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div data-gh-body aria-live="polite">
                        <?php if ($ghUser === null && $ghLink === ''): ?>
                        <div class="gh-state">
                            <strong>No GitHub link yet</strong>
                            <p>Add <?= htmlspecialchars((string) ($contact['name'] ?? 'the student')) ?>’s GitHub profile to see their contributions, languages and latest projects here.</p>
                            <button type="button" class="gh-btn" onclick="openGithubLink()">Add GitHub link</button>
                        </div>
                        <?php elseif ($ghUser === null): ?>
                        <div class="gh-state gh-state--invalid">
                            <strong>Invalid GitHub link</strong>
                            <p>“<?= htmlspecialchars(mb_strimwidth($ghLink, 0, 80, '…')) ?>” isn’t a GitHub profile address. Use a link like https://github.com/username.</p>
                            <button type="button" class="gh-btn" onclick="openGithubLink()">Fix the link</button>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Dates, Package & Guarantee -->
                <div class="glass-card">
                    <div class="section-title">
                        <h3>Dates, Package & Guarantee</h3>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Enrolled Date</label>
                            <p><?= htmlspecialchars($contact['enrolled_date'] ?? 'N/A') ?></p>
                        </div>
                        <div class="form-group">
                            <label>Start Date</label>
                            <p><?= htmlspecialchars($contact['start_date'] ?? 'N/A') ?></p>
                        </div>
                        <div class="form-group">
                            <label>Deadline Date</label>
                            <p>
                                <?= htmlspecialchars($contact['end_date'] ?? 'N/A') ?>
                                <?php if ($endDate): ?>
                                    <span class="info-badge <?= $deadlineClass ?>" style="margin-left:6px;"><?= htmlspecialchars($deadlineLabel) ?></span>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="form-group">
                            <label>Package</label>
                            <p><?= htmlspecialchars($contact['package'] ?? 'N/A') ?></p>
                        </div>
                        <div class="form-group">
                            <label>Assigned User</label>
                            <p><?= htmlspecialchars($contact['assigned_user'] ?? 'N/A') ?></p>
                        </div>
                        <div class="form-group">
                            <label>Certificate</label>
                            <p><?= htmlspecialchars($contact['certificate'] ?? 'N/A') ?></p>
                        </div>
                        <div class="form-group">
                            <label>Guaranteed</label>
                            <p><?= $isGuaranteed ? 'Yes' : 'No' ?></p>
                        </div>
                        <div class="form-group">
                            <label>Refund Given</label>
                            <p><?= $isRefunded ? 'Yes' : 'No' ?></p>
                        </div>
                        <div class="form-group" style="grid-column:span 2;">
                            <label>Guarantee Status</label>
                            <p><span class="info-badge <?= $guaranteeClass ?>"><?= htmlspecialchars($guaranteeLabel) ?></span></p>
                        </div>
                    </div>
                </div>

                <?php if (!$isGuaranteed): ?>
                <!-- No-Guarantee Details -->
                <div class="glass-card">
                    <div class="section-title">
                        <h3>No-Guarantee Details</h3>
                        <?php if (strtolower($current_role) === 'boss'): ?>
                            <a href="editContact.php?id=<?= (int) $contact['id'] ?>" class="btn glass-btn" style="padding:5px 10px;font-size:0.8em;text-decoration:none;">
                                Edit
                            </a>
                        <?php endif; ?>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Enrolled Date</label>
                            <p><?= htmlspecialchars($ngFormatDate($contact['enrolled_date'] ?? null)) ?></p>
                        </div>
                        <div class="form-group">
                            <label>Exam Passed Date</label>
                            <p><?= htmlspecialchars($ngFormatDate($ngExamPassed)) ?></p>
                        </div>
                        <div class="form-group" style="grid-column:span 2;">
                            <label>Time Taken to Complete the Course</label>
                            <p>
                                <?php if ($ngDuration !== null): ?>
                                    <span class="info-badge badge-info"><?= htmlspecialchars($ngDuration['label']) ?></span>
                                    <span style="color:#888;font-size:.8rem;margin-left:6px;"><?= (int) $ngDuration['days'] ?> day<?= $ngDuration['days'] === 1 ? '' : 's' ?></span>
                                <?php elseif ($ngExamPassed === null): ?>
                                    <span class="info-badge badge-neutral">Not completed yet</span>
                                <?php else: ?>
                                    <span class="info-badge badge-warning">Check the dates: the exam date is before the enrolled date</span>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="form-group">
                            <label>Payment Missed</label>
                            <p><?php if ($ngPaymentMissed === 'Yes'): ?><span class="info-badge badge-danger">Yes</span><?php else: ?><?= $ngPaymentMissed ?><?php endif; ?></p>
                        </div>
                        <div class="form-group">
                            <label>Failed Exam</label>
                            <p><?php if ($ngFailedExam === 'Yes'): ?><span class="info-badge badge-danger">Yes</span><?php else: ?><?= $ngFailedExam ?><?php endif; ?></p>
                        </div>
                        <div class="form-group" style="grid-column:span 2;">
                            <label>Other Reason</label>
                            <p><?= $ngOtherReason !== '' ? htmlspecialchars($ngOtherReason) : 'None given' ?></p>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($isPlaced): ?>
                <!-- Placement Details -->
                <div class="glass-card placement-card">
                    <div class="section-title">
                        <h3>Placement Details</h3>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Placement Date</label>
                            <div class="placement-date-row">
                                <?php if (!empty($contact['placement_date'])): ?>
                                    <p id="placementDateText"><?= htmlspecialchars(date('d M Y', strtotime($contact['placement_date']))) ?></p>
                                    <button type="button" class="placement-date-btn" data-open-placement="change">
                                        Change date
                                    </button>
                                <?php else: ?>
                                    <p id="placementDateText" class="placement-date-missing">Not set</p>
                                    <button type="button" class="placement-date-btn placement-date-btn--warn" data-open-placement="change">
                                        Add date
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Placed Company</label>
                            <p><?= htmlspecialchars($contact['placed_company'] ?? $contact['company'] ?? 'N/A') ?></p>
                        </div>
                        <div class="form-group">
                            <label>Placed Job Title</label>
                            <p><?= htmlspecialchars($contact['placed_job_title'] ?? $contact['job_title'] ?? 'N/A') ?></p>
                        </div>
                        <div class="form-group">
                            <label>Status</label>
                            <p><span class="info-badge badge-success">Successfully Placed</span></p>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Workflow Progress -->
                <div class="glass-card">
                    <h3>Workflow Progress</h3>
                    <?php
                    $total      = count($default_steps);
                    $completed  = count(array_filter($workflow_steps, fn($s) => $s['status'] === 'complete'));
                    $percentage = ($total > 0) ? round(($completed / $total) * 100) : 0;
                    ?>
                    <div style="margin-bottom:10px;font-weight:600;color:#555;">
                        Progress: <?php echo $percentage; ?>% Complete (<?= $completed ?>/<?= $total ?>)
                    </div>
                    <div class="workflow-graph">
                        <div class="progress-line"></div>
                        <div class="workflow-stepper">
                            <?php foreach ($default_steps as $step_name):
                                $matches   = array_filter($workflow_steps, fn($s) => $s['step_name'] === $step_name);
                                $step      = !empty($matches) ? reset($matches) : null;
                                $status    = $step ? $step['status'] : 'incomplete';
                                $cssStatus = str_replace(' ', '-', $status);
                            ?>
                            <div class="step-item"
                                 onclick="toggleStep(<?php echo (int) $id; ?>, <?= htmlspecialchars(json_encode($step_name, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode((string) $status), ENT_QUOTES, 'UTF-8') ?>)">
                                <div class="step-circle status-<?php echo $cssStatus; ?>"></div>
                                <span class="step-label"><?php echo htmlspecialchars($step_name); ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Activity Timeline -->
                <div class="glass-card">
                    <div class="section-title">
                        <h3>Activity Timeline</h3>
                    </div>
                    <?php if (!empty($timeline)): ?>
                        <?php foreach (array_slice($timeline, 0, 20) as $item): ?>
                        <div class="timeline-item">
                            <div class="timeline-body">
                                <div class="timeline-meta">
                                    <?= $item['date'] ? date('d M Y, H:i', strtotime($item['date'])) : 'Unknown date' ?>
                                    · <?= ucfirst($item['type']) ?>
                                </div>
                                <div class="timeline-title"><?= htmlspecialchars($item['title']) ?></div>
                                <?php if (!empty($item['body'])): ?>
                                <div class="timeline-text"><?= nl2br(htmlspecialchars(mb_strimwidth($item['body'], 0, 200, '…'))) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p class="empty-state">No activity recorded yet.</p>
                    <?php endif; ?>
                </div>

            </div><!-- /col-left -->

            <!-- RIGHT COLUMN -->
            <div class="col-right">

                <!-- Notices Sent -->
                <div class="glass-card" style="margin-bottom:20px;">
                    <h3>Notices Sent</h3>
                    <div class="workflow-graph" style="margin-top:15px;">
                        <div class="progress-line"></div>
                        <div class="workflow-stepper">
                            <?php
                            $notices = [
                                'first_notice'  => '1st',
                                'second_notice' => '2nd',
                                'third_notice'  => '3rd',
                            ];
                            foreach ($notices as $col => $label):
                                $isSent    = filter_var($contact[$col] ?? false, FILTER_VALIDATE_BOOLEAN);
                                $cssStatus = $isSent ? 'complete' : 'incomplete';
                            ?>
                            <div class="step-item"
                                 onclick="toggleNotice('<?php echo $id; ?>', '<?php echo $col; ?>', <?php echo $isSent ? 'true' : 'false'; ?>)">
                                <div class="step-circle status-<?php echo $cssStatus; ?>"></div>
                                <span class="step-label"><?php echo htmlspecialchars($label); ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Uploaded Files -->
                <div class="glass-card" style="margin-bottom:20px;display:flex;flex-direction:column;height:235px;">
                    <h3>Uploaded Files</h3>
                    <ul class="activity-list" style="flex:1;overflow-y:auto;margin-bottom:10px;padding-right:5px;">
                        <?php if (!empty($files)): ?>
                            <?php foreach ($files as $file): ?>
                            <li style="display:flex;align-items:center;justify-content:space-between;padding:5px 0;border-bottom:1px solid #f0f0f0;">
                                <?php $fileUrl = '../actions/download_file.php?id=' . (int) $file['id']; ?>
                                <?php /* PDFs and images open in a new tab/window; other files download in place. */ ?>
                                <a href="<?php echo htmlspecialchars($fileUrl); ?>"
                                   <?php echo crm_upload_is_inline((string) $file['file_name']) ? 'target="_blank" rel="noopener noreferrer"' : 'download'; ?>
                                   style="text-decoration:none;color:#333;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;padding-right:10px;">
                                    <?php echo htmlspecialchars((string) ($file['file_name'] ?? '')); ?>
                                </a>
                                <?php $fcv = $pvCvOf[(int) $file['id']] ?? null; if ($fcv): ?>
                                    <span class="cv-tag" title="CV version <?= (int) $fcv['version'] ?>">CV v<?= (int) $fcv['version'] ?></span>
                                <?php elseif ($pvCanFiles && cv_is_cv_name((string) ($file['file_name'] ?? ''))): ?>
                                    <button type="button" class="cv-mark-btn" data-cv-op="mark" data-file="<?= (int) $file['id'] ?>" title="Add this file as the newest CV version">Mark as CV</button>
                                <?php endif; ?>
                                <button class="edit-btn"
                                        onclick="deleteFile(<?php echo $file['id']; ?>, '<?php echo htmlspecialchars(addslashes((string) ($file['file_name'] ?? '')), ENT_QUOTES); ?>')"
                                        style="flex-shrink:0;padding:3px 10px;font-size:0.78rem;">
                                    Delete
                                </button>
                            </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li style="color:#888;">No files uploaded.</li>
                        <?php endif; ?>
                    </ul>
                    <button class="btn glass-btn" onclick="CrmModal.open('fileModal')">
                        Upload File
                    </button>
                </div>

                <!-- CV versions (includes/cv_versions.php, assets/js/cv-versions.js) -->
                <div class="glass-card cv-card" id="cvVersions" data-contact="<?= (int) $id ?>">
                    <div class="cv-card__head">
                        <h3>CV versions</h3>
                        <?php if ($pvCvComparable >= 2): ?>
                        <button type="button" class="edit-btn" id="cvCompareBtn" disabled title="Tick two CVs to compare">Compare</button>
                        <?php endif; ?>
                    </div>
                    <?php if (!$pvCvs): ?>
                        <p class="cv-empty">No CVs yet. When uploading, tick <strong>This is a CV</strong>, or use <strong>Mark as CV</strong> on a file above.</p>
                    <?php else: ?>
                    <?php if ($pvCvComparable >= 2): ?><p class="cv-hint">Tick two to compare them side by side.</p><?php endif; ?>
                    <ul class="cv-list">
                        <?php foreach ($pvCvs as $cv): ?>
                        <li class="cv-row<?= $cv['is_current'] ? ' is-current' : '' ?>">
                            <?php if ($pvCvComparable >= 2): ?>
                            <input type="checkbox" class="cv-pick" value="<?= (int) $cv['file_id'] ?>" data-version="<?= (int) $cv['version'] ?>" aria-label="Compare version <?= (int) $cv['version'] ?>"<?= cv_can_compare($cv['name']) ? '' : ' disabled title="Old .doc files can\'t be compared"' ?>>
                            <?php endif; ?>
                            <span class="cv-ver">v<?= (int) $cv['version'] ?></span>
                            <div class="cv-main">
                                <a href="../actions/download_file.php?id=<?= (int) $cv['file_id'] ?>" target="_blank" rel="noopener noreferrer" class="cv-name"><?= htmlspecialchars($cv['name']) ?></a>
                                <span class="cv-meta">
                                    <?php if ($cv['is_current']): ?><span class="cv-current">Current</span><?php endif; ?>
                                    <?= htmlspecialchars(date('j M Y', strtotime($cv['uploaded_at'] ?? $cv['added_at']))) ?>
                                    <?php if ($cv['best_score'] !== null): ?> · <span class="cv-score" title="Best ATS score for this version">ATS <?= (int) $cv['best_score'] ?></span><?php if ($cv['checks'] > 1): ?> (<?= (int) $cv['checks'] ?> checks)<?php endif; ?>
                                    <?php else: ?> · not checked yet<?php endif; ?>
                                </span>
                            </div>
                            <span class="cv-actions">
                                <a class="cv-action" href="ATS_dashboard.php?contact_id=<?= (int) $id ?>&amp;file_id=<?= (int) $cv['file_id'] ?>">ATS check</a>
                                <?php if ($pvCanFiles && !$cv['is_current']): ?>
                                <button type="button" class="cv-action" data-cv-op="current" data-file="<?= (int) $cv['file_id'] ?>">Make current</button>
                                <?php endif; ?>
                                <?php if ($pvCanFiles): ?>
                                <button type="button" class="cv-action cv-action--quiet" data-cv-op="unmark" data-file="<?= (int) $cv['file_id'] ?>" title="Stop treating this file as a CV. The file stays.">Remove</button>
                                <?php endif; ?>
                            </span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                    <p class="cv-status" id="cvStatus" role="status" hidden></p>
                </div>

                <!-- Recent Notes -->
                <div class="glass-card pv-notes-card" style="margin-bottom:20px;max-height:440px;overflow-y:auto;">
                    <h3>Recent Notes</h3>
                    <ul class="activity-list" style="padding:0;list-style:none;">
                        <?php if (!empty($notes)): ?>
                            <?php foreach ($notes as $note): ?>
                            <li class="pv-note">
                                <div class="pv-note__body">
                                    <strong>
                                        <?php
                                        echo !empty($note['date'])
                                            ? date('d M Y, H:i', strtotime($note['date']))
                                            : 'Unknown Date';
                                        ?>
                                    </strong>
                                    <?php $nt = $pvNoteTypes[$pvNoteTypeOf[(int) $note['id']] ?? 0] ?? null; if ($nt): ?>
                                        <?= crm_chip($nt['value'], $nt['colour'], 'pv-note-type') ?>
                                    <?php endif; ?>
                                    <?php if (!empty($note['title'])): ?>
                                        <span style="margin-left:8px;font-weight:600;color:var(--color-vibrant-teal);">
                                            — <?php echo htmlspecialchars($note['title']); ?>
                                        </span>
                                    <?php endif; ?>
                                    <br>
                                    <?php echo nl2br(htmlspecialchars($note['content'] ?? '')); ?>
                                </div>
                                <div class="pv-note__actions">
                                    <button type="button" class="edit-btn pv-note__edit"
                                        data-note-edit="<?= (int) $note['id'] ?>"
                                        data-note-title="<?= htmlspecialchars((string) ($note['title'] ?? ''), ENT_QUOTES) ?>"
                                        data-note-content="<?= htmlspecialchars((string) ($note['content'] ?? ''), ENT_QUOTES) ?>"
                                        data-note-type="<?= (int) ($pvNoteTypeOf[(int) $note['id']] ?? 0) ?>"
                                        data-note-type-name="<?= htmlspecialchars((string) ($nt['value'] ?? ''), ENT_QUOTES) ?>"
                                        aria-label="Edit this note">
                                        Edit
                                    </button>
                                    <button type="button" class="edit-btn pv-note__del" onclick="deleteNote(<?php echo (int) $note['id']; ?>)" aria-label="Delete this note">
                                        Delete
                                    </button>
                                </div>
                            </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li style="color:#888;">No notes available.</li>
                        <?php endif; ?>
                    </ul>
                </div>

                <!-- Calls -->
                <div class="glass-card" style="margin-bottom:20px;">
                    <div class="section-title">
                        <h3>Calls</h3>
                    </div>
                    <?php if (!empty($calls)): ?>
                        <?php foreach ($calls as $call): ?>
                        <div class="link-row">
                            <div style="flex:1;min-width:0;">
                                <div style="font-weight:600;font-size:.9rem;">
                                    <?= htmlspecialchars($call['outcome'] ?? $call['title'] ?? 'Call') ?>
                                </div>
                                <div style="font-size:.78rem;color:#888;">
                                    <?= !empty($call['call_date'] ?? $call['date'] ?? null)
                                        ? date('d M Y, H:i', strtotime($call['call_date'] ?? $call['date']))
                                        : 'No date' ?>
                                </div>
                                <?php if (!empty($call['notes'] ?? $call['content'] ?? null)): ?>
                                <div style="font-size:.82rem;color:#555;margin-top:2px;">
                                    <?= htmlspecialchars(mb_strimwidth($call['notes'] ?? $call['content'], 0, 120, '…')) ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p class="empty-state">No calls logged.</p>
                    <?php endif; ?>
                </div>

                <!-- Emails -->
                <div class="glass-card" style="margin-bottom:20px;">
                    <div class="section-title">
                        <h3>Emails</h3>
                    </div>
                    <?php if (!empty($emails)): ?>
                        <?php foreach ($emails as $email): ?>
                        <div class="link-row">
                            <div style="flex:1;min-width:0;">
                                <div style="font-weight:600;font-size:.9rem;">
                                    <?= htmlspecialchars($email['subject'] ?? 'Email') ?>
                                </div>
                                <div style="font-size:.78rem;color:#888;">
                                    <?= !empty($email['email_date'] ?? $email['date'] ?? null)
                                        ? date('d M Y, H:i', strtotime($email['email_date'] ?? $email['date']))
                                        : 'No date' ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p class="empty-state">No emails logged.</p>
                    <?php endif; ?>
                </div>

                <!-- Job Links -->
                <div class="glass-card" style="margin-bottom:20px;">
                    <div class="section-title">
                        <h3>Job Links</h3>
                    </div>
                    <?php if (!empty($links)): ?>
                        <?php foreach ($links as $link):
                            $url = $link['url'] ?? $link['link'] ?? '';
                            $title = $link['title'] ?? $url;
                        ?>
                        <div class="link-row">
                            <?php if ($url): ?>
                                <a href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener">
                                    <?= htmlspecialchars($title) ?>
                                </a>
                            <?php else: ?>
                                <span><?= htmlspecialchars($title) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p class="empty-state">No job links added.</p>
                    <?php endif; ?>
                </div>

            </div><!-- /col-right -->
        </div><!-- /dashboard-main-grid -->
    </div>
</main>

<!-- Popups: shared .crm-modal style (assets/css/crm-modal.css), always centred over a dimmed page -->
<div id="placementModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="placementModalTitle" style="--crm-modal-width:440px;">
    <form class="crm-modal__dialog" id="placementForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="placementModalTitle">Mark as placed</h2>
                <p class="crm-modal__subtitle" id="placementModalSub">When did <?php echo htmlspecialchars(trim(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? ''))); ?> start their placement?</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="placementError" role="alert" hidden></p>
            <?php if ($pvPlacedMissing && !$isPlaced): ?>
            <div class="pv-missing" data-placed-missing>
                <strong>Fill these in first</strong>
                <span>The boss made them required before a student is placed:</span>
                <ul><?php foreach ($pvPlacedMissing as $m): ?><li><?= htmlspecialchars($m) ?></li><?php endforeach; ?></ul>
            </div>
            <?php endif; ?>
            <div class="crm-field">
                <label for="placementDateInput">Placement date</label>
                <input type="date" id="placementDateInput" required min="2000-01-01"
                       max="<?= date('Y-m-d', strtotime('+1 year')) ?>"
                       value="<?= !empty($contact['placement_date']) ? htmlspecialchars(date('Y-m-d', strtotime($contact['placement_date']))) : date('Y-m-d') ?>">
                <span class="crm-field__hint">Used for the placement charts, Reports and the Calendar.</span>
            </div>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary" id="placementSubmit">Mark as placed</button>
        </div>
    </form>
</div>

<div id="socialModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="socialModalTitle">
    <form class="crm-modal__dialog" id="socialForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="socialModalTitle">Social links</h2>
                <p class="crm-modal__subtitle">Links shown on <?php echo htmlspecialchars(trim(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? ''))); ?>'s profile.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <input type="hidden" id="socialContactId" value="<?php echo (int) $id; ?>">
            <p class="crm-modal__error" id="socialError" role="alert" hidden></p>
            <div class="crm-field">
                <label for="editLinkedin">LinkedIn</label>
                <input type="url" id="editLinkedin" placeholder="https://www.linkedin.com/in/…" value="<?php echo htmlspecialchars($contact['linkedin'] ?? ''); ?>">
            </div>
            <div class="crm-field">
                <label for="editGithub">GitHub</label>
                <input type="url" id="editGithub" placeholder="https://github.com/…" value="<?php echo htmlspecialchars($contact['github'] ?? ''); ?>">
            </div>
            <div class="crm-field">
                <label for="editPortfolio">Portfolio</label>
                <input type="url" id="editPortfolio" placeholder="https://…" value="<?php echo htmlspecialchars($contact['portfolio'] ?? ''); ?>">
            </div>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary">Save links</button>
        </div>
    </form>
</div>

<div id="noteModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="noteModalTitle" style="--crm-modal-width:560px;">
    <form class="crm-modal__dialog" id="noteForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="noteModalTitle">Add a note</h2>
                <p class="crm-modal__subtitle">Saved to this contact's notes under your name.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <input type="hidden" id="currentContactId" value="<?= (int) $contact['id'] ?>">
            <input type="hidden" id="editNoteId" value="0">
            <p class="crm-modal__error" id="noteError" role="alert" hidden></p>
            <?php $pvShownTypes = array_filter($pvNoteTypes, static fn($t) => $t['active']); if ($pvShownTypes): ?>
            <div class="crm-field">
                <label for="noteType">Type <span class="crm-field__hint">(optional)</span></label>
                <select id="noteType">
                    <option value="0">No type</option>
                    <?php foreach ($pvShownTypes as $t): ?>
                    <option value="<?= (int) $t['id'] ?>"><?= htmlspecialchars($t['value']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="crm-field">
                <label for="noteTitle">Title <span class="crm-field__hint">(optional)</span></label>
                <input type="text" id="noteTitle" placeholder="e.g. Follow-up call" maxlength="255">
            </div>
            <div class="crm-field">
                <label for="newNote">Note</label>
                <textarea id="newNote" rows="6" placeholder="Write your note here…"></textarea>
            </div>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary">Save note</button>
        </div>
    </form>
</div>

<?php if ($pvCanTag): ?>
<div id="tagEditModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="teTitle" style="--crm-modal-width:460px;" data-csrf="<?= htmlspecialchars($csrfToken) ?>" data-contact="<?= (int) $id ?>">
    <form class="crm-modal__dialog" id="teForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="teTitle">Tags</h2>
                <p class="crm-modal__subtitle">Tick the tags for <?= htmlspecialchars(trim(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? ''))) ?>.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <p class="crm-modal__error" id="teError" role="alert" hidden></p>
            <fieldset class="tag-pick">
                <legend class="sr-only">Tags</legend>
                <?php foreach ($pvTags as $t): ?>
                <label class="tag-pick__opt"><input type="checkbox" name="te_tag" value="<?= (int) $t['id'] ?>"<?= in_array($t['id'], $pvContactTags, true) ? ' checked' : '' ?>><?= crm_chip($t['value'], $t['colour']) ?></label>
                <?php endforeach; ?>
            </fieldset>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary" id="teSave">Save tags</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($pvMessages): ?>
<!-- Message templates (assets/js/message-templates.js) -->
<script type="application/json" id="msgTemplates"><?= json_encode($pvMessages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<div id="msgModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="msgTitle" style="--crm-modal-width:620px;" data-email="<?= htmlspecialchars(trim((string) ($contact['email'] ?? ''))) ?>">
    <div class="crm-modal__dialog">
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="msgTitle">Message</h2>
                <p class="crm-modal__subtitle">Filled in for <?= htmlspecialchars(trim(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? ''))) ?>. Change anything before you copy it.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <div class="crm-field">
                <label for="msgPick">Template</label>
                <select id="msgPick"></select>
            </div>
            <p class="msg-warn" id="msgWarn" hidden></p>
            <div class="crm-field" id="msgSubjectWrap">
                <label for="msgSubject">Subject</label>
                <input type="text" id="msgSubject" maxlength="200">
            </div>
            <div class="crm-field">
                <label for="msgBody">Message</label>
                <textarea id="msgBody" rows="11"></textarea>
            </div>
            <p class="msg-done" id="msgDone" role="status" hidden></p>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Close</button>
            <a class="crm-btn crm-btn--ghost" id="msgMail" href="#" style="text-decoration:none;" hidden>Open in email</a>
            <button type="button" class="crm-btn crm-btn--primary" id="msgCopy">Copy message</button>
        </div>
    </div>
</div>
<?php endif; ?>

<div id="fileModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="fileModalTitle">
    <form class="crm-modal__dialog" id="fileForm" novalidate>
        <div class="crm-modal__header">
            <div>
                <h2 class="crm-modal__title" id="fileModalTitle">Upload a file</h2>
                <p class="crm-modal__subtitle">Attach a CV, certificate or other document to this contact.</p>
            </div>
            <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        </div>
        <div class="crm-modal__body">
            <input type="hidden" id="fileContactId" value="<?= (int) $contact['id'] ?>">
            <p class="crm-modal__error" id="fileError" role="alert" hidden></p>
            <label class="crm-file-drop" for="fileInput">
                <strong id="fileChosenName">Choose a file</strong>
                <span>Click to browse your computer</span>
                <input type="file" id="fileInput">
            </label>
            <label class="cv-upload-check">
                <input type="checkbox" id="fileIsCv" value="1">
                <span><strong>This is a CV</strong> Adds it as the newest CV version and makes it the current CV.</span>
            </label>
        </div>
        <div class="crm-modal__footer">
            <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
            <button type="submit" class="crm-btn crm-btn--primary">Upload</button>
        </div>
    </form>
</div>

<script>
const CSRF_TOKEN = <?php echo json_encode($csrfToken); ?>;
const USER_DATA  = <?php echo json_encode($userData);  ?>;

async function updateContact(action, data) {
    try {
        const response = await fetch('../actions/update_contact_field.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF_TOKEN },
            body: JSON.stringify({ action, ...data })
        });
        const text = await response.text();
        try {
            const res = JSON.parse(text);
            if (!response.ok || !res.success) {
                console.error('Update failed:', res.error || text);
                return { success: false, error: res.error || 'Unknown server error' };
            }
            return res;
        } catch {
            console.error('Server returned non-JSON:', text);
            return { success: false, error: 'Invalid JSON from server' };
        }
    } catch (e) {
        console.error('Network error:', e);
        return { success: false, error: 'Network/Connection error' };
    }
}

document.addEventListener('click', async function (event) {
    const toggle = event.target.closest('.toggle-wrapper');
    if (!toggle) return;
    event.preventDefault();
    const contactId    = toggle.dataset.contactId;
    const currentState = parseInt(toggle.dataset.state, 10);
    const newState     = currentState === 1 ? 0 : 1;
    const typeMap = {
        'active-toggle-wrapper': 'active',
        'opted-out-toggle'     : 'opted_out',
        'placed-toggle'        : 'placed_transitioned',
        'defaulter-toggle'     : 'defaulter',
        'NoContact-toggle'     : 'NoContact',
    };
    const type = Object.entries(typeMap).find(([cls]) => toggle.classList.contains(cls))?.[1];
    if (!type) return;
    if (type === 'placed_transitioned') {
        if (newState === 1) { openPlacementModal('place'); return; }
        if (!confirm('Mark this student as not placed? Their placement date is kept in case you switch it back.')) return;
    }
    const res = await updateContact('toggle_status', { id: contactId, type, value: newState });
    if (res?.success) location.reload();
    else alert('Update failed. Check the browser console for details.');
});

// The account menu is opened and closed by assets/js/topnav.js.


function toggleNotice(id, noticeColumn, currentStatus) {
    const newStatus = currentStatus ? 0 : 1;
    fetch('../actions/update_notices.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF_TOKEN },
        body: `id=${id}&column=${noticeColumn}&status=${newStatus}&csrf_token=${encodeURIComponent(CSRF_TOKEN)}`
    })
    .then(r => r.text())
    .then(text => {
        try {
            const data = JSON.parse(text);
            if (data.success) location.reload();
            else alert('Server Error: ' + data.error);
        } catch {
            console.error('toggleNotice non-JSON:', text);
            alert('Unexpected server response.');
        }
    });
}

// Placement date: asked for when marking as placed, and changeable afterwards
let placementMode = 'place';
function openPlacementModal(mode) {
    placementMode = mode;
    document.getElementById('placementModalTitle').textContent = mode === 'place' ? 'Mark as placed' : 'Placement date';
    document.getElementById('placementSubmit').textContent = mode === 'place' ? 'Mark as placed' : 'Save date';
    showModalError('placementError', '');
    CrmModal.open('placementModal');
}
document.querySelectorAll('[data-open-placement]').forEach(btn => {
    btn.addEventListener('click', () => openPlacementModal(btn.dataset.openPlacement));
});
document.getElementById('placementForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    const input = document.getElementById('placementDateInput');
    if (!input.value || !input.checkValidity()) {
        showModalError('placementError', 'Choose a date between 2000 and a year from today.');
        input.focus();
        return;
    }
    const id = <?php echo (int) $id; ?>;
    setBusy(this, true, 'Saving…');
    const res = placementMode === 'place'
        ? await updateContact('toggle_status', { id, type: 'placed_transitioned', value: 1, placement_date: input.value })
        : await updateContact('update_placement', { id, placement_date: input.value });
    setBusy(this, false);
    if (res?.success) { location.reload(); return; }
    showModalError('placementError', res?.error || 'The date could not be saved. Please try again.');
});

function showModalError(id, message) {
    const el = document.getElementById(id);
    el.textContent = message;
    el.hidden = !message;
}
function setBusy(form, busy, label) {
    const btn = form.querySelector('button[type=submit]');
    if (!btn.dataset.label) btn.dataset.label = btn.textContent;
    btn.disabled = busy;
    btn.textContent = busy ? label : btn.dataset.label;
}

function openSocialModal() {
    showModalError('socialError', '');
    CrmModal.open('socialModal');
}
/** Socials popup with the GitHub field focused (GitHub card, and contacts.php?tab=github "Add one"). */
function openGithubLink() {
    openSocialModal();
    setTimeout(() => document.getElementById('editGithub')?.focus(), 60);
}
if (new URLSearchParams(location.search).get('add') === 'github') {
    document.addEventListener('DOMContentLoaded', openGithubLink);
}
document.getElementById('socialForm').addEventListener('submit', function (e) {
    e.preventDefault();
    saveSocials();
});
function saveSocials() {
    const form = document.getElementById('socialForm');
    const fields = ['editLinkedin', 'editGithub', 'editPortfolio'].map(id => document.getElementById(id));
    const bad = fields.find(f => f.value.trim() && !f.checkValidity());
    if (bad) {
        showModalError('socialError', 'Links must be full web addresses, starting with https://');
        bad.focus();
        return;
    }
    const [linkedin, github, portfolio] = fields.map(f => f.value.trim());
    const id = document.getElementById('socialContactId').value;
    showModalError('socialError', '');
    setBusy(form, true, 'Saving…');
    fetch('../actions/update_socials.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF_TOKEN },
        body: `id=${id}&linkedin=${encodeURIComponent(linkedin)}&github=${encodeURIComponent(github)}&portfolio=${encodeURIComponent(portfolio)}`
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) { location.reload(); return; }
        showModalError('socialError', 'The links could not be saved. Please try again.');
        setBusy(form, false);
    })
    .catch(() => {
        showModalError('socialError', 'Could not reach the server. Please try again.');
        setBusy(form, false);
    });
}

function setNoteForm(id, title, content, typeId, typeName) {
    document.getElementById('editNoteId').value = String(id);
    document.getElementById('noteTitle').value = title;
    document.getElementById('newNote').value = content;
    const sel = document.getElementById('noteType');
    if (sel) {
        sel.querySelectorAll('option[data-note-old]').forEach(o => o.remove());
        // A type that has since been hidden in Settings stays on the note.
        if (typeId && !sel.querySelector('option[value="' + typeId + '"]')) {
            const o = document.createElement('option');
            o.value = typeId; o.textContent = typeName || 'Current type'; o.dataset.noteOld = '1';
            sel.appendChild(o);
        }
        sel.value = String(typeId || 0);
    }
    document.getElementById('noteModalTitle').textContent = id ? 'Edit note' : 'Add a note';
    document.querySelector('#noteModal .crm-modal__subtitle').textContent = id
        ? 'Changes keep the note\'s original date and author.'
        : "Saved to this contact's notes under your name.";
    document.querySelector('#noteForm button[type=submit]').textContent = id ? 'Save changes' : 'Save note';
}

function openForm(type) {
    if (type !== 'note') return;
    showModalError('noteError', '');
    setNoteForm(0, '', '', 0, '');
    CrmModal.open('noteModal');
}

document.addEventListener('click', function (e) {
    const btn = e.target.closest('[data-note-edit]');
    if (!btn) return;
    showModalError('noteError', '');
    setNoteForm(parseInt(btn.dataset.noteEdit, 10), btn.dataset.noteTitle || '', btn.dataset.noteContent || '',
        parseInt(btn.dataset.noteType || '0', 10), btn.dataset.noteTypeName || '');
    CrmModal.open('noteModal');
});
document.getElementById('noteForm').addEventListener('submit', function (e) {
    e.preventDefault();
    saveNote();
});

async function saveNote() {
    const contactId = document.getElementById('currentContactId').value;
    const noteText  = document.getElementById('newNote').value.trim();
    const noteTitle = document.getElementById('noteTitle').value.trim();
    const noteType = document.getElementById('noteType')?.value || '0';
    const form = document.getElementById('noteForm');
    if (!noteText) {
        showModalError('noteError', 'Please write a note before saving.');
        document.getElementById('newNote').focus();
        return;
    }
    showModalError('noteError', '');
    setBusy(form, true, 'Saving…');
    try {
        const response = await fetch('../actions/update_note.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF_TOKEN },
            body: `note_id=${encodeURIComponent(document.getElementById('editNoteId').value)}&contact_id=${encodeURIComponent(contactId)}&note=${encodeURIComponent(noteText)}&title=${encodeURIComponent(noteTitle)}&note_type=${encodeURIComponent(noteType)}&csrf_token=${encodeURIComponent(CSRF_TOKEN)}`
        });
        const data = JSON.parse(await response.text());
        if (data.success) {
            location.reload();
            return;
        }
        showModalError('noteError', 'The note could not be saved: ' + (data.error || 'unknown error'));
    } catch (e) {
        console.error(e);
        showModalError('noteError', 'Could not save the note. Please try again.');
    }
    setBusy(form, false);
}

async function deleteNote(noteId) {
    if (!confirm('Are you sure you want to delete this note?')) return;
    try {
        const response = await fetch('../actions/delete_note.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF_TOKEN },
            body: `note_id=${noteId}&csrf_token=${encodeURIComponent(CSRF_TOKEN)}`
        });
        const data = JSON.parse(await response.text());
        if (data.success) location.reload();
        else alert('Error deleting note: ' + (data.error || 'Unknown'));
    } catch (e) {
        console.error(e);
        alert('Delete failed.');
    }
}

async function deleteFile(fileId, fileName) {
    if (!confirm(`Delete "${fileName}"? This cannot be undone.`)) return;
    try {
        const response = await fetch('../actions/delete_file.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF_TOKEN },
            body: `file_id=${fileId}&csrf_token=${encodeURIComponent(CSRF_TOKEN)}`
        });
        const data = JSON.parse(await response.text());
        if (data.success) location.reload();
        else alert('Error deleting file: ' + (data.error || 'Unknown'));
    } catch (e) {
        console.error(e);
        alert('Delete failed.');
    }
}

async function uploadFile() {
    const contactId = document.getElementById('fileContactId').value;
    const fileInput = document.getElementById('fileInput');
    const form = document.getElementById('fileForm');
    if (fileInput.files.length === 0) {
        showModalError('fileError', 'Please choose a file first.');
        return;
    }
    showModalError('fileError', '');
    setBusy(form, true, 'Uploading…');
    const formData = new FormData();
    formData.append('contact_id', contactId);
    formData.append('file', fileInput.files[0]);
    formData.append('csrf_token', CSRF_TOKEN);
    if (document.getElementById('fileIsCv').checked) formData.append('is_cv', '1');
    try {
        const response = await fetch('../actions/add_file.php', { method: 'POST', body: formData });
        const data = JSON.parse(await response.text());
        if (data.success) { location.reload(); return; }
        showModalError('fileError', 'The file could not be uploaded: ' + (data.error || 'unknown server error'));
    } catch (err) {
        console.error(err);
        showModalError('fileError', 'The file could not be uploaded. Please try again.');
    }
    setBusy(form, false);
}
document.getElementById('fileForm').addEventListener('submit', function (e) {
    e.preventDefault();
    uploadFile();
});
document.getElementById('fileInput').addEventListener('change', function () {
    document.getElementById('fileChosenName').textContent = this.files.length ? this.files[0].name : 'Choose a file';
    // Tick "This is a CV" for a PDF, Word or text file whose name looks like a CV.
    const cvName = this.files.length ? this.files[0].name : '';
    document.getElementById('fileIsCv').checked = /\.(pdf|docx?|txt)$/i.test(cvName) && /(^|[^a-z])(cv|resume|curriculum)([^a-z]|$)/i.test(cvName.replace(/[_\-.]/g, ' '));
    showModalError('fileError', '');
});

async function toggleStep(contactId, stepName, currentStatus) {
    const newStatus = (currentStatus === 'complete') ? 'incomplete' : 'complete';
    try {
        const response = await fetch('../actions/update_workflow.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF_TOKEN },
            body: `contact_id=${contactId}&step_name=${encodeURIComponent(stepName)}&status=${newStatus}`
        });
        const data = await response.json();
        if (data.success) location.reload();
        else alert('Error: ' + (data.error || 'Could not update step.'));
    } catch (err) {
        console.error(err);
        alert('A network or system error occurred.');
    }
}

(function checkCachePrompt() {
    const today = new Date().toDateString();
    const lastPrompt = localStorage.getItem('cache_prompt_date');
    if (lastPrompt !== today) {
        localStorage.setItem('cache_prompt_date', today);
        location.reload();
    }
})();
</script>
<script src="<?= crm_asset_url('js/github.js') ?>"></script>
<script src="<?= crm_asset_url('js/custom-fields.js') ?>"></script>
<?php if ($pvCanTag): ?><script src="<?= crm_asset_url('js/contact-tags.js') ?>"></script><?php endif; ?>
<?php if ($pvMessages): ?><script src="<?= crm_asset_url('js/message-templates.js') ?>"></script><?php endif; ?>
<script src="<?= crm_asset_url('js/cv-versions.js') ?>"></script>
<?php if ($ivyPvOn): ?><script src="<?= crm_asset_url('js/ivy.js') ?>"></script><?php endif; ?>
</body>
</html>