<?php
declare(strict_types=1);
session_start();

$timeout = 7200;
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

/* 
 Rate Limiting to 10 per 60 seconds
*/

$limit = 100 ; // limiting to only 100 / 60 seconds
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


require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';

// AI insights run on the server (actions/ats_ai.php). The API key is never
// sent to the browser; the page only needs to know whether AI is available.
// config.php has already loaded config/.env.
$aiEnabled = trim((string) ($_ENV['OPENROUTER_API_KEY'] ?? getenv('OPENROUTER_API_KEY') ?: '')) !== '';

$username = $_SESSION['username'];
$csrfToken = CsrfToken::generate();

$role_stmt = $conn->prepare("SELECT username, email, profile_pic, role FROM users WHERE username = ?");
$role_stmt->bind_param("s", $username);
$role_stmt->execute();
$userData = $role_stmt->get_result()->fetch_assoc();
$role_stmt->close();

$current_role = $userData['role'] ?? 'staff';
$profile_pic  = $userData['profile_pic'] ?? '../assets/img/ProfileLogo.jpg';

if (!in_array(strtolower($current_role), ['boss', 'staff'])) {
    header("Location: Login.php");
    exit();
}

function getClientIP(): string {
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) return $_SERVER['HTTP_CLIENT_IP'];
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
}

$s = $conn->prepare("UPDATE users SET last_login_time = NOW(), last_ip_address = ?, last_page_visited = ? WHERE username = ?");
$ip = getClientIP();
$pg = basename($_SERVER['PHP_SELF']);
$s->bind_param("sss", $ip, $pg, $username);
$s->execute();
$s->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ATS CV Checker | ITOL Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/ats.css?v=<?= @filemtime(__DIR__ . '/../assets/css/ats.css') ?: time() ?>">
    <style>
        .menu-toggle{display:none;align-items:center;justify-content:center;width:42px;height:42px;border:none;border-radius:12px;background:rgba(0,178,169,.1);color:#00B2A9;font-size:1.4rem;cursor:pointer}
        .sidebar-overlay{display:none;position:fixed;inset:0;background:rgba(27,29,33,.45);z-index:1090;opacity:0;transition:opacity .25s}
        .sidebar-overlay.show{display:block;opacity:1}
        body.menu-open{overflow:hidden}
        @media(max-width:1200px){
            .menu-toggle{display:inline-flex}
            .sidebar{display:flex!important;flex-direction:column;position:fixed;top:var(--top-nav-height,72px);left:0;width:min(280px,85vw);height:calc(100vh - var(--top-nav-height,72px));z-index:1100;transform:translateX(-105%);transition:transform .28s cubic-bezier(.4,0,.2,1);box-shadow:var(--shadow-lg);background:rgba(255,255,255,.97);overflow-y:auto}
            .sidebar.open{transform:translateX(0)}
            .welcome-text{display:none}
        }
        .profile-dropdown{display:none;position:absolute;right:0;top:48px;background:#fff;border:1px solid var(--color-border);border-radius:12px;box-shadow:var(--shadow-md);min-width:180px;z-index:50;padding:8px}
        .profile-dropdown.show{display:block}
        .profile-dropdown a{display:block;padding:10px 12px;text-decoration:none;color:inherit;font-size:.88rem;border-radius:8px}
        .profile-dropdown a:hover{background:rgba(0,178,169,.08)}
        .profile-menu-container{position:relative}
    </style>
</head>
<body class="ats-page">
<header class="top-nav">
    <div class="nav-content">
        <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open menu" aria-expanded="false"><i class="bi bi-list"></i></button>
        <a href="Boss_dashboard.php" class="brand-logo"><img src="../assets/img/ITOL_logo.png" alt="ITOL" onerror="this.style.display='none'"></a>
        <div class="user-actions">
            <span class="welcome-text">Welcome back, <strong><?= htmlspecialchars($username ?? '') ?></strong></span>
            <div class="profile-menu-container">
                <img src="<?= htmlspecialchars($profile_pic ?? '../assets/img/ProfileLogo.jpg') ?>" alt="Profile" class="nav-profile-pic"
                     onclick="toggleProfileMenu()"
                     onerror="this.onerror=null;this.src='https://ui-avatars.com/api/?name=User&background=00B2A9&color=fff'">
                <div id="profileDropdown" class="profile-dropdown">
                    <a href="javascript:void(0)" onclick="openProfilePopup()"><i class="bi bi-person"></i> My Profile</a>
                    <a href="logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a>
                </div>
            </div>
        </div>
    </div>
    <div id="profilePopup" style="display:none;">
        <h2>Edit Profile</h2>
        <img id="profilePicPreview" src="" alt="" style="width:80px;height:80px;border-radius:50%;object-fit:cover;">
        <input type="text" id="profilePicUrl" placeholder="Image URL">
        <div class="input-row">
            <input type="text" id="profileName" placeholder="Full Name">
            <input type="email" id="profileEmail" placeholder="Email">
        </div>
        <button type="button" onclick="saveProfile()">Save Changes</button>
    </div>
</header>

<aside class="sidebar">
    <a href="Boss_dashboard.php" class="sidebar-item"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a>
    <a href="ATS_dashboard.php" class="sidebar-item active"><i class="bi bi-kanban"></i><span>ATS System</span></a>
    <a href="contacts.php" class="sidebar-item"><i class="bi bi-person-rolodex"></i><span>Contacts</span></a>
    <a href="reports.php" class="sidebar-item"><i class="bi bi-bar-chart-line"></i><span>Reports</span></a>
    <a href="settings.php" class="sidebar-item"><i class="bi bi-gear"></i><span>Settings</span></a>
    <div class="sidebar-support">
        <h6>Need Help?</h6>
        <p>Contact support team</p>
        <a href="support.php" class="support-btn">Contact Support</a>
    </div>
</aside>

<main class="dashboard-container">
<div class="main-content ats">

    <div class="ats-hero">
        <div>
            <h1><i class="bi bi-file-earmark-check" aria-hidden="true"></i> ATS CV Checker</h1>
            <p>Check a candidate's CV against a job, see the evidence, and get a coaching plan and interview questions.</p>
        </div>
        <?php if ($aiEnabled): ?>
            <span class="ats-badge"><i class="bi bi-stars" aria-hidden="true"></i> AI insights available</span>
        <?php else: ?>
            <span class="ats-badge muted"><i class="bi bi-shield-check" aria-hidden="true"></i> Built-in analysis (no AI)</span>
        <?php endif; ?>
    </div>

    <ol class="ats-stepper" aria-label="Steps">
        <li data-step="1"><button type="button"><span class="ats-step-num">1</span> Candidate &amp; CV</button></li>
        <li data-step="2"><button type="button"><span class="ats-step-num">2</span> Job</button></li>
        <li data-step="3"><button type="button"><span class="ats-step-num">3</span> Report</button></li>
    </ol>

    <!-- STEP 1 -->
    <section class="ats-step-panel" data-step="1" aria-labelledby="ats-step1-title">
        <div class="ats-layout">
            <div class="ats-card">
                <h2 id="ats-step1-title"><i class="bi bi-person-badge" aria-hidden="true"></i> Candidate</h2>
                <div id="ats-search-wrap" class="ats-search">
                    <label for="ats-search" class="ats-label">Find a candidate</label>
                    <div class="ats-input-icon">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <input type="search" id="ats-search" placeholder="Name or email…" autocomplete="off" aria-controls="ats-search-results">
                    </div>
                    <div id="ats-search-results" class="ats-results" role="listbox" hidden></div>
                </div>
                <div id="ats-candidate"></div>
                <div id="ats-files" class="ats-files"></div>

                <h2 class="ats-mt"><i class="bi bi-file-person" aria-hidden="true"></i> CV</h2>
                <div class="ats-drop" id="ats-drop" role="button" tabindex="0" aria-label="Upload a CV file">
                    <i class="bi bi-cloud-arrow-up" aria-hidden="true"></i>
                    <strong>Drop a CV here or click to choose</strong>
                    <span>PDF, DOCX or TXT · read in your browser, not uploaded</span>
                </div>
                <input type="file" id="ats-file-input" accept=".pdf,.docx,.txt" hidden>
                <div class="ats-label-row">
                    <label for="ats-cv-text" class="ats-label">CV text (check it was read correctly, or paste it here)</label>
                    <button type="button" class="ats-link-btn" id="ats-clear-cv">Clear</button>
                </div>
                <textarea id="ats-cv-text" rows="12" placeholder="CV text appears here when a file is loaded. You can also paste it."></textarea>
                <div id="ats-cv-status" class="ats-cv-status" aria-live="polite"></div>
                <div class="ats-row ats-row-end">
                    <button type="button" class="ats-btn" id="ats-next-1" disabled>Next: job <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                </div>
            </div>

            <aside class="ats-card ats-side">
                <h2><i class="bi bi-clock-history" aria-hidden="true"></i> Previous checks</h2>
                <div id="ats-history"></div>
                <h2 class="ats-mt"><i class="bi bi-lightbulb" aria-hidden="true"></i> Tips</h2>
                <ul class="ats-tips">
                    <li>Use the CV the candidate will actually send.</li>
                    <li>Paste the <strong>whole</strong> advert, including the requirements or person specification.</li>
                    <li>The report is guidance: always use your own judgement.</li>
                </ul>
            </aside>
        </div>
    </section>

    <!-- STEP 2 -->
    <section class="ats-step-panel" data-step="2" hidden aria-labelledby="ats-step2-title">
        <div class="ats-card ats-narrow">
            <h2 id="ats-step2-title"><i class="bi bi-briefcase" aria-hidden="true"></i> Job</h2>
            <div class="ats-grid-2">
                <div class="ats-field">
                    <label for="ats-job-title" class="ats-label">Job title <span aria-hidden="true">*</span></label>
                    <input type="text" id="ats-job-title" placeholder="e.g. HR Administrator" maxlength="200" required>
                </div>
                <div class="ats-field">
                    <label for="ats-employer" class="ats-label">Employer</label>
                    <input type="text" id="ats-employer" placeholder="e.g. Brightway Logistics" maxlength="200">
                </div>
            </div>
            <div class="ats-field">
                <label for="ats-jd" class="ats-label">Job description <span aria-hidden="true">*</span></label>
                <textarea id="ats-jd" rows="16" placeholder="Paste the full job advert: duties, essential and desirable requirements…"></textarea>
                <div id="ats-jd-preview" class="ats-hint" aria-live="polite"></div>
            </div>
            <?php if ($aiEnabled): ?>
            <label class="ats-toggle">
                <input type="checkbox" id="ats-use-ai" checked>
                <span><strong>Add AI insights</strong><br>
                <small>Runs on the CRM server. Names, emails, phone numbers, addresses, links and dates of birth are removed before the CV is sent to the AI provider.</small></span>
            </label>
            <?php else: ?>
            <input type="checkbox" id="ats-use-ai" hidden>
            <?php endif; ?>
            <div class="ats-row ats-row-between">
                <button type="button" class="ats-btn ats-btn-ghost" id="ats-back-2"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back</button>
                <button type="button" class="ats-btn" id="ats-analyse"><i class="bi bi-lightning-charge" aria-hidden="true"></i> Analyse CV</button>
            </div>
        </div>
    </section>

    <!-- STEP 3 -->
    <section class="ats-step-panel" data-step="3" hidden aria-label="Report">
        <div id="ats-saved-banner" class="ats-callout" hidden><i class="bi bi-archive" aria-hidden="true"></i> You are viewing a saved report. Use <strong>New check</strong> to run it again.</div>
        <div class="ats-card ats-report-head">
            <div class="ats-ring" id="ats-r-ring" role="img" aria-label="Overall match score"><span id="ats-r-score">0</span><small>/100</small></div>
            <div class="ats-report-title">
                <div class="ats-report-candidate" id="ats-r-candidate"></div>
                <div class="ats-report-job" id="ats-r-job"></div>
                <div class="ats-report-verdict"><span class="ats-verdict" id="ats-r-verdict"></span> <span id="ats-r-action"></span></div>
                <div class="ats-muted ats-small"><span id="ats-r-confidence"></span> · <span id="ats-r-date"></span></div>
            </div>
            <div class="ats-report-actions">
                <button type="button" class="ats-btn" id="ats-save"><i class="bi bi-cloud-arrow-up" aria-hidden="true"></i> Save to candidate record</button>
                <button type="button" class="ats-btn ats-btn-ghost" id="ats-print"><i class="bi bi-printer" aria-hidden="true"></i> Print / PDF</button>
                <button type="button" class="ats-btn ats-btn-ghost" id="ats-edit-job"><i class="bi bi-pencil" aria-hidden="true"></i> Edit job</button>
                <button type="button" class="ats-btn ats-btn-ghost" id="ats-new"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> New check</button>
            </div>
            <div class="ats-breakdown" id="ats-r-breakdown"></div>
        </div>

        <div class="ats-card">
            <div class="ats-tabs" role="tablist" aria-label="Report sections">
                <button type="button" class="ats-tab" role="tab" data-tab="overview" id="ats-tab-overview" aria-controls="ats-panel-overview"><i class="bi bi-grid" aria-hidden="true"></i> Overview</button>
                <button type="button" class="ats-tab" role="tab" data-tab="requirements" id="ats-tab-requirements" aria-controls="ats-panel-requirements"><i class="bi bi-list-check" aria-hidden="true"></i> Requirements <span class="ats-count" id="ats-tab-req-count">0</span></button>
                <button type="button" class="ats-tab" role="tab" data-tab="coaching" id="ats-tab-coaching" aria-controls="ats-panel-coaching"><i class="bi bi-mortarboard" aria-hidden="true"></i> Coaching</button>
                <button type="button" class="ats-tab" role="tab" data-tab="interview" id="ats-tab-interview" aria-controls="ats-panel-interview"><i class="bi bi-chat-dots" aria-hidden="true"></i> Interview prep</button>
                <button type="button" class="ats-tab" role="tab" data-tab="quality" id="ats-tab-quality" aria-controls="ats-panel-quality"><i class="bi bi-clipboard-check" aria-hidden="true"></i> CV quality</button>
                <button type="button" class="ats-tab" role="tab" data-tab="ai" id="ats-tab-ai" aria-controls="ats-panel-ai" hidden><i class="bi bi-stars" aria-hidden="true"></i> AI insights</button>
            </div>
            <div class="ats-tab-panel" role="tabpanel" data-panel="overview" id="ats-panel-overview" aria-labelledby="ats-tab-overview" data-print-title="Overview"></div>
            <div class="ats-tab-panel" role="tabpanel" data-panel="requirements" id="ats-panel-requirements" aria-labelledby="ats-tab-requirements" data-print-title="Requirements" hidden></div>
            <div class="ats-tab-panel" role="tabpanel" data-panel="coaching" id="ats-panel-coaching" aria-labelledby="ats-tab-coaching" data-print-title="Coaching" hidden></div>
            <div class="ats-tab-panel" role="tabpanel" data-panel="interview" id="ats-panel-interview" aria-labelledby="ats-tab-interview" data-print-title="Interview preparation" hidden></div>
            <div class="ats-tab-panel" role="tabpanel" data-panel="quality" id="ats-panel-quality" aria-labelledby="ats-tab-quality" data-print-title="CV quality" hidden></div>
            <div class="ats-tab-panel" role="tabpanel" data-panel="ai" id="ats-panel-ai" aria-labelledby="ats-tab-ai" data-print-title="AI insights" hidden></div>
        </div>
        <p class="ats-muted ats-small ats-disclaimer">This report supports, and does not replace, an advisor's judgement. It only reads the text of the CV and advert. Synonyms and experience described in other words may be missed.</p>
    </section>

</div>
</main>

<div id="toast" role="status" aria-live="polite"></div>

<script>
window.ATS_CONFIG = {
    csrfToken: <?= json_encode($csrfToken) ?>,
    aiEnabled: <?= $aiEnabled ? 'true' : 'false' ?>,
    username: <?= json_encode($username) ?>,
    pdfWorkerSrc: 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js'
};
const userProfileData = <?= json_encode($userData) ?>;
const CSRF_TOKEN = window.ATS_CONFIG.csrfToken;

function toggleProfileMenu() {
    document.getElementById('profileDropdown').classList.toggle('show');
}
function openProfilePopup() {
    document.getElementById('profileName').value = userProfileData.username || '';
    document.getElementById('profileEmail').value = userProfileData.email || '';
    document.getElementById('profilePicUrl').value = userProfileData.profile_pic || '';
    document.getElementById('profilePicPreview').src = userProfileData.profile_pic || '../assets/img/ProfileLogo.jpg';
    document.getElementById('profilePopup').style.display = 'block';
    document.getElementById('profileDropdown').classList.remove('show');
}
function saveProfile() {
    fetch('../actions/update_profile.php', {
        method: 'POST',
        credentials: 'include',
        headers: { 'X-CSRF-Token': CSRF_TOKEN },
        body: new URLSearchParams({
            name: document.getElementById('profileName').value,
            email: document.getElementById('profileEmail').value,
            pic: document.getElementById('profilePicUrl').value,
            csrf_token: CSRF_TOKEN,
        })
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            document.getElementById('profilePopup').style.display = 'none';
            location.reload();
        } else {
            alert('Error: ' + d.message);
        }
    });
}
window.addEventListener('click', e => {
    if (!e.target.matches('.nav-profile-pic')) {
        const dd = document.getElementById('profileDropdown');
        if (dd) dd.classList.remove('show');
    }
});

(function () {
    const toggle = document.getElementById('menuToggle');
    const sidebar = document.querySelector('.sidebar');
    if (!toggle || !sidebar) return;
    const overlay = document.createElement('div');
    overlay.id = 'sidebarOverlay';
    overlay.className = 'sidebar-overlay';
    document.body.appendChild(overlay);
    const closeMenu = () => { sidebar.classList.remove('open'); overlay.classList.remove('show'); toggle.setAttribute('aria-expanded', 'false'); document.body.classList.remove('menu-open'); };
    const openMenu = () => { sidebar.classList.add('open'); overlay.classList.add('show'); toggle.setAttribute('aria-expanded', 'true'); document.body.classList.add('menu-open'); };
    toggle.addEventListener('click', () => sidebar.classList.contains('open') ? closeMenu() : openMenu());
    overlay.addEventListener('click', closeMenu);
    sidebar.querySelectorAll('a').forEach(a => a.addEventListener('click', closeMenu));
    window.addEventListener('resize', () => { if (window.innerWidth > 1200) closeMenu(); });
})();
</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js" defer></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/mammoth/1.6.0/mammoth.browser.min.js" defer></script>
<script src="../assets/js/ats-engine.js?v=<?= @filemtime(__DIR__ . '/../assets/js/ats-engine.js') ?: time() ?>" defer></script>
<script src="../assets/js/ats.js?v=<?= @filemtime(__DIR__ . '/../assets/js/ats.js') ?: time() ?>" defer></script>
</body>
</html>
