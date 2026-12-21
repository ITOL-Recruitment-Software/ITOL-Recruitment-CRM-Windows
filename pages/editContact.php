<?php

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

session_start();

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/no_guarantee.php';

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
$profile_pic  = $userData['profile_pic'] ?? '../assets/img/ProfileLogo.jpg';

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
$courses  = ['None','BA','CIPD','Coding','CSS','Cyber','Data','DMI','IT','AI_Engineer','NEBOSH','PFQ PM','PM','PM Workshop','PRINCE2','CYSA','WSD'];
$packages = ['Placement','Amazon','WorkShop','CV'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Contact | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/dashboard.css'); ?>">
    <style>
    /* ── Page-specific overrides ── */
    .edit-shell {
        max-width: 820px;
        margin: 0 auto;
        padding-bottom: 60px;
    }

    .edit-card {
        background: rgba(255,255,255,.72);
        backdrop-filter: blur(14px);
        border: 1px solid rgba(255,255,255,.5);
        border-radius: 22px;
        padding: 30px 32px;
        margin-bottom: 20px;
    }

    .edit-card h3 {
        font-size: .88rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: #999;
        margin: 0 0 18px;
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .edit-card h3 i { color: var(--color-vibrant-teal, #00b2a9); font-size: 1rem; }
    .edit-card[hidden] { display: none; }
    .ng-duration { margin: 0; padding: 10px 0; font-weight: 600; color: #0369a1; font-size: .88rem; }
    .ng-note { margin: 14px 0 0; font-size: .78rem; color: #888; }

    /* ── Form grid ── */
    .fg { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 20px; }
    .fg.three { grid-template-columns: 1fr 1fr 1fr; }
    .fg.full  { grid-template-columns: 1fr; }
    @media(max-width: 600px) { .fg, .fg.three { grid-template-columns: 1fr; } }

    .form-group { display: flex; flex-direction: column; gap: 5px; }
    .form-group label {
        font-size: .72rem;
        font-weight: 700;
        color: #666;
        text-transform: uppercase;
        letter-spacing: .04em;
    }
    .form-group input,
    .form-group select {
        padding: 10px 13px;
        border-radius: 12px;
        border: 1px solid rgba(0,0,0,.1);
        background: rgba(255,255,255,.7);
        font-family: 'Inter', sans-serif;
        font-size: .88rem;
        color: #222;
        outline: none;
        transition: border-color .2s, box-shadow .2s;
        width: 100%;
        box-sizing: border-box;
    }
    .form-group input:focus,
    .form-group select:focus {
        border-color: var(--color-vibrant-teal, #00b2a9);
        background: #fff;
        box-shadow: 0 0 0 3px rgba(0,178,169,.1);
    }

    /* ── Buttons ── */
    .btn-row { display: flex; gap: 12px; margin-top: 6px; }
    .btn-save {
        flex: 1;
        padding: 13px;
        background: var(--color-vibrant-teal, #00b2a9);
        color: #fff;
        border: none;
        border-radius: 14px;
        font-family: 'Inter', sans-serif;
        font-size: .95rem;
        font-weight: 700;
        cursor: pointer;
        transition: .2s;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
    }
    .btn-save:hover { background: #008f88; transform: translateY(-2px); box-shadow: 0 6px 18px rgba(0,178,169,.3); }
    .btn-cancel {
        padding: 13px 22px;
        background: rgba(0,0,0,.06);
        color: #555;
        border: none;
        border-radius: 14px;
        font-family: 'Inter', sans-serif;
        font-size: .95rem;
        font-weight: 600;
        cursor: pointer;
        transition: .2s;
        text-decoration: none;
        display: flex;
        align-items: center;
        gap: 7px;
    }
    .btn-cancel:hover { background: rgba(0,0,0,.1); }

    /* ── Alert ── */
    .alert {
        padding: 12px 16px;
        border-radius: 12px;
        font-size: .85rem;
        font-weight: 600;
        margin-bottom: 18px;
        display: flex;
        align-items: center;
        gap: 9px;
    }
    .alert-error   { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
    .alert-success { background: #d4edda; color: #1a7f5a; border: 1px solid #c3e6cb; }

    /* ── Contact header chip ── */
    .contact-chip {
        display: flex;
        align-items: center;
        gap: 14px;
        margin-bottom: 24px;
    }
    .contact-avatar {
        width: 52px; height: 52px; border-radius: 50%;
        background: linear-gradient(135deg, #1a7f5a, #25b07d);
        display: flex; align-items: center; justify-content: center;
        color: #fff; font-weight: 800; font-size: 1.1rem; flex-shrink: 0;
    }
    .contact-chip-info h2 { margin: 0; font-size: 1.25rem; font-weight: 800; color: #222; }
    .contact-chip-info p  { margin: 2px 0 0; font-size: .8rem; color: #999; }
    </style>
</head>
<body>

<!-- ════ HEADER ════ -->
<header class="top-nav">
    <div class="nav-content">
        <a href="Boss_dashboard.php" class="brand-logo"><img src="../assets/img/ITOL_logo.png" alt="ABS Logo"></a>
        <div class="user-actions">
            <span class="welcome-text">Welcome back, <strong><?= htmlspecialchars($username) ?></strong></span>
            <div class="profile-menu-container">
                <img src="<?= htmlspecialchars($profile_pic) ?>" alt="Profile" class="nav-profile-pic" onclick="toggleProfileMenu()">
                <div id="profileDropdown" class="profile-dropdown">
                    <a href="javascript:void(0)" onclick="openProfilePopup()"><i class="bi bi-person"></i> My Profile</a>
                    <a href="logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a>
                </div>
            </div>
        </div>
    </div>
    <div id="profilePopup" style="display:none;">
        <h2>Edit Profile</h2>
        <div style="text-align:center;margin-bottom:15px;">
            <img id="profilePicPreview" src="" alt="Profile Picture"
                 style="width:80px;height:80px;border-radius:50%;object-fit:cover;border:2px solid var(--color-vibrant-teal);">
        </div>
        <input type="text" id="profilePicUrl" placeholder="Image URL">
        <div class="input-row">
            <input type="text"  id="profileName"  placeholder="Full Name">
            <input type="email" id="profileEmail" placeholder="Email">
        </div>
        <button onclick="saveProfile()">Save Changes</button>
    </div>
</header>

<!-- ════ SIDEBAR ════ -->
<aside class="sidebar">
    <?php
    $nav=[
        ['Boss_dashboard.php','bi-speedometer2','Dashboard'],
        //['Job_board.php','bi-briefcase','Job Board'],
        ['ATS_dashboard.php','bi-kanban','ATS System'],
        //['Interviews.php','bi-chat-left-dots','Interviews'],
        ['contacts.php','bi-person-rolodex','Contacts'],
        ['reports.php','bi-bar-chart-line','Reports'],
        ['settings.php','bi-gear','Settings'],
    ];
    foreach ($nav as [$href, $icon, $label]):
        $active = (basename($_SERVER['PHP_SELF']) === $href) ? 'active' : '';
    ?>
    <a href="<?= $href ?>" class="<?= $active ?> sidebar-item">
        <i class="bi <?= $icon ?>"></i><span><?= $label ?></span>
    </a>
    <?php endforeach; ?>
    <div class="sidebar-support">
        <h6>Need Help?</h6><p>Contact support team</p>
        <a href="support.php" class="support-btn">Contact Support</a>
    </div>
</aside>

<!-- ════ MAIN ════ -->
<main class="dashboard-container">
<div class="content-wrapper">
<div class="main-content">
<div class="edit-shell">

    <!-- Page header -->
    <div class="header-row" style="margin-bottom:22px;">
        <div>
            <h1 style="font-size:1.6rem;font-weight:800;margin:0;">Edit Contact</h1>
            <p style="color:#999;font-size:.84rem;margin:3px 0 0;">Changes are saved immediately and reflected in the contact preview.</p>
        </div>
        <a href="contact_preview.php?id=<?= $id ?>" class="edit-btn" style="display:flex;align-items:center;gap:6px;text-decoration:none;">
            <i class="bi bi-arrow-left"></i> Back to Contact
        </a>
    </div>

    <!-- Contact identity chip -->
    <div class="contact-chip">
        <div class="contact-avatar">
            <?= strtoupper(substr($contact['name'] ?? '?', 0, 1) . substr($contact['surname'] ?? '', 0, 1)) ?>
        </div>
        <div class="contact-chip-info">
            <h2><?= htmlspecialchars(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? '')) ?></h2>
            <p>Profile ID: <?= htmlspecialchars($contact['profile_id'] ?? 'N/A') ?> &nbsp;·&nbsp; <?= htmlspecialchars($contact['course'] ?? 'No course') ?></p>
        </div>
    </div>

    <?php if ($errorMsg): ?>
    <div class="alert alert-error"><i class="bi bi-exclamation-triangle-fill"></i> <?= $errorMsg ?></div>
    <?php endif; ?>

    <form method="POST" id="editForm" data-no-guarantee>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

        <!-- ── Personal Information ── -->
        <div class="edit-card">
            <h3><i class="bi bi-person-badge"></i> Personal Information</h3>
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
                    <label>Email</label>
                    <input type="email" name="email" value="<?= htmlspecialchars($contact['email'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Phone</label>
                    <input type="text" name="phone" value="<?= htmlspecialchars($contact['phone'] ?? '') ?>">
                </div>
                <div class="form-group" style="grid-column:span 2;">
                    <label>Address</label>
                    <input type="text" name="address" value="<?= htmlspecialchars($contact['address'] ?? '') ?>">
                </div>
            </div>
        </div>

        <!-- ── Professional Details ── -->
        <div class="edit-card">
            <h3><i class="bi bi-briefcase"></i> Professional Details</h3>
            <div class="fg">
                <div class="form-group">
                    <label>Profile ID</label>
                    <input type="text" name="profile_id" value="<?= htmlspecialchars($contact['profile_id'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Job Title</label>
                    <input type="text" name="job_title" value="<?= htmlspecialchars($contact['job_title'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Company</label>
                    <select name="company">
                        <?php foreach (['Career Smarter','ITOL Recruit','ITonlinelearning'] as $co): ?>
                        <option value="<?= htmlspecialchars($co) ?>" <?= ($contact['company'] ?? '') === $co ? 'selected' : '' ?>>
                            <?= htmlspecialchars($co) ?>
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
        <div class="edit-card">
            <h3><i class="bi bi-mortarboard"></i> Course & Package</h3>
            <div class="fg three">
                <div class="form-group">
                    <label>Course</label>
                    <select name="course">
                        <?php foreach ($courses as $c): ?>
                        <option value="<?= htmlspecialchars($c) ?>" <?= ($contact['course'] ?? '') === $c ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Package</label>
                    <select name="package">
                        <?php foreach ($packages as $p): ?>
                        <option value="<?= htmlspecialchars($p) ?>" <?= ($contact['package'] ?? '') === $p ? 'selected' : '' ?>>
                            <?= htmlspecialchars($p) ?>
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
        <div class="edit-card">
            <h3><i class="bi bi-calendar-event"></i> Dates</h3>
            <div class="fg three">
                <div class="form-group">
                    <label>Enrolled Date</label>
                    <input type="date" name="enrolled_date"
                           value="<?= htmlspecialchars($contact['enrolled_date'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Start Date</label>
                    <input type="date" name="start_date" id="start_date"
                           value="<?= htmlspecialchars($contact['start_date'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Deadline Date</label>
                    <input type="date" name="end_date" id="end_date"
                           value="<?= htmlspecialchars($contact['end_date'] ?? '') ?>">
                </div>
            </div>
        </div>

        <!-- ── No-guarantee details (Guarantee = No only; issues #10, #15) ── -->
        <?php
        $ngExam   = (string) (ng_row_value($contact, NG_COL_EXAM_PASSED) ?? '');
        $ngPay    = (string) (int) (ng_row_value($contact, NG_COL_PAY_MISSED) ?? 0);
        $ngFailed = (string) (int) (ng_row_value($contact, NG_COL_FAILED_EXAM) ?? 0);
        $ngReason = (string) (ng_row_value($contact, NG_COL_OTHER_REASON) ?? '');
        ?>
        <div class="edit-card" data-ng>
            <h3><i class="bi bi-shield-x"></i> No-Guarantee Details</h3>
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

        <!-- ── Social Profiles ── -->
        <div class="edit-card">
            <h3><i class="bi bi-share"></i> Social Profiles</h3>
            <div class="fg">
                <div class="form-group">
                    <label>LinkedIn URL</label>
                    <input type="url" name="linkedin" placeholder="https://linkedin.com/in/username"
                           value="<?= htmlspecialchars($contact['linkedin'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>GitHub URL</label>
                    <input type="url" name="github" placeholder="https://github.com/username"
                           value="<?= htmlspecialchars($contact['github'] ?? '') ?>">
                </div>
                <div class="form-group" style="grid-column:span 2;">
                    <label>Portfolio URL</label>
                    <input type="url" name="portfolio" placeholder="https://yourwebsite.com"
                           value="<?= htmlspecialchars($contact['portfolio'] ?? '') ?>">
                </div>
            </div>
        </div>

        <!-- ── Actions ── -->
        <div class="btn-row">
            <a href="contact_preview.php?id=<?= $id ?>" class="btn-cancel">
                <i class="bi bi-x-circle"></i> Cancel
            </a>
            <button type="submit" class="btn-save">
                <i class="bi bi-check-circle-fill"></i> Save Changes
            </button>
        </div>

    </form>

</div><!-- /edit-shell -->
</div><!-- /main-content -->
</div><!-- /content-wrapper -->
</main>

<script src="../assets/js/no-guarantee.js?v=<?= filemtime(__DIR__ . '/../assets/js/no-guarantee.js') ?>"></script>
<script>
const userProfileData = <?= json_encode($userData) ?>;
const csrfToken       = <?= json_encode($csrfToken) ?>;

// ── Profile dropdown ──────────────────────────────────────
function toggleProfileMenu() { document.getElementById('profileDropdown').classList.toggle('show'); }
function openProfilePopup() {
    document.getElementById('profileName').value     = userProfileData.username    || '';
    document.getElementById('profileEmail').value    = userProfileData.email       || '';
    document.getElementById('profilePicUrl').value   = userProfileData.profile_pic || '';
    document.getElementById('profilePicPreview').src = userProfileData.profile_pic || '../assets/img/ProfileLogo.jpg';
    document.getElementById('profilePopup').style.display = 'block';
    document.getElementById('profileDropdown').classList.remove('show');
}
function saveProfile() {
    fetch('../actions/update_profile.php', {
        method: 'POST', credentials: 'include',
        headers: { 'X-CSRF-Token': csrfToken },
        body: new URLSearchParams({
            name      : document.getElementById('profileName').value,
            email     : document.getElementById('profileEmail').value,
            pic       : document.getElementById('profilePicUrl').value,
            csrf_token: csrfToken,
        })
    }).then(r => r.json()).then(d => {
        if (d.success) { document.getElementById('profilePopup').style.display = 'none'; location.reload(); }
        else alert('Error: ' + d.message);
    });
}
window.onclick = e => {
    if (!e.target.matches('.nav-profile-pic'))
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