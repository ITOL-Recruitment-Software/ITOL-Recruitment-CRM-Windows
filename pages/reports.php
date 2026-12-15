<?php
session_start();
require_once __DIR__ . '/../config/config.php';

$timeout = 7200; // Based in Seconds 7200 / 2 hours

// Check if user is logged in
if (!isset($_SESSION['username'])) {
    header("Location: Login.php");
    exit();
}

// Check session inactivity timeout
if (isset($_SESSION['LAST_ACTIVITY']) && // this does not pull from the database
    (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    
    session_unset();
    session_destroy(); // Session destroyed 
    header("Location: Login.php"); // redirect back to the login page
    exit(); 
}

// Update last activity time
$_SESSION['LAST_ACTIVITY'] = time();

// Logged-in user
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

// Fetch User Role & Profile Picture
$role_stmt = $conn->prepare("
    SELECT
        username,
        email,
        profile_pic,
        role
    FROM users
    WHERE username = ?
");
$role_stmt->bind_param("s", $username);
$role_stmt->execute();
$role_result = $role_stmt->get_result();
$userData = $role_result->fetch_assoc();

$current_role = $userData['role'] ?? 'staff';
$profile_pic = $userData['profile_pic'] ?? '../assets/img/ProfileLogo.jpg';


// ============================
// Active Students
// ============================

function getActiveUserStats($conn) {
    $query = "SELECT assigned_user, COUNT(*) as count 
              FROM contacts 
              WHERE active = 1 
              GROUP BY assigned_user";
    $res = $conn->query($query);
    $userStats = [];
    while($row = $res->fetch_assoc()) {
        $userStats[$row['assigned_user']] = $row['count'];
    }
    return $userStats;
}

// Call this if the user is a boss
$userActiveCounts = (strtolower($current_role) === 'boss') ? getActiveUserStats($conn) : [];


// ============================
// USER LIST
// ============================
$users = [];
if (strtolower($current_role) === 'boss') {
    $res = $conn->query("SELECT username FROM users ORDER BY username ASC");
    while ($row = $res->fetch_assoc()) {
        if (strtolower($row['username']) !== strtolower($username)) {
            $users[] = $row['username'];
        }
    }
} else {
    $users[] = $username;
}

// ============================
// WORKFLOW STAGES
// ============================
$stages = ['Welcome Email','R&R Received','Intro Call','CV Done','2nd Call','CV Tailoring Call','3rd Call','LinkedIn','Job Links','Mock Interview'];

// ============================
// FUNCTIONS
// ============================

function safe_id($str) {
    return preg_replace("/[^a-z0-9_-]/", "-", strtolower($str));
}

function getWorkflowStats($conn, $user = null) {
   $query = "
        SELECT 
            COUNT(*) AS total_contacts,
            SUM(CASE WHEN opted_out = 1 THEN 1 ELSE 0 END) AS opted_out,
            SUM(CASE WHEN placed_transitioned = 'Placed' THEN 1 ELSE 0 END) AS placed,
            SUM(CASE WHEN active = 1 THEN 1 ELSE 0 END) AS active_contacts,
            SUM(CASE WHEN active = 0 THEN 1 ELSE 0 END) AS inactive_contacts,
            SUM(CASE WHEN defaulter = 1 then 1 ELSE 0 END) AS defaulter,
            SUM(CASE WHEN deadline_reached = 1 THEN 1 ELSE 0 END) AS deadline_reached,
            SUM(CASE WHEN NoContact = 1 THEN 1 ELSE 0 END) AS noContact
        FROM contacts
    ";
    if ($user !== null) {
        $query .= " WHERE assigned_user = ?";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("s", $user);
    } else {
        $stmt = $conn->prepare($query);
    }

    $stmt->execute();
    $res = $stmt->get_result();
    return $res->fetch_assoc() ?? ['total_contacts'=>0,'opted_out'=>0,'placed'=>0,'active_contacts'=>0,'deadline_reached'=>0];
}

function getWorkflowPipelineTotals($conn, $user = null) {
    $stages = [
        'Welcome Email', 'R&R Received', 'Intro Call', 'CV Done',
        '2nd Call', 'CV Tailoring Call', '3rd Call', 'LinkedIn',
        'Job Links', 'Mock Interview'
    ];
    $counts = [];
    foreach ($stages as $stage) {
        $counts[$stage] = ['complete' => 0, 'inprogress' => 0, 'incomplete' => 0];
    }

    $query = "
        SELECT w.step_name, LOWER(TRIM(w.status)) AS status, COUNT(*) AS count
        FROM workflow w
        JOIN contacts c ON c.id = w.contact_id
        WHERE (c.opted_out = 0 OR c.opted_out IS NULL)
          AND (c.active = 1 OR c.active IS NULL)
    ";
    if ($user !== null) $query .= " AND c.assigned_user = ?";
    $query .= " GROUP BY w.step_name, w.status";

    $stmt = $conn->prepare($query);
    if ($user !== null) $stmt->bind_param("s", $user);
    $stmt->execute();
    $res = $stmt->get_result();

    $completeStatuses = ['complete', 'completed', 'done', 'yes'];
    $inProgressStatuses = ['inprogress', 'in progress', 'pending', 'started'];

    while ($row = $res->fetch_assoc()) {
        $step = $row['step_name'];
        $status = $row['status'];
        $count = (int)$row['count'];

        if (in_array($status, $completeStatuses, true)) $normalized = 'complete';
        elseif (in_array($status, $inProgressStatuses, true)) $normalized = 'inprogress';
        else $normalized = 'incomplete';

        if (!isset($counts[$step])) $counts[$step] = ['complete'=>0,'inprogress'=>0,'incomplete'=>0];
        $counts[$step][$normalized] = $count;
    }

    return $counts;
}

// ============================
// DEADLINE STATUS UPDATE
// ============================

// Apply filtering: boss can see all users, staff only themselves
$userCondition = "";
$params = [];
$types = "";

if (strtolower($current_role) !== 'boss') {
    $userCondition = " AND assigned_user = ?";
    $params[] = $username;
    $types = "s";
}

// 1️⃣ Update Deadline Reached statuses
$queries = [
    "UPDATE contacts SET deadline_reached = 1, active = 0 WHERE end_date IS NOT NULL AND end_date <= CURDATE()" . $userCondition,
    "UPDATE contacts SET deadline_reached = 0 WHERE (end_date IS NULL OR end_date > CURDATE())" . $userCondition
];

foreach ($queries as $sql) {
    $stmt = $conn->prepare($sql);
    if (!empty($userCondition)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
}

// ============================
// FETCH REPORT DATA
// ============================
// Fetch the data based on whether the user is a boss or staff
$targetUser = (strtolower($current_role) === 'boss') ? null : $username;
$stats = getWorkflowStats($conn, $targetUser);
$pipeline = getWorkflowPipelineTotals($conn, $targetUser);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Boss Dashboard | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="../assets/css/reports.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/reports.css'); ?>">
    <style>
        /* Ensuring internal styling matches the grid */
        #popupWeekly { 
            display: none; 
            margin-top: 15px; 
            padding: 15px; 
            background: rgba(255,255,255,0.5); 
            border-radius: 12px; 
            
        }
        .stat-item { 
            background: #fff; 
            padding: 20px;
            border-radius: 
            20px; text-align: center; 
        }
    
        /* Mobile menu */
        .menu-toggle {
            display: none; align-items: center; justify-content: center;
            width: 42px; height: 42px; border: none; border-radius: 12px;
            background: rgba(0,178,169,0.1); color: #00B2A9; font-size: 1.4rem;
            cursor: pointer; flex-shrink: 0;
        }
        .sidebar-overlay {
            display: none; position: fixed; inset: 0; background: rgba(27,29,33,0.45);
            z-index: 1090; opacity: 0; transition: opacity 0.25s ease;
        }
        .sidebar-overlay.show { display: block; opacity: 1; }
        body.menu-open { overflow: hidden; }
        @media (max-width: 1200px) {
            .menu-toggle { display: inline-flex; }
            .sidebar {
                display: flex !important; flex-direction: column;
                position: fixed; top: var(--top-nav-height, 72px); left: 0;
                width: min(280px, 85vw); height: calc(100vh - var(--top-nav-height, 72px));
                z-index: 1100; transform: translateX(-105%);
                transition: transform 0.28s cubic-bezier(0.4,0,0.2,1);
                box-shadow: 0 20px 50px rgba(27,29,33,0.12);
                background: rgba(255,255,255,0.97); overflow-y: auto;
            }
            .sidebar.open { transform: translateX(0); }
            .welcome-text { display: none; }
        }
        @media (max-width: 600px) {
            .stat-grid, .dashboard-row, .dash-grid { grid-template-columns: 1fr !important; }
        }

</style>
</head>
<body>

<header class="top-nav">
    <div class="nav-content">
                <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open navigation menu" aria-expanded="false">
            <i class="bi bi-list"></i>
        </button>
<a href="Boss_dashboard.php" class="brand-logo"><img src="../assets/img/ITOL_logo.png" alt="ABS Logo"></a>
        <div class="user-actions">
            <span class="welcome-text">Welcome back, <strong><?php echo htmlspecialchars($username); ?></strong></span>
            
            <!-- Profile Container -->
            <div class="profile-menu-container">
                <img src="<?php echo htmlspecialchars($profile_pic); ?>" alt="Profile" class="nav-profile-pic" onclick="toggleProfileMenu()">
                
                <!-- The Popup Menu -->
                <div id="profileDropdown" class="profile-dropdown">
                    <a href="javascript:void(0)" onclick="openProfilePopup()"><i class="bi bi-person"></i>My Profile</a>
                    <a href="javascript:void(0)" onclick="openNotificationsPopup()"><i class="bi bi-bell"></i>Notifications</a>
                    <a href="logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a>
                </div>
                </a>
            </div>
        </div>
    </div>
    
    <div id="profilePopup" style="display:none;">
        <h2>Edit Profile</h2>
        
        <div style="text-align: center; margin-bottom: 15px;">
            <img id="profilePicPreview" src="" alt="Profile Picture" style="width: 80px; height: 80px; border-radius: 50%; object-fit: cover; border: 2px solid var(--color-vibrant-teal);">
        </div>
        
        <input type="text" id="profilePicUrl" placeholder="Image URL">
        
        <!-- Horizontal container -->
        <div class="input-row">
            <input type="text" id="profileName" placeholder="Full Name">
            <input type="email" id="profileEmail" placeholder="Email">
        </div>
        
        <button onclick="saveProfile()">Save Changes</button>
    </div>
</header>
<aside class="sidebar">
    <!-- Dashboard -->
    <a href="Boss_dashboard.php" class="<?php echo basename($_SERVER['PHP_SELF'])=='Boss_dashboard.php'?'active':''; ?> sidebar-item">
        <i class="bi bi-speedometer2"></i><span>Dashboard</span>
    </a>

    <!-- ATS System -->
    <a href="ATS_dashboard.php" class="<?php echo basename($_SERVER['PHP_SELF'])=='ATS_dashboard.php'?'active':''; ?> sidebar-item">
        <i class="bi bi-kanban"></i><span>ATS System</span>
    </a>
    
    <!-- Contacts -->
    <a href="contacts.php" class="<?php echo basename($_SERVER['PHP_SELF'])=='Contacts.php'?'active':''; ?> sidebar-item">
        <i class="bi bi-person-rolodex"></i><span>Contacts</span>
    </a>
    
    <!-- Reports -->
    <a href="reports.php" class="<?php echo basename($_SERVER['PHP_SELF'])=='reports.php'?'active':''; ?> sidebar-item">
        <i class="bi bi-bar-chart-line"></i><span>Reports</span>
    </a>

    <!-- Settings -->
    <a href="settings.php" class="<?php echo basename($_SERVER['PHP_SELF'])=='settings.php'?'active':''; ?> sidebar-item">
        <i class="bi bi-gear"></i><span>Settings</span>
    </a>


    <!-- Support Box -->
    <div class="sidebar-support">
        <h6>Need Help?</h6>
        <p>Contact support team</p>
        <a href="support.php" class="support-btn">
            Contact Support
        </a>
    </div>

</aside>

<main class="dashboard-container">
    <div class="main-content" style="margin-top: 30px;">
        <div class="glass-card" style="overflow:auto;height: 750px;scrollbar-width: none; -ms-overflow-style: none;">
            <div class="header-row">
                <h2>Workflow Overview</h2>
            </div>

            <!-- Summary Stats Cards -->
            <div class="dashboard-row" style="grid-template-columns: repeat(4, 1fr);">
                <?php 
                $cards = [
                    'Total' => $stats['total_contacts'],
                    'Active' => $stats['active_contacts'],
                    'Inactive' => $stats['inactive_contacts'],
                    'Opted Out' => $stats['opted_out'],
                    'No Contact' => $stats['noContact'],
                    'Placed' => $stats['placed'],
                    'Defaulter' => $stats['defaulter'],
                    'DeadLine Reached' => $stats['deadline_reached']
                ];
                foreach ($cards as $title => $value): ?>
                    <div class="stat-card" style="background: rgba(255,255,255,0.3); border-radius: 20px;">
                        <h4 style="font-size: 0.75rem; text-transform: uppercase; opacity: 0.7;"><?php echo $title; ?></h4>
                        <h2 style="margin:0;"><?php echo $value; ?></h2>
                    </div>
                <?php endforeach; ?>
            </div>
            
            <?php if (strtolower($current_role) === 'boss' && !empty($userActiveCounts)): ?>
                <div style="margin: 30px 0;">
                    <h3>Active Contacts by Staff Member</h3>
                    <div class="dashboard-row" style="grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 15px; margin-top: 15px;">
                        <?php foreach ($userActiveCounts as $user => $count): ?>
                            <div class="glass-card" style="padding: 15px; text-align: center;">
                                <h4 style="font-size: 0.75rem; text-transform: uppercase; opacity: 0.6; margin-bottom: 5px;"><?php echo htmlspecialchars($user); ?></h4>
                                <h2 style="font-size: 1.2rem; color: var(--color-vibrant-teal);"><?php echo $count; ?></h2>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Pipeline Table -->
            <h3 style="margin: 20px 0 10px 0;">Pipeline Breakdown</h3>
            <div class="table-container">
                <table class="contacts-table">
                    <thead>
                        <tr>
                            <th>Stage</th>
                            <th>Incomplete</th>
                            <th>InProgress</th>
                            <th>Completed</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pipeline as $stage => $data): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($stage); ?></td>
                                <td><?php echo $data['incomplete']; ?></td>
                                <td><?php echo $data['inprogress']; ?></td>
                                <td><?php echo $data['complete']; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>
<script>
    
// Data passed from PHP
const userProfileData = <?php echo json_encode($userData); ?>;

// Toggle Profile Menu (Dropdown)
function toggleProfileMenu() {
    document.getElementById("profileDropdown").classList.toggle("show");
}

// Toggle the dropdown menu
function toggleProfileMenu() {
    document.getElementById('profileDropdown').classList.toggle('show');
}

// Open the popup and load current values
function openProfilePopup() {

    document.getElementById('profileName').value =
        userProfileData.username || "";

    document.getElementById('profileEmail').value =
        userProfileData.email || "";
        
    document.getElementById('profilePassword').value =
        userProfileData.password || "";

    document.getElementById('profilePicUrl').value =
        userProfileData.profile_pic || "";

    document.getElementById('profilePicPreview').src =
        userProfileData.profile_pic || "../assets/img/ProfileLogo.jpg";

    document.getElementById('profilePopup').style.display = "block";
    document.getElementById('profileDropdown').classList.remove("show");
}
function saveProfile() {
    const formData = new FormData();
    formData.append('name', document.getElementById('profileName').value);
    formData.append('email', document.getElementById('profileEmail').value);
    formData.append('pic', document.getElementById('profilePicUrl').value);
    
    fetch('../actions/update_profile.php', {
        method: 'POST',
        credentials: 'include',
        body: new URLSearchParams(formData)
    })
    .then(async res => {
        console.log("Status:", res.status);
        console.log("Content-Type:", res.headers.get("content-type"));
    
        const text = await res.text();
        console.log("Response:", text);
    
        return text;
    })
    .then(text => {
        const data = JSON.parse(text);
        console.log(data);
    
        if (data.success) {
            // Close popup (optional)
            document.getElementById('profilePopup').style.display = "none";
    
            // Refresh page after saving
            location.reload();
        } else {
            alert("Error: " + data.message);
        }
    }); 
}

// Close dropdowns/popups when clicking outside
window.onclick = function(event) {
    // Close Profile Dropdown
    if (!event.target.matches('.nav-profile-pic')) {
        const dropdown = document.getElementById("profileDropdown");
        if (dropdown.classList.contains('show')) {
            dropdown.classList.remove('show');
        }
    }
}

// Weekly Quote Toggle
function togglePopupWeekly() {
    var popup = document.getElementById("popupWeekly");
    popup.style.display = (popup.style.display === "none" || popup.style.display === "") ? "block" : "none";
}

// Graph logic
const ctx = document.getElementById('pipelineChart').getContext('2d');
new Chart(ctx, {
    type: 'bar',
    data: {
        labels: ['Applied', 'Interviewing', 'Offered', 'Hired'],
        datasets: [{
            label: 'Candidates',
            data: [12, 5, 2, 1],
            backgroundColor: '#00B2A9'
        }]
    },
    options: { responsive: true, maintainAspectRatio: false }
});

function checkCachePrompt() {
    const today = new Date().toDateString();
    const lastPrompt = localStorage.getItem('cache_prompt_date');

    if (lastPrompt !== today) {
        // Update the date immediately
        localStorage.setItem('cache_prompt_date', today);
        
        // Perform a forced reload
        location.reload(true);
    }
}

// Run on page load
window.onload = checkCachePrompt;
</script>
</html>