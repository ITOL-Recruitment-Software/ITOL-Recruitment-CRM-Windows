<?php
declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_secure'   => isset($_SERVER['HTTPS']),
    'cookie_samesite' => 'Strict',
]);

$timeout = 7200;
if (!isset($_SESSION['username'])) {
    header('Location: Login.php');
    exit;
}
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {
    session_unset();
    session_destroy();
    header('Location: Login.php');
    exit;
}
$_SESSION['LAST_ACTIVITY'] = time();

$username = $_SESSION['username'];
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/profile_modal.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/abort.php';

if (!isset($conn) || !$conn) {
    abort(503, 'Database connection unavailable.');
}

$csrfToken = CsrfToken::generate();

// Activity logging
$lastPage = basename($_SERVER['PHP_SELF']);
$clientIP = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
if (str_contains((string) $clientIP, ',')) {
    $clientIP = trim(explode(',', (string) $clientIP)[0]);
}
$s = $conn->prepare('UPDATE users SET last_login_time=NOW(), last_ip_address=?, last_page_visited=? WHERE username=?');
if ($s) {
    $s->bind_param('sss', $clientIP, $lastPage, $username);
    $s->execute();
    $s->close();
}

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


// Profile
$s = $conn->prepare('SELECT username, email, profile_pic, role, id FROM users WHERE username=?');
$s->bind_param('s', $username);
$s->execute();
$userData = $s->get_result()->fetch_assoc() ?: [];
$s->close();

$current_role = strtolower((string) ($userData['role'] ?? 'staff'));
$profile_pic  = $userData['profile_pic'] ?? '../assets/img/ProfileLogo.jpg';
$user_id      = (int) ($userData['id'] ?? 0);

// Boss only
if ($current_role !== 'boss') {
    abort(403, 'Boss access only. You do not have permission to view Settings.');
}

// Ensure users table has expected columns
$conn->query("
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    email VARCHAR(100) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role ENUM('staff','manager','boss','developer') NOT NULL DEFAULT 'staff',
    active TINYINT(1) NOT NULL DEFAULT 1,
    profile_pic VARCHAR(255) DEFAULT NULL,
    last_login_time DATETIME DEFAULT NULL,
    last_ip_address VARCHAR(45) DEFAULT NULL,
    last_page_visited VARCHAR(100) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)
");

$message = '';
$msgType = '';
$activeTab = $_GET['tab'] ?? 'users';
if (!in_array($activeTab, ['users', 'system', 'security'], true)) {
    $activeTab = 'users';
}

// ── System settings (JSON under config/data) ──────────────
$settingsFile = dirname(__DIR__) . '/config/data/settings.json';
$defaultSettings = [
    'email_notifications'    => true,
    'desktop_notifications'  => false,
    'sms_notifications'      => true,
    'auto_assign_candidates' => true,
    'require_2fa'            => false,
    'show_online_status'     => true,
    'weekly_report_email'    => true,
    'dark_mode_ui'           => false,
    'allow_staff_exports'    => false,
    'audit_log_enabled'      => true,
    'maintenance_mode'       => false,
];

$settings = $defaultSettings;
if (file_exists($settingsFile)) {
    $json = json_decode((string) file_get_contents($settingsFile), true);
    if (is_array($json)) {
        $settings = array_merge($defaultSettings, $json);
    }
}

function saveSettingsFile(string $path, array $data): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return $json !== false && file_put_contents($path, $json) !== false;
}

// ── POST handlers ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CsrfToken::verify($_POST['csrf_token'] ?? null);

    if (isset($_POST['save_settings'])) {
        foreach ($defaultSettings as $key => $default) {
            $settings[$key] = isset($_POST[$key]);
        }
        if (saveSettingsFile($settingsFile, $settings)) {
            $message = 'Settings saved successfully.';
            $msgType = 'success';
        } else {
            $message = 'Could not write settings file. Check folder permissions on config/data/.';
            $msgType = 'error';
        }
        $activeTab = 'system';
        $csrfToken = CsrfToken::rotate();
    }

    if (isset($_POST['create_user'])) {
        $new_username = trim($_POST['username'] ?? '');
        $new_email    = trim($_POST['email'] ?? '');
        $new_password = trim($_POST['password'] ?? '');
        $new_role     = $_POST['role'] ?? 'staff';
        $allowedRoles = ['staff', 'manager', 'boss'];
        if (!in_array($new_role, $allowedRoles, true)) {
            $new_role = 'staff';
        }
        if ($new_username === '' || $new_email === '' || $new_password === '') {
            $message = 'All fields are required.';
            $msgType = 'error';
        } elseif (strlen($new_password) < 8) {
            $message = 'Password must be at least 8 characters.';
            $msgType = 'error';
        } elseif (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
            $message = 'Please enter a valid email address.';
            $msgType = 'error';
        } else {
            $hashed = password_hash($new_password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('INSERT INTO users (username, email, role, password) VALUES (?, ?, ?, ?)');
            $stmt->bind_param('ssss', $new_username, $new_email, $new_role, $hashed);
            if ($stmt->execute()) {
                $message = 'User created successfully.';
                $msgType = 'success';
            } else {
                $message = 'Could not create user (username or email may already exist).';
                $msgType = 'error';
            }
            $stmt->close();
        }
        $activeTab = 'users';
        $csrfToken = CsrfToken::rotate();
    }

    if (isset($_POST['update_password'])) {
        $uid = (int) ($_POST['user_id'] ?? 0);
        $new_password = trim($_POST['new_password'] ?? '');
        if ($uid < 1 || $new_password === '') {
            $message = 'Please enter a valid password.';
            $msgType = 'error';
        } elseif (strlen($new_password) < 8) {
            $message = 'Password must be at least 8 characters.';
            $msgType = 'error';
        } else {
            $hashed = password_hash($new_password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE users SET password = ? WHERE id = ?');
            $stmt->bind_param('si', $hashed, $uid);
            $stmt->execute();
            $stmt->close();
            $message = 'Password updated successfully.';
            $msgType = 'success';
        }
        $activeTab = 'users';
        $csrfToken = CsrfToken::rotate();
    }

    if (isset($_POST['toggle_active'])) {
        $uid = (int) ($_POST['user_id'] ?? 0);
        $new_active = (int) ($_POST['new_active'] ?? 0);
        if ($uid === $user_id) {
            $message = 'You cannot deactivate your own account.';
            $msgType = 'error';
        } elseif ($uid > 0) {
            $new_active = $new_active ? 1 : 0;
            $stmt = $conn->prepare('UPDATE users SET active = ? WHERE id = ?');
            $stmt->bind_param('ii', $new_active, $uid);
            $stmt->execute();
            $stmt->close();
            $message = $new_active ? 'User activated.' : 'User deactivated.';
            $msgType = 'success';
        }
        $activeTab = 'users';
        $csrfToken = CsrfToken::rotate();
    }

    if (isset($_POST['delete_user'])) {
        $uid = (int) ($_POST['user_id'] ?? 0);
        if ($uid === $user_id) {
            $message = 'You cannot delete your own account.';
            $msgType = 'error';
        } elseif ($uid > 0) {
            $stmt = $conn->prepare('DELETE FROM users WHERE id = ? AND role <> ?');
            $bossRole = 'boss';
            // Soft-safe: allow delete but never delete self (already blocked)
            $stmt = $conn->prepare('DELETE FROM users WHERE id = ?');
            $stmt->bind_param('i', $uid);
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                $message = 'User deleted.';
                $msgType = 'success';
            } else {
                $message = 'Could not delete user.';
                $msgType = 'error';
            }
            $stmt->close();
        }
        $activeTab = 'users';
        $csrfToken = CsrfToken::rotate();
    }
}

// ── Users list ───────────────────────────────────────────
$roleFilter = $_GET['role'] ?? 'all';
$allowedFilters = ['all', 'staff', 'manager', 'boss'];
if (!in_array($roleFilter, $allowedFilters, true)) {
    $roleFilter = 'all';
}

function loadUsers(object $conn, string $roleFilter): object|false
{
    if ($roleFilter === 'all') {
        return $conn->query("
            SELECT * FROM users
            ORDER BY CASE LOWER(COALESCE(role,''))
                WHEN 'boss' THEN 1 WHEN 'manager' THEN 2 WHEN 'staff' THEN 3 ELSE 4 END,
                created_at DESC
        ");
    }
    $stmt = $conn->prepare('SELECT * FROM users WHERE LOWER(TRIM(COALESCE(role,\'\'))) = ? ORDER BY created_at DESC');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $roleFilter);
    $stmt->execute();
    return $stmt->get_result();
}

$users_result = loadUsers($conn, $roleFilter);
if ($users_result === false) {
    abort(500, 'Users query failed.');
}

$c = $conn->query("SELECT COUNT(*) AS a,
    SUM(LOWER(TRIM(COALESCE(role,'')))='staff') AS s,
    SUM(LOWER(TRIM(COALESCE(role,'')))='manager') AS m,
    SUM(LOWER(TRIM(COALESCE(role,'')))='boss') AS b,
    SUM(active=1) AS active_cnt
    FROM users")->fetch_assoc();
$countAll     = (int) ($c['a'] ?? 0);
$countStaff   = (int) ($c['s'] ?? 0);
$countManager = (int) ($c['m'] ?? 0);
$countBoss    = (int) ($c['b'] ?? 0);
$activeUsers  = (int) ($c['active_cnt'] ?? 0);
$inactiveUsers = max(0, $countAll - $activeUsers);

$onlineUsers = [];
$ouRes = @$conn->query("
    SELECT username, last_page_visited, last_login_time
    FROM users
    WHERE last_login_time >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
    ORDER BY last_login_time DESC LIMIT 8
");
if ($ouRes) {
    while ($r = $ouRes->fetch_assoc()) {
        $onlineUsers[] = $r;
    }
}

$recentUsers = [];
$ruRes = @$conn->query('SELECT id, username, role, created_at FROM users ORDER BY created_at DESC LIMIT 5');
if ($ruRes) {
    while ($r = $ruRes->fetch_assoc()) {
        $recentUsers[] = $r;
    }
}

$phpVersion = PHP_VERSION;
$dbOk = ($conn && !$conn->connect_error);
$settingsWritable = is_dir(dirname($settingsFile))
    ? (is_writable(dirname($settingsFile)) || (file_exists($settingsFile) && is_writable($settingsFile)))
    : is_writable(dirname(dirname($settingsFile)));
$diskFree = @disk_free_space(dirname(__DIR__));
$diskFreeLabel = $diskFree !== false ? round($diskFree / 1024 / 1024 / 1024, 1) . ' GB free' : 'N/A';

function ios_toggle(string $name, string $label, bool $on): void
{
    $active = $on ? 'active' : '';
    $checked = $on ? 'checked' : '';
    echo '<label class="ios-row ios-toggle-row">';
    echo '<span class="ios-row-label">' . htmlspecialchars($label) . '</span>';
    echo '<div class="ios-switch ' . $active . '"><div class="ios-switch-knob"></div></div>';
    echo '<input type="checkbox" name="' . htmlspecialchars($name) . '" value="1" ' . $checked . ' hidden>';
    echo '</label>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/settings.css?v=<?= @filemtime(__DIR__ . '/../assets/css/settings.css') ?: time() ?>">
<?= crm_modal_assets() ?>
</head>
<body>

<header class="top-nav">
    <div class="nav-content">
        <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open navigation menu" aria-expanded="false">
            <i class="bi bi-list"></i>
        </button>
        <a href="Boss_dashboard.php" class="brand-logo">
            <img src="../assets/img/ITOL_logo.png" alt="ABS Logo" onerror="this.style.display='none'">
        </a>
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
</header>
<?php render_profile_modal($userData ?? []); ?>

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
        <h6>Need Help?</h6>
        <p>Contact support team</p>
        <a href="support.php" class="support-btn">Contact Support</a>
    </div>
</aside>

<main class="dashboard-container">
<div class="main-content">

    <div class="settings-header">
        <div>
            <h2><i class="bi bi-gear" style="color:var(--color-vibrant-teal)"></i> Settings</h2>
            <p class="settings-sub">Manage users, system preferences, and security</p>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert-msg <?= $msgType === 'success' ? 'alert-success' : 'alert-error' ?>" role="status">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <!-- Tabs -->
    <nav class="settings-tabs" aria-label="Settings sections">
        <a href="?tab=users&role=<?= urlencode($roleFilter) ?>" class="settings-tab <?= $activeTab === 'users' ? 'active' : '' ?>">
            <i class="bi bi-people"></i> Users
        </a>
        <a href="?tab=system" class="settings-tab <?= $activeTab === 'system' ? 'active' : '' ?>">
            <i class="bi bi-sliders"></i> System
        </a>
        <a href="?tab=security" class="settings-tab <?= $activeTab === 'security' ? 'active' : '' ?>">
            <i class="bi bi-shield-lock"></i> Security
        </a>
    </nav>

    <?php if ($activeTab === 'users'): ?>
    <!-- ════════════ USERS TAB ════════════ -->
    <div class="settings-grid">
        <div>
            <div class="panel-toolbar">
                <h3>User Management</h3>
                <button type="button" id="openUserFormBtn" class="open-form-btn">
                    <i class="bi bi-person-plus"></i> Add User
                </button>
            </div>

            <div class="role-filters">
                <a href="?tab=users&role=all" class="role-filter-btn <?= $roleFilter === 'all' ? 'active' : '' ?>">
                    All <span class="count"><?= $countAll ?></span>
                </a>
                <a href="?tab=users&role=staff" class="role-filter-btn <?= $roleFilter === 'staff' ? 'active' : '' ?>">
                    Staff <span class="count"><?= $countStaff ?></span>
                </a>
                <a href="?tab=users&role=manager" class="role-filter-btn <?= $roleFilter === 'manager' ? 'active' : '' ?>">
                    Manager <span class="count"><?= $countManager ?></span>
                </a>
                <a href="?tab=users&role=boss" class="role-filter-btn <?= $roleFilter === 'boss' ? 'active' : '' ?>">
                    Boss <span class="count"><?= $countBoss ?></span>
                </a>
            </div>

            <div id="userFormModal" class="modal" hidden>
                <div class="modal-content">
                    <button type="button" class="close-btn" id="closeUserFormBtn" aria-label="Close">&times;</button>
                    <h3>Create New User</h3>
                    <form method="POST" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <label for="new_username">Username</label>
                        <input type="text" id="new_username" name="username" required minlength="3" maxlength="50">
                        <label for="new_email">Email</label>
                        <input type="email" id="new_email" name="email" required>
                        <label for="new_password">Password (min 8 characters)</label>
                        <input type="password" id="new_password" name="password" required minlength="8">
                        <label for="new_role">Role</label>
                        <select id="new_role" name="role" required>
                            <option value="staff">Staff</option>
                            <option value="manager">Manager</option>
                            <option value="boss">Boss</option>
                        </select>
                        <button type="submit" name="create_user" value="1">Create User</button>
                    </form>
                </div>
            </div>

            <div class="table-wrap">
                <table class="users-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Username</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Created</th>
                            <th>Password</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($users_result && $users_result->num_rows > 0): ?>
                        <?php while ($user = $users_result->fetch_assoc()):
                            $isActive = !empty($user['active']);
                            $activeClass = $isActive ? 'toggle-active' : 'toggle-inactive';
                            $activeText  = $isActive ? 'Active' : 'Inactive';
                            $new_active  = $isActive ? 0 : 1;
                            $roleClass   = 'role-' . strtolower((string) ($user['role'] ?? 'staff'));
                            $uid = (int) $user['id'];
                        ?>
                        <tr>
                            <td><?= $uid ?></td>
                            <td><?= htmlspecialchars((string) $user['username']) ?></td>
                            <td><?= htmlspecialchars((string) $user['email']) ?></td>
                            <td><span class="role-badge <?= $roleClass ?>"><?= htmlspecialchars((string) $user['role']) ?></span></td>
                            <td><?= htmlspecialchars((string) ($user['created_at'] ?? '')) ?></td>
                            <td>
                                <form method="POST" class="password-form">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="user_id" value="<?= $uid ?>">
                                    <input type="password" name="new_password" placeholder="New" required minlength="8">
                                    <button type="submit" name="update_password" value="1">Update</button>
                                </form>
                            </td>
                            <td>
                                <form method="POST">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="user_id" value="<?= $uid ?>">
                                    <input type="hidden" name="new_active" value="<?= $new_active ?>">
                                    <button type="submit" name="toggle_active" value="1" class="toggle-btn <?= $activeClass ?>"
                                        <?= $uid === $user_id ? 'disabled title="Cannot change your own status"' : '' ?>>
                                        <?= $activeText ?>
                                    </button>
                                </form>
                            </td>
                            <td>
                                <?php if ($uid !== $user_id): ?>
                                <form method="POST" onsubmit="return confirm('Delete this user permanently?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="user_id" value="<?= $uid ?>">
                                    <button type="submit" name="delete_user" value="1" class="btn-danger-sm" title="Delete user">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr><td colspan="8" class="empty-row">No users found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="side-column">
            <div class="side-card">
                <h4><i class="bi bi-bar-chart"></i> User Overview</h4>
                <div class="mini-stats">
                    <div class="mini-stat"><div class="val"><?= $countAll ?></div><div class="lbl">Total</div></div>
                    <div class="mini-stat"><div class="val" style="color:#065f46"><?= $activeUsers ?></div><div class="lbl">Active</div></div>
                    <div class="mini-stat"><div class="val" style="color:#9a3412"><?= $inactiveUsers ?></div><div class="lbl">Inactive</div></div>
                    <div class="mini-stat"><div class="val" style="color:#00B2A9"><?= count($onlineUsers) ?></div><div class="lbl">Online</div></div>
                </div>
            </div>

            <div class="side-card">
                <h4><i class="bi bi-circle-fill" style="color:#22c55e;font-size:.65rem"></i> Online now</h4>
                <?php if ($onlineUsers): ?>
                    <ul class="online-list">
                        <?php foreach ($onlineUsers as $ou): ?>
                        <li>
                            <strong><?= htmlspecialchars($ou['username']) ?></strong>
                            <span><?= htmlspecialchars((string) ($ou['last_page_visited'] ?? '')) ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="muted">No users active in the last 15 minutes.</p>
                <?php endif; ?>
            </div>

            <div class="side-card">
                <h4><i class="bi bi-clock-history"></i> Recently added</h4>
                <?php if ($recentUsers): ?>
                    <ul class="online-list">
                        <?php foreach ($recentUsers as $ru): ?>
                        <li>
                            <strong><?= htmlspecialchars($ru['username']) ?></strong>
                            <span><?= htmlspecialchars((string) $ru['role']) ?> · <?= htmlspecialchars((string) $ru['created_at']) ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="muted">No recent users.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($activeTab === 'system'): ?>
    <!-- ════════════ SYSTEM TAB ════════════ -->
    <div class="settings-grid">
        <div>
            <form method="POST" id="settingsForm" class="ios-panel">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="save_settings" value="1">

                <div class="ios-section-title">Notifications</div>
                <div class="ios-group">
                    <?php ios_toggle('email_notifications', 'Email Notifications', !empty($settings['email_notifications'])); ?>
                    <?php ios_toggle('desktop_notifications', 'Push Notifications', !empty($settings['desktop_notifications'])); ?>
                    <?php ios_toggle('sms_notifications', 'SMS Notifications', !empty($settings['sms_notifications'])); ?>
                    <?php ios_toggle('weekly_report_email', 'Weekly Report Emails', !empty($settings['weekly_report_email'])); ?>
                </div>

                <div class="ios-section-title">Workflow</div>
                <div class="ios-group">
                    <?php ios_toggle('auto_assign_candidates', 'Auto-assign Candidates', !empty($settings['auto_assign_candidates'])); ?>
                    <?php ios_toggle('allow_staff_exports', 'Allow Staff Exports', !empty($settings['allow_staff_exports'])); ?>
                </div>

                <div class="ios-section-title">Appearance</div>
                <div class="ios-group">
                    <?php ios_toggle('dark_mode_ui', 'Dark Mode', !empty($settings['dark_mode_ui'])); ?>
                    <?php ios_toggle('show_online_status', 'Show Online Status', !empty($settings['show_online_status'])); ?>
                </div>

                <div class="ios-section-title">System</div>
                <div class="ios-group">
                    <?php ios_toggle('maintenance_mode', 'Maintenance Mode', !empty($settings['maintenance_mode'])); ?>
                </div>

                <button type="submit" class="cta-button">
                    <i class="bi bi-check2-circle"></i> Save Settings
                </button>
            </form>
        </div>

        <div class="side-column">
            <div class="side-card">
                <h4><i class="bi bi-hdd-stack"></i> Environment</h4>
                <ul class="env-list">
                    <li><span>PHP</span><strong><?= htmlspecialchars($phpVersion) ?></strong></li>
                    <li><span>Database</span><strong class="<?= $dbOk ? 'ok' : 'bad' ?>"><?= $dbOk ? 'Connected' : 'Error' ?></strong></li>
                    <li><span>Settings file</span><strong class="<?= $settingsWritable ? 'ok' : 'bad' ?>"><?= $settingsWritable ? 'Writable' : 'Not writable' ?></strong></li>
                    <li><span>Disk</span><strong><?= htmlspecialchars($diskFreeLabel) ?></strong></li>
                    <li><span>Path</span><strong class="path-hint">config/data/settings.json</strong></li>
                </ul>
            </div>
            <div class="side-card">
                <h4><i class="bi bi-info-circle"></i> Tip</h4>
                <p class="muted">Maintenance mode shows the maintenance page to non-boss users when you enable it in app logic.</p>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($activeTab === 'security'): ?>
    <!-- ════════════ SECURITY TAB ════════════ -->
    <div class="settings-grid">
        <div>
            <form method="POST" class="ios-panel">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="save_settings" value="1">
                <?php
                // Preserve other toggles when saving from security tab only
                foreach ($defaultSettings as $key => $default) {
                    if (in_array($key, ['require_2fa', 'audit_log_enabled'], true)) {
                        continue;
                    }
                    if (!empty($settings[$key])) {
                        echo '<input type="hidden" name="' . htmlspecialchars($key) . '" value="1">';
                    }
                }
                ?>

                <div class="ios-section-title">Privacy &amp; Security</div>
                <div class="ios-group">
                    <?php ios_toggle('require_2fa', 'Two-Factor Authentication (policy flag)', !empty($settings['require_2fa'])); ?>
                    <?php ios_toggle('audit_log_enabled', 'Audit Log', !empty($settings['audit_log_enabled'])); ?>
                </div>

                <button type="submit" class="cta-button">
                    <i class="bi bi-shield-check"></i> Save Security Settings
                </button>
            </form>

            <div class="side-card" style="margin-top:20px">
                <h4><i class="bi bi-key"></i> Session &amp; access</h4>
                <ul class="env-list">
                    <li><span>Session timeout</span><strong>2 hours</strong></li>
                    <li><span>CSRF protection</span><strong class="ok">Enabled</strong></li>
                    <li><span>Password hashing</span><strong class="ok">PASSWORD_DEFAULT</strong></li>
                    <li><span>Your role</span><strong><?= htmlspecialchars($current_role) ?></strong></li>
                </ul>
            </div>
        </div>

        <div class="side-column">
            <div class="side-card">
                <h4><i class="bi bi-exclamation-triangle"></i> Recommendations</h4>
                <ul class="tips-list">
                    <li>Use strong unique passwords (8+ characters).</li>
                    <li>Deactivate accounts for staff who leave.</li>
                    <li>Keep <code>config/.env</code> out of public access.</li>
                    <li>Enable HTTPS in production for secure cookies.</li>
                </ul>
            </div>
        </div>
    </div>
    <?php endif; ?>

</div>
</main>

<script>
(function () {
  // Mobile menu
  const toggle = document.getElementById('menuToggle');
  const sidebar = document.querySelector('.sidebar');
  if (toggle && sidebar) {
    let overlay = document.getElementById('sidebarOverlay');
    if (!overlay) {
      overlay = document.createElement('div');
      overlay.id = 'sidebarOverlay';
      overlay.className = 'sidebar-overlay';
      document.body.appendChild(overlay);
    }
    function closeMenu() {
      sidebar.classList.remove('open');
      overlay.classList.remove('show');
      toggle.setAttribute('aria-expanded', 'false');
      document.body.classList.remove('menu-open');
    }
    function openMenu() {
      sidebar.classList.add('open');
      overlay.classList.add('show');
      toggle.setAttribute('aria-expanded', 'true');
      document.body.classList.add('menu-open');
    }
    toggle.addEventListener('click', function () {
      sidebar.classList.contains('open') ? closeMenu() : openMenu();
    });
    overlay.addEventListener('click', closeMenu);
    sidebar.querySelectorAll('a').forEach(function (a) { a.addEventListener('click', closeMenu); });
    window.addEventListener('resize', function () { if (window.innerWidth > 1200) closeMenu(); });
  }

  // Profile menu
  window.toggleProfileMenu = function () {
    var d = document.getElementById('profileDropdown');
    if (d) d.classList.toggle('show');
  };
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.profile-menu-container')) {
      var d = document.getElementById('profileDropdown');
      if (d) d.classList.remove('show');
    }
  });

  // Add user modal
  var modal = document.getElementById('userFormModal');
  var openBtn = document.getElementById('openUserFormBtn');
  var closeBtn = document.getElementById('closeUserFormBtn');
  if (modal && openBtn) {
    openBtn.addEventListener('click', function () { modal.hidden = false; });
    if (closeBtn) closeBtn.addEventListener('click', function () { modal.hidden = true; });
    modal.addEventListener('click', function (e) {
      if (e.target === modal) modal.hidden = true;
    });
  }

  // iOS-style toggles
  document.querySelectorAll('.ios-toggle-row').forEach(function (row) {
    row.addEventListener('click', function (e) {
      e.preventDefault();
      var sw = row.querySelector('.ios-switch');
      var input = row.querySelector('input[type="checkbox"]');
      if (!sw || !input) return;
      sw.classList.toggle('active');
      input.checked = sw.classList.contains('active');
    });
  });
})();
</script>
</body>
</html>
