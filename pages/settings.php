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
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';
require_once __DIR__ . '/../includes/abort.php';
require_once __DIR__ . '/../includes/departments.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/custom_fields.php';
require_once __DIR__ . '/../includes/crm_lists.php';
require_once __DIR__ . '/../includes/tags.php';
require_once __DIR__ . '/../includes/note_types.php';
require_once __DIR__ . '/../includes/required_fields.php';
require_once __DIR__ . '/../includes/workflow_steps.php';
require_once __DIR__ . '/../includes/message_templates.php';
require_once __DIR__ . '/../includes/date_reminders.php';
require_once __DIR__ . '/../includes/dashboard_cards.php';
require_once __DIR__ . '/../includes/badges_ui.php';
require_once __DIR__ . '/../includes/two_factor.php';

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

// Rate limiting: 100 requests per 60 seconds per user
$limit = 100;
$timeWindow = 60;
$key = 'rate_limit_' . $username;
$currentTime = time();
if (!isset($_SESSION[$key])) {
    $_SESSION[$key] = ['count' => 0, 'start_time' => $currentTime];
}
$rateLimit = &$_SESSION[$key];
if (($currentTime - $rateLimit['start_time']) >= $timeWindow) {
    $rateLimit['count'] = 0;
    $rateLimit['start_time'] = $currentTime;
}
if ($rateLimit['count'] >= $limit) {
    http_response_code(429);
    header('Retry-After: ' . ($timeWindow - ($currentTime - $rateLimit['start_time'])));
    header('Location: ../404.php');
    exit;
}
$rateLimit['count']++;

// Profile
$s = $conn->prepare('SELECT username, email, profile_pic, role, id FROM users WHERE username=?');
$s->bind_param('s', $username);
$s->execute();
$userData = $s->get_result()->fetch_assoc() ?: [];
$s->close();

$current_role = strtolower((string) ($userData['role'] ?? 'staff'));
$profile_pic  = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';
$user_id      = (int) ($userData['id'] ?? 0);

// Boss only
if ($current_role !== 'boss') {
    abort(403, 'Boss access only. You do not have permission to view Settings.');
}

$hasDept      = crm_column_exists($conn, 'users', 'department');
$hasAudit     = crm_table_exists($conn, 'audit_log');
$hasLoginLogs = crm_table_exists($conn, 'login_logs');
$departments  = crm_departments();
$roles        = ['staff' => 'Staff', 'manager' => 'Manager', 'boss' => 'Boss'];

$activeTab = $_GET['tab'] ?? 'users';
if (!in_array($activeTab, ['users', 'fields', 'lists', 'workflow', 'dashboard', 'badges', 'system', 'security'], true)) {
    $activeTab = 'users';
}

// Users-tab filters (kept across actions)
$roleFilter = strtolower((string) ($_GET['role'] ?? 'all'));
if ($roleFilter !== 'all' && !isset($roles[$roleFilter])) {
    $roleFilter = 'all';
}
$deptFilter = (string) ($_GET['dept'] ?? 'all');
if ($deptFilter !== 'all' && $deptFilter !== 'none') {
    $deptFilter = crm_department_or_null($deptFilter) ?? 'all';
}
if (!$hasDept) {
    $deptFilter = 'all';
}
$statusFilter = (string) ($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'active', 'inactive'], true)) {
    $statusFilter = 'all';
}
$search = trim((string) ($_GET['q'] ?? ''));
if (mb_strlen($search) > 60) {
    $search = mb_substr($search, 0, 60);
}

/** settings.php?tab=…&filters, for redirects and links. */
function settings_url(string $tab, array $extra = []): string
{
    global $roleFilter, $deptFilter, $statusFilter, $search;
    $q = ['tab' => $tab];
    if ($tab === 'users') {
        $q += array_filter([
            'role'   => $roleFilter !== 'all' ? $roleFilter : null,
            'dept'   => $deptFilter !== 'all' ? $deptFilter : null,
            'status' => $statusFilter !== 'all' ? $statusFilter : null,
            'q'      => $search !== '' ? $search : null,
        ]);
    }
    $q = array_merge($q, $extra);
    return 'settings.php?' . http_build_query($q);
}

function settings_flash(string $message, string $type, array $reopen = []): void
{
    $_SESSION['settings_flash'] = ['message' => $message, 'type' => $type, 'reopen' => $reopen];
}

function settings_client_ip(): string
{
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    if (str_contains((string) $ip, ',')) {
        $ip = trim(explode(',', (string) $ip)[0]);
    }
    return substr((string) $ip, 0, 45);
}

/** Adds an audit entry when the audit log is on (or $force, for turning it off). */
function settings_audit(mysqli $conn, bool $hasAudit, string $actor, string $action, string $details, bool $force = false): void
{
    if (!$hasAudit || (!$force && !crm_setting('audit_log_enabled'))) {
        return;
    }
    $ip = settings_client_ip();
    $details = mb_substr($details, 0, 255);
    $stmt = $conn->prepare('INSERT INTO audit_log (username, action, details, ip_address) VALUES (?, ?, ?, ?)');
    if ($stmt) {
        $stmt->bind_param('ssss', $actor, $action, $details, $ip);
        $stmt->execute();
        $stmt->close();
    }
}

/** Active bosses other than $exceptId. */
function settings_other_active_bosses(mysqli $conn, int $exceptId): int
{
    $stmt = $conn->prepare("SELECT COUNT(*) FROM users WHERE LOWER(TRIM(COALESCE(role,''))) = 'boss' AND active = 1 AND id <> ?");
    $stmt->bind_param('i', $exceptId);
    $stmt->execute();
    $n = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $n;
}

function settings_load_user(mysqli $conn, int $uid): ?array
{
    $stmt = $conn->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

// ── POST handlers: each one saves, sets a message and redirects (no resubmits on refresh) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CsrfToken::verify($_POST['csrf_token'] ?? null);
    $action = (string) ($_POST['action'] ?? '');
    $redirectTab = 'users';

    if ($action === 'create_user') {
        $new_username = trim((string) ($_POST['username'] ?? ''));
        $new_email    = trim((string) ($_POST['email'] ?? ''));
        $new_password = (string) ($_POST['password'] ?? '');
        $new_role     = strtolower((string) ($_POST['role'] ?? 'staff'));
        $new_dept     = crm_department_or_null((string) ($_POST['department'] ?? ''));
        if (!isset($roles[$new_role])) {
            $new_role = 'staff';
        }
        $old = ['username' => $new_username, 'email' => $new_email, 'role' => $new_role, 'department' => $new_dept ?? ''];
        $error = '';

        if ($new_username === '' || $new_email === '' || $new_password === '') {
            $error = 'Username, email and password are all required.';
        } elseif (mb_strlen($new_username) < 3 || mb_strlen($new_username) > 50) {
            $error = 'Username must be 3 to 50 characters.';
        } elseif (!filter_var($new_email, FILTER_VALIDATE_EMAIL) || strlen($new_email) > 100) {
            $error = 'Please enter a valid email address.';
        } elseif (strlen($new_password) < 8) {
            $error = 'Password must be at least 8 characters.';
        } else {
            $chk = $conn->prepare('SELECT username, email FROM users WHERE username = ? OR email = ? LIMIT 1');
            $chk->bind_param('ss', $new_username, $new_email);
            $chk->execute();
            $dupe = $chk->get_result()->fetch_assoc();
            $chk->close();
            if ($dupe) {
                $error = strcasecmp((string) $dupe['username'], $new_username) === 0
                    ? 'That username is already taken.'
                    : 'That email address is already used by another account.';
            }
        }

        if ($error !== '') {
            settings_flash($error, 'error', ['modal' => 'create', 'old' => $old]);
        } else {
            $hashed = password_hash($new_password, PASSWORD_DEFAULT);
            if ($hasDept) {
                $stmt = $conn->prepare('INSERT INTO users (username, email, role, department, password, active) VALUES (?, ?, ?, ?, ?, 1)');
                $stmt->bind_param('sssss', $new_username, $new_email, $new_role, $new_dept, $hashed);
            } else {
                $stmt = $conn->prepare('INSERT INTO users (username, email, role, password, active) VALUES (?, ?, ?, ?, 1)');
                $stmt->bind_param('ssss', $new_username, $new_email, $new_role, $hashed);
            }
            if ($stmt->execute()) {
                settings_flash('Added ' . $new_username . '. They can sign in now.', 'success');
                settings_audit($conn, $hasAudit, $username, 'user.create',
                    $new_username . ' (' . $new_role . ($new_dept ? ', ' . $new_dept : '') . ')');
            } else {
                settings_flash('Could not add the user. Please try again.', 'error', ['modal' => 'create', 'old' => $old]);
            }
            $stmt->close();
        }
    } elseif ($action === 'update_user') {
        $uid    = (int) ($_POST['user_id'] ?? 0);
        $target = $uid > 0 ? settings_load_user($conn, $uid) : null;
        if (!$target) {
            settings_flash('That user no longer exists.', 'error');
        } else {
            $email    = trim((string) ($_POST['email'] ?? ''));
            $role     = strtolower((string) ($_POST['role'] ?? ''));
            $dept     = crm_department_or_null((string) ($_POST['department'] ?? ''));
            $password = (string) ($_POST['new_password'] ?? '');
            $oldRole  = strtolower((string) ($target['role'] ?? ''));
            $error    = '';

            if (!isset($roles[$role])) {
                $error = 'Please choose a role.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
                $error = 'Please enter a valid email address.';
            } elseif ($password !== '' && strlen($password) < 8) {
                $error = 'A new password must be at least 8 characters.';
            } elseif ($uid === $user_id && $role !== 'boss') {
                $error = "You can't remove your own boss role. Ask another boss to change it.";
            } elseif ($oldRole === 'boss' && $role !== 'boss' && !empty($target['active'])
                && settings_other_active_bosses($conn, $uid) === 0) {
                $error = 'This is the only active boss. Make someone else a boss first.';
            } else {
                $chk = $conn->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
                $chk->bind_param('si', $email, $uid);
                $chk->execute();
                if ($chk->get_result()->fetch_row()) {
                    $error = 'That email address is already used by another account.';
                }
                $chk->close();
            }

            if ($error !== '') {
                settings_flash($error, 'error', ['modal' => 'edit', 'id' => $uid,
                    'old' => ['email' => $email, 'role' => $role, 'department' => $dept ?? '']]);
            } else {
                $sets  = ['email = ?', 'role = ?'];
                $types = 'ss';
                $vals  = [$email, $role];
                if ($hasDept) {
                    $sets[] = 'department = ?';
                    $types .= 's';
                    $vals[] = $dept;
                }
                if ($password !== '') {
                    $sets[] = 'password = ?';
                    $types .= 's';
                    $vals[] = password_hash($password, PASSWORD_DEFAULT);
                }
                $types .= 'i';
                $vals[] = $uid;
                $stmt = $conn->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?');
                $stmt->bind_param($types, ...$vals);
                $stmt->execute();
                $stmt->close();

                $changes = [];
                if (strcasecmp((string) ($target['email'] ?? ''), $email) !== 0) {
                    $changes[] = 'email';
                }
                if ($oldRole !== $role) {
                    $changes[] = 'role ' . $oldRole . ' → ' . $role;
                }
                if ($hasDept && (string) ($target['department'] ?? '') !== (string) ($dept ?? '')) {
                    $changes[] = 'department ' . (($target['department'] ?? '') ?: 'none') . ' → ' . ($dept ?: 'none');
                }
                if ($password !== '') {
                    $changes[] = 'password reset';
                }
                settings_flash('Saved changes to ' . $target['username'] . '.', 'success');
                if ($changes) {
                    settings_audit($conn, $hasAudit, $username, 'user.update', $target['username'] . ': ' . implode(', ', $changes));
                }
            }
        }
    } elseif ($action === 'toggle_active') {
        $uid    = (int) ($_POST['user_id'] ?? 0);
        $target = $uid > 0 ? settings_load_user($conn, $uid) : null;
        if (!$target) {
            settings_flash('That user no longer exists.', 'error');
        } elseif ($uid === $user_id) {
            settings_flash("You can't deactivate your own account.", 'error');
        } else {
            $makeActive = empty($target['active']) ? 1 : 0;
            if (!$makeActive && strtolower((string) $target['role']) === 'boss' && settings_other_active_bosses($conn, $uid) === 0) {
                settings_flash('This is the only active boss, so it stays active.', 'error');
            } else {
                $stmt = $conn->prepare('UPDATE users SET active = ? WHERE id = ?');
                $stmt->bind_param('ii', $makeActive, $uid);
                $stmt->execute();
                $stmt->close();
                settings_flash($target['username'] . ($makeActive ? ' can sign in again.' : " is deactivated and can't sign in."), 'success');
                settings_audit($conn, $hasAudit, $username, $makeActive ? 'user.activate' : 'user.deactivate', (string) $target['username']);
            }
        }
    } elseif ($action === 'delete_user') {
        $uid    = (int) ($_POST['user_id'] ?? 0);
        $target = $uid > 0 ? settings_load_user($conn, $uid) : null;
        if (!$target) {
            settings_flash('That user no longer exists.', 'error');
        } elseif ($uid === $user_id) {
            settings_flash("You can't delete your own account.", 'error');
        } elseif (strtolower((string) $target['role']) === 'boss' && !empty($target['active'])
            && settings_other_active_bosses($conn, $uid) === 0) {
            settings_flash("This is the only active boss, so it can't be deleted.", 'error');
        } else {
            $stmt = $conn->prepare('DELETE FROM users WHERE id = ?');
            $stmt->bind_param('i', $uid);
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                settings_flash('Deleted ' . $target['username'] . '. Their contacts stay assigned to them until you reassign them.', 'success');
                settings_audit($conn, $hasAudit, $username, 'user.delete', (string) $target['username']);
            } else {
                settings_flash('Could not delete the user.', 'error');
            }
            $stmt->close();
        }
    } elseif ($action === 'tf_policy' || $action === 'tf_reset') {
        // Two-step sign-in (includes/two_factor.php)
        $redirectTab = 'security';
        try {
            if ($action === 'tf_policy') {
                $policy = (string) ($_POST['required_for'] ?? 'none');
                if (!isset(TF_POLICIES[$policy])) {
                    throw new DomainException('Choose who must use two-step sign-in.');
                }
                if ($policy !== tf_policy($conn)) {
                    tf_set_policy($conn, $policy, $username);
                    settings_audit($conn, $hasAudit, $username, 'two_factor.policy', TF_POLICIES[$policy]);
                }
                settings_flash('Saved. ' . ($policy === 'none'
                    ? 'Two-step sign-in is optional.'
                    : 'Anyone who must use it and hasn\'t set it up will be asked to at their next sign-in.'), 'success');
            } else {
                $who = (string) ($_POST['username'] ?? '');
                if (!tf_get($conn, $who)) {
                    throw new DomainException('Two-step sign-in is not set up for ' . $who . '.');
                }
                tf_disable($conn, $who);
                settings_audit($conn, $hasAudit, $username, 'two_factor.reset', $who);
                settings_flash('Reset two-step sign-in for ' . $who . '. They sign in with just their password'
                    . ' until they set it up again.', 'success');
            }
        } catch (DomainException $e) {
            settings_flash($e->getMessage(), 'error');
        } catch (Throwable $e) {
            error_log('settings: two-step: ' . $e->getMessage());
            settings_flash('Could not save. Please try again.', 'error');
        }
    } elseif ($action === 'ivy_relearn') {
        $redirectTab = 'system';
        try {
            require_once __DIR__ . '/../includes/ivy.php';
            ivy_model($conn, true);
            settings_flash('Ivy has relearned from your database.', 'success');
        } catch (Throwable $e) {
            error_log('settings: ivy relearn: ' . $e->getMessage());
            settings_flash('Ivy could not relearn. Please try again.', 'error');
        }
    } elseif ($action === 'save_settings') {
        $scope = (string) ($_POST['scope'] ?? 'system');
        $keys  = match ($scope) {
            'security' => ['audit_log_enabled', 'remember_me_enabled'],
            'ivy'      => ['ivy_enabled'],
            default    => ['maintenance_mode', 'allow_staff_exports', 'show_online_status', 'festive_theme'],
        };
        $redirectTab = $scope === 'security' ? 'security' : 'system';
        $before = crm_settings();
        $after  = $before;
        foreach ($keys as $k) {
            $after[$k] = !empty($_POST[$k]);
        }
        $changed = [];
        foreach ($keys as $k) {
            if ($before[$k] !== $after[$k]) {
                $changed[] = str_replace('_', ' ', $k) . ' ' . ($after[$k] ? 'on' : 'off');
            }
        }
        if (crm_save_settings($after)) {
            settings_flash('Settings saved.', 'success');
            if ($changed) {
                // Recorded even when this save turns the audit log off.
                $logIt = $before['audit_log_enabled'] || $after['audit_log_enabled'];
                if ($logIt) {
                    settings_audit($conn, $hasAudit, $username, 'settings.update', implode(', ', $changed), true);
                }
            }
        } else {
            settings_flash("Could not save: the server can't write to config/data/. Check that folder's permissions.", 'error');
        }
    } elseif (str_starts_with($action, 'cf_')) {
        // Custom fields (includes/custom_fields.php)
        $redirectTab = 'fields';
        $cfId = (int) ($_POST['field_id'] ?? 0);
        try {
            if ($action === 'cf_save') {
                $existing = $cfId > 0 ? cf_field($conn, $cfId) : null;
                if ($cfId > 0 && !$existing) {
                    settings_flash('That field no longer exists.', 'error');
                } else {
                    [$def, $error] = cf_clean_definition($_POST, $existing);
                    if ($def !== null && $def['show_in_list']) {
                        $listed = array_filter(cf_fields($conn, true), static fn($f) => $f['show_in_list'] && $f['id'] !== $cfId);
                        if (count($listed) >= CF_MAX_LIST_COLUMNS) {
                            [$def, $error] = [null, 'Contacts can show at most ' . CF_MAX_LIST_COLUMNS . ' custom field columns. Turn one off first.'];
                        }
                    }
                    if ($def === null) {
                        settings_flash($error, 'error', ['modal' => 'cf', 'id' => $cfId, 'old' => [
                            'label' => (string) ($_POST['label'] ?? ''), 'type' => (string) ($existing['type'] ?? $_POST['type'] ?? 'text'),
                            'options' => (string) ($_POST['options'] ?? ''), 'help' => (string) ($_POST['help'] ?? ''),
                            'staff_can_edit' => !empty($_POST['staff_can_edit']),
                            'section' => (string) ($_POST['section'] ?? ''),
                            'courses' => array_values(array_filter((array) ($_POST['courses'] ?? []), 'is_string')),
                            'show_in_list' => !empty($_POST['show_in_list']), 'on_create' => !empty($_POST['on_create']),
                            'on_dashboard' => !empty($_POST['on_dashboard']),
                        ]]);
                    } elseif (($remindDays = dr_clean_days($_POST['remind_days'] ?? '')) === false && ($existing['type'] ?? $def['type']) === 'date') {
                        settings_flash('Remind between 1 and ' . DR_MAX_DAYS . ' days before, or leave it empty for no reminder.', 'error');
                    } elseif ($existing) {
                        cf_update_field($conn, $cfId, $def);
                        if ($existing['type'] === 'date') {
                            dr_save($conn, $cfId, $remindDays ?: null, !empty($_POST['remind_boss']), $username);
                        }
                        settings_flash('Saved ' . $def['label'] . '.', 'success');
                        settings_audit($conn, $hasAudit, $username, 'field.update', 'Custom field: ' . $def['label']);
                    } else {
                        $newId = cf_create_field($conn, $def, $username);
                        if ($def['type'] === 'date' && $remindDays) {
                            dr_save($conn, $newId, $remindDays, !empty($_POST['remind_boss']), $username);
                        }
                        settings_flash('Added ' . $def['label'] . '. It shows on every student page now.', 'success');
                        settings_audit($conn, $hasAudit, $username, 'field.create', 'Custom field: ' . $def['label'] . ' (' . CF_TYPES[$def['type']] . ')');
                    }
                }
            } elseif ($action === 'cf_move') {
                cf_move_field($conn, $cfId, ($_POST['direction'] ?? '') === 'up' ? -1 : 1);
            } elseif ($action === 'cf_toggle') {
                $field = cf_field($conn, $cfId);
                if ($field) {
                    cf_set_active($conn, $cfId, !$field['active']);
                    settings_flash(($field['active'] ? 'Hid ' : 'Showing ') . $field['label'] . ($field['active'] ? '. Its values are kept.' : ' again.'), 'success');
                    settings_audit($conn, $hasAudit, $username, $field['active'] ? 'field.hide' : 'field.show', 'Custom field: ' . $field['label']);
                }
            }
        } catch (LengthException $e) {
            settings_flash($e->getMessage(), 'error');
        } catch (Throwable $e) {
            error_log('settings: custom fields: ' . $e->getMessage());
            settings_flash('Could not save the field. Please try again.', 'error');
        }
    }

    if (str_starts_with($action, 'dl_') || str_starts_with($action, 'dc_')) {
        // Dashboard layout per role and custom cards (includes/dashboard_cards.php)
        $redirectTab = 'dashboard';
        $dlRole = (string) ($_POST['dash_role'] ?? 'boss');
        $dlRole = isset(DASH_ROLES[$dlRole]) ? $dlRole : 'boss';
        $redirectExtra = ['dash_role' => $dlRole];
        $itemId = (int) ($_POST['item_id'] ?? 0);
        try {
            if ($action === 'dl_change') {
                $key = (string) ($_POST['section'] ?? '');
                $op = (string) ($_POST['op'] ?? '');
                if (isset(DASH_SECTIONS[$key]) && in_array($op, ['toggle', 'up', 'down'], true)) {
                    $layout = dash_layout_change(dash_layout($conn, $dlRole), $key, $op);
                    dash_layout_save($conn, $dlRole, $layout, $username);
                    if ($op === 'toggle') {
                        $shown = in_array($key, array_column(array_filter($layout, static fn($x) => $x['show']), 'key'), true);
                        settings_flash(($shown ? 'Showing ' : 'Hid ') . DASH_SECTIONS[$key]['label'] . ' on the ' . DASH_ROLES[$dlRole] . ' dashboard.', 'success');
                    }
                    settings_audit($conn, $hasAudit, $username, 'dashboard.layout', DASH_ROLES[$dlRole] . ': ' . DASH_SECTIONS[$key]['label'] . ' ' . $op);
                }
            } elseif ($action === 'dl_reset') {
                dash_layout_reset($conn, $dlRole);
                settings_flash('The ' . DASH_ROLES[$dlRole] . ' dashboard is back to the standard layout.', 'success');
                settings_audit($conn, $hasAudit, $username, 'dashboard.reset', DASH_ROLES[$dlRole]);
            } elseif ($action === 'dc_save') {
                $existing = $itemId > 0 ? dash_card_get($conn, $itemId) : null;
                [$clean, $error] = dash_card_clean($_POST, cf_fields($conn));
                if ($itemId > 0 && !$existing) {
                    settings_flash('That card no longer exists.', 'error');
                } elseif ($clean === null) {
                    settings_flash($error, 'error', ['modal' => 'dc', 'id' => $itemId, 'old' => [
                        'title' => (string) ($_POST['title'] ?? ''), 'field_id' => (int) ($_POST['field_id'] ?? 0), 'rule' => (string) ($_POST['rule'] ?? ''),
                        'value' => (string) ($_POST['value'] ?? ''), 'colour' => (string) ($_POST['colour'] ?? 'teal'),
                        'include_inactive' => !empty($_POST['include_inactive']),
                        'roles' => array_values(array_filter((array) ($_POST['roles'] ?? []), 'is_string')),
                    ]]);
                } else {
                    dash_card_save($conn, $itemId, $clean, $username);
                    settings_flash('Saved the card ' . $clean['title'] . '.' . (!$existing ? ' It shows on the dashboard now.' : ''), 'success');
                    settings_audit($conn, $hasAudit, $username, $existing ? 'dashboard.card_update' : 'dashboard.card_add', 'Card: ' . $clean['title']);
                }
            } elseif ($action === 'dc_toggle' || $action === 'dc_move') {
                $card = dash_card_get($conn, $itemId);
                if (!$card) {
                    settings_flash('That card no longer exists.', 'error');
                } elseif ($action === 'dc_toggle') {
                    dash_card_set_active($conn, $card['id'], !$card['active']);
                    settings_flash(($card['active'] ? 'Hid ' : 'Showing ') . $card['title'] . '.', 'success');
                    settings_audit($conn, $hasAudit, $username, $card['active'] ? 'dashboard.card_hide' : 'dashboard.card_show', 'Card: ' . $card['title']);
                } else {
                    dash_card_move($conn, $card['id'], ($_POST['direction'] ?? '') === 'up' ? -1 : 1);
                }
            }
        } catch (LengthException $e) {
            settings_flash($e->getMessage(), 'error');
        } catch (Throwable $e) {
            error_log('settings: dashboard: ' . $e->getMessage());
            settings_flash('Could not save. Please try again.', 'error');
        }
    }

    if (str_starts_with($action, 'bd_')) {
        // Targets & badges (includes/badges.php)
        $redirectTab = 'badges';
        try {
            if ($action === 'bd_save') {
                $on = array_values(array_intersect((array) ($_POST['badges'] ?? []), array_keys(BADGE_DEFS)));
                $new = [
                    'enabled'        => !empty($_POST['enabled']),
                    'team_visible'   => !empty($_POST['team_visible']),
                    'min_note_words' => (int) ($_POST['min_note_words'] ?? 0),
                    'off'            => array_values(array_diff(array_keys(BADGE_DEFS), $on)),
                ];
                badge_settings_save($conn, $new, $username);
                settings_flash('Targets & badges saved.' . ($new['enabled'] ? '' : ' Badges are off.'), 'success');
                settings_audit($conn, $hasAudit, $username, 'badges.settings', ($new['enabled'] ? 'On' : 'Off') . ', team view ' . ($new['team_visible'] ? 'on' : 'off') . ', ' . count($on) . ' badges');
            } elseif ($action === 'bd_targets') {
                $known = array_column(badge_advisors($conn), 'username');
                $old = badge_targets($conn);
                $changed = 0;
                foreach ((array) ($_POST['target'] ?? []) as $who => $value) {
                    $who = (string) $who;
                    $value = trim((string) $value) === '' ? 0 : (int) $value;
                    if (in_array($who, $known, true) && $value >= 0 && $value !== ($old[$who] ?? 0)) {
                        badge_target_save($conn, $who, $value, $username);
                        settings_audit($conn, $hasAudit, $username, 'badges.target', $who . ': ' . $value . ' a month');
                        $changed++;
                    }
                }
                settings_flash($changed ? 'Saved ' . $changed . ' target' . ($changed === 1 ? '' : 's') . '.' : 'No targets changed.', 'success');
            }
        } catch (Throwable $e) {
            error_log('settings: badges: ' . $e->getMessage());
            settings_flash('Could not save. Please try again.', 'error');
        }
    }

    if (str_starts_with($action, 'wf_') || str_starts_with($action, 'mt_')) {
        // Workflow steps (includes/workflow_steps.php) and message templates (includes/message_templates.php)
        $redirectTab = 'workflow';
        $itemId = (int) ($_POST['item_id'] ?? 0);
        $knownCourses = crm_list_values($conn, 'course');
        try {
            if ($action === 'wf_add') {
                [$clean, $error] = wf_clean($_POST, $knownCourses);
                if ($clean === null) {
                    settings_flash($error, 'error', ['modal' => 'wf', 'id' => 0, 'old' => ['name' => (string) ($_POST['name'] ?? ''), 'courses' => array_values(array_filter((array) ($_POST['courses'] ?? []), 'is_string'))]]);
                } else {
                    wf_add($conn, $clean['name'], $clean['courses'], $username);
                    settings_flash('Added the step ' . $clean['name'] . '. Students see it on their page now.', 'success');
                    settings_audit($conn, $hasAudit, $username, 'workflow.add', 'Step: ' . $clean['name'] . ($clean['courses'] ? ' (' . implode(', ', $clean['courses']) . ')' : ''));
                }
            } elseif (str_starts_with($action, 'wf_')) {
                if ($itemId === 0) {
                    // One of the usual steps, not stored yet: store them, then find it.
                    wf_seed($conn, $username);
                    $step = wf_find($conn, (string) ($_POST['item_name'] ?? ''));
                } else {
                    $step = wf_get($conn, $itemId);
                }
                if (!$step) {
                    settings_flash('That step no longer exists.', 'error');
                } elseif ($action === 'wf_courses') {
                    [$clean] = wf_clean(['name' => $step['name'], 'courses' => $_POST['courses'] ?? []], $knownCourses);
                    wf_set_courses($conn, $step['id'], $clean['courses']);
                    settings_flash('Saved ' . $step['name'] . '.', 'success');
                    settings_audit($conn, $hasAudit, $username, 'workflow.courses', 'Step: ' . $step['name'] . ' → ' . ($clean['courses'] ? implode(', ', $clean['courses']) : 'every course'));
                } elseif ($action === 'wf_toggle') {
                    wf_set_active($conn, $step['id'], !$step['active']);
                    settings_flash(($step['active'] ? 'Hid ' : 'Showing ') . $step['name'] . ($step['active'] ? '. Students keep their progress on it.' : ' again, with students\' progress.'), 'success');
                    settings_audit($conn, $hasAudit, $username, $step['active'] ? 'workflow.hide' : 'workflow.show', 'Step: ' . $step['name']);
                } elseif ($action === 'wf_move') {
                    wf_move($conn, $step['id'], ($_POST['direction'] ?? '') === 'up' ? -1 : 1);
                }
            } elseif ($action === 'mt_save') {
                $existing = $itemId > 0 ? mt_get($conn, $itemId) : null;
                [$clean, $error] = mt_clean($_POST, $knownCourses);
                if ($itemId > 0 && !$existing) {
                    settings_flash('That template no longer exists.', 'error');
                } elseif ($clean === null) {
                    settings_flash($error, 'error', ['modal' => 'mt', 'id' => $itemId, 'old' => [
                        'name' => (string) ($_POST['name'] ?? ''), 'subject' => (string) ($_POST['subject'] ?? ''), 'body' => (string) ($_POST['body'] ?? ''),
                        'courses' => array_values(array_filter((array) ($_POST['courses'] ?? []), 'is_string')),
                    ]]);
                } else {
                    mt_save($conn, $itemId, $clean, $username);
                    $unknown = mt_unknown_fillins($clean['subject'] . "\n" . $clean['body'], cf_fields($conn));
                    settings_flash('Saved ' . $clean['name'] . '.' . ($unknown ? ' Note: ' . implode(', ', $unknown) . ($unknown === [reset($unknown)] ? " isn't a fill-in" : " aren't fill-ins") . ', so ' . (count($unknown) === 1 ? 'it stays' : 'they stay') . ' as typed.' : ''), $unknown ? 'error' : 'success');
                    settings_audit($conn, $hasAudit, $username, $existing ? 'template.update' : 'template.add', 'Message template: ' . $clean['name']);
                }
            } elseif ($action === 'mt_toggle' || $action === 'mt_move') {
                $t = mt_get($conn, $itemId);
                if (!$t) {
                    settings_flash('That template no longer exists.', 'error');
                } elseif ($action === 'mt_toggle') {
                    mt_set_active($conn, $t['id'], !$t['active']);
                    settings_flash(($t['active'] ? 'Hid ' : 'Showing ') . $t['name'] . '.', 'success');
                    settings_audit($conn, $hasAudit, $username, $t['active'] ? 'template.hide' : 'template.show', 'Message template: ' . $t['name']);
                } else {
                    mt_move($conn, $t['id'], ($_POST['direction'] ?? '') === 'up' ? -1 : 1);
                }
            }
        } catch (DomainException | LengthException $e) {
            settings_flash($e->getMessage(), 'error');
        } catch (Throwable $e) {
            error_log('settings: workflow / templates: ' . $e->getMessage());
            settings_flash('Could not save. Please try again.', 'error');
        }
    }

    if (str_starts_with($action, 'list_') || $action === 'req_save') {
        // Lists & tags (includes/crm_lists.php) and Required details (includes/required_fields.php)
        $redirectTab = 'lists';
        $listKey = (string) ($_POST['list_key'] ?? '');
        $itemId = (int) ($_POST['item_id'] ?? 0);
        try {
            if ($action === 'req_save') {
                req_save($conn, (array) ($_POST['req_save'] ?? []), (array) ($_POST['req_placed'] ?? []), $username);
                settings_flash('Saved the required details.', 'success');
                settings_audit($conn, $hasAudit, $username, 'required.update', 'To save: ' . count((array) ($_POST['req_save'] ?? [])) . ', before Placed: ' . count((array) ($_POST['req_placed'] ?? [])));
            } elseif ($action === 'list_add') {
                [$clean, $error] = crm_list_clean($listKey, $_POST);
                if ($clean === null) {
                    settings_flash($error, 'error', ['modal' => 'list', 'id' => 0, 'old' => ['list_key' => $listKey, 'value' => (string) ($_POST['value'] ?? ''), 'colour' => (string) ($_POST['colour'] ?? '')]]);
                } else {
                    crm_list_add($conn, $listKey, $clean['value'], $clean['colour'], $username);
                    settings_flash('Added ' . $clean['value'] . ' to ' . strtolower(CRM_LISTS[$listKey]['label']) . '.', 'success');
                    settings_audit($conn, $hasAudit, $username, 'list.add', CRM_LISTS[$listKey]['label'] . ': ' . $clean['value']);
                }
            } else {
                $item = $itemId > 0 ? crm_list_item($conn, $itemId) : null;
                if (!$item && $itemId === 0 && isset(CRM_DEFAULT_LISTS[$listKey])) {
                    // A default item (not stored yet): store the defaults, then find it.
                    crm_list_seed($conn, $listKey, $username);
                    $item = crm_list_find($conn, $listKey, (string) ($_POST['item_value'] ?? ''));
                }
                if (!$item) {
                    settings_flash('That item no longer exists.', 'error');
                } elseif ($action === 'list_update') {
                    [$clean, $error] = crm_list_clean($item['list_key'], $_POST + ['value' => $item['value']]);
                    if ($clean === null) {
                        settings_flash($error, 'error', ['modal' => 'list', 'id' => $item['id'], 'old' => ['list_key' => $item['list_key'], 'value' => (string) ($_POST['value'] ?? ''), 'colour' => (string) ($_POST['colour'] ?? '')]]);
                    } else {
                        crm_list_update($conn, $item, $clean['value'], $clean['colour']);
                        settings_flash('Saved ' . (CRM_LISTS[$item['list_key']]['rename'] ? $clean['value'] : $item['value']) . '.', 'success');
                        settings_audit($conn, $hasAudit, $username, 'list.update', CRM_LISTS[$item['list_key']]['label'] . ': ' . $item['value'] . ($clean['value'] !== $item['value'] && CRM_LISTS[$item['list_key']]['rename'] ? ' → ' . $clean['value'] : ''));
                    }
                } elseif ($action === 'list_toggle') {
                    crm_list_set_active($conn, $item['id'], !$item['active']);
                    settings_flash(($item['active'] ? 'Hid ' : 'Showing ') . $item['value'] . ($item['active'] ? '. Students who have it keep it.' : ' again.'), 'success');
                    settings_audit($conn, $hasAudit, $username, $item['active'] ? 'list.hide' : 'list.show', CRM_LISTS[$item['list_key']]['label'] . ': ' . $item['value']);
                } elseif ($action === 'list_move') {
                    crm_list_move($conn, $item, ($_POST['direction'] ?? '') === 'up' ? -1 : 1);
                }
            }
        } catch (DomainException | LengthException $e) {
            settings_flash($e->getMessage(), 'error');
        } catch (Throwable $e) {
            error_log('settings: lists: ' . $e->getMessage());
            settings_flash('Could not save. Please try again.', 'error');
        }
    }

    header('Location: ' . settings_url($redirectTab, $redirectExtra ?? []));
    exit;
}

$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);
$settings = crm_settings();

// ── Users list ───────────────────────────────────────────
$where  = [];
$types  = '';
$params = [];
if ($roleFilter !== 'all') {
    $where[] = "LOWER(TRIM(COALESCE(role,''))) = ?";
    $types  .= 's';
    $params[] = $roleFilter;
}
if ($hasDept && $deptFilter === 'none') {
    $where[] = "(department IS NULL OR department = '')";
} elseif ($hasDept && $deptFilter !== 'all') {
    $where[] = 'department = ?';
    $types  .= 's';
    $params[] = $deptFilter;
}
if ($statusFilter === 'active') {
    $where[] = 'active = 1';
} elseif ($statusFilter === 'inactive') {
    $where[] = '(active = 0 OR active IS NULL)';
}
if ($search !== '') {
    $where[] = '(username LIKE ? OR email LIKE ?)';
    $types  .= 'ss';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
}
$sql = 'SELECT * FROM users' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . " ORDER BY CASE LOWER(COALESCE(role,'')) WHEN 'boss' THEN 1 WHEN 'manager' THEN 2 WHEN 'staff' THEN 3 ELSE 4 END, username ASC";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    abort(500, 'Users query failed.');
}
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Counts
$roleCounts = ['all' => 0, 'staff' => 0, 'manager' => 0, 'boss' => 0];
$activeUsers = 0;
$res = $conn->query("SELECT LOWER(TRIM(COALESCE(role,''))) AS r, COUNT(*) AS n, SUM(active = 1) AS a FROM users GROUP BY r");
while ($r = $res->fetch_assoc()) {
    $roleCounts['all'] += (int) $r['n'];
    if (isset($roleCounts[$r['r']])) {
        $roleCounts[$r['r']] += (int) $r['n'];
    }
    $activeUsers += (int) $r['a'];
}
$inactiveUsers = max(0, $roleCounts['all'] - $activeUsers);

$deptCounts = [];
if ($hasDept) {
    foreach ($departments as $d) {
        $deptCounts[$d] = 0;
    }
    $deptCounts['Not set'] = 0;
    $res = $conn->query('SELECT department, COUNT(*) AS n FROM users GROUP BY department');
    while ($r = $res->fetch_assoc()) {
        $d = crm_department_or_null($r['department']) ?? 'Not set';
        $deptCounts[$d] += (int) $r['n'];
    }
}

$onlineUsers = [];
if ($settings['show_online_status']) {
    $ouRes = $conn->query("
        SELECT username, last_page_visited, last_login_time
        FROM users
        WHERE last_login_time >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
        ORDER BY last_login_time DESC LIMIT 8
    ");
    if ($ouRes) {
        $onlineUsers = $ouRes->fetch_all(MYSQLI_ASSOC);
    }
}

$recentUsers = [];
$ruRes = $conn->query('SELECT username, role, created_at FROM users ORDER BY created_at DESC LIMIT 5');
if ($ruRes) {
    $recentUsers = $ruRes->fetch_all(MYSQLI_ASSOC);
}

// Security tab data
$recentLogins = [];
$failed24h = 0;
if ($activeTab === 'security' && $hasLoginLogs) {
    $r = $conn->query('SELECT username_attempted, status, created_at FROM login_logs ORDER BY created_at DESC, id DESC LIMIT 15');
    if ($r) {
        $recentLogins = $r->fetch_all(MYSQLI_ASSOC);
    }
    $r = $conn->query("SELECT COUNT(*) FROM login_logs WHERE status IN ('failed','locked_out','ip_locked','failed_2fa') AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)");
    if ($r) {
        $failed24h = (int) $r->fetch_row()[0];
    }
}
$tfPolicy = 'none';
$tfTeam = [];
$tfUsers = [];
if ($activeTab === 'security') {
    $tfPolicy = tf_policy($conn);
    $tfTeam = tf_team_status($conn);
    $r = $conn->query('SELECT username, role, active FROM users ORDER BY active DESC, username');
    $tfUsers = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}
$auditRows = [];
if ($activeTab === 'security' && $hasAudit) {
    $r = $conn->query('SELECT username, action, details, created_at FROM audit_log ORDER BY created_at DESC, id DESC LIMIT 20');
    if ($r) {
        $auditRows = $r->fetch_all(MYSQLI_ASSOC);
    }
}

// Custom fields tab data
// Dashboard tab
$dlRole = (string) ($_GET['dash_role'] ?? 'boss');
$dlRole = isset(DASH_ROLES[$dlRole]) ? $dlRole : 'boss';
$dlLayout = [];
$dlStored = false;
$dcList = [];
$dcFields = [];
$dlError = '';
if ($activeTab === 'dashboard') {
    try {
        $dlLayout = dash_layout($conn, $dlRole);
        $dlStored = dash_layout_stored($conn, $dlRole);
        $dcList = dash_cards($conn, true);
        $dcFields = cf_fields($conn);
    } catch (Throwable $e) {
        error_log('settings: dashboard: ' . $e->getMessage());
        $dlError = 'This needs a one-off database update: run database/migrations/2027_01_03_dashboard_cards.sql.';
    }
}

// Targets & badges tab
$bdSet = ['enabled' => false, 'team_visible' => false, 'min_note_words' => 0, 'off' => []];
$bdAdvisors = [];
$bdTargets = [];
$bdError = '';
if ($activeTab === 'badges') {
    try {
        badge_ensure($conn);
        $bdSet = badge_settings($conn);
        $bdAdvisors = badge_advisors($conn);
        $bdTargets = badge_targets($conn);
    } catch (Throwable $e) {
        error_log('settings: badges: ' . $e->getMessage());
        $bdError = 'This needs a one-off database update: run database/migrations/2027_01_05_badges.sql.';
    }
}

// Workflow & messages tab
$wfSteps = [];
$wfDone = [];
$mtList = [];
$wfError = '';
if ($activeTab === 'workflow') {
    try {
        $wfSteps = wf_steps($conn, true);
        $wfDone = wf_done_counts($conn);
        $mtList = mt_all($conn, true);
    } catch (Throwable $e) {
        error_log('settings: workflow: ' . $e->getMessage());
        $wfError = 'This needs a one-off database update: run database/migrations/2027_01_02_workflow_templates_reminders.sql.';
    }
}
// Date reminders, shown in the Custom fields tab
$cfReminders = [];
if ($activeTab === 'fields') {
    try {
        $cfReminders = dr_all($conn);
    } catch (Throwable $e) {
        error_log('settings: reminders: ' . $e->getMessage());
    }
}

// Lists & tags tab
$listData = [];
$listUsage = [];
$reqRules = ['save' => [], 'placed' => []];
$listError = '';
if ($activeTab === 'lists') {
    try {
        foreach (array_keys(CRM_LISTS) as $lk) {
            $listData[$lk] = crm_list_items_fresh($conn, $lk, true);
            $listUsage[$lk] = $lk === 'tag' ? tags_usage($conn) : ($lk === 'note_type' ? (function () use ($conn) {
                note_types_ensure($conn);
                $r = $conn->query('SELECT type_id, COUNT(*) FROM note_type_links GROUP BY type_id');
                $o = [];
                foreach ($r ? $r->fetch_all(MYSQLI_NUM) : [] as [$t, $n]) { $o[(int) $t] = (int) $n; }
                return $o;
            })() : crm_list_usage($conn, $lk));
        }
        $reqRules = req_rules($conn);
        $reqFields = cf_fields($conn);
    } catch (Throwable $e) {
        error_log('settings: lists: ' . $e->getMessage());
        $listError = 'Lists need a one-off database update: run database/migrations/2027_01_01_lists_tags_required.sql.';
    }
}

$cfFields = [];
$cfCounts = [];
$cfError = '';
if ($activeTab === 'fields') {
    try {
        $cfFields = cf_fields($conn, true);
        $cfCounts = cf_value_counts($conn);
    } catch (Throwable $e) {
        error_log('settings: custom fields: ' . $e->getMessage());
        $cfError = 'Custom fields need a one-off database update: run database/migrations/2026_12_29_custom_fields.sql.';
    }
}

$phpVersion = PHP_VERSION;
$dbOk = ($conn && !$conn->connect_error);
$settingsDir = dirname(crm_settings_file());
$settingsWritable = is_dir($settingsDir) ? is_writable($settingsDir) : is_writable(dirname($settingsDir));
$diskFree = @disk_free_space(dirname(__DIR__));
$diskFreeLabel = $diskFree !== false ? round($diskFree / 1024 / 1024 / 1024, 1) . ' GB free' : 'N/A';

$h = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

/** "5 min ago", "Yesterday", "3 Mar 2026". */
function settings_when(?string $dt): string
{
    if (!$dt) {
        return 'Never';
    }
    $t = strtotime($dt);
    if ($t === false) {
        return 'Never';
    }
    $diff = time() - $t;
    if ($diff < 60) {
        return 'Just now';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' min ago';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' h ago';
    }
    if ($diff < 172800) {
        return 'Yesterday';
    }
    return date('j M Y', $t);
}

function settings_switch(string $name, string $label, string $help, bool $on, string $icon): void
{
    $id = 'sw_' . $name;
    echo '<label class="set-switch" for="' . $id . '">';
    // $icon is kept for callers but no longer shown: settings rows are text only.
    echo '<span class="set-switch__text"><strong>' . htmlspecialchars($label) . '</strong><span>' . htmlspecialchars($help) . '</span></span>';
    echo '<input type="checkbox" class="switch" id="' . $id . '" name="' . htmlspecialchars($name) . '" value="1"' . ($on ? ' checked' : '') . '>';
    echo '</label>';
}

$deptClass = static fn(?string $d): string => 'dept-' . strtolower((string) ($d ?: 'none'));
$actionLabels = [
    'user.create' => 'Added user', 'user.update' => 'Changed user', 'user.delete' => 'Deleted user',
    'user.activate' => 'Activated user', 'user.deactivate' => 'Deactivated user', 'settings.update' => 'Changed settings',
    'two_factor.policy' => 'Two-step sign-in rule', 'two_factor.reset' => 'Reset two-step sign-in',
    'field.create' => 'Added field', 'field.update' => 'Changed field', 'field.hide' => 'Hid field', 'field.show' => 'Showed field',
];
$loginLabels = ['success' => 'Signed in', 'failed' => 'Wrong password', 'inactive' => 'Deactivated account', 'locked_out' => 'Locked out', 'ip_locked' => 'Computer locked out', 'failed_2fa' => 'Wrong two-step code'];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings | ITOL Recruitment CRM</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/settings.css?v=<?= @filemtime(__DIR__ . '/../assets/css/settings.css') ?: time() ?>">
    <link rel="stylesheet" href="<?= crm_asset_url('css/badges.css') ?>">
    <link rel="stylesheet" href="<?= crm_asset_url('css/ivy.css') ?>">
<?= crm_head_assets() ?>
</head>
<body>

<?= crm_top_nav(['username' => $username ?? '', 'profile_pic' => $profile_pic ?? '']) ?>
<?php render_profile_modal($userData ?? []); ?>

<?php crm_sidebar(); ?>

<main class="dashboard-container">
<div class="main-content settings-page">

    <section class="set-card set-head">
        <div class="set-head__title">
            <div>
                <h1>Settings</h1>
                <p>Manage your team, how the CRM behaves and who has signed in.</p>
            </div>
        </div>
        <nav class="set-tabs" aria-label="Settings sections">
            <a href="<?= $h(settings_url('users')) ?>" class="set-tab <?= $activeTab === 'users' ? 'active' : '' ?>" <?= $activeTab === 'users' ? 'aria-current="page"' : '' ?>>
                Users
            </a>
            <a href="settings.php?tab=fields" class="set-tab <?= $activeTab === 'fields' ? 'active' : '' ?>" <?= $activeTab === 'fields' ? 'aria-current="page"' : '' ?>>
                Custom fields
            </a>
            <a href="settings.php?tab=lists" class="set-tab <?= $activeTab === 'lists' ? 'active' : '' ?>" <?= $activeTab === 'lists' ? 'aria-current="page"' : '' ?>>
                Lists &amp; tags
            </a>
            <a href="settings.php?tab=workflow" class="set-tab <?= $activeTab === 'workflow' ? 'active' : '' ?>" <?= $activeTab === 'workflow' ? 'aria-current="page"' : '' ?>>
                Workflow &amp; messages
            </a>
            <a href="settings.php?tab=dashboard" class="set-tab <?= $activeTab === 'dashboard' ? 'active' : '' ?>" <?= $activeTab === 'dashboard' ? 'aria-current="page"' : '' ?>>
                Dashboard
            </a>
            <a href="settings.php?tab=badges" class="set-tab <?= $activeTab === 'badges' ? 'active' : '' ?>" <?= $activeTab === 'badges' ? 'aria-current="page"' : '' ?>>
                Targets &amp; badges
            </a>
            <a href="settings.php?tab=system" class="set-tab <?= $activeTab === 'system' ? 'active' : '' ?>" <?= $activeTab === 'system' ? 'aria-current="page"' : '' ?>>
                System
            </a>
            <a href="settings.php?tab=security" class="set-tab <?= $activeTab === 'security' ? 'active' : '' ?>" <?= $activeTab === 'security' ? 'aria-current="page"' : '' ?>>
                Security
            </a>
        </nav>
    </section>

    <?php if ($settings['maintenance_mode']): ?>
        <div class="set-alert set-alert--warn" role="status">
            <span><strong>Maintenance mode is on.</strong> Only bosses can use the CRM. Turn it off in <a href="settings.php?tab=system">System</a>.</span>
        </div>
    <?php endif; ?>

    <?php if ($flash && empty($flash['reopen'])): ?>
        <div class="set-alert <?= $flash['type'] === 'success' ? 'set-alert--ok' : 'set-alert--error' ?>" role="status">
            <span><?= $h($flash['message']) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($activeTab === 'users'): ?>
    <!-- ════════════ USERS ════════════ -->
    <div class="set-grid">
        <section class="set-card">
            <div class="set-toolbar">
                <div>
                    <h2>Team members</h2>
                    <p class="set-muted"><?= count($users) ?> shown of <?= $roleCounts['all'] ?></p>
                </div>
                <button type="button" class="set-btn set-btn--primary" id="openCreateUser">
                    Add user
                </button>
            </div>

            <?php if (!$hasDept): ?>
                <div class="set-alert set-alert--info">
                    <span>Departments need a one-off database update. Run <code>database/migrations/2026_12_22_departments_support_audit.sql</code>, then refresh this page.</span>
                </div>
            <?php endif; ?>

            <form method="GET" class="set-filters" id="userFilters">
                <input type="hidden" name="tab" value="users">
                <div class="set-chips" role="group" aria-label="Filter by role">
                    <?php foreach (['all' => 'All'] + $roles as $rk => $rl): ?>
                        <button type="submit" name="role" value="<?= $h($rk) ?>" class="set-chip <?= $roleFilter === $rk ? 'active' : '' ?>" <?= $roleFilter === $rk ? 'aria-pressed="true"' : 'aria-pressed="false"' ?>>
                            <?= $h($rl) ?> <span class="set-chip__n"><?= (int) ($roleCounts[$rk] ?? 0) ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
                <input type="hidden" name="role" value="<?= $h($roleFilter) ?>" id="roleKeep">
                <div class="set-filters__right">
                    <label class="set-search">
                        <input type="search" name="q" value="<?= $h($search) ?>" placeholder="Search name or email" aria-label="Search users">
                    </label>
                    <?php if ($hasDept): ?>
                    <select name="dept" class="set-select" aria-label="Filter by department" onchange="this.form.submit()">
                        <option value="all">All departments</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $h($d) ?>" <?= $deptFilter === $d ? 'selected' : '' ?>><?= $h($d) ?></option>
                        <?php endforeach; ?>
                        <option value="none" <?= $deptFilter === 'none' ? 'selected' : '' ?>>No department</option>
                    </select>
                    <?php endif; ?>
                    <select name="status" class="set-select" aria-label="Filter by status" onchange="this.form.submit()">
                        <option value="all">Any status</option>
                        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>
            </form>

            <div class="set-table-wrap">
                <table class="set-table">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Role</th>
                            <?php if ($hasDept): ?><th>Department</th><?php endif; ?>
                            <th>Status</th>
                            <th>Last active</th>
                            <th class="set-col-added">Added</th>
                            <th class="set-table__actions"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$users): ?>
                        <tr><td colspan="<?= $hasDept ? 7 : 6 ?>" class="set-empty">No users match these filters.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($users as $u):
                        $uid      = (int) $u['id'];
                        $isSelf   = $uid === $user_id;
                        $isActive = !empty($u['active']);
                        $role     = strtolower((string) ($u['role'] ?? 'staff'));
                        $dept     = $hasDept ? crm_department_or_null($u['department'] ?? null) : null;
                        $initial  = mb_strtoupper(mb_substr((string) $u['username'], 0, 1)) ?: '?';
                        $payload  = json_encode([
                            'id' => $uid, 'username' => (string) $u['username'], 'email' => (string) ($u['email'] ?? ''),
                            'role' => $role, 'department' => $dept ?? '', 'self' => $isSelf,
                        ], $jsonFlags);
                    ?>
                        <tr class="<?= $isActive ? '' : 'is-inactive' ?>">
                            <td>
                                <div class="set-user">
                                    <span class="set-avatar <?= $h($deptClass($dept)) ?>" aria-hidden="true"><?= $h($initial) ?></span>
                                    <div class="set-user__meta">
                                        <strong><?= $h($u['username']) ?><?php if ($isSelf): ?> <span class="set-you">You</span><?php endif; ?></strong>
                                        <span><?= $h(($u['email'] ?? '') ?: 'No email') ?></span>
                                    </div>
                                </div>
                            </td>
                            <td><span class="role-pill role-<?= $h($role) ?>"><?= $h($roles[$role] ?? ucfirst($role)) ?></span></td>
                            <?php if ($hasDept): ?>
                            <td>
                                <?php if ($dept): ?>
                                    <span class="dept-pill <?= $h($deptClass($dept)) ?>"><?= $h($dept) ?></span>
                                <?php else: ?>
                                    <span class="set-muted">Not set</span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                            <td>
                                <form method="POST">
                                    <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="user_id" value="<?= $uid ?>">
                                    <button type="submit" class="status-pill <?= $isActive ? 'is-on' : 'is-off' ?>"
                                        <?= $isSelf ? "disabled title=\"You can't deactivate yourself\"" : 'title="' . ($isActive ? 'Click to deactivate' : 'Click to activate') . '"' ?>>
                                        <span class="status-dot"></span><?= $isActive ? 'Active' : 'Inactive' ?>
                                    </button>
                                </form>
                            </td>
                            <td class="set-nowrap" title="<?= $h($u['last_login_time'] ?? '') ?>"><?= $h(settings_when($u['last_login_time'] ?? null)) ?></td>
                            <td class="set-nowrap set-col-added"><?= !empty($u['created_at']) ? $h(date('j M Y', strtotime((string) $u['created_at']))) : '—' ?></td>
                            <td class="set-table__actions">
                                <button type="button" class="icon-btn" data-edit-user="<?= $h($payload) ?>" title="Edit <?= $h($u['username']) ?>" aria-label="Edit <?= $h($u['username']) ?>">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <?php if (!$isSelf): ?>
                                <form method="POST" class="inline-form" data-confirm="<?= $h('Delete ' . $u['username'] . ' permanently? Their contacts stay assigned to them until you reassign them.') ?>">
                                    <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete_user">
                                    <input type="hidden" name="user_id" value="<?= $uid ?>">
                                    <button type="submit" class="icon-btn icon-btn--danger" title="Delete <?= $h($u['username']) ?>" aria-label="Delete <?= $h($u['username']) ?>">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <aside class="set-side">
            <section class="set-card">
                <h3>Overview</h3>
                <div class="set-stats">
                    <div><strong><?= $roleCounts['all'] ?></strong><span>Total</span></div>
                    <div class="ok"><strong><?= $activeUsers ?></strong><span>Active</span></div>
                    <div class="warn"><strong><?= $inactiveUsers ?></strong><span>Inactive</span></div>
                    <?php if ($settings['show_online_status']): ?>
                    <div class="teal"><strong><?= count($onlineUsers) ?></strong><span>Online</span></div>
                    <?php else: ?>
                    <div><strong><?= $roleCounts['boss'] ?></strong><span>Bosses</span></div>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($hasDept): ?>
            <section class="set-card">
                <h3>Departments</h3>
                <ul class="set-dept-list">
                    <?php $maxDept = max(1, ...array_values($deptCounts)); ?>
                    <?php foreach ($deptCounts as $d => $n): if ($d === 'Not set' && $n === 0) continue; ?>
                        <li>
                            <a href="<?= $h('settings.php?' . http_build_query(['tab' => 'users', 'dept' => $d === 'Not set' ? 'none' : $d])) ?>">
                                <span class="dept-dot <?= $h($deptClass($d === 'Not set' ? null : $d)) ?>"></span>
                                <span class="set-dept-list__name"><?= $h($d) ?></span>
                                <span class="set-dept-list__bar"><span class="<?= $h($deptClass($d === 'Not set' ? null : $d)) ?>" style="width:<?= round($n / $maxDept * 100) ?>%"></span></span>
                                <strong><?= $n ?></strong>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
            <?php endif; ?>

            <?php if ($settings['show_online_status']): ?>
            <section class="set-card">
                <h3><span class="online-dot-lg"></span> Online now</h3>
                <?php if ($onlineUsers): ?>
                    <ul class="set-list">
                        <?php foreach ($onlineUsers as $ou): ?>
                        <li><strong><?= $h($ou['username']) ?></strong><span><?= $h(basename((string) ($ou['last_page_visited'] ?? ''))) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="set-muted">Nobody active in the last 15 minutes.</p>
                <?php endif; ?>
            </section>
            <?php endif; ?>

            <section class="set-card">
                <h3>Recently added</h3>
                <?php if ($recentUsers): ?>
                    <ul class="set-list">
                        <?php foreach ($recentUsers as $ru): ?>
                        <li><strong><?= $h($ru['username']) ?></strong><span><?= $h(ucfirst((string) $ru['role'])) ?><?= !empty($ru['created_at']) ? ' · ' . $h(date('j M Y', strtotime((string) $ru['created_at']))) : '' ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="set-muted">No users yet.</p>
                <?php endif; ?>
            </section>
        </aside>
    </div>

    <!-- Add user -->
    <div id="createUserModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="createUserTitle">
        <form class="crm-modal__dialog" method="POST" autocomplete="off">
            <div class="crm-modal__header">
                <div>
                    <h2 class="crm-modal__title" id="createUserTitle">Add a user</h2>
                    <p class="crm-modal__subtitle">They can sign in straight away with this username and password.</p>
                </div>
                <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="crm-modal__body">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" value="create_user">
                <p class="crm-modal__error" id="createUserError" role="alert" hidden></p>
                <section class="crm-modal__section">
                    <h3 class="crm-modal__section-title">Sign-in</h3>
                    <div class="crm-field">
                        <label for="cu_username">Username</label>
                        <input type="text" id="cu_username" name="username" required minlength="3" maxlength="50" autocomplete="off">
                    </div>
                    <div class="crm-field">
                        <label for="cu_email">Email</label>
                        <input type="email" id="cu_email" name="email" required maxlength="100" autocomplete="off">
                    </div>
                    <div class="crm-field">
                        <label for="cu_password">Password</label>
                        <input type="password" id="cu_password" name="password" required minlength="8" autocomplete="new-password">
                        <p class="crm-field__hint">At least 8 characters. Share it with them privately.</p>
                    </div>
                </section>
                <section class="crm-modal__section">
                    <h3 class="crm-modal__section-title">Access</h3>
                    <div class="crm-field-row">
                        <div class="crm-field">
                            <label for="cu_role">Role</label>
                            <select id="cu_role" name="role" class="crm-select">
                                <?php foreach ($roles as $rk => $rl): ?><option value="<?= $h($rk) ?>"><?= $h($rl) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($hasDept): ?>
                        <div class="crm-field">
                            <label for="cu_department">Department</label>
                            <select id="cu_department" name="department" class="crm-select">
                                <option value="">Not set</option>
                                <?php foreach ($departments as $d): ?><option value="<?= $h($d) ?>"><?= $h($d) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                    </div>
                    <p class="crm-field__hint">Bosses see everything and can change settings. Staff see only the contacts assigned to them.</p>
                </section>
            </div>
            <div class="crm-modal__footer">
                <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="crm-btn crm-btn--primary">Add user</button>
            </div>
        </form>
    </div>

    <!-- Edit user -->
    <div id="editUserModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="editUserTitle">
        <form class="crm-modal__dialog" method="POST" autocomplete="off">
            <div class="crm-modal__header">
                <div>
                    <h2 class="crm-modal__title" id="editUserTitle">Edit user</h2>
                    <p class="crm-modal__subtitle" id="editUserSubtitle"></p>
                </div>
                <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="crm-modal__body">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" value="update_user">
                <input type="hidden" name="user_id" id="eu_id">
                <p class="crm-modal__error" id="editUserError" role="alert" hidden></p>
                <section class="crm-modal__section">
                    <h3 class="crm-modal__section-title">Details</h3>
                    <div class="crm-field">
                        <label for="eu_username">Username</label>
                        <input type="text" id="eu_username" readonly>
                        <p class="crm-field__hint">Usernames can't be changed, because contacts are assigned by username.</p>
                    </div>
                    <div class="crm-field">
                        <label for="eu_email">Email</label>
                        <input type="email" id="eu_email" name="email" required maxlength="100">
                    </div>
                    <div class="crm-field-row">
                        <div class="crm-field">
                            <label for="eu_role">Role</label>
                            <select id="eu_role" name="role" class="crm-select">
                                <?php foreach ($roles as $rk => $rl): ?><option value="<?= $h($rk) ?>"><?= $h($rl) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($hasDept): ?>
                        <div class="crm-field">
                            <label for="eu_department">Department</label>
                            <select id="eu_department" name="department" class="crm-select">
                                <option value="">Not set</option>
                                <?php foreach ($departments as $d): ?><option value="<?= $h($d) ?>"><?= $h($d) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                    </div>
                </section>
                <section class="crm-modal__section">
                    <h3 class="crm-modal__section-title">Reset password</h3>
                    <div class="crm-field">
                        <label for="eu_password">New password</label>
                        <input type="password" id="eu_password" name="new_password" minlength="8" autocomplete="new-password" placeholder="Leave blank to keep their current password">
                        <p class="crm-field__hint">At least 8 characters. They'll use it the next time they sign in.</p>
                    </div>
                </section>
            </div>
            <div class="crm-modal__footer">
                <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="crm-btn crm-btn--primary">Save changes</button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($activeTab === 'fields'): ?>
    <!-- ════════════ CUSTOM FIELDS ════════════ -->
    <div class="set-grid">
        <section class="set-card">
            <div class="set-toolbar">
                <div>
                    <h2>Custom fields</h2>
                    <p class="set-muted">Extra details on every student, such as visa status or a preferred location. <?= count($cfFields) ?> of <?= CF_MAX_FIELDS ?> used.</p>
                </div>
                <button type="button" class="set-btn set-btn--primary" id="cfAdd"<?= $cfError ? ' disabled' : '' ?>>Add field</button>
            </div>
            <?php if ($cfError): ?>
                <p class="set-muted"><?= $h($cfError) ?></p>
            <?php elseif (!$cfFields): ?>
                <div class="cf-empty">
                    <strong>No custom fields yet</strong>
                    <p class="set-muted">Add one and it appears in a "More details" card on every student's page, ready to fill in.</p>
                </div>
            <?php else: ?>
            <div class="set-table-wrap">
                <table class="set-table cf-table">
                    <thead><tr><th class="cf-col-order"><span class="sr-only">Order</span></th><th>Field</th><th>Type</th><th>Who can edit</th><th>Filled in</th><th class="set-table__actions"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php $cfIds = array_keys($cfFields); foreach ($cfFields as $f): $i = array_search($f['id'], $cfIds, true);
                        $payload = json_encode(['id' => $f['id'], 'label' => $f['label'], 'type' => $f['type'], 'options' => implode("\n", $f['options']), 'help' => $f['help'], 'staff_can_edit' => $f['staff_can_edit'],
                            'section' => $f['section'], 'courses' => $f['courses'], 'show_in_list' => $f['show_in_list'], 'on_create' => $f['on_create'], 'on_dashboard' => $f['on_dashboard'],
                            'remind_days' => $cfReminders[$f['id']]['days'] ?? 0, 'remind_boss' => $cfReminders[$f['id']]['boss'] ?? false], $jsonFlags);
                        $where = array_filter([$f['show_in_list'] ? 'Contacts column' : '', $f['on_create'] ? 'New contact' : '', $f['on_dashboard'] ? 'Dashboard' : '']); ?>
                        <tr class="<?= $f['active'] ? '' : 'is-inactive' ?>">
                            <td class="cf-col-order">
                                <form method="POST" class="cf-move">
                                    <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="cf_move">
                                    <input type="hidden" name="field_id" value="<?= (int) $f['id'] ?>">
                                    <button type="submit" name="direction" value="up" class="cf-move__btn" aria-label="Move <?= $h($f['label']) ?> up"<?= $i === 0 ? ' disabled' : '' ?>>&#9650;</button>
                                    <button type="submit" name="direction" value="down" class="cf-move__btn" aria-label="Move <?= $h($f['label']) ?> down"<?= $i === count($cfIds) - 1 ? ' disabled' : '' ?>>&#9660;</button>
                                </form>
                            </td>
                            <td>
                                <strong class="cf-name"><?= $h($f['label']) ?><?php if (!$f['active']): ?> <span class="cf-hidden-tag">Hidden</span><?php endif; ?></strong>
                                <?php if ($f['section'] !== ''): ?><span class="cf-sub">Section: <?= $h($f['section']) ?></span><?php endif; ?>
                                <?php if ($f['type'] === 'select' || $f['type'] === 'multi'): ?><span class="cf-sub"><?= $h(implode(' · ', $f['options'])) ?></span><?php endif; ?>
                                <?php if ($f['courses']): ?><span class="cf-sub">Only for: <?= $h(implode(', ', $f['courses'])) ?></span><?php endif; ?>
                                <?php if ($where): ?><span class="cf-sub">Also on: <?= $h(implode(' · ', $where)) ?></span><?php endif; ?>
                                <?php if ($f['type'] === 'date' && isset($cfReminders[$f['id']])): $rm = $cfReminders[$f['id']]; ?><span class="cf-sub cf-sub--remind">Reminder <?= (int) $rm['days'] ?> day<?= $rm['days'] === 1 ? '' : 's' ?> before<?= $rm['boss'] ? ', to the advisor and bosses' : ', to the advisor' ?></span><?php endif; ?>
                                <?php if ($f['help'] !== ''): ?><span class="cf-sub"><?= $h($f['help']) ?></span><?php endif; ?>
                            </td>
                            <td class="set-nowrap"><?= $h(CF_TYPES[$f['type']] ?? $f['type']) ?></td>
                            <td class="set-nowrap"><?= $f['staff_can_edit'] ? 'Staff and boss' : 'Boss only' ?></td>
                            <td class="set-nowrap"><?php $n = (int) ($cfCounts[$f['id']] ?? 0); ?><?= $n ?> student<?= $n === 1 ? '' : 's' ?></td>
                            <td class="set-table__actions">
                                <div class="cf-actions">
                                    <button type="button" class="set-btn" data-cf-edit="<?= $h($payload) ?>">Edit</button>
                                    <form method="POST">
                                        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="cf_toggle">
                                        <input type="hidden" name="field_id" value="<?= (int) $f['id'] ?>">
                                        <button type="submit" class="set-btn"><?= $f['active'] ? 'Hide' : 'Show' ?></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>

        <aside class="set-side">
            <section class="set-card">
                <h3>How custom fields work</h3>
                <ul class="set-tips">
                    <li>Fields show in a <strong>More details</strong> card on the student page and on Edit contact, in the order set here.</li>
                    <li><strong>Staff and boss:</strong> staff can fill it in on their own students. <strong>Boss only:</strong> staff can see it but not change it.</li>
                    <li>Every value shows when it was last changed and by whom.</li>
                    <li>Hiding a field keeps what was filled in; show it again to bring it back.</li>
                    <li>Custom fields can be used in the Contacts filters and are included in exports.</li>
                    <li><strong>Section</strong> groups fields under a heading. <strong>Courses</strong> shows a field only for students on those courses (a field already filled in always shows).</li>
                    <li>Each field can also be a <strong>column in Contacts</strong> (up to <?= CF_MAX_LIST_COLUMNS ?>), a box in the <strong>New contact</strong> popup, and, for choices, <strong>counts on the dashboard</strong>.</li>
                    <li><strong>History</strong> on the student page lists every change. To set a field on many students at once, select them in Contacts and choose <strong>Set field</strong>.</li>
                </ul>
            </section>
            <section class="set-card">
                <h3>Field types</h3>
                <ul class="set-env">
                    <li><span>Text box</span><strong>Any text, up to <?= CF_MAX_TEXT ?> characters</strong></li>
                    <li><span>Date</span><strong>A date picker</strong></li>
                    <li><span>Dropdown</span><strong>One of your choices</strong></li>
                    <li><span>Yes / No</span><strong>Yes or No</strong></li>
                    <li><span>Long text</span><strong>Several lines, up to <?= CF_MAX_LONG ?> characters</strong></li>
                    <li><span>Number</span><strong>A whole or decimal number</strong></li>
                    <li><span>Email</span><strong>Checked and clickable</strong></li>
                    <li><span>Phone</span><strong>Clickable to call</strong></li>
                    <li><span>Web link</span><strong>Opens in a new tab</strong></li>
                    <li><span>Tick several</span><strong>Any number of your choices</strong></li>
                </ul>
            </section>
        </aside>
    </div>

    <div id="cfModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="cfTitle" style="--crm-modal-width:560px;">
        <form method="POST" class="crm-modal__dialog" id="cfForm">
            <div class="crm-modal__header">
                <div>
                    <h2 class="crm-modal__title" id="cfTitle">Add field</h2>
                    <p class="crm-modal__subtitle">It shows on every student's page.</p>
                </div>
                <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
            </div>
            <div class="crm-modal__body">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" value="cf_save">
                <input type="hidden" name="field_id" id="cf_id" value="0">
                <p class="crm-modal__error" id="cfError" role="alert" hidden></p>
                <div class="crm-field">
                    <label for="cf_label">Name</label>
                    <input type="text" id="cf_label" name="label" required maxlength="<?= CF_MAX_LABEL ?>" placeholder="For example: Visa status">
                </div>
                <div class="crm-field">
                    <label for="cf_type">Type</label>
                    <select id="cf_type" name="type" class="crm-select">
                        <?php foreach (CF_TYPES as $tk => $tl): ?><option value="<?= $h($tk) ?>"><?= $h($tl) ?></option><?php endforeach; ?>
                    </select>
                    <p class="crm-field__hint" id="cf_type_hint" hidden>The type can't be changed once the field exists.</p>
                </div>
                <div class="crm-field" id="cf_options_wrap" hidden>
                    <label for="cf_options">Choices</label>
                    <textarea id="cf_options" name="options" rows="5" placeholder="One per line, for example:&#10;Not needed&#10;Applied&#10;Granted"></textarea>
                    <p class="crm-field__hint">One choice per line, up to <?= CF_MAX_OPTIONS ?>.</p>
                </div>
                <div class="crm-field">
                    <label for="cf_section">Section <span class="cf-optional">(optional)</span></label>
                    <input type="text" id="cf_section" name="section" maxlength="<?= CF_MAX_SECTION ?>" list="cf_section_list" placeholder="For example: Visa" autocomplete="off">
                    <datalist id="cf_section_list"><?php foreach (cf_sections($cfFields) as $sec): ?><option value="<?= $h($sec) ?>"><?php endforeach; ?></datalist>
                    <p class="crm-field__hint">Fields with the same section are grouped under that heading on the student page.</p>
                </div>
                <div class="crm-field">
                    <label for="cf_help">Hint <span class="cf-optional">(optional)</span></label>
                    <input type="text" id="cf_help" name="help" maxlength="<?= CF_MAX_HELP ?>" placeholder="Shown under the field, for example: As on their visa letter">
                </div>
                <label class="cf-check">
                    <input type="checkbox" id="cf_staff" name="staff_can_edit" value="1" checked>
                    <span><strong>Staff can edit</strong><span>Staff can fill it in on their own students. Untick to make it boss only.</span></span>
                </label>
                <fieldset class="cf-remind" id="cf_remind_wrap" hidden>
                    <legend>Reminder</legend>
                    <div class="cf-remind__row">
                        <label for="cf_remind_days">Alert the advisor</label>
                        <input type="number" id="cf_remind_days" name="remind_days" min="1" max="<?= DR_MAX_DAYS ?>" inputmode="numeric" placeholder="—">
                        <span>days before the date</span>
                    </div>
                    <label class="cf-check">
                        <input type="checkbox" id="cf_remind_boss" name="remind_boss" value="1">
                        <span><strong>Tell bosses too</strong><span>Bosses get the alert for every student, not just their own.</span></span>
                    </label>
                    <p class="crm-field__hint">Leave the days empty for no reminder. Alerts arrive in the bell for active students, once per student and date.</p>
                </fieldset>
                <details class="cf-more" id="cf_more">
                    <summary>Where it shows</summary>
                    <fieldset class="cf-courses">
                        <legend>Courses</legend>
                        <p class="crm-field__hint">Leave all unticked to show it for every course.</p>
                        <div class="cf-courses__grid">
                            <?php foreach (crm_courses($conn) as $ci => $course): ?>
                            <label class="cf-course"><input type="checkbox" name="courses[]" value="<?= $h($course) ?>" data-cf-course><span><?= $h($course) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <label class="cf-check">
                        <input type="checkbox" id="cf_list" name="show_in_list" value="1">
                        <span><strong>Column in Contacts</strong><span>Shows as a column in the All contacts table (up to <?= CF_MAX_LIST_COLUMNS ?> fields).</span></span>
                    </label>
                    <label class="cf-check">
                        <input type="checkbox" id="cf_create" name="on_create" value="1">
                        <span><strong>Ask in New contact</strong><span>A box for it in the New contact popup.</span></span>
                    </label>
                    <label class="cf-check" id="cf_dash_wrap">
                        <input type="checkbox" id="cf_dash" name="on_dashboard" value="1">
                        <span><strong>Counts on the dashboard</strong><span>How many students have each choice, each a link to that list. For dropdown, tick several and yes/no fields.</span></span>
                    </label>
                </details>
            </div>
            <div class="crm-modal__footer">
                <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="crm-btn crm-btn--primary" id="cfSubmit">Add field</button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($activeTab === 'dashboard'): ?>
    <!-- ════════════ DASHBOARD ════════════ -->
    <?php if ($dlError): ?>
        <section class="set-card"><p class="set-muted"><?= $h($dlError) ?></p></section>
    <?php else: ?>
    <div class="lt-grid dl-grid">
        <section class="set-card lt-card" id="dash-layout">
            <div class="set-toolbar">
                <div>
                    <h2>Dashboard layout</h2>
                    <p class="set-muted">Which blocks each role sees on the Dashboard tab, and in what order. Bosses see the whole team's numbers; everyone else sees their own students.</p>
                </div>
            </div>
            <nav class="dl-roles" aria-label="Role">
                <?php foreach (DASH_ROLES as $rk => $rl): ?>
                <a href="<?= $h(settings_url('dashboard', ['dash_role' => $rk])) ?>" class="dl-role<?= $rk === $dlRole ? ' is-active' : '' ?>"<?= $rk === $dlRole ? ' aria-current="true"' : '' ?>><?= $h($rl) ?></a>
                <?php endforeach; ?>
            </nav>
            <p class="lt-note"><?= $dlStored ? 'The ' . $h(DASH_ROLES[$dlRole]) . ' dashboard has its own layout.' : 'The ' . $h(DASH_ROLES[$dlRole]) . ' dashboard uses the standard layout.' ?> The Overview, Pipeline, Activity and Team tabs don't change.</p>
            <ul class="lt-list">
                <?php $n = count($dlLayout); foreach ($dlLayout as $i => $sec): $info = DASH_SECTIONS[$sec['key']]; ?>
                <li class="lt-item<?= $sec['show'] ? '' : ' is-inactive' ?>">
                    <form method="POST" class="cf-move">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                        <input type="hidden" name="action" value="dl_change">
                        <input type="hidden" name="dash_role" value="<?= $h($dlRole) ?>">
                        <input type="hidden" name="section" value="<?= $h($sec['key']) ?>">
                        <button type="submit" name="op" value="up" class="cf-move__btn" aria-label="Move <?= $h($info['label']) ?> up"<?= $i === 0 ? ' disabled' : '' ?>>&#9650;</button>
                        <button type="submit" name="op" value="down" class="cf-move__btn" aria-label="Move <?= $h($info['label']) ?> down"<?= $i === $n - 1 ? ' disabled' : '' ?>>&#9660;</button>
                    </form>
                    <span class="lt-item__name">
                        <span class="mt-summary">
                            <strong><?= $h($info['label']) ?></strong><?php if (!$sec['show']): ?> <span class="cf-hidden-tag">Hidden</span><?php endif; ?>
                            <span class="cf-sub"><?= $h($info['hint']) ?></span>
                        </span>
                    </span>
                    <span></span>
                    <span class="cf-actions">
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                            <input type="hidden" name="action" value="dl_change">
                            <input type="hidden" name="dash_role" value="<?= $h($dlRole) ?>">
                            <input type="hidden" name="section" value="<?= $h($sec['key']) ?>">
                            <button type="submit" name="op" value="toggle" class="set-btn"><?= $sec['show'] ? 'Hide' : 'Show' ?></button>
                        </form>
                    </span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($dlStored): ?>
            <form method="POST" class="dl-reset" data-confirm="Put the <?= $h(DASH_ROLES[$dlRole]) ?> dashboard back to the standard layout?">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" value="dl_reset">
                <input type="hidden" name="dash_role" value="<?= $h($dlRole) ?>">
                <button type="submit" class="set-btn">Back to the standard layout</button>
            </form>
            <?php endif; ?>
        </section>

        <section class="set-card lt-card" id="dash-cards">
            <div class="set-toolbar">
                <div>
                    <h2>Custom cards</h2>
                    <p class="set-muted">Count students by a custom field, such as "Visa expiring this month" or "Visa status is Pending", with the first few names. They show in the Custom cards block.</p>
                </div>
                <?php if ($dcFields): ?><button type="button" class="set-btn set-btn--primary" data-dc-add>Add card</button><?php endif; ?>
            </div>
            <?php if (!$dcFields): ?>
                <p class="set-muted lt-empty">Cards count students by a custom field. Add one first in <a href="settings.php?tab=fields">Custom fields</a>.</p>
            <?php elseif (!$dcList): ?>
                <p class="set-muted lt-empty">None yet. For example, a card for students whose visa expires this month.</p>
            <?php else: ?>
            <ul class="lt-list">
                <?php $n = count($dcList); foreach ($dcList as $i => $c): $cf = $dcFields[$c['field_id']] ?? null;
                    $payload = json_encode(['id' => $c['id'], 'title' => $c['title'], 'field_id' => $c['field_id'], 'rule' => $c['rule'], 'value' => $c['value'],
                        'colour' => $c['colour'], 'include_inactive' => $c['include_inactive'], 'roles' => $c['roles']], $jsonFlags); ?>
                <li class="lt-item<?= $c['active'] && $cf ? '' : ' is-inactive' ?>">
                    <form method="POST" class="cf-move">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                        <input type="hidden" name="action" value="dc_move">
                        <input type="hidden" name="dash_role" value="<?= $h($dlRole) ?>">
                        <input type="hidden" name="item_id" value="<?= (int) $c['id'] ?>">
                        <button type="submit" name="direction" value="up" class="cf-move__btn" aria-label="Move <?= $h($c['title']) ?> up"<?= $i === 0 ? ' disabled' : '' ?>>&#9650;</button>
                        <button type="submit" name="direction" value="down" class="cf-move__btn" aria-label="Move <?= $h($c['title']) ?> down"<?= $i === $n - 1 ? ' disabled' : '' ?>>&#9660;</button>
                    </form>
                    <span class="lt-item__name">
                        <span class="lt-colour__dot crm-swatch--<?= $h($c['colour']) ?>" aria-hidden="true"></span>
                        <span class="mt-summary">
                            <strong><?= $h($c['title']) ?></strong><?php if (!$c['active']): ?> <span class="cf-hidden-tag">Hidden</span><?php endif; ?>
                            <span class="cf-sub"><?= $cf ? $h(dash_card_summary($c, $cf)) : 'Its custom field is hidden or deleted, so it doesn\'t show.' ?></span>
                            <span class="cf-sub"><?= $c['roles'] ? 'For: ' . $h(implode(', ', array_map(static fn($r) => DASH_ROLES[$r], $c['roles']))) : 'For every role' ?><?= $c['include_inactive'] ? ' · all students' : ' · active students' ?></span>
                        </span>
                    </span>
                    <span></span>
                    <span class="cf-actions">
                        <?php if ($cf): ?><button type="button" class="set-btn" data-dc-edit="<?= $h($payload) ?>">Edit</button><?php endif; ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                            <input type="hidden" name="action" value="dc_toggle">
                            <input type="hidden" name="dash_role" value="<?= $h($dlRole) ?>">
                            <input type="hidden" name="item_id" value="<?= (int) $c['id'] ?>">
                            <button type="submit" class="set-btn"><?= $c['active'] ? 'Hide' : 'Show' ?></button>
                        </form>
                    </span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>
    </div>

    <?php if ($dcFields):
        $dcFieldData = [];
        foreach ($dcFields as $f) {
            $choices = [];
            if ($f['type'] === 'yesno') {
                $choices = [['1', 'Yes'], ['0', 'No']];
            } elseif (in_array($f['type'], CF_CHOICE_TYPES, true)) {
                foreach ($f['options'] as $o) { $choices[] = [$o, $o]; }
            }
            $rules = [];
            foreach (dash_rules_for($f['type']) as $rk => $rl) { $rules[] = [$rk, $rl]; }
            $dcFieldData[(string) $f['id']] = ['rules' => $rules, 'choices' => $choices];
        } ?>
    <script type="application/json" id="dcFieldData"><?= json_encode($dcFieldData, $jsonFlags) ?></script>
    <div id="dcModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="dcTitle" style="--crm-modal-width:560px;">
        <form method="POST" class="crm-modal__dialog">
            <div class="crm-modal__header">
                <div>
                    <h2 class="crm-modal__title" id="dcTitle">Add card</h2>
                    <p class="crm-modal__subtitle">Counts students by a custom field.</p>
                </div>
                <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
            </div>
            <div class="crm-modal__body">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" value="dc_save">
                <input type="hidden" name="dash_role" value="<?= $h($dlRole) ?>">
                <input type="hidden" name="item_id" id="dc_id" value="0">
                <p class="crm-modal__error" id="dcError" role="alert" hidden></p>
                <div class="crm-field">
                    <label for="dc_title">Title</label>
                    <input type="text" id="dc_title" name="title" maxlength="60" required autocomplete="off" placeholder="e.g. Visa expiring this month">
                </div>
                <div class="dc-form-row">
                    <div class="crm-field">
                        <label for="dc_field">Custom field</label>
                        <select id="dc_field" name="field_id">
                            <?php foreach ($dcFields as $f): ?>
                            <option value="<?= (int) $f['id'] ?>"><?= $h($f['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="crm-field">
                        <label for="dc_rule">Count students whose value</label>
                        <select id="dc_rule" name="rule"></select>
                    </div>
                </div>
                <div class="crm-field" id="dc_value_wrap" style="display:none">
                    <label for="dc_value">Answer</label>
                    <select id="dc_value" name="value"></select>
                </div>
                <label class="cf-check">
                    <input type="checkbox" id="dc_inactive" name="include_inactive" value="1">
                    <span><strong>Include students who aren't active</strong><span>Such as placed students. Off: active students only.</span></span>
                </label>
                <fieldset class="lt-colours">
                    <legend>Colour</legend>
                    <?php foreach (CRM_LIST_COLOURS as $ck => $cl): ?>
                    <label class="lt-colour"><input type="radio" name="colour" value="<?= $h($ck) ?>" data-dc-colour><span class="lt-colour__dot crm-swatch--<?= $h($ck) ?>" aria-hidden="true"></span><span class="lt-colour__name"><?= $h($cl) ?></span></label>
                    <?php endforeach; ?>
                </fieldset>
                <fieldset class="cf-courses">
                    <legend>Show to</legend>
                    <p class="crm-field__hint">Leave all unticked for every role. Bosses count every student; everyone else counts their own.</p>
                    <div class="cf-courses__grid">
                        <?php foreach (DASH_ROLES as $rk => $rl): ?>
                        <label class="cf-course"><input type="checkbox" name="roles[]" value="<?= $h($rk) ?>" data-dc-role><span><?= $h($rl) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            </div>
            <div class="crm-modal__footer">
                <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="crm-btn crm-btn--primary" id="dcSubmit">Add card</button>
            </div>
        </form>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($activeTab === 'workflow'): ?>
    <!-- ════════════ WORKFLOW & MESSAGES ════════════ -->
    <?php if ($wfError): ?>
        <section class="set-card"><p class="set-muted"><?= $h($wfError) ?></p></section>
    <?php else: $wfCourses = crm_list_values($conn, 'course'); $wfIsDefault = $wfSteps && $wfSteps[0]['id'] === 0; ?>
    <div class="lt-grid wf-grid">
        <section class="set-card lt-card" id="workflow-steps">
            <div class="set-toolbar">
                <div>
                    <h2>Workflow steps</h2>
                    <p class="set-muted">The steps on each student's page, ticked off as they progress. A step can be for some courses only. Students keep their progress when steps are reordered or hidden.</p>
                </div>
                <button type="button" class="set-btn set-btn--primary" data-wf-add>Add step</button>
            </div>
            <?php if ($wfIsDefault): ?><p class="lt-note">These are the CRM's usual 10 steps. Your first change saves a copy you can then change.</p><?php endif; ?>
            <p class="lt-note">Progress is saved by step name, so names can't be changed. Hide a step and add the new name instead. Reports and the dashboard keep counting the usual 10 steps.</p>
            <ul class="lt-list">
                <?php $n = count($wfSteps); foreach ($wfSteps as $i => $st): $done = (int) ($wfDone[$st['name']] ?? 0);
                    $payload = json_encode(['id' => $st['id'], 'name' => $st['name'], 'courses' => $st['courses']], $jsonFlags); ?>
                <li class="lt-item<?= $st['active'] ? '' : ' is-inactive' ?>">
                    <form method="POST" class="cf-move">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                        <input type="hidden" name="action" value="wf_move">
                        <input type="hidden" name="item_id" value="<?= (int) $st['id'] ?>">
                        <input type="hidden" name="item_name" value="<?= $h($st['name']) ?>">
                        <button type="submit" name="direction" value="up" class="cf-move__btn" aria-label="Move <?= $h($st['name']) ?> up"<?= $i === 0 ? ' disabled' : '' ?>>&#9650;</button>
                        <button type="submit" name="direction" value="down" class="cf-move__btn" aria-label="Move <?= $h($st['name']) ?> down"<?= $i === $n - 1 ? ' disabled' : '' ?>>&#9660;</button>
                    </form>
                    <span class="lt-item__name wf-name">
                        <span class="wf-num" aria-hidden="true"><?= $i + 1 ?></span>
                        <span>
                            <strong><?= $h($st['name']) ?></strong><?php if (!$st['active']): ?> <span class="cf-hidden-tag">Hidden</span><?php endif; ?>
                            <span class="cf-sub"><?= $st['courses'] ? 'Only for: ' . $h(implode(', ', $st['courses'])) : 'Every course' ?></span>
                        </span>
                    </span>
                    <span class="lt-item__used"><?= $done ?> done</span>
                    <span class="cf-actions">
                        <button type="button" class="set-btn" data-wf-edit="<?= $h($payload) ?>">Courses</button>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                            <input type="hidden" name="action" value="wf_toggle">
                            <input type="hidden" name="item_id" value="<?= (int) $st['id'] ?>">
                            <input type="hidden" name="item_name" value="<?= $h($st['name']) ?>">
                            <button type="submit" class="set-btn"><?= $st['active'] ? 'Hide' : 'Show' ?></button>
                        </form>
                    </span>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>

        <section class="set-card lt-card" id="message-templates">
            <div class="set-toolbar">
                <div>
                    <h2>Message templates</h2>
                    <p class="set-muted">Ready-made messages with fill-ins such as {first name}. On a student's page, <strong>Message</strong> fills them in for that student to copy or open in email. The CRM sends nothing itself.</p>
                </div>
                <button type="button" class="set-btn set-btn--primary" data-mt-add>Add template</button>
            </div>
            <?php if (!$mtList): ?>
                <p class="set-muted lt-empty">None yet. For example: Welcome email, CV reminder, Interview tips.</p>
            <?php else: ?>
            <ul class="lt-list">
                <?php $n = count($mtList); foreach ($mtList as $i => $t):
                    $payload = json_encode(['id' => $t['id'], 'name' => $t['name'], 'subject' => $t['subject'], 'body' => $t['body'], 'courses' => $t['courses']], $jsonFlags); ?>
                <li class="lt-item<?= $t['active'] ? '' : ' is-inactive' ?>">
                    <form method="POST" class="cf-move">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                        <input type="hidden" name="action" value="mt_move">
                        <input type="hidden" name="item_id" value="<?= (int) $t['id'] ?>">
                        <button type="submit" name="direction" value="up" class="cf-move__btn" aria-label="Move <?= $h($t['name']) ?> up"<?= $i === 0 ? ' disabled' : '' ?>>&#9650;</button>
                        <button type="submit" name="direction" value="down" class="cf-move__btn" aria-label="Move <?= $h($t['name']) ?> down"<?= $i === $n - 1 ? ' disabled' : '' ?>>&#9660;</button>
                    </form>
                    <span class="lt-item__name">
                        <span class="mt-summary">
                            <strong><?= $h($t['name']) ?></strong><?php if (!$t['active']): ?> <span class="cf-hidden-tag">Hidden</span><?php endif; ?>
                            <span class="cf-sub"><?= $h($t['subject'] !== '' ? $t['subject'] : mb_strimwidth(str_replace("\n", ' ', $t['body']), 0, 80, '…')) ?></span>
                            <?php if ($t['courses']): ?><span class="cf-sub">Only for: <?= $h(implode(', ', $t['courses'])) ?></span><?php endif; ?>
                        </span>
                    </span>
                    <span></span>
                    <span class="cf-actions">
                        <button type="button" class="set-btn" data-mt-edit="<?= $h($payload) ?>">Edit</button>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                            <input type="hidden" name="action" value="mt_toggle">
                            <input type="hidden" name="item_id" value="<?= (int) $t['id'] ?>">
                            <button type="submit" class="set-btn"><?= $t['active'] ? 'Hide' : 'Show' ?></button>
                        </form>
                    </span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>
    </div>

    <div id="wfModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="wfTitle" style="--crm-modal-width:520px;">
        <form method="POST" class="crm-modal__dialog">
            <div class="crm-modal__header">
                <div>
                    <h2 class="crm-modal__title" id="wfTitle">Add step</h2>
                    <p class="crm-modal__subtitle" id="wfSubtitle">Added at the end. Move it up afterwards if needed.</p>
                </div>
                <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
            </div>
            <div class="crm-modal__body">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" id="wf_action" value="wf_add">
                <input type="hidden" name="item_id" id="wf_id" value="0">
                <input type="hidden" name="item_name" id="wf_item_name" value="">
                <p class="crm-modal__error" id="wfError" role="alert" hidden></p>
                <div class="crm-field">
                    <label for="wf_name">Step name</label>
                    <input type="text" id="wf_name" name="name" maxlength="<?= WF_MAX_NAME ?>" required autocomplete="off" placeholder="e.g. Portfolio review">
                    <p class="crm-field__hint" id="wf_name_hint" hidden>Progress is saved by name, so it can't be changed.</p>
                </div>
                <fieldset class="cf-courses">
                    <legend>Courses</legend>
                    <p class="crm-field__hint">Leave all unticked for every course.</p>
                    <div class="cf-courses__grid">
                        <?php foreach ($wfCourses as $course): ?>
                        <label class="cf-course"><input type="checkbox" name="courses[]" value="<?= $h($course) ?>" data-wf-course><span><?= $h($course) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            </div>
            <div class="crm-modal__footer">
                <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="crm-btn crm-btn--primary" id="wfSubmit">Add step</button>
            </div>
        </form>
    </div>

    <div id="mtModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="mtTitle" style="--crm-modal-width:680px;">
        <form method="POST" class="crm-modal__dialog">
            <div class="crm-modal__header">
                <div>
                    <h2 class="crm-modal__title" id="mtTitle">Add template</h2>
                    <p class="crm-modal__subtitle">Click a fill-in to add it where the cursor is.</p>
                </div>
                <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
            </div>
            <div class="crm-modal__body">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" value="mt_save">
                <input type="hidden" name="item_id" id="mt_id" value="0">
                <p class="crm-modal__error" id="mtError" role="alert" hidden></p>
                <div class="crm-field">
                    <label for="mt_name">Name</label>
                    <input type="text" id="mt_name" name="name" maxlength="<?= MT_MAX_NAME ?>" required autocomplete="off" placeholder="e.g. Welcome email">
                </div>
                <div class="crm-field">
                    <label for="mt_subject">Subject <span class="cf-optional">(optional, for emails)</span></label>
                    <input type="text" id="mt_subject" name="subject" maxlength="<?= MT_MAX_SUBJECT ?>" autocomplete="off" placeholder="e.g. Welcome to your {course} course, {first name}">
                </div>
                <div class="crm-field">
                    <label for="mt_body">Message</label>
                    <textarea id="mt_body" name="body" rows="9" maxlength="<?= MT_MAX_BODY ?>" required placeholder="Hi {first name},&#10;&#10;I'm {advisor}, your advisor for {course}…"></textarea>
                </div>
                <div class="mt-fillins" role="group" aria-label="Fill-ins">
                    <?php foreach (MT_FILLINS as $key => $what): ?>
                    <button type="button" class="mt-fillin" data-fillin="{<?= $h($key) ?>}" title="<?= $h($what) ?>">{<?= $h($key) ?>}</button>
                    <?php endforeach; ?>
                    <?php foreach (cf_fields($conn) as $f): if (array_key_exists(mt_key($f['label']), MT_FILLINS)) continue; ?>
                    <button type="button" class="mt-fillin mt-fillin--cf" data-fillin="{<?= $h($f['label']) ?>}" title="Custom field">{<?= $h($f['label']) ?>}</button>
                    <?php endforeach; ?>
                </div>
                <details class="cf-more" id="mt_more">
                    <summary>Courses</summary>
                    <fieldset class="cf-courses">
                        <legend class="sr-only">Courses</legend>
                        <p class="crm-field__hint">Leave all unticked to offer it for every course.</p>
                        <div class="cf-courses__grid">
                            <?php foreach ($wfCourses as $course): ?>
                            <label class="cf-course"><input type="checkbox" name="courses[]" value="<?= $h($course) ?>" data-mt-course><span><?= $h($course) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                </details>
            </div>
            <div class="crm-modal__footer">
                <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="crm-btn crm-btn--primary" id="mtSubmit">Add template</button>
            </div>
        </form>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($activeTab === 'lists'): ?>
    <!-- ════════════ LISTS & TAGS ════════════ -->
    <?php if ($listError): ?>
        <section class="set-card"><p class="set-muted"><?= $h($listError) ?></p></section>
    <?php else:
        $listIntro = [
            'tag'       => 'Coloured labels on students, such as VIP or Needs CV help. Staff tick them on their students; they show on the student page and in Contacts, where you can filter by them.',
            'note_type' => 'Staff choose one when adding a note, such as Call or Interview feedback. Reports count notes by type.',
            'course'    => 'The courses offered on New contact, Edit contact and the Contacts filters. Give a course a colour to colour its rows in Contacts.',
            'package'   => 'The packages offered on New contact, Edit contact and the Contacts filters.',
            'company'   => 'The companies offered on New contact and Edit contact.',
        ];
        $usageWord = ['tag' => 'student', 'note_type' => 'note', 'course' => 'student', 'package' => 'student', 'company' => 'student'];
    ?>
    <div class="lt-grid">
        <?php foreach (CRM_LISTS as $lk => $meta): $items = $listData[$lk] ?? []; $isDefault = isset(CRM_DEFAULT_LISTS[$lk]) && $items && $items[0]['id'] === 0; ?>
        <section class="set-card lt-card" id="list-<?= $h($lk) ?>">
            <div class="set-toolbar">
                <div>
                    <h2><?= $h($meta['label']) ?></h2>
                    <p class="set-muted"><?= $h($listIntro[$lk]) ?></p>
                </div>
                <button type="button" class="set-btn set-btn--primary" data-list-add="<?= $h(json_encode(['list_key' => $lk, 'one' => $meta['one'], 'rename' => true], $jsonFlags)) ?>">Add <?= $h($meta['one']) ?></button>
            </div>
            <?php if ($isDefault): ?><p class="lt-note">This is the CRM's usual list. Your first change saves a copy you can then change.</p><?php endif; ?>
            <?php if (!$meta['rename']): ?><p class="lt-note">Students keep the name they have, so names can't be changed. Hide one instead and add the new name.</p><?php endif; ?>
            <?php if (!$items): ?>
                <p class="set-muted lt-empty">None yet.<?= $lk === 'note_type' ? ' For example: Call, Email sent, Interview feedback, Complaint.' : ($lk === 'tag' ? ' For example: VIP, Needs CV help, Referral.' : '') ?></p>
            <?php else: ?>
            <ul class="lt-list">
                <?php $n = count($items); foreach ($items as $i => $it):
                    $used = $lk === 'tag' || $lk === 'note_type' ? (int) ($listUsage[$lk][$it['id']] ?? 0) : (int) ($listUsage[$lk][$it['value']] ?? 0);
                    $payload = json_encode(['list_key' => $lk, 'one' => $meta['one'], 'rename' => $meta['rename'], 'id' => $it['id'], 'value' => $it['value'], 'colour' => $it['colour']], $jsonFlags); ?>
                <li class="lt-item<?= $it['active'] ? '' : ' is-inactive' ?>">
                    <form method="POST" class="cf-move">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                        <input type="hidden" name="action" value="list_move">
                        <input type="hidden" name="list_key" value="<?= $h($lk) ?>">
                        <input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>">
                        <input type="hidden" name="item_value" value="<?= $h($it['value']) ?>">
                        <button type="submit" name="direction" value="up" class="cf-move__btn" aria-label="Move <?= $h($it['value']) ?> up"<?= $i === 0 ? ' disabled' : '' ?>>&#9650;</button>
                        <button type="submit" name="direction" value="down" class="cf-move__btn" aria-label="Move <?= $h($it['value']) ?> down"<?= $i === $n - 1 ? ' disabled' : '' ?>>&#9660;</button>
                    </form>
                    <span class="lt-item__name">
                        <?php if ($lk === 'tag' || $lk === 'note_type'): ?>
                            <?= crm_chip($it['value'], $it['colour']) ?>
                        <?php else: ?>
                            <?php if ($it['colour'] !== ''): ?><span class="crm-swatch crm-swatch--<?= $h($it['colour']) ?>" title="<?= $h(CRM_LIST_COLOURS[$it['colour']]) ?>"></span><?php endif; ?>
                            <strong><?= $h($it['value']) ?></strong>
                        <?php endif; ?>
                        <?php if (!$it['active']): ?><span class="cf-hidden-tag">Hidden</span><?php endif; ?>
                    </span>
                    <span class="lt-item__used"><?= $used ?> <?= $usageWord[$lk] ?><?= $used === 1 ? '' : 's' ?></span>
                    <span class="cf-actions">
                        <button type="button" class="set-btn" data-list-edit="<?= $h($payload) ?>"><?= $meta['rename'] ? 'Edit' : 'Colour' ?></button>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                            <input type="hidden" name="action" value="list_toggle">
                            <input type="hidden" name="list_key" value="<?= $h($lk) ?>">
                            <input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>">
                            <input type="hidden" name="item_value" value="<?= $h($it['value']) ?>">
                            <button type="submit" class="set-btn"><?= $it['active'] ? 'Hide' : 'Show' ?></button>
                        </form>
                    </span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>

        <section class="set-card lt-card lt-card--wide" id="required">
            <div class="set-toolbar">
                <div>
                    <h2>Required details</h2>
                    <p class="set-muted">Choose what must be filled in. <strong>To save</strong> applies when adding a student, saving Edit contact and changing a detail on the student page. <strong>Before Placed</strong> applies when marking a student as placed (along with everything required to save). Name, surname, profile ID, assigned user and the start and deadline dates are always needed to add a student.</p>
                </div>
            </div>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" value="req_save">
                <div class="set-table-wrap">
                    <table class="set-table req-table">
                        <thead><tr><th>Detail</th><th class="req-col">To save</th><th class="req-col">Before Placed</th></tr></thead>
                        <tbody>
                        <?php
                        $reqRows = [];
                        foreach (REQ_CONTACT_FIELDS as $col => $label) { $reqRows[] = ['contact:' . $col, $label, in_array($col, ['job_title', 'address'], true) ? 'Student detail · checked on Edit contact' : 'Student detail']; }
                        foreach ($reqFields ?? [] as $f) { $reqRows[] = ['cf:' . $f['id'], $f['label'], 'Custom field' . ($f['courses'] ? ' · ' . implode(', ', $f['courses']) . ' only' : '')]; }
                        foreach ($reqRows as [$key, $label, $kind]): ?>
                            <tr>
                                <td><strong><?= $h($label) ?></strong><span class="cf-sub"><?= $h($kind) ?></span></td>
                                <td class="req-col"><input type="checkbox" name="req_save[]" value="<?= $h($key) ?>" aria-label="<?= $h($label) ?> required to save"<?= in_array($key, $reqRules['save'], true) ? ' checked' : '' ?>></td>
                                <td class="req-col"><input type="checkbox" name="req_placed[]" value="<?= $h($key) ?>" aria-label="<?= $h($label) ?> required before Placed"<?= in_array($key, $reqRules['placed'], true) ? ' checked' : '' ?>></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="req-actions"><button type="submit" class="set-btn set-btn--primary">Save required details</button></div>
            </form>
        </section>
    </div>

    <div id="listModal" class="crm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="listTitle" style="--crm-modal-width:460px;">
        <form method="POST" class="crm-modal__dialog" id="listForm">
            <div class="crm-modal__header">
                <div>
                    <h2 class="crm-modal__title" id="listTitle">Add</h2>
                    <p class="crm-modal__subtitle" id="listSubtitle"></p>
                </div>
                <button type="button" class="crm-modal__close" data-modal-close aria-label="Close"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
            </div>
            <div class="crm-modal__body">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" id="list_action" value="list_add">
                <input type="hidden" name="list_key" id="list_key" value="">
                <input type="hidden" name="item_id" id="list_item_id" value="0">
                <input type="hidden" name="item_value" id="list_item_value" value="">
                <p class="crm-modal__error" id="listError" role="alert" hidden></p>
                <div class="crm-field">
                    <label for="list_value">Name</label>
                    <input type="text" id="list_value" name="value" maxlength="60" required autocomplete="off">
                    <p class="crm-field__hint" id="list_value_hint" hidden>Students keep the name they have, so it can't be changed.</p>
                </div>
                <fieldset class="lt-colours">
                    <legend>Colour</legend>
                    <label class="lt-colour"><input type="radio" name="colour" value="" checked><span class="lt-colour__dot lt-colour__dot--none" aria-hidden="true"></span><span class="sr-only">None</span><span class="lt-colour__name">None</span></label>
                    <?php foreach (CRM_LIST_COLOURS as $ck => $cl): ?>
                    <label class="lt-colour"><input type="radio" name="colour" value="<?= $h($ck) ?>"><span class="lt-colour__dot crm-swatch--<?= $h($ck) ?>" aria-hidden="true"></span><span class="lt-colour__name"><?= $h($cl) ?></span></label>
                    <?php endforeach; ?>
                </fieldset>
            </div>
            <div class="crm-modal__footer">
                <button type="button" class="crm-btn crm-btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="crm-btn crm-btn--primary" id="listSubmit">Add</button>
            </div>
        </form>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($activeTab === 'badges'): ?>
    <!-- ════════════ TARGETS & BADGES ════════════ -->
    <?php if ($bdError): ?>
        <section class="set-card"><p class="set-muted"><?= $h($bdError) ?></p></section>
    <?php else: ?>
    <section class="set-card" id="badge-settings">
        <div class="set-toolbar">
            <div>
                <h2>Streaks and badges</h2>
                <p class="set-muted">A "My progress" card on each advisor's dashboard with their notes and follow-up streaks, badges and this month's target. Everything is worked out from notes, tasks and placements already in the CRM. Streaks count working days only: weekends and bank holidays don't break them.</p>
            </div>
        </div>
        <form method="POST" class="set-switches">
            <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
            <input type="hidden" name="action" value="bd_save">
            <?php settings_switch('enabled', 'Turn on streaks and badges',
                'Shows the My progress card on the dashboard, a pop-up and an alert when someone earns a badge, and a team table in Reports. Off: the dashboard and Reports stay as they are.',
                $bdSet['enabled'], 'bi-award'); ?>
            <?php settings_switch('team_visible', 'Staff can see each other\'s badges',
                'Off: staff see only their own progress. Bosses and managers always see the whole team in Reports.',
                $bdSet['team_visible'], 'bi-people'); ?>
            <label class="set-switch" for="bd_min_words">
                <span class="set-switch__text"><strong>Short notes</strong><span>Blank or one-word notes can be set not to count towards the notes streak.</span></span>
                <select id="bd_min_words" name="min_note_words" class="bd-words">
                    <?php foreach (BADGE_NOTE_WORDS as $n): ?>
                    <option value="<?= $n ?>"<?= $bdSet['min_note_words'] === $n ? ' selected' : '' ?>><?= $n === 0 ? 'Every note counts' : 'Ignore notes under ' . $n . ' words' ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <h3 class="bd-subhead">Badges</h3>
            <p class="set-muted">Untick a badge to stop awarding it and hide it everywhere. Badges already earned are kept.</p>
            <div class="bd-set-badges">
                <?php foreach (BADGE_DEFS as $bk => $bdef): ?>
                <label class="bd-set-badge">
                    <input type="checkbox" name="badges[]" value="<?= $h($bk) ?>"<?= in_array($bk, $bdSet['off'], true) ? '' : ' checked' ?>>
                    <img src="../assets/img/badges/<?= $h($bdef['img']) ?>" alt="">
                    <span><strong><?= $h($bdef['label']) ?></strong><small><?= $h($bdef['desc']) ?><?= $bdef['monthly'] ? ' Can be earned every month.' : '' ?></small></span>
                </label>
                <?php endforeach; ?>
            </div>
            <div class="set-actions">
                <button type="submit" class="set-btn set-btn--primary">Save</button>
            </div>
        </form>
    </section>

    <section class="set-card" id="badge-targets">
        <div class="set-toolbar">
            <div>
                <h2>Monthly placement targets</h2>
                <p class="set-muted">How many students each advisor aims to place each month (by placement date). Leave blank or 0 for no target. Reaching it earns the Target met badge for that month.</p>
            </div>
        </div>
        <?php if (!$bdAdvisors): ?>
            <p class="set-muted">No advisors yet: targets can be set for users with students assigned to them.</p>
        <?php else: ?>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
            <input type="hidden" name="action" value="bd_targets">
            <div class="set-table-wrap">
            <table class="set-table">
                <thead><tr><th>Advisor</th><th>Role</th><th>Placements a month</th></tr></thead>
                <tbody>
                <?php foreach ($bdAdvisors as $adv): $tv = $bdTargets[$adv['username']] ?? 0; ?>
                <tr>
                    <td><strong><?= $h($adv['username']) ?></strong></td>
                    <td><?= $h(ucfirst($adv['role'])) ?></td>
                    <td><input type="number" class="bd-target-input" min="0" max="999" name="target[<?= $h($adv['username']) ?>]" value="<?= $tv > 0 ? (int) $tv : '' ?>" aria-label="Monthly target for <?= $h($adv['username']) ?>" placeholder="0"></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <div class="set-actions">
                <button type="submit" class="set-btn set-btn--primary">Save targets</button>
            </div>
        </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($activeTab === 'system'): ?>
    <!-- ════════════ SYSTEM ════════════ -->
    <div class="set-grid">
        <div class="set-stack">
        <section class="set-card">
            <div class="set-toolbar">
                <div>
                    <h2>How the CRM behaves</h2>
                    <p class="set-muted">These apply to everyone.</p>
                </div>
            </div>
            <form method="POST" class="set-switches">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" value="save_settings">
                <input type="hidden" name="scope" value="system">
                <?php settings_switch('maintenance_mode', 'Maintenance mode',
                    "Only bosses can use the CRM. Everyone else sees a 'closed for maintenance' page until you turn this off.",
                    $settings['maintenance_mode'], 'bi-tools'); ?>
                <?php settings_switch('allow_staff_exports', 'Allow staff exports',
                    'Staff can download their own contacts to Excel. Bosses can always export everything.',
                    $settings['allow_staff_exports'], 'bi-file-earmark-excel'); ?>
                <?php settings_switch('show_online_status', 'Show who is online',
                    'Shows staff who were active in the last 15 minutes on the dashboard and in Settings.',
                    $settings['show_online_status'], 'bi-activity'); ?>
                <?php settings_switch('festive_theme', 'Festive themes',
                    'Christmas (1–27 Dec), New Year (28 Dec – 3 Jan) and Valentine\'s (7–14 Feb) looks: snow, lights, sparkles, hearts and festive greetings. Everyone can still turn it off for themselves in their account menu.',
                    $settings['festive_theme'], 'bi-snowflake'); ?>
                <div class="set-actions">
                    <button type="submit" class="set-btn set-btn--primary">Save settings</button>
                </div>
            </form>
        </section>

        <section class="set-card ivy-settings" id="ivy">
            <div class="set-toolbar">
                <div class="ivy-settings__title">
                    <img src="../assets/img/ivy/ivy-icon.svg" alt="" width="30" height="30">
                    <div>
                        <h2>Ivy</h2>
                        <p class="set-muted">The CRM's assistant. It learns only from this CRM's own database and never connects to the internet.</p>
                    </div>
                </div>
            </div>
            <form method="POST" class="set-switches">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="action" value="save_settings">
                <input type="hidden" name="scope" value="ivy">
                <?php settings_switch('ivy_enabled', 'Turn on Ivy',
                    'Adds "Ivy: needs attention" to the dashboard (students who need a look, why, and a next step) and an Ivy panel on each student page with a summary, roles past students on the same course were placed in, and a check-in message to adapt. Staff see only their own students.',
                    $settings['ivy_enabled'], 'bi-stars'); ?>
                <div class="set-actions">
                    <button type="submit" class="set-btn set-btn--primary">Save</button>
                </div>
            </form>
            <?php if ($settings['ivy_enabled']):
                require_once __DIR__ . '/../includes/ivy.php';
                try { $ivyModel = ivy_model($conn); } catch (Throwable $e) { $ivyModel = null; error_log('settings: ivy: ' . $e->getMessage()); }
                if ($ivyModel): ?>
            <div class="ivy-learned">
                <h3>What Ivy has learned</h3>
                <ul>
                    <li><span>Placed students learned from</span><strong><?= (int) $ivyModel['placed_used'] ?></strong></li>
                    <li><span>"Gone quiet" after</span><strong><?= (int) $ivyModel['quiet_days'] ?> days without a note
                        <?= $ivyModel['quiet_source'] === 'learned'
                            ? '(learned from ' . (int) $ivyModel['quiet_gaps'] . ' gaps between notes of ' . (int) $ivyModel['quiet_students'] . ' placed students)'
                            : '(standard: Ivy needs notes on at least ' . IVY_MIN_STUDENTS . ' placed students to learn this)' ?></strong></li>
                    <li><span>Usual time to placement</span><strong><?php
                        if ($ivyModel['pace']) {
                            echo $h(implode(', ', array_map(static fn($k, $p) => ucwords($k) . ': day ' . $p['median_days'], array_keys($ivyModel['pace']), $ivyModel['pace'])));
                        } else {
                            echo 'Not learned yet (needs ' . IVY_MIN_COURSE . ' placed students on a course)';
                        } ?></strong></li>
                    <li><span>Courses with placed roles</span><strong><?= count($ivyModel['jobs']) ?></strong></li>
                    <li><span>Last learned</span><strong><?= $h(date('j M Y, H:i', strtotime((string) $ivyModel['learned_at']) ?: time())) ?> (every 6 hours)</strong></li>
                </ul>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                    <input type="hidden" name="action" value="ivy_relearn">
                    <button type="submit" class="set-btn">Relearn now</button>
                </form>
            </div>
            <?php endif; endif; ?>
        </section>
        </div>

        <aside class="set-side">
            <section class="set-card">
                <h3>Light and dark mode</h3>
                <p class="set-muted">Each person picks their own with the light/dark button in the top bar. It's remembered on their computer and starts out matching their Windows setting.</p>
            </section>
            <section class="set-card">
                <h3>Environment</h3>
                <ul class="set-env">
                    <li><span>PHP</span><strong><?= $h($phpVersion) ?></strong></li>
                    <li><span>Database</span><strong class="<?= $dbOk ? 'ok' : 'bad' ?>"><?= $dbOk ? 'Connected' : 'Error' ?></strong></li>
                    <li><span>Settings file</span><strong class="<?= $settingsWritable ? 'ok' : 'bad' ?>"><?= $settingsWritable ? 'Writable' : 'Not writable' ?></strong></li>
                    <li><span>Database update</span><strong class="<?= $hasDept && $hasAudit ? 'ok' : 'bad' ?>"><?= $hasDept && $hasAudit ? 'Done' : 'Needed' ?></strong></li>
                    <li><span>Disk</span><strong><?= $h($diskFreeLabel) ?></strong></li>
                </ul>
            </section>
        </aside>
    </div>
    <?php endif; ?>

    <?php if ($activeTab === 'security'): ?>
    <!-- ════════════ SECURITY ════════════ -->
    <div class="set-grid">
        <div class="set-stack">
            <section class="set-card">
                <form method="POST" class="set-switches">
                    <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_settings">
                    <input type="hidden" name="scope" value="security">
                    <?php settings_switch('audit_log_enabled', 'Audit log',
                        'Records who added, changed, deactivated or deleted users, and who changed these settings.',
                        $settings['audit_log_enabled'], 'bi-journal-text'); ?>
                    <?php settings_switch('remember_me_enabled', 'Keep me signed in',
                        'Shows "Keep me signed in for 30 days" on the sign-in page. Ticking it keeps that browser or app signed in, even past the 2-hour idle limit, until the person signs out there or ends it in Sign-in & security. Two-step codes are not asked again on that device. Turning this off stops every remembered sign-in.',
                        $settings['remember_me_enabled'], 'bi-clock-history'); ?>
                    <div class="set-actions">
                        <button type="submit" class="set-btn set-btn--primary">Save</button>
                    </div>
                </form>
            </section>

            <section class="set-card" id="two-step">
                <div class="set-toolbar">
                    <div>
                        <h2>Two-step sign-in</h2>
                        <p class="set-muted">A code from an authenticator app after the password. Each person sets it up in their profile menu → Sign-in &amp; security.</p>
                    </div>
                </div>
                <form method="POST" class="set-tf-policy">
                    <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                    <input type="hidden" name="action" value="tf_policy">
                    <fieldset>
                        <legend class="set-muted">Who must use it</legend>
                        <?php foreach (TF_POLICIES as $k => $label): ?>
                            <label class="set-radio"><input type="radio" name="required_for" value="<?= $h($k) ?>"<?= $tfPolicy === $k ? ' checked' : '' ?>> <?= $h($label) ?><?= $k === 'bosses' ? ' <span class="set-muted">(and developers)</span>' : '' ?></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <p class="set-muted">People who must use it and haven't set it up are taken to set it up straight after their next sign-in. Nobody is signed out.</p>
                    <div class="set-actions"><button type="submit" class="set-btn set-btn--primary">Save</button></div>
                </form>
                <?php if ($tfUsers): ?>
                <div class="set-table-wrap">
                    <table class="set-table">
                        <thead><tr><th>User</th><th>Role</th><th>Two-step</th><th><span class="sr-only">Reset</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($tfUsers as $u):
                            $st = $tfTeam[$u['username']] ?? null;
                            $on = $st && $st['on'];
                            $needs = !$on && tf_required_for($tfPolicy, (string) $u['role']); ?>
                            <tr<?= (int) $u['active'] === 1 ? '' : ' class="is-muted"' ?>>
                                <td><?= $h($u['username']) ?><?= (int) $u['active'] === 1 ? '' : ' <span class="set-muted">(deactivated)</span>' ?></td>
                                <td><?= $h(ucfirst((string) $u['role'])) ?></td>
                                <td><span class="status-pill <?= $on ? 'is-on' : 'is-off' ?> is-static"><span class="status-dot"></span><?= $on ? 'On' : ($needs ? 'Not set up yet' : 'Off') ?></span></td>
                                <td class="set-nowrap">
                                    <?php if ($st): ?>
                                    <form method="POST" data-confirm="Reset two-step sign-in for <?= $h($u['username']) ?>? Use this when they've lost their phone and backup codes.">
                                        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="tf_reset">
                                        <input type="hidden" name="username" value="<?= $h($u['username']) ?>">
                                        <button type="submit" class="set-btn set-btn--small">Reset</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>

            <section class="set-card">
                <div class="set-toolbar">
                    <div>
                        <h2>Recent sign-ins</h2>
                        <p class="set-muted">The last 15 attempts<?= $hasLoginLogs ? ' · ' . $failed24h . ' failed in the last 24 hours' : '' ?></p>
                    </div>
                </div>
                <?php if (!$recentLogins): ?>
                    <p class="set-muted">No sign-in attempts recorded yet.</p>
                <?php else: ?>
                <div class="set-table-wrap">
                    <table class="set-table">
                        <thead><tr><th>When</th><th>Username</th><th>Result</th></tr></thead>
                        <tbody>
                        <?php foreach ($recentLogins as $l): $ok = $l['status'] === 'success'; ?>
                            <tr>
                                <td class="set-nowrap" title="<?= $h($l['created_at']) ?>"><?= $h(settings_when($l['created_at'])) ?></td>
                                <td><?= $h($l['username_attempted']) ?></td>
                                <td><span class="status-pill <?= $ok ? 'is-on' : 'is-off' ?> is-static"><span class="status-dot"></span><?= $h($loginLabels[$l['status']] ?? $l['status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>

            <section class="set-card">
                <div class="set-toolbar">
                    <div>
                        <h2>Audit log</h2>
                        <p class="set-muted">The last 20 changes made in Settings</p>
                    </div>
                </div>
                <?php if (!$hasAudit): ?>
                    <p class="set-muted">The audit log needs a one-off database update: run <code>database/migrations/2026_12_22_departments_support_audit.sql</code>.</p>
                <?php elseif (!$auditRows): ?>
                    <p class="set-muted">Nothing recorded yet.</p>
                <?php else: ?>
                <div class="set-table-wrap">
                    <table class="set-table">
                        <thead><tr><th>When</th><th>Who</th><th>What</th><th>Details</th></tr></thead>
                        <tbody>
                        <?php foreach ($auditRows as $a): ?>
                            <tr>
                                <td class="set-nowrap" title="<?= $h($a['created_at']) ?>"><?= $h(settings_when($a['created_at'])) ?></td>
                                <td><?= $h($a['username']) ?></td>
                                <td class="set-nowrap"><?= $h($actionLabels[$a['action']] ?? $a['action']) ?></td>
                                <td><?= $h($a['details']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>
        </div>

        <aside class="set-side">
            <section class="set-card">
                <h3>Sign-in protection</h3>
                <ul class="set-env">
                    <li><span>Session timeout</span><strong><?= $settings['remember_me_enabled'] ? '2 hours idle, or 30 days if kept signed in' : '2 hours idle' ?></strong></li>
                    <li><span>Wrong passwords</span><strong>Locked 15 min after 5</strong></li>
                    <li><span>Two-step sign-in</span><strong<?= $tfPolicy === 'none' ? '' : ' class="ok"' ?>><?= $h(TF_POLICIES[$tfPolicy]) ?></strong></li>
                    <li><span>Passwords</span><strong class="ok">Hashed</strong></li>
                    <li><span>Form protection</span><strong class="ok">CSRF tokens</strong></li>
                </ul>
            </section>
            <section class="set-card">
                <h3>Good practice</h3>
                <ul class="set-tips">
                    <li>Deactivate accounts as soon as someone leaves.</li>
                    <li>Use the edit button to reset a forgotten password.</li>
                    <li>Keep at least two active bosses so nobody gets locked out.</li>
                    <li>Check Recent sign-ins if someone reports a lockout.</li>
                </ul>
            </section>
        </aside>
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

  // Role chips submit the filter form with the clicked role only.
  var filters = document.getElementById('userFilters');
  if (filters) {
    filters.addEventListener('submit', function (e) {
      var keep = document.getElementById('roleKeep');
      if (keep) keep.disabled = !!(e.submitter && e.submitter.name === 'role');
    });
  }

  // Confirm before deleting
  document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (!confirm(f.getAttribute('data-confirm'))) e.preventDefault();
    });
  });

  function showError(id, msg) {
    var el = document.getElementById(id);
    if (!el) return;
    el.textContent = msg || '';
    el.hidden = !msg;
  }

  // Add user
  var openCreate = document.getElementById('openCreateUser');
  if (openCreate) {
    openCreate.addEventListener('click', function () {
      showError('createUserError', '');
      CrmModal.open('createUserModal');
    });
  }

  // Edit user
  function openEdit(u, error) {
    document.getElementById('eu_id').value = u.id;
    document.getElementById('eu_username').value = u.username;
    document.getElementById('eu_email').value = u.email || '';
    var role = document.getElementById('eu_role');
    role.value = u.role || 'staff';
    // Your own role is fixed (another boss must change it). The server checks too.
    role.disabled = !!u.self;
    var dept = document.getElementById('eu_department');
    if (dept) dept.value = u.department || '';
    document.getElementById('eu_password').value = '';
    document.getElementById('editUserTitle').textContent = 'Edit ' + u.username;
    document.getElementById('editUserSubtitle').textContent = u.self
      ? 'This is you. Another boss would need to change your role.'
      : 'Change their email, role, department or password.';
    showError('editUserError', error || '');
    CrmModal.open('editUserModal');
  }
  document.querySelectorAll('[data-edit-user]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      openEdit(JSON.parse(btn.getAttribute('data-edit-user')));
    });
  });
  // A disabled select isn't sent, so enable it just before sending.
  var editForm = document.querySelector('#editUserModal form');
  if (editForm) {
    editForm.addEventListener('submit', function () {
      document.getElementById('eu_role').disabled = false;
    });
  }

  // Dashboard: custom card popup
  var dcModal = document.getElementById('dcModal');
  var dcData = {};
  try { dcData = JSON.parse((document.getElementById('dcFieldData') || {}).textContent || '{}'); } catch (e) { dcData = {}; }
  function dcFill(select, pairs, current) {
    while (select.firstChild) select.removeChild(select.firstChild);
    pairs.forEach(function (p) {
      var o = document.createElement('option');
      o.value = p[0];
      o.textContent = p[1];
      if (p[0] === current) o.selected = true;
      select.appendChild(o);
    });
  }
  function dcSync(rule, value) {
    var info = dcData[document.getElementById('dc_field').value] || { rules: [], choices: [] };
    var ruleSel = document.getElementById('dc_rule');
    dcFill(ruleSel, info.rules, rule != null ? rule : ruleSel.value);
    dcFill(document.getElementById('dc_value'), info.choices, value);
    document.getElementById('dc_value_wrap').style.display = ruleSel.value === 'is' ? '' : 'none';
  }
  function dcOpen(f, error) {
    if (!dcModal) return;
    f = f || {};
    document.getElementById('dc_id').value = f.id || 0;
    document.getElementById('dc_title').value = f.title || '';
    var fieldSel = document.getElementById('dc_field');
    if (f.field_id) fieldSel.value = String(f.field_id);
    dcSync(f.rule || null, f.value || '');
    document.getElementById('dc_inactive').checked = !!f.include_inactive;
    var colour = f.colour || 'teal';
    dcModal.querySelectorAll('[data-dc-colour]').forEach(function (r) { r.checked = r.value === colour; });
    var roles = f.roles || [];
    dcModal.querySelectorAll('[data-dc-role]').forEach(function (b) { b.checked = roles.indexOf(b.value) !== -1; });
    document.getElementById('dcTitle').textContent = f.id ? 'Edit ' + (f.title || 'card') : 'Add card';
    document.getElementById('dcSubmit').textContent = f.id ? 'Save changes' : 'Add card';
    var err = document.getElementById('dcError');
    err.textContent = error || '';
    err.hidden = !error;
    CrmModal.open(dcModal);
  }
  if (dcModal) {
    document.getElementById('dc_field').addEventListener('change', function () { dcSync(null, ''); });
    document.getElementById('dc_rule').addEventListener('change', function () {
      document.getElementById('dc_value_wrap').style.display = this.value === 'is' ? '' : 'none';
    });
  }
  document.querySelectorAll('[data-dc-add]').forEach(function (b) { b.addEventListener('click', function () { dcOpen(null); }); });
  document.querySelectorAll('[data-dc-edit]').forEach(function (b) {
    b.addEventListener('click', function () { dcOpen(JSON.parse(b.getAttribute('data-dc-edit'))); });
  });
  // Workflow steps: add / courses popup
  var wfModal = document.getElementById('wfModal');
  function wfOpen(f, error) {
    if (!wfModal) return;
    f = f || {};
    var isNew = !f.name || f.isNew;
    document.getElementById('wf_action').value = isNew ? 'wf_add' : 'wf_courses';
    document.getElementById('wf_id').value = f.id || 0;
    document.getElementById('wf_item_name').value = isNew ? '' : (f.name || '');
    var name = document.getElementById('wf_name');
    name.value = f.name || '';
    name.readOnly = !isNew;
    document.getElementById('wf_name_hint').hidden = isNew;
    var courses = f.courses || [];
    wfModal.querySelectorAll('[data-wf-course]').forEach(function (b) { b.checked = courses.indexOf(b.value) !== -1; });
    document.getElementById('wfTitle').textContent = isNew ? 'Add step' : 'Courses for ' + f.name;
    document.getElementById('wfSubtitle').textContent = isNew ? 'Added at the end. Move it up afterwards if needed.' : 'Students on other courses won\'t see this step.';
    document.getElementById('wfSubmit').textContent = isNew ? 'Add step' : 'Save';
    var err = document.getElementById('wfError');
    err.textContent = error || '';
    err.hidden = !error;
    CrmModal.open(wfModal);
  }
  document.querySelectorAll('[data-wf-add]').forEach(function (b) { b.addEventListener('click', function () { wfOpen(null); }); });
  document.querySelectorAll('[data-wf-edit]').forEach(function (b) {
    b.addEventListener('click', function () { wfOpen(JSON.parse(b.getAttribute('data-wf-edit'))); });
  });

  // Message templates: add / edit popup, fill-in buttons
  var mtModal = document.getElementById('mtModal');
  function mtOpen(f, error) {
    if (!mtModal) return;
    f = f || {};
    var isNew = !f.id;
    document.getElementById('mt_id').value = f.id || 0;
    document.getElementById('mt_name').value = f.name || '';
    document.getElementById('mt_subject').value = f.subject || '';
    document.getElementById('mt_body').value = f.body || '';
    var courses = f.courses || [];
    mtModal.querySelectorAll('[data-mt-course]').forEach(function (b) { b.checked = courses.indexOf(b.value) !== -1; });
    document.getElementById('mt_more').open = courses.length > 0;
    document.getElementById('mtTitle').textContent = isNew ? 'Add template' : 'Edit ' + (f.name || 'template');
    document.getElementById('mtSubmit').textContent = isNew ? 'Add template' : 'Save changes';
    var err = document.getElementById('mtError');
    err.textContent = error || '';
    err.hidden = !error;
    CrmModal.open(mtModal);
  }
  if (mtModal) {
    var mtLast = document.getElementById('mt_body');
    ['mt_subject', 'mt_body'].forEach(function (id) {
      document.getElementById(id).addEventListener('focus', function () { mtLast = this; });
    });
    mtModal.querySelectorAll('[data-fillin]').forEach(function (b) {
      b.addEventListener('click', function () {
        var el = mtLast, text = b.getAttribute('data-fillin');
        var start = el.selectionStart != null ? el.selectionStart : el.value.length;
        var end = el.selectionEnd != null ? el.selectionEnd : el.value.length;
        el.value = el.value.slice(0, start) + text + el.value.slice(end);
        el.focus();
        el.setSelectionRange(start + text.length, start + text.length);
      });
    });
  }
  document.querySelectorAll('[data-mt-add]').forEach(function (b) { b.addEventListener('click', function () { mtOpen(null); }); });
  document.querySelectorAll('[data-mt-edit]').forEach(function (b) {
    b.addEventListener('click', function () { mtOpen(JSON.parse(b.getAttribute('data-mt-edit'))); });
  });

  // Lists & tags: add / edit popup
  var listModal = document.getElementById('listModal');
  function listOpen(f, error) {
    if (!listModal) return;
    var isNew = !f.id && !f.value;
    var canRename = isNew || f.rename !== false;
    document.getElementById('list_action').value = isNew ? 'list_add' : 'list_update';
    document.getElementById('list_key').value = f.list_key || '';
    document.getElementById('list_item_id').value = f.id || 0;
    document.getElementById('list_item_value').value = f.value || '';
    var name = document.getElementById('list_value');
    name.value = f.value || '';
    name.readOnly = !canRename;
    document.getElementById('list_value_hint').hidden = canRename;
    listModal.querySelectorAll('input[name="colour"]').forEach(function (r) { r.checked = r.value === (f.colour || ''); });
    document.getElementById('listTitle').textContent = isNew ? 'Add ' + (f.one || 'item') : (canRename ? 'Edit ' : 'Colour of ') + (f.value || '');
    document.getElementById('listSubtitle').textContent = isNew ? 'It can be hidden later; nothing is ever deleted.' : '';
    document.getElementById('listSubmit').textContent = isNew ? 'Add' : 'Save';
    var err = document.getElementById('listError');
    err.textContent = error || '';
    err.hidden = !error;
    CrmModal.open(listModal);
  }
  document.querySelectorAll('[data-list-add]').forEach(function (btn) {
    btn.addEventListener('click', function () { listOpen(JSON.parse(btn.getAttribute('data-list-add'))); });
  });
  document.querySelectorAll('[data-list-edit]').forEach(function (btn) {
    btn.addEventListener('click', function () { listOpen(JSON.parse(btn.getAttribute('data-list-edit'))); });
  });

  // Custom fields: add / edit popup
  var cfModal = document.getElementById('cfModal');
  function cfOpen(f, error) {
    if (!cfModal) return;
    f = f || {};
    var isNew = !f.id;
    document.getElementById('cf_id').value = f.id || 0;
    document.getElementById('cf_label').value = f.label || '';
    var type = document.getElementById('cf_type');
    type.value = f.type || 'text';
    type.disabled = !isNew;
    document.getElementById('cf_type_hint').hidden = isNew;
    document.getElementById('cf_options').value = f.options || '';
    document.getElementById('cf_help').value = f.help || '';
    document.getElementById('cf_staff').checked = f.staff_can_edit !== false;
    document.getElementById('cf_section').value = f.section || '';
    var courses = f.courses || [];
    document.querySelectorAll('[data-cf-course]').forEach(function (box) { box.checked = courses.indexOf(box.value) !== -1; });
    document.getElementById('cf_list').checked = !!f.show_in_list;
    document.getElementById('cf_create').checked = !!f.on_create;
    document.getElementById('cf_dash').checked = !!f.on_dashboard;
    document.getElementById('cf_remind_days').value = f.remind_days ? String(f.remind_days) : '';
    document.getElementById('cf_remind_boss').checked = !!f.remind_boss;
    document.getElementById('cf_more').open = courses.length > 0 || !!f.show_in_list || !!f.on_create || !!f.on_dashboard;
    document.getElementById('cfTitle').textContent = isNew ? 'Add field' : 'Edit ' + (f.label || 'field');
    document.getElementById('cfSubmit').textContent = isNew ? 'Add field' : 'Save changes';
    cfShowOptions();
    var err = document.getElementById('cfError');
    err.textContent = error || '';
    err.hidden = !error;
    CrmModal.open(cfModal);
  }
  function cfShowOptions() {
    var t = document.getElementById('cf_type').value;
    document.getElementById('cf_options_wrap').hidden = t !== 'select' && t !== 'multi';
    // Dashboard counts are only for fields with a fixed set of choices.
    var choice = t === 'select' || t === 'multi' || t === 'yesno';
    document.getElementById('cf_dash_wrap').hidden = !choice;
    if (!choice) document.getElementById('cf_dash').checked = false;
    // Reminders are for date fields only.
    document.getElementById('cf_remind_wrap').hidden = t !== 'date';
  }
  if (cfModal) {
    document.getElementById('cf_type').addEventListener('change', cfShowOptions);
    var cfAdd = document.getElementById('cfAdd');
    if (cfAdd) cfAdd.addEventListener('click', function () { cfOpen(null); });
    document.querySelectorAll('[data-cf-edit]').forEach(function (btn) {
      btn.addEventListener('click', function () { cfOpen(JSON.parse(btn.getAttribute('data-cf-edit'))); });
    });
  }

  // After a failed save, re-open the popup with what was typed and the reason.
  var reopen = <?= json_encode($flash['reopen'] ?? null, $jsonFlags) ?>;
  var reopenMsg = <?= json_encode(!empty($flash['reopen']) ? (string) $flash['message'] : '', $jsonFlags) ?>;
  if (reopen && reopen.modal) {
    var run = function () {
      if (reopen.modal === 'create') {
        var o = reopen.old || {};
        document.getElementById('cu_username').value = o.username || '';
        document.getElementById('cu_email').value = o.email || '';
        document.getElementById('cu_role').value = o.role || 'staff';
        var d = document.getElementById('cu_department');
        if (d) d.value = o.department || '';
        showError('createUserError', reopenMsg);
        CrmModal.open('createUserModal');
      } else if (reopen.modal === 'dc') {
        var dco = reopen.old || {};
        dcOpen({ id: reopen.id || 0, title: dco.title, field_id: dco.field_id, rule: dco.rule, value: dco.value, colour: dco.colour, include_inactive: dco.include_inactive, roles: dco.roles }, reopenMsg);
      } else if (reopen.modal === 'wf') {
        wfOpen({ isNew: true, name: (reopen.old || {}).name || '', courses: (reopen.old || {}).courses || [] }, reopenMsg);
      } else if (reopen.modal === 'mt') {
        var mo = reopen.old || {};
        mtOpen({ id: reopen.id || 0, name: mo.name, subject: mo.subject, body: mo.body, courses: mo.courses }, reopenMsg);
      } else if (reopen.modal === 'list') {
        var lo = reopen.old || {};
        var meta = document.querySelector('[data-list-add*="' + (lo.list_key || '') + '"]');
        var info = meta ? JSON.parse(meta.getAttribute('data-list-add')) : {};
        listOpen({ list_key: lo.list_key, one: info.one, id: reopen.id || 0, value: lo.value, colour: lo.colour, rename: reopen.id ? undefined : true }, reopenMsg);
      } else if (reopen.modal === 'cf') {
        var cf = reopen.old || {};
        cf.id = reopen.id || 0;
        cfOpen(cf, reopenMsg);
      } else if (reopen.modal === 'edit') {
        var btn = Array.prototype.find.call(document.querySelectorAll('[data-edit-user]'), function (b) {
          return JSON.parse(b.getAttribute('data-edit-user')).id === reopen.id;
        });
        if (!btn) return;
        var u = JSON.parse(btn.getAttribute('data-edit-user'));
        var old = reopen.old || {};
        if (old.email !== undefined) u.email = old.email;
        if (old.role) u.role = old.role;
        if (old.department !== undefined) u.department = old.department;
        openEdit(u, reopenMsg);
      }
    };
    if (window.CrmModal) run(); else window.addEventListener('load', run);
  }
})();
</script>
</body>
</html>
