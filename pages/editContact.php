<?php

session_start();

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/no_guarantee.php';
require_once __DIR__ . '/../includes/custom_fields_ui.php';
require_once __DIR__ . '/../includes/crm_lists.php';
require_once __DIR__ . '/../includes/required_fields.php';

// ── Auth ─────────────────────────────────────────────────
if (!isset($_SESSION['username'])) { header("Location: Login.php"); exit(); }

$timeout = 7200;
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset(); session_destroy(); header("Location: Login.php"); exit();
}
$_SESSION['LAST_ACTIVITY'] = time();

$username  = $_SESSION['username'];
$csrfToken = CsrfToken::generate();

// ── User profile ─────────────────────────────────────────
$role_stmt = $conn->prepare("SELECT username, email, profile_pic, role FROM users WHERE username = ?");
$role_stmt->bind_param("s", $username);
$role_stmt->execute();
$userData    = $role_stmt->get_result()->fetch_assoc();
$role_stmt->close();
$current_role = $userData['role']        ?? 'staff';
$profile_pic  = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';

// Only boss can edit contacts
if (strtolower($current_role) !== 'boss') {
    header("Location: contacts.php"); exit();
}

// ── Contact ID ───────────────────────────────────────────
if (!isset($_GET['id'])) { echo "Missing contact ID."; exit(); }
$id = intval($_GET['id']);

// ── Fetch contact ─────────────────────────────────────────
$stmt = $conn->prepare("SELECT * FROM contacts WHERE id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();
$contact = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$contact) { echo "Contact not found."; exit(); }

// ── Users dropdown ────────────────────────────────────────
$stmt_users = $conn->prepare("SELECT username FROM users WHERE LOWER(role) NOT IN ('developer','boss') ORDER BY username ASC");
$stmt_users->execute();
$users_result = $stmt_users->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_users->close();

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


// ── Handle form submission ────────────────────────────────
$successMsg = '';
$errorMsg   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF
    try {
        CsrfToken::verify($_POST['csrf_token'] ?? null);
    } catch (Exception $e) {
        $errorMsg = 'Invalid or expired form token. Please try again.';
        goto render;
    }

    $fields = [
        'name','surname','profile_id','company','phone','email',
        'enrolled_date','start_date','end_date','guaranteed',
        'certificate','course','package','assigned_user',
        'linkedin','github','portfolio','address','job_title'
    ];

    $params = [];
    foreach ($fields as $f) {
        $params[$f] = trim($_POST[$f] ?? '');
    }
    // Guarantee is always stored as 1 (Yes) or 0 (No).
    $params['guaranteed'] = $params['guaranteed'] === '1' ? '1' : '0';

    // No-guarantee details (issues #10, #15). Switching to Guarantee = Yes
    // clears them, so no stale details stay on the record.
    $noGuarantee = ng_values_from_input($params['guaranteed'] === '1', $params['enrolled_date'], $_POST);
    if ($noGuarantee['error'] !== null) {
        $errorMsg = htmlspecialchars($noGuarantee['error']);
        // Show what was typed rather than the saved values.
        $contact = array_merge($contact, $params, [
            NG_COL_EXAM_PASSED  => $_POST['exams_passed_date'] ?? null,
            NG_COL_PAY_MISSED   => $_POST['payment_missed'] ?? null,
            NG_COL_FAILED_EXAM  => $_POST['failed_exam'] ?? null,
            NG_COL_OTHER_REASON => $_POST['guarantee_other_reason'] ?? null,
        ]);
        goto render;
    }
    $saveNoGuarantee = ng_columns_ready($conn);

    // Required details (Settings → Lists & tags). Nothing ticked = no check.
    $reqRules = req_rules($conn);
    if ($reqRules['save']) {
        $missing = req_missing($reqRules, 'save', $params, cf_values_for_contact($conn, $id), cf_fields($conn));
        if ($missing) {
            $errorMsg = htmlspecialchars(req_message($missing, 'Not saved. Please fill in'));
            $contact = array_merge($contact, $params);
            goto render;
        }
    }

    $ngSet = $saveNoGuarantee
        ? ', ' . NG_COL_EXAM_PASSED . '=?, ' . NG_COL_PAY_MISSED . '=?, ' . NG_COL_FAILED_EXAM . '=?, ' . NG_COL_OTHER_REASON . '=?'
        : '';
    $update = $conn->prepare("
        UPDATE contacts SET
            name=?, surname=?, profile_id=?, company=?, phone=?, email=?,
            enrolled_date=?, start_date=?, end_date=?, guaranteed=?,
            certificate=?, course=?, package=?, assigned_user=?,
            linkedin=?, github=?, portfolio=?, address=?, job_title=?{$ngSet}
        WHERE id=?
    ");
    $types = "sssssssssssssssssss";
    $values = [
        $params['name'], $params['surname'], $params['profile_id'], $params['company'],
        $params['phone'], $params['email'], $params['enrolled_date'], $params['start_date'],
        $params['end_date'], $params['guaranteed'], $params['certificate'], $params['course'],
        $params['package'], $params['assigned_user'], $params['linkedin'], $params['github'],
        $params['portfolio'], $params['address'], $params['job_title'],
    ];
    if ($saveNoGuarantee) {
        $ng = $noGuarantee['values'];
        $types .= 'siis';
        array_push($values, $ng[NG_COL_EXAM_PASSED], $ng[NG_COL_PAY_MISSED], $ng[NG_COL_FAILED_EXAM], $ng[NG_COL_OTHER_REASON]);
    }
    $types .= 'i';
    $values[] = $id;
    $update->bind_param($types, ...$values);

    if ($update->execute()) {
        header("Location: contact_preview.php?id=" . $id);
        exit();
    } else {
        $errorMsg = "Error updating contact: " . htmlspecialchars($update->error);
    }
    $update->close();
}

render:
// Choices from Settings → Lists & tags. The student's current value is always
// offered, even when it isn't in the list, so saving never changes it by itself.
$curCourse  = (string) ($contact['course'] ?? '');
$curPackage = (string) ($contact['package'] ?? '');
$courseChoices  = array_merge([['value' => 'None', 'label' => 'None']], crm_list_choices_with($conn, 'course', strcasecmp($curCourse, 'None') === 0 ? '' : $curCourse));
$packageChoices = array_merge($curPackage === '' ? [['value' => '', 'label' => 'Not set']] : [], crm_list_choices_with($conn, 'package', $curPackage));
$companyChoices = crm_list_choices_with($conn, 'company', (string) ($contact['company'] ?? ''));
$reqSave = req_rules($conn)['save'];
$reqMark = static fn(string $col): string => in_array('contact:' . $col, $reqSave, true) ? ' <span class="req-star" title="Required">*</span>' : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Contact | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/contact.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/contact.css'); ?>">
    <link rel="stylesheet" href="<?= crm_asset_url('css/custom-fields.css') ?>">
    <style>
    .req-star { color: #dc2626; font-weight: 700; }
    html[data-theme="dark"] .req-star { color: #fca5a5; }
    /* Same layout as the contact page: header card, then a main column and a side column. */
    .edit-shell { padding-bottom: 40px; }

    .glass-card.contact-header-card { background: #ffffff !important; padding: 20px 24px; margin-bottom: 20px; overflow: visible; }
    .contact-header__top { margin-bottom: 0 !important; align-items: center; }
    .contact-header__who { min-width: 0; flex: 1 1 auto; }
    .contact-header__eyebrow { margin: 0 0 2px; font-size: .74rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--crm-text-muted, #64748b); }
    .contact-header__who h1 { margin: 0; font-size: 1.5rem; font-weight: 800; overflow-wrap: anywhere; }
    .contact-header__actions { display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; }
    .edit-btn { font-family: inherit; font-size: inherit; cursor: pointer; }
    .edit-btn.edit-btn--primary,
    html[data-theme="dark"] .edit-btn.edit-btn--primary { background: var(--color-vibrant-teal, #00b2a9) !important; border-color: transparent !important; color: #fff !important; }
    .edit-btn.edit-btn--primary:hover,
    html[data-theme="dark"] .edit-btn.edit-btn--primary:hover { background: #009a92 !important; }

    .top-meta-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 8px; }
    .info-badge { display: inline-flex; align-items: center; padding: 5px 12px; border-radius: 20px; font-size: .78rem; font-weight: 700; white-space: nowrap; }
    .badge-success { background: #d1fae5; color: #065f46; }
    .badge-info    { background: #e0f2fe; color: #0369a1; }
    .badge-neutral { background: #f3f4f6; color: #4b5563; }
    .badge-purple  { background: #f3e8ff; color: #6b21a8; }

    .col-right { gap: 20px; }
    .edit-card[hidden] { display: none; }
    .section-title { margin-bottom: 16px; }
    .section-title h3 { margin: 0; font-size: 1.05rem; font-weight: 700; }

    /* Fields */
    .fg { display: grid; grid-template-columns: 1fr 1fr; gap: 14px 18px; }
    .fg.three { grid-template-columns: repeat(3, 1fr); }
    .col-right .fg { grid-template-columns: 1fr; }
    .col-right .fg .form-group { grid-column: auto !important; }
    @media (max-width: 700px) { .fg, .fg.three { grid-template-columns: 1fr; } .fg .form-group { grid-column: auto !important; } }
    .edit-card .form-group { display: flex; flex-direction: column; gap: 6px; }
    .edit-card .form-group label { font-size: .72rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--crm-text-muted, #64748b); }
    .edit-card .form-group input,
    .edit-card .form-group select {
        width: 100%; box-sizing: border-box; height: 42px; padding: 0 12px;
        border: 1px solid var(--crm-border, rgba(15,23,42,.08)); border-radius: 10px;
        background: var(--crm-surface-2, #f8fafc); color: var(--crm-text, #0f172a);
        font: inherit; font-size: .9rem; outline: none; transition: border-color .15s, box-shadow .15s;
    }
    .edit-card .form-group input:focus,
    .edit-card .form-group select:focus { border-color: var(--color-vibrant-teal, #00b2a9); box-shadow: 0 0 0 3px rgba(0,178,169,.15); }
    .ng-duration { margin: 0; padding: 10px 0; font-weight: 600; color: #0369a1; font-size: .88rem; }
    .ng-note { margin: 14px 0 0; font-size: .78rem; color: var(--crm-text-muted, #64748b); }

    /* Save card stays in view on long forms */
    .edit-save { position: sticky; top: 96px; display: flex; flex-direction: column; gap: 10px; }
    .edit-save .section-title { margin-bottom: 0; }
    .edit-save__hint { margin: 0 0 4px; font-size: .84rem; color: var(--crm-text-muted, #64748b); }
    .btn-save, .btn-cancel { display: flex; align-items: center; justify-content: center; height: 44px; border-radius: 12px; font: inherit; font-weight: 700; font-size: .92rem; cursor: pointer; text-decoration: none; transition: background .15s; }
    .btn-save { border: 0; background: var(--color-vibrant-teal, #00b2a9); color: #fff; }
    .btn-save:hover { background: #009a92; }
    .btn-cancel { border: 1px solid var(--crm-border, rgba(15,23,42,.08)); background: transparent; color: var(--crm-text, #0f172a); font-weight: 600; }
    .btn-cancel:hover { background: var(--crm-surface-2, #f8fafc); }

    .alert { padding: 12px 16px; border-radius: 12px; font-size: .85rem; font-weight: 600; margin-bottom: 18px; }
    .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }

    html[data-theme="dark"] .glass-card.contact-header-card { background: #111827 !important; }
    html[data-theme="dark"] .badge-success { background: rgba(16,185,129,.16); color: #6ee7b7; }
    html[data-theme="dark"] .badge-info    { background: rgba(14,165,233,.16); color: #7dd3fc; }
    html[data-theme="dark"] .badge-neutral { background: rgba(148,163,184,.14); color: #cbd5e1; }
    html[data-theme="dark"] .badge-purple  { background: rgba(168,85,247,.18); color: #d8b4fe; }
    html[data-theme="dark"] .ng-duration { color: #7dd3fc; }
    html[data-theme="dark"] .alert-error { background: rgba(239,68,68,.14); color: #fca5a5; border-color: rgba(239,68,68,.3); }
    @media (max-width: 1200px) { .edit-save { position: static; } }
    @media (max-width: 900px) { .contact-header__actions { justify-content: flex-start; width: 100%; } }
    </style>
<?= crm_head_assets() ?>
</head>
<body>

<!-- ════ HEADER ════ -->
<?= crm_top_nav(['username' => $username ?? '', 'profile_pic' => $profile_pic ?? '', 'menu' => false]) ?>
<?php render_profile_modal($userData ?? []); ?>

<!-- ════ SIDEBAR ════ -->
<?php crm_sidebar(); ?>

<!-- ════ MAIN ════ -->
<main class="dashboard-container">
<div class="content-wrapper">
<div class="main-content">
<div class="edit-shell">

    <!-- Page header card: who is being edited, and the actions -->
    <div class="glass-card contact-header-card">
        <div class="header-row contact-header__top">
            <div class="contact-header__who">
                <p class="contact-header__eyebrow">Edit contact</p>
                <h1><?= htmlspecialchars(trim(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? ''))) ?></h1>
                <div class="top-meta-row">
                    <span class="info-badge badge-neutral">Profile ID <?= htmlspecialchars((string) ($contact['profile_id'] ?? '') !== '' ? $contact['profile_id'] : 'N/A') ?></span>
                    <?php if (!empty($contact['course'])): ?>
                        <span class="info-badge badge-info"><?= htmlspecialchars($contact['course']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($contact['package'])): ?>
                        <span class="info-badge badge-purple"><?= htmlspecialchars($contact['package']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($contact['assigned_user'])): ?>
                        <span class="info-badge badge-success"><?= htmlspecialchars($contact['assigned_user']) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="contact-header__actions">
                <a href="contact_preview.php?id=<?= $id ?>" class="edit-btn">Back to contact</a>
                <button type="submit" form="editForm" class="edit-btn edit-btn--primary">Save changes</button>
            </div>
        </div>
    </div>

    <?php if ($errorMsg): ?>
    <div class="alert alert-error"><?= $errorMsg ?></div>
    <?php endif; ?>

    <form method="POST" id="editForm" data-no-guarantee>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

        <div class="dashboard-main-grid">

            <div class="col-left">
            <!-- ── Personal Information ── -->
            <div class="glass-card edit-card">
                <div class="section-title"><h3>Personal Information</h3></div>
                <div class="fg">
                    <div class="form-group">
                        <label>First Name</label>
                        <input type="text" name="name" value="<?= htmlspecialchars($contact['name'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Surname</label>
                        <input type="text" name="surname" value="<?= htmlspecialchars($contact['surname'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Email<?= $reqMark('email') ?></label>
                        <input type="email" name="email" value="<?= htmlspecialchars($contact['email'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Phone<?= $reqMark('phone') ?></label>
                        <input type="text" name="phone" value="<?= htmlspecialchars($contact['phone'] ?? '') ?>">
                    </div>
                    <div class="form-group" style="grid-column:span 2;">
                        <label>Address<?= $reqMark('address') ?></label>
                        <input type="text" name="address" value="<?= htmlspecialchars($contact['address'] ?? '') ?>">
                    </div>
                </div>
            </div>
    
            <!-- ── Professional Details ── -->
            <div class="glass-card edit-card">
                <div class="section-title"><h3>Professional Details</h3></div>
                <div class="fg">
                    <div class="form-group">
                        <label>Profile ID</label>
                        <input type="text" name="profile_id" value="<?= htmlspecialchars($contact['profile_id'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Job Title<?= $reqMark('job_title') ?></label>
                        <input type="text" name="job_title" value="<?= htmlspecialchars($contact['job_title'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Company<?= $reqMark('company') ?></label>
                        <select name="company">
                            <?php foreach ($companyChoices as $co): ?>
                            <option value="<?= htmlspecialchars($co['value']) ?>" <?= ($contact['company'] ?? '') === $co['value'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($co['label']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Assigned User</label>
                        <select name="assigned_user">
                            <option value="">Select User</option>
                            <?php foreach ($users_result as $u): ?>
                            <option value="<?= htmlspecialchars($u['username']) ?>"
                                <?= ($contact['assigned_user'] ?? '') === $u['username'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($u['username']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
    
            <!-- ── Course & Package ── -->
            <div class="glass-card edit-card">
                <div class="section-title"><h3>Course & Package</h3></div>
                <div class="fg three">
                    <div class="form-group">
                        <label>Course<?= $reqMark('course') ?></label>
                        <select name="course">
                            <?php foreach ($courseChoices as $c): ?>
                            <option value="<?= htmlspecialchars($c['value']) ?>" <?= ($contact['course'] ?? '') === $c['value'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['label']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Package<?= $reqMark('package') ?></label>
                        <select name="package">
                            <?php foreach ($packageChoices as $p): ?>
                            <option value="<?= htmlspecialchars($p['value']) ?>" <?= ($contact['package'] ?? '') === $p['value'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['label']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Guarantee</label>
                        <select name="guaranteed">
                            <option value="0" <?= ((int)($contact['guaranteed'] ?? 0) === 0) ? 'selected' : '' ?>>
                                No
                            </option>
                    
                            <option value="1" <?= ((int)($contact['guaranteed'] ?? 0) === 1) ? 'selected' : '' ?>>
                                Yes
                            </option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Certificate</label>
                        <select name="certificate">
                            <option value="no"  <?= ($contact['certificate'] ?? '') === 'no'  ? 'selected' : '' ?>>No</option>
                            <option value="yes" <?= ($contact['certificate'] ?? '') === 'yes' ? 'selected' : '' ?>>Yes</option>
                        </select>
                    </div>
                </div>
            </div>
    
            <!-- ── Dates ── -->
            <div class="glass-card edit-card">
                <div class="section-title"><h3>Dates</h3></div>
                <div class="fg three">
                    <div class="form-group">
                        <label>Enrolled Date</label>
                        <input type="date" name="enrolled_date"
                               value="<?= htmlspecialchars($contact['enrolled_date'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Start Date<?= $reqMark('start_date') ?></label>
                        <input type="date" name="start_date" id="start_date"
                               value="<?= htmlspecialchars($contact['start_date'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Deadline Date<?= $reqMark('end_date') ?></label>
                        <input type="date" name="end_date" id="end_date"
                               value="<?= htmlspecialchars($contact['end_date'] ?? '') ?>">
                    </div>
                </div>
            </div>
    
            </div>

            <div class="col-right">
            <!-- ── No-guarantee details (Guarantee = No only; issues #10, #15) ── -->
            <?php
            $ngExam   = (string) (ng_row_value($contact, NG_COL_EXAM_PASSED) ?? '');
            $ngPay    = (string) (int) (ng_row_value($contact, NG_COL_PAY_MISSED) ?? 0);
            $ngFailed = (string) (int) (ng_row_value($contact, NG_COL_FAILED_EXAM) ?? 0);
            $ngReason = (string) (ng_row_value($contact, NG_COL_OTHER_REASON) ?? '');
            ?>
            <div class="glass-card edit-card" data-ng>
                <div class="section-title"><h3>No-Guarantee Details</h3></div>
                <div class="fg">
                    <div class="form-group">
                        <label>Exam Passed Date</label>
                        <input type="date" name="exams_passed_date" max="<?= date('Y-m-d') ?>"
                               value="<?= htmlspecialchars(substr($ngExam, 0, 10)) ?>">
                    </div>
                    <div class="form-group">
                        <label>Time Taken to Complete the Course</label>
                        <p class="ng-duration" data-ng-duration></p>
                    </div>
                    <div class="form-group">
                        <label>Payment Missed</label>
                        <select name="payment_missed">
                            <option value="0" <?= $ngPay === '0' ? 'selected' : '' ?>>No</option>
                            <option value="1" <?= $ngPay === '1' ? 'selected' : '' ?>>Yes</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Failed Exam</label>
                        <select name="failed_exam">
                            <option value="0" <?= $ngFailed === '0' ? 'selected' : '' ?>>No</option>
                            <option value="1" <?= $ngFailed === '1' ? 'selected' : '' ?>>Yes</option>
                        </select>
                    </div>
                    <div class="form-group" style="grid-column:span 2;">
                        <label>Other Reason</label>
                        <input type="text" name="guarantee_other_reason" maxlength="50" placeholder="Optional, up to 50 characters"
                               value="<?= htmlspecialchars($ngReason) ?>">
                    </div>
                </div>
                <p class="ng-note">Uses the Enrolled Date above. Changing Guarantee to Yes clears these details when you save.</p>
            </div>
    
            <!-- ── More details (custom fields; each saves on its own) ── -->
            <?php
            try {
                echo cf_render_card(cf_fields($conn), cf_values_for_contact($conn, (int) $id), $contact, (string) $current_role, (string) $username, $csrfToken, 'glass-card edit-card');
            } catch (Throwable $e) {
                error_log('editContact: custom fields: ' . $e->getMessage());
            }
            ?>

            <!-- ── Social Profiles ── -->
            <div class="glass-card edit-card">
                <div class="section-title"><h3>Social Profiles</h3></div>
                <div class="fg">
                    <div class="form-group">
                        <label>LinkedIn URL<?= $reqMark('linkedin') ?></label>
                        <input type="url" name="linkedin" placeholder="https://linkedin.com/in/username"
                               value="<?= htmlspecialchars($contact['linkedin'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>GitHub URL<?= $reqMark('github') ?></label>
                        <input type="url" name="github" placeholder="https://github.com/username"
                               value="<?= htmlspecialchars($contact['github'] ?? '') ?>">
                    </div>
                    <div class="form-group" style="grid-column:span 2;">
                        <label>Portfolio URL<?= $reqMark('portfolio') ?></label>
                        <input type="url" name="portfolio" placeholder="https://yourwebsite.com"
                               value="<?= htmlspecialchars($contact['portfolio'] ?? '') ?>">
                    </div>
                </div>
            </div>
    

                <div class="glass-card edit-card edit-save">
                    <div class="section-title"><h3>Save</h3></div>
                    <p class="edit-save__hint">Changes show on the contact page straight away.</p>
                    <button type="submit" class="btn-save">Save changes</button>
                    <a href="contact_preview.php?id=<?= $id ?>" class="btn-cancel">Cancel</a>
                </div>
            </div>

        </div>

    </form>

</div><!-- /edit-shell -->
</div><!-- /main-content -->
</div><!-- /content-wrapper -->
</main>

<script src="<?= crm_asset_url('js/custom-fields.js') ?>"></script>
<script src="../assets/js/no-guarantee.js?v=<?= filemtime(__DIR__ . '/../assets/js/no-guarantee.js') ?>"></script>
<script>
const userProfileData = <?= json_encode($userData) ?>;
const csrfToken       = <?= json_encode($csrfToken) ?>;

// ── Profile dropdown ──────────────────────────────────────
function toggleProfileMenu() { document.getElementById('profileDropdown').classList.toggle('show'); }
window.onclick = e => {
    if (!e.target.closest('.profile-menu-container'))
        document.getElementById('profileDropdown').classList.remove('show');
};

// ── Auto-fill end_date = start_date + 1 year ─────────────
document.getElementById('start_date').addEventListener('change', function () {
    const d = new Date(this.value);
    if (!isNaN(d)) {
        d.setFullYear(d.getFullYear() + 1);
        document.getElementById('end_date').value = d.toISOString().split('T')[0];
    }
});
</script>
</body>
</html>