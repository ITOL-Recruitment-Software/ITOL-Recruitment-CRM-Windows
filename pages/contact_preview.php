<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/uploads.php';
require_once __DIR__ . '/../includes/no_guarantee.php';
require_once __DIR__ . '/../includes/github.php';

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

// Workflow defaults
$default_steps = [
    "Welcome Email", "R&R Received", "Intro Call", "CV Done",
    "2nd Call", "CV Tailoring Call", "3rd Call", "LinkedIn",
    "Job Links", "Mock Interview"
];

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
    <style>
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
<header class="top-nav">
    <div class="nav-content">
        <a href="Boss_dashboard.php" class="brand-logo">
            <img src="../assets/img/ITOL_logo.png" alt="ABS Logo">
        </a>
        <div class="user-actions">
            <span class="welcome-text">Welcome back, <strong><?php echo htmlspecialchars($username); ?></strong></span>
            <?= crm_notification_bell() ?>
            <div class="profile-menu-container">
                <img src="<?php echo htmlspecialchars($profile_pic); ?>"
                     alt="Profile"
                     class="nav-profile-pic"
                     id="profilePicTrigger">
                <div id="profileDropdown" class="profile-dropdown">
                    <a href="javascript:void(0)" onclick="openProfilePopup()">My Profile</a>
                    <a href="logout.php">Logout</a>
                </div>
            </div>
        </div>
    </div>
</header>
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

        <!-- Page header card: name + badges, actions, then notes and status switches -->
        <div class="glass-card contact-header-card">
        <div class="header-row contact-header__top">
            <div class="contact-header__who">
                <h1 style="margin:0;font-size:1.5rem;font-weight:800;">
                    <?= htmlspecialchars(($contact['name'] ?? '') . ' ' . ($contact['surname'] ?? '')) ?>
                </h1>
                <div class="top-meta-row" style="margin-top:8px;margin-bottom:0;">
                    <?php if (!empty($contact['package'])): ?>
                        <span class="info-badge badge-purple"><i class="bi bi-box-seam"></i> <?= htmlspecialchars($contact['package']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($contact['assigned_user'])): ?>
                        <span class="info-badge badge-info"><i class="bi bi-person-badge"></i> <?= htmlspecialchars($contact['assigned_user']) ?></span>
                    <?php endif; ?>
                    <span class="info-badge <?= $guaranteeClass ?>"><i class="bi bi-shield-check"></i> <?= htmlspecialchars($guaranteeLabel) ?></span>
                    <span class="info-badge <?= $deadlineClass ?>"><i class="bi bi-calendar-event"></i> <?= htmlspecialchars($deadlineLabel) ?></span>
                    <?php if ($isPlaced): ?>
                        <span class="info-badge badge-success"><i class="bi bi-check-circle"></i> Placed</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="contact-header__actions">
                <a href="contacts.php" class="edit-btn">
                    Back
                </a>
                <a href="ATS_dashboard.php?contact_id=<?= (int)$id ?>" class="edit-btn" title="Check this candidate's CV against a job">
                    <i class="bi bi-file-earmark-check"></i> ATS check
                </a>
                <?php if ($current_role === 'boss'): ?>
                <a href="editContact.php?id=<?= (int)$id ?>" class="edit-btn">
                    <i class="bi bi-pencil"></i> Edit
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

                <!-- GitHub (tech students, or anyone with a GitHub link) -->
                <?php
                $ghLink = trim((string) ($contact['github'] ?? ''));
                $ghUser = github_username_from_url($ghLink);
                if ($ghLink !== '' || github_is_tech_course($contact['course'] ?? null)):
                ?>
                <div class="glass-card gh-panel gh-scope" id="github"<?php if ($ghUser !== null): ?> data-gh-preview data-contact-id="<?= (int) $id ?>" data-gh-user="<?= htmlspecialchars($ghUser) ?>" data-csrf="<?= htmlspecialchars($csrfToken) ?>"<?php endif; ?>>
                    <div class="section-title">
                        <h3><i class="bi bi-github"></i> GitHub</h3>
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
                                <i class="bi bi-pencil"></i> Edit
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
                                    <span class="info-badge badge-info"><i class="bi bi-hourglass-split"></i> <?= htmlspecialchars($ngDuration['label']) ?></span>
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
                                    <p id="placementDateText" class="placement-date-missing"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Not set</p>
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
                                 onclick="toggleStep(<?php echo $id; ?>, '<?php echo addslashes($step_name); ?>', '<?php echo $status; ?>')">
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
                        <?php foreach (array_slice($timeline, 0, 20) as $item):
                            $iconClass = $item['type'];
                            $icon = match($item['type']) {
                                'note'  => 'bi-journal-text',
                                'call'  => 'bi-telephone',
                                'email' => 'bi-envelope',
                                'link'  => 'bi-link-45deg',
                                default => 'bi-circle',
                            };
                        ?>
                        <div class="timeline-item">
                            <div class="timeline-icon <?= $iconClass ?>">
                                <i class="bi <?= $icon ?>"></i>
                            </div>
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
                                    <i class="bi bi-file-earmark" style="margin-right:6px;"></i>
                                    <?php echo htmlspecialchars((string) ($file['file_name'] ?? '')); ?>
                                </a>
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

                <!-- Recent Notes -->
                <div class="glass-card" style="margin-bottom:20px;height:200px;overflow-y:auto;">
                    <h3>Recent Notes</h3>
                    <ul class="activity-list" style="padding:0;list-style:none;">
                        <?php if (!empty($notes)): ?>
                            <?php foreach ($notes as $note): ?>
                            <li style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:15px;padding-bottom:10px;border-bottom:1px solid rgba(0,0,0,.06);">
                                <div style="flex:1;padding-right:15px;">
                                    <strong>
                                        <?php
                                        echo !empty($note['date'])
                                            ? date('d M Y, H:i', strtotime($note['date']))
                                            : 'Unknown Date';
                                        ?>
                                    </strong>
                                    <?php if (!empty($note['title'])): ?>
                                        <span style="margin-left:8px;font-weight:600;color:var(--color-vibrant-teal);">
                                            — <?php echo htmlspecialchars($note['title']); ?>
                                        </span>
                                    <?php endif; ?>
                                    <br>
                                    <?php echo nl2br(htmlspecialchars($note['content'] ?? '')); ?>
                                </div>
                                <button class="edit-btn" onclick="deleteNote(<?php echo $note['id']; ?>)" style="flex-shrink:0;">
                                    Delete
                                </button>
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
                <label for="editLinkedin"><i class="bi bi-linkedin"></i> LinkedIn</label>
                <input type="url" id="editLinkedin" placeholder="https://www.linkedin.com/in/…" value="<?php echo htmlspecialchars($contact['linkedin'] ?? ''); ?>">
            </div>
            <div class="crm-field">
                <label for="editGithub"><i class="bi bi-github"></i> GitHub</label>
                <input type="url" id="editGithub" placeholder="https://github.com/…" value="<?php echo htmlspecialchars($contact['github'] ?? ''); ?>">
            </div>
            <div class="crm-field">
                <label for="editPortfolio"><i class="bi bi-globe"></i> Portfolio</label>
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
            <p class="crm-modal__error" id="noteError" role="alert" hidden></p>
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
                <i class="bi bi-cloud-arrow-up"></i>
                <strong id="fileChosenName">Choose a file</strong>
                <span>Click to browse your computer</span>
                <input type="file" id="fileInput">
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

document.getElementById('profilePicTrigger').addEventListener('click', function (e) {
    e.stopPropagation();
    document.getElementById('profileDropdown').classList.toggle('show');
});
document.addEventListener('click', function (e) {
    const dropdown = document.getElementById('profileDropdown');
    if (dropdown && !e.target.closest('.profile-menu-container')) dropdown.classList.remove('show');
});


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

function openForm(type) {
    if (type !== 'note') return;
    showModalError('noteError', '');
    CrmModal.open('noteModal');
}
document.getElementById('noteForm').addEventListener('submit', function (e) {
    e.preventDefault();
    saveNote();
});

async function saveNote() {
    const contactId = document.getElementById('currentContactId').value;
    const noteText  = document.getElementById('newNote').value.trim();
    const noteTitle = document.getElementById('noteTitle').value.trim();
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
            body: `contact_id=${encodeURIComponent(contactId)}&note=${encodeURIComponent(noteText)}&title=${encodeURIComponent(noteTitle)}&csrf_token=${encodeURIComponent(CSRF_TOKEN)}`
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
</body>
</html>