<?php
/**
 * Notifications centre: the bell in every page's top bar, pages/notifications.php
 * and actions/process_notifications.php.
 *
 * Anything in the CRM can tell someone about something:
 *
 *   notify($conn, 'advisor1', 'task_assigned', 'New task from boss', 'Call Amira', 'tasks.php',
 *          contactId: 4, actor: 'boss');
 *
 * notify() never throws into the caller: errors are logged and it does nothing
 * when the table is missing (migration not run) or the user turned the type off.
 *
 * Everything above the "Database helpers" line is pure (no database, no
 * session) so tests/notifications/notifications_test.php can check it.
 *
 * Tables: notifications, notification_prefs, created by
 * database/migrations/2026_12_25_notifications.sql.
 *
 * Adding a new kind of notification (e.g. team messaging in 2027):
 *  1. add it to notify_types() (and a category in notify_categories() if new);
 *  2. call notify() where the event happens. The bell, the page, the filters
 *     and the preferences pick it up from notify_types().
 */

declare(strict_types=1);

require_once __DIR__ . '/departments.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';

if (!function_exists('notify_types')) {

    define('NOTIFY_TITLE_MAX', 190);
    define('NOTIFY_BODY_MAX', 500);
    define('NOTIFY_URL_MAX', 255);
    define('NOTIFY_KEY_MAX', 190);
    define('NOTIFY_PAGE_SIZE', 30);
    define('NOTIFY_BELL_SIZE', 8);
    define('NOTIFY_SWEEP_EVERY', 900);       // seconds between reminder sweeps per user (15 min)
    define('NOTIFY_DEADLINE_DAYS', 7);       // student deadlines within this many days
    define('NOTIFY_SESSION_KEY', 'notify_sweep_at');
    define('NOTIFY_OVERDUE_DAYS', 30);       // overdue tasks are only reminded about for 30 days
    define('NOTIFY_DISMISSED_DAYS', 45);     // keep hidden reminders this long (> NOTIFY_OVERDUE_DAYS)
    define('NOTIFY_KEEP_DAYS', 180);         // read notifications are deleted after this long

    /** Message shown when the migration has not been run on this database. */
    define('NOTIFY_NOT_SET_UP', "Notifications aren't set up yet — ask an admin to run the database update.");

    /** category key => [label, icon], in tab order */
    function notify_categories(): array
    {
        return [
            'students' => ['label' => 'Students', 'icon' => 'bi-mortarboard'],
            'tasks'    => ['label' => 'Tasks', 'icon' => 'bi-check2-square'],
            'support'  => ['label' => 'Support', 'icon' => 'bi-headset'],
            'messages' => ['label' => 'Messages', 'icon' => 'bi-chat-dots'],
            'system'   => ['label' => 'System', 'icon' => 'bi-info-circle'],
        ];
    }

    /**
     * type => [label, icon, category, description, available]
     * available = false: reserved (shown in preferences as "coming soon",
     * never produced yet). 'message' is for team messaging (2027).
     */
    function notify_types(): array
    {
        return [
            'student_deadline' => ['label' => 'Student deadlines', 'icon' => 'bi-hourglass-split', 'category' => 'students',
                'description' => 'One of your students reaches their deadline within a week.', 'available' => true],
            'student_placed'   => ['label' => 'Students placed', 'icon' => 'bi-trophy', 'category' => 'students',
                'description' => 'A student is marked as placed.', 'available' => true],
            'student_date'     => ['label' => 'Date reminders', 'icon' => 'bi-calendar-event', 'category' => 'students',
                'description' => 'A date in a custom field, such as a visa expiry, is coming up for one of your students.', 'available' => true],
            'student_stalled'  => ['label' => 'Students with no progress', 'icon' => 'bi-pause-circle', 'category' => 'students',
                'description' => 'A weekly reminder about active students with no workflow steps done.', 'available' => true],
            'task_assigned'    => ['label' => 'Tasks given to me', 'icon' => 'bi-check2-square', 'category' => 'tasks',
                'description' => 'Someone adds a task to your list.', 'available' => true],
            'task_completed'   => ['label' => 'Tasks I gave are done', 'icon' => 'bi-check-circle', 'category' => 'tasks',
                'description' => 'Someone completes a task you gave them.', 'available' => true],
            'task_due'         => ['label' => 'Tasks due today', 'icon' => 'bi-alarm', 'category' => 'tasks',
                'description' => 'A task on your list is due today.', 'available' => true],
            'task_overdue'     => ['label' => 'Overdue tasks', 'icon' => 'bi-exclamation-triangle', 'category' => 'tasks',
                'description' => 'A task on your list is past its due date.', 'available' => true],
            'support_reply'    => ['label' => 'Support replies', 'icon' => 'bi-reply', 'category' => 'support',
                'description' => 'Someone replies on a support ticket.', 'available' => true],
            'support_status'   => ['label' => 'Support ticket updates', 'icon' => 'bi-ticket-detailed', 'category' => 'support',
                'description' => 'The status of your support ticket changes.', 'available' => true],
            'message'          => ['label' => 'Team messages', 'icon' => 'bi-chat-dots', 'category' => 'messages',
                'description' => 'Direct and team messages. Coming in 2027.', 'available' => false],
            'badge_earned'     => ['label' => 'Badges earned', 'icon' => 'bi-award', 'category' => 'system',
                'description' => 'You earn a badge (when the boss has turned on Targets & badges).', 'available' => true],
            'new_sign_in'      => ['label' => 'New sign-ins', 'icon' => 'bi-shield-lock', 'category' => 'system',
                'description' => 'Your account is signed in to from a browser or device it hasn\'t used lately.', 'available' => true],
            'system'           => ['label' => 'CRM updates', 'icon' => 'bi-info-circle', 'category' => 'system',
                'description' => 'News about the CRM itself, such as new features.', 'available' => true],
        ];
    }

    /** filter tab key => label, in order (categories plus All and Unread) */
    function notify_tabs(): array
    {
        $tabs = ['all' => 'All', 'unread' => 'Unread'];
        foreach (notify_categories() as $k => $c) {
            if ($k !== 'system') {
                $tabs[$k] = $c['label'];
            }
        }
        return $tabs;
    }

    function notify_valid_type($type): bool
    {
        return is_string($type) && array_key_exists($type, notify_types());
    }

    /** Type info, with a neutral fallback for types written by newer code. */
    function notify_type_meta(?string $type): array
    {
        $types = notify_types();
        return $types[(string) $type] ?? [
            'label' => ucfirst(str_replace('_', ' ', (string) $type)),
            'icon' => 'bi-bell', 'category' => 'system', 'description' => '', 'available' => true,
        ];
    }

    /** Types in a category. */
    function notify_types_in(string $category): array
    {
        return array_keys(array_filter(notify_types(), static fn(array $t): bool => $t['category'] === $category));
    }

    /** Length in characters (not bytes). */
    function notify_strlen(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }

    /**
     * One line of plain text: control characters and runs of spaces become one
     * space, trimmed, cut to $max characters with an ellipsis. Non-strings become ''.
     */
    function notify_clean_text($value, int $max): string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return '';
        }
        if (function_exists('mb_check_encoding') && !mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if (notify_strlen($value) > $max) {
            $cut = function_exists('mb_substr') ? mb_substr($value, 0, $max - 1, 'UTF-8') : substr($value, 0, $max - 1);
            $value = rtrim($cut) . '…';
        }
        return $value;
    }

    /**
     * A link inside the CRM's pages folder, or null.
     * Allowed: "page.php", "page.php?id=4&x=y", "page.php#section".
     * Refused: other sites, "//host", "javascript:", folders, "..", backslashes.
     */
    function notify_safe_url($url): ?string
    {
        if (!is_string($url)) {
            return null;
        }
        $url = trim($url);
        if ($url === '' || strlen($url) > NOTIFY_URL_MAX) {
            return null;
        }
        if (!preg_match('/^[A-Za-z0-9_-]+\.php(\?[A-Za-z0-9_\-.=&%+]*)?(#[A-Za-z0-9_-]*)?$/', $url)) {
            return null;
        }
        return $url;
    }

    /** A positive id from input (int or digit string), or 0. */
    function notify_id($value): int
    {
        if (is_int($value)) {
            return $value > 0 && $value <= 2147483647 ? $value : 0;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', trim($value))) {
            $id = (int) trim($value);
            return $id <= 2147483647 ? $id : 0;
        }
        return 0;
    }

    /** Unique positive ids from an array or "1,2,3" (at most $max; invalid ones dropped). */
    function notify_ids($value, int $max = 100): array
    {
        if (is_string($value) || is_int($value)) {
            $value = explode(',', (string) $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $ids = [];
        foreach ($value as $v) {
            $id = notify_id(is_string($v) ? trim($v) : $v);
            if ($id > 0) {
                $ids[$id] = $id;
            }
            if (count($ids) >= $max) {
                break;
            }
        }
        return array_values($ids);
    }

    /** A username-shaped string (same rule as tasks), or ''. */
    function notify_clean_username($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        return ($value !== '' && strlen($value) <= 50 && preg_match('/^[^\s<>"\'\\\\](?:[^\t\r\n\x00-\x1f<>"\'\\\\]*[^\s<>"\'\\\\])?$/u', $value)) ? $value : '';
    }

    /**
     * Check and tidy a notification before it is saved.
     * @return array{ok: bool, values: array}
     */
    function notify_prepare(string $username, $type, $title, $body = null, $url = null, $contactId = null, $actor = null, $dedupeKey = null): array
    {
        $user  = notify_clean_username($username);
        $title = notify_clean_text($title, NOTIFY_TITLE_MAX);
        $body  = notify_clean_text($body, NOTIFY_BODY_MAX);
        $key   = is_string($dedupeKey) ? trim($dedupeKey) : '';
        $ok = $user !== '' && notify_valid_type($type) && $title !== '' && strlen($key) <= NOTIFY_KEY_MAX;
        $cid = $contactId === null ? 0 : notify_id($contactId);
        $act = $actor === null ? '' : notify_clean_username($actor);
        return [
            'ok' => $ok,
            'values' => [
                'username'   => $user,
                'type'       => is_string($type) ? $type : '',
                'title'      => $title,
                'body'       => $body === '' ? null : $body,
                'url'        => notify_safe_url($url),
                'contact_id' => $cid > 0 ? $cid : null,
                'actor'      => $act === '' ? null : $act,
                'dedupe_key' => $key === '' ? null : $key,
            ],
        ];
    }

    /** Per-type on/off from stored rows ([type => bool]); every known type, default on. */
    function notify_prefs_merge(array $stored): array
    {
        $out = [];
        foreach (notify_types() as $type => $meta) {
            $out[$type] = array_key_exists($type, $stored) ? (bool) $stored[$type] : true;
        }
        return $out;
    }

    /** Preference changes from input (prefs[type] = 0|1|"on"|true…): only known, available types. */
    function notify_prefs_from_input($input): array
    {
        if (!is_array($input)) {
            return [];
        }
        $out = [];
        foreach (notify_types() as $type => $meta) {
            if (!$meta['available'] || !array_key_exists($type, $input)) {
                continue;
            }
            $v = $input[$type];
            $out[$type] = in_array($v, [true, 1, '1', 'on', 'true'], true);
        }
        return $out;
    }

    /**
     * List filters from input, cleaned to whitelisted values.
     * @return array{tab: string, page: int, limit: int}
     */
    function notify_filters(array $input): array
    {
        $tab = is_string($input['tab'] ?? null) && array_key_exists($input['tab'], notify_tabs() + ['system' => 'System'])
            ? $input['tab'] : 'all';
        $page = notify_id($input['page'] ?? 1) ?: 1;
        $page = min($page, 1000);
        $limit = notify_id($input['limit'] ?? NOTIFY_PAGE_SIZE) ?: NOTIFY_PAGE_SIZE;
        $limit = max(1, min(50, $limit));
        return ['tab' => $tab, 'page' => $page, 'limit' => $limit];
    }

    /** today | yesterday | earlier, for grouping the list. */
    function notify_day_group(?string $createdAt, string $today): string
    {
        $day = substr((string) $createdAt, 0, 10);
        if ($day === $today) {
            return 'today';
        }
        $yesterday = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        return $day === $yesterday ? 'yesterday' : 'earlier';
    }

    function notify_day_groups(): array
    {
        return ['today' => 'Today', 'yesterday' => 'Yesterday', 'earlier' => 'Earlier'];
    }

    /** "Just now", "5 min ago", "3 h ago", "Yesterday", "Mon 21 Dec", "21 Dec 2025". */
    function notify_relative_time(?string $createdAt, string $now): string
    {
        if ($createdAt === null || $createdAt === '') {
            return '';
        }
        try {
            $t = new DateTimeImmutable($createdAt);
            $n = new DateTimeImmutable($now);
        } catch (Throwable $e) {
            return '';
        }
        $secs = $n->getTimestamp() - $t->getTimestamp();
        if ($secs < 60) {
            return 'Just now';
        }
        if ($secs < 3600) {
            return intdiv($secs, 60) . ' min ago';
        }
        $sameDay = $t->format('Y-m-d') === $n->format('Y-m-d');
        if ($sameDay || $secs < 6 * 3600) {
            return intdiv($secs, 3600) . ' h ago';
        }
        if ($t->format('Y-m-d') === $n->modify('-1 day')->format('Y-m-d')) {
            return 'Yesterday';
        }
        if ($secs < 6 * 86400) {
            return $t->format('D j M');
        }
        return $t->format('Y') === $n->format('Y') ? $t->format('j M') : $t->format('j M Y');
    }

    /** Should the reminder sweep run? (never ran, ran 15+ minutes ago, or the clock went back) */
    function notify_sweep_due($lastRun, int $now, int $every = NOTIFY_SWEEP_EVERY): bool
    {
        if (!is_int($lastRun) || $lastRun <= 0 || $lastRun > $now) {
            return true;
        }
        return ($now - $lastRun) >= $every;
    }

    /** "2026-W52" — reminders that should come once a week. */
    function notify_week_key(string $today): string
    {
        return (new DateTimeImmutable($today))->format('o-\WW');
    }

    /** Wording for a deadline reminder: "Deadline today", "Deadline tomorrow", "Deadline in 5 days". */
    function notify_deadline_phrase(string $endDate, string $today): string
    {
        $days = (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable(substr($endDate, 0, 10)))->format('%r%a');
        if ($days <= 0) {
            return 'Deadline today';
        }
        return $days === 1 ? 'Deadline tomorrow' : 'Deadline in ' . $days . ' days';
    }

    /** "Amira Khan", or "Student #4" when the name is blank. */
    function notify_contact_name(?string $name, ?string $surname, int $id): string
    {
        $full = trim(trim((string) $name) . ' ' . trim((string) $surname));
        return $full !== '' ? $full : 'Student #' . $id;
    }

    /** A notifications row as sent to the browser. */
    function notify_out(array $r, string $now): array
    {
        $type = (string) ($r['type'] ?? '');
        $meta = notify_type_meta($type);
        $created = (string) ($r['created_at'] ?? '');
        return [
            'id'         => (int) ($r['id'] ?? 0),
            'type'       => $type,
            'type_label' => $meta['label'],
            'icon'       => $meta['icon'],
            'category'   => $meta['category'],
            'title'      => (string) ($r['title'] ?? ''),
            'body'       => (string) ($r['body'] ?? ''),
            'url'        => notify_safe_url($r['url'] ?? null),
            'contact_id' => isset($r['contact_id']) ? (int) $r['contact_id'] : null,
            'actor'      => isset($r['actor']) && $r['actor'] !== '' ? (string) $r['actor'] : null,
            'unread'     => empty($r['read_at']),
            'created_at' => $created,
            'time'       => notify_relative_time($created, $now),
            'group'      => notify_day_group($created, substr($now, 0, 10)),
        ];
    }

    /* ── Database helpers (need the notifications table; see notify_ready) ── */

    function notify_ready(mysqli $conn): bool
    {
        return crm_table_exists($conn, 'notifications');
    }

    function notify_prefs_ready(mysqli $conn): bool
    {
        return crm_table_exists($conn, 'notification_prefs');
    }

    function notify_now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** @param list<mixed> $params */
    function notify_query(mysqli $conn, string $sql, string $types = '', array $params = []): array
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('prepare failed');
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            throw new RuntimeException('query failed');
        }
        $res = $stmt->get_result();
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        return $rows;
    }

    /** @param list<mixed> $params  Returns affected rows. */
    function notify_exec(mysqli $conn, string $sql, string $types, array $params): int
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('prepare failed');
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            throw new RuntimeException('write failed');
        }
        $n = (int) $stmt->affected_rows;
        $stmt->close();
        return $n;
    }

    /** Is this type switched on for the user? (on unless they turned it off) */
    function notify_type_enabled(mysqli $conn, string $username, string $type): bool
    {
        if (!notify_prefs_ready($conn)) {
            return true;
        }
        $rows = notify_query($conn, 'SELECT enabled FROM notification_prefs WHERE username = ? AND type = ?', 'ss', [$username, $type]);
        return !$rows || (int) $rows[0]['enabled'] === 1;
    }

    /**
     * Tell $username about something. Returns true when a notification was stored.
     * Never throws: does nothing (false) when the table is missing, the input is
     * invalid, the user is the actor, the type is switched off, or $dedupeKey was
     * already used for this user.
     */
    function notify(mysqli $conn, string $username, string $type, string $title, ?string $body = null, ?string $url = null,
                    ?int $contactId = null, ?string $actor = null, ?string $dedupeKey = null): bool
    {
        try {
            if (!notify_ready($conn)) {
                return false;
            }
            $p = notify_prepare($username, $type, $title, $body, $url, $contactId, $actor, $dedupeKey);
            if (!$p['ok']) {
                error_log('notify: invalid notification (' . $type . ') skipped');
                return false;
            }
            $v = $p['values'];
            if ($v['actor'] !== null && hash_equals($v['actor'], $v['username'])) {
                return false; // nobody is told about their own actions
            }
            if (!notify_type_enabled($conn, $v['username'], $v['type'])) {
                return false;
            }
            $n = notify_exec(
                $conn,
                'INSERT IGNORE INTO notifications (username, type, title, body, url, contact_id, actor, dedupe_key)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                'sssssiss',
                [$v['username'], $v['type'], $v['title'], $v['body'], $v['url'], $v['contact_id'], $v['actor'], $v['dedupe_key']]
            );
            return $n > 0;
        } catch (Throwable $e) {
            error_log('notify: ' . $e->getMessage());
            return false;
        }
    }

    /** notify() for several people (duplicates removed). Returns how many were stored. */
    function notify_many(mysqli $conn, array $usernames, string $type, string $title, ?string $body = null, ?string $url = null,
                         ?int $contactId = null, ?string $actor = null, ?string $dedupeKey = null): int
    {
        $sent = 0;
        foreach (array_unique(array_filter(array_map('strval', $usernames))) as $u) {
            $sent += notify($conn, $u, $type, $title, $body, $url, $contactId, $actor, $dedupeKey) ? 1 : 0;
        }
        return $sent;
    }

    /** Active bosses' usernames (empty on error). */
    function notify_bosses(mysqli $conn): array
    {
        try {
            $rows = notify_query(
                $conn,
                "SELECT username FROM users
                  WHERE LOWER(role) = 'boss' AND COALESCE(active, 1) = 1 AND username IS NOT NULL AND username <> ''"
            );
            return array_map(static fn(array $r): string => (string) $r['username'], $rows);
        } catch (Throwable $e) {
            error_log('notify_bosses: ' . $e->getMessage());
            return [];
        }
    }

    function notify_user_role(mysqli $conn, string $username): ?string
    {
        $rows = notify_query($conn, 'SELECT role FROM users WHERE username = ?', 's', [$username]);
        return $rows ? (string) ($rows[0]['role'] ?? '') : null;
    }

    function notify_is_boss(?string $role): bool
    {
        return strtolower(trim((string) $role)) === 'boss';
    }

    /** SQL condition and params for a filter tab. */
    function notify_tab_where(string $tab): array
    {
        if ($tab === 'unread') {
            return ['read_at IS NULL', '', []];
        }
        if (array_key_exists($tab, notify_categories())) {
            $types = notify_types_in($tab);
            return ['type IN (' . implode(',', array_fill(0, count($types), '?')) . ')', str_repeat('s', count($types)), $types];
        }
        return ['1=1', '', []];
    }

    function notify_unread_count(mysqli $conn, string $username): int
    {
        $rows = notify_query($conn, 'SELECT COUNT(*) AS n FROM notifications WHERE username = ? AND read_at IS NULL AND dismissed_at IS NULL', 's', [$username]);
        return (int) ($rows[0]['n'] ?? 0);
    }

    /** Unread count per tab: all, unread and each category. */
    function notify_counts(mysqli $conn, string $username): array
    {
        $rows = notify_query(
            $conn,
            'SELECT type, COUNT(*) AS n FROM notifications
              WHERE username = ? AND read_at IS NULL AND dismissed_at IS NULL GROUP BY type',
            's',
            [$username]
        );
        $counts = ['all' => 0, 'unread' => 0];
        foreach (notify_categories() as $k => $c) {
            $counts[$k] = 0;
        }
        foreach ($rows as $r) {
            $n = (int) $r['n'];
            $counts['all'] += $n;
            $counts['unread'] += $n;
            $counts[notify_type_meta((string) $r['type'])['category']] += $n;
        }
        return $counts;
    }

    /**
     * One page of the user's notifications, newest first.
     * @return array{items: array, unread: int, counts: array, page: int, has_more: bool}
     */
    function notify_list(mysqli $conn, string $username, array $filters, ?string $now = null): array
    {
        $now = $now ?? notify_now();
        [$where, $types, $params] = notify_tab_where($filters['tab']);
        $limit = (int) $filters['limit'];
        $offset = ((int) $filters['page'] - 1) * $limit;
        $rows = notify_query(
            $conn,
            'SELECT id, type, title, body, url, contact_id, actor, read_at, created_at
               FROM notifications
              WHERE username = ? AND dismissed_at IS NULL AND ' . $where . '
              ORDER BY created_at DESC, id DESC
              LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset,
            's' . $types,
            array_merge([$username], $params)
        );
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $counts = notify_counts($conn, $username);
        return [
            'items'    => array_map(static fn(array $r): array => notify_out($r, $now), $rows),
            'unread'   => $counts['unread'],
            'counts'   => $counts,
            'page'     => (int) $filters['page'],
            'has_more' => $hasMore,
        ];
    }

    /** Which of $ids belong to $username. */
    function notify_owned_ids(mysqli $conn, string $username, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $rows = notify_query(
            $conn,
            'SELECT id FROM notifications WHERE username = ? AND dismissed_at IS NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            's' . str_repeat('i', count($ids)),
            array_merge([$username], $ids)
        );
        return array_map(static fn(array $r): int => (int) $r['id'], $rows);
    }

    /** Mark some of the user's notifications read. Returns rows changed. */
    function notify_mark_read(mysqli $conn, string $username, array $ids): int
    {
        if (!$ids) {
            return 0;
        }
        return notify_exec(
            $conn,
            'UPDATE notifications SET read_at = NOW()
              WHERE username = ? AND read_at IS NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            's' . str_repeat('i', count($ids)),
            array_merge([$username], $ids)
        );
    }

    /** Mark everything (or one tab's worth) read. Returns rows changed. */
    function notify_mark_all_read(mysqli $conn, string $username, string $tab = 'all'): int
    {
        [$where, $types, $params] = notify_tab_where($tab);
        return notify_exec(
            $conn,
            'UPDATE notifications SET read_at = NOW() WHERE username = ? AND read_at IS NULL AND ' . $where,
            's' . $types,
            array_merge([$username], $params)
        );
    }

    /**
     * Remove some of the user's notifications. Reminders (rows with a
     * dedupe_key) are hidden instead of deleted, so the sweep doesn't create
     * them again; notify_prune() deletes them later. Returns rows removed.
     */
    function notify_delete(mysqli $conn, string $username, array $ids): int
    {
        if (!$ids) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $types = 's' . str_repeat('i', count($ids));
        $params = array_merge([$username], $ids);
        $n = notify_exec(
            $conn,
            'UPDATE notifications SET dismissed_at = NOW(), read_at = COALESCE(read_at, NOW())
              WHERE username = ? AND dismissed_at IS NULL AND dedupe_key IS NOT NULL AND id IN (' . $in . ')',
            $types,
            $params
        );
        return $n + notify_exec(
            $conn,
            'DELETE FROM notifications WHERE username = ? AND dedupe_key IS NULL AND id IN (' . $in . ')',
            $types,
            $params
        );
    }

    /** Remove all of the user's read notifications (reminders hidden, as above). */
    function notify_clear_read(mysqli $conn, string $username): int
    {
        $n = notify_exec(
            $conn,
            'UPDATE notifications SET dismissed_at = NOW()
              WHERE username = ? AND read_at IS NOT NULL AND dismissed_at IS NULL AND dedupe_key IS NOT NULL',
            's',
            [$username]
        );
        return $n + notify_exec(
            $conn,
            'DELETE FROM notifications WHERE username = ? AND read_at IS NOT NULL AND dedupe_key IS NULL',
            's',
            [$username]
        );
    }

    /**
     * Housekeeping for one user: hidden reminders older than NOTIFY_DISMISSED_DAYS
     * and read notifications older than NOTIFY_KEEP_DAYS are deleted. The sweep
     * never looks further back than NOTIFY_OVERDUE_DAYS, so they can't return.
     */
    function notify_prune(mysqli $conn, string $username): int
    {
        return notify_exec(
            $conn,
            'DELETE FROM notifications
              WHERE username = ?
                AND ((dismissed_at IS NOT NULL AND dismissed_at < NOW() - INTERVAL ' . NOTIFY_DISMISSED_DAYS . ' DAY)
                  OR (read_at IS NOT NULL AND created_at < NOW() - INTERVAL ' . NOTIFY_KEEP_DAYS . ' DAY))',
            's',
            [$username]
        );
    }

    /** Preferences for the page: [{type, label, description, icon, category, category_label, enabled, available}] */
    function notify_prefs_get(mysqli $conn, string $username): array
    {
        $stored = [];
        if (notify_prefs_ready($conn)) {
            foreach (notify_query($conn, 'SELECT type, enabled FROM notification_prefs WHERE username = ?', 's', [$username]) as $r) {
                $stored[(string) $r['type']] = (int) $r['enabled'] === 1;
            }
        }
        $merged = notify_prefs_merge($stored);
        $cats = notify_categories();
        $out = [];
        foreach (notify_types() as $type => $meta) {
            $out[] = [
                'type'           => $type,
                'label'          => $meta['label'],
                'description'    => $meta['description'],
                'icon'           => $meta['icon'],
                'category'       => $meta['category'],
                'category_label' => $cats[$meta['category']]['label'] ?? '',
                'enabled'        => $meta['available'] && $merged[$type],
                'available'      => $meta['available'],
            ];
        }
        return $out;
    }

    /** Save on/off per type (from notify_prefs_from_input). */
    function notify_prefs_save(mysqli $conn, string $username, array $changes): void
    {
        if (!notify_prefs_ready($conn)) {
            throw new RuntimeException('notification_prefs table missing');
        }
        foreach ($changes as $type => $enabled) {
            $on = $enabled ? 1 : 0;
            notify_exec(
                $conn,
                'INSERT INTO notification_prefs (username, type, enabled) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)',
                'ssi',
                [$username, (string) $type, $on]
            );
        }
    }

    /* ── Reminder sweep ── */

    /**
     * Run the sweep if this session hasn't in the last 15 minutes.
     * Needs a writable session (call before session_write_close()).
     * Returns true when the sweep ran. Never throws.
     */
    function notify_maybe_sweep(mysqli $conn, string $username, ?string $role): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        $last = $_SESSION[NOTIFY_SESSION_KEY] ?? null;
        if (!notify_sweep_due(is_int($last) ? $last : null, time())) {
            return false;
        }
        $_SESSION[NOTIFY_SESSION_KEY] = time();
        notify_sweep($conn, $username, $role);
        return true;
    }

    /**
     * Create the time-based reminders for one user. Each has a dedupe key, so
     * running it again creates nothing new:
     *  - student_deadline: their active, not-placed students whose end_date is
     *    within a week (once per student and end date);
     *  - task_due / task_overdue: open tasks on their list due today / past due
     *    (once per task and due date);
     *  - student_stalled: once a week, how many of their active students have no
     *    workflow steps complete (the dashboard's "no workflow steps yet");
     *  - bosses also get weekly team summaries of deadlines and stalled students.
     * Returns how many notifications were created. Never throws.
     */
    function notify_sweep(mysqli $conn, string $username, ?string $role, ?string $today = null): int
    {
        $made = 0;
        try {
            if (!notify_ready($conn) || $username === '') {
                return 0;
            }
            $today = $today ?? date('Y-m-d');
            $until = (new DateTimeImmutable($today))->modify('+' . NOTIFY_DEADLINE_DAYS . ' days')->format('Y-m-d');
            $week = notify_week_key($today);
            $isBoss = notify_is_boss($role);
            $notPlaced = "(c.placed_transitioned IS NULL OR c.placed_transitioned <> 'Placed')";

            // Student deadlines (own students)
            if (crm_table_exists($conn, 'contacts')) {
                $rows = notify_query(
                    $conn,
                    "SELECT c.id, c.name, c.surname, c.end_date FROM contacts c
                      WHERE c.assigned_user = ? AND c.active = 1 AND $notPlaced
                        AND c.end_date BETWEEN ? AND ?
                      ORDER BY c.end_date, c.id LIMIT 50",
                    'sss',
                    [$username, $today, $until]
                );
                foreach ($rows as $r) {
                    $id = (int) $r['id'];
                    $end = substr((string) $r['end_date'], 0, 10);
                    $name = notify_contact_name($r['name'] ?? null, $r['surname'] ?? null, $id);
                    $made += notify(
                        $conn, $username, 'student_deadline',
                        notify_deadline_phrase($end, $today) . ': ' . $name,
                        $name . '’s deadline is ' . date('l j F', strtotime($end)) . ' and they are not placed yet.',
                        'contact_preview.php?id=' . $id, $id, null, 'deadline:' . $id . ':' . $end
                    ) ? 1 : 0;
                }

                // Stalled students: active, no workflow step complete (same as the dashboard)
                if (crm_table_exists($conn, 'workflow')) {
                    $stalledSql = "SELECT COUNT(*) AS n FROM contacts c
                                    WHERE c.active = 1 %s
                                      AND NOT EXISTS (SELECT 1 FROM workflow w WHERE w.contact_id = c.id AND w.status = 'complete')";
                    $mine = (int) (notify_query($conn, sprintf($stalledSql, 'AND c.assigned_user = ?'), 's', [$username])[0]['n'] ?? 0);
                    if ($mine > 0) {
                        $made += notify(
                            $conn, $username, 'student_stalled',
                            $mine === 1 ? '1 of your students has no progress yet' : $mine . ' of your students have no progress yet',
                            'Active students with no workflow steps complete. A quick call or email can get them moving.',
                            'contacts.php', null, null, 'stalled:' . $week
                        ) ? 1 : 0;
                    }
                    if ($isBoss) {
                        $team = (int) (notify_query($conn, sprintf($stalledSql, ''))[0]['n'] ?? 0);
                        if ($team > 0) {
                            $made += notify(
                                $conn, $username, 'student_stalled',
                                'Team: ' . $team . ($team === 1 ? ' student has' : ' students have') . ' no progress yet',
                                'Across the whole team, active students with no workflow steps complete.',
                                'reports.php#attention', null, null, 'stalled_team:' . $week
                            ) ? 1 : 0;
                        }
                    }
                }

                if ($isBoss) {
                    $team = (int) (notify_query(
                        $conn,
                        "SELECT COUNT(*) AS n FROM contacts c WHERE c.active = 1 AND $notPlaced AND c.end_date BETWEEN ? AND ?",
                        'ss',
                        [$today, $until]
                    )[0]['n'] ?? 0);
                    if ($team > 0) {
                        $made += notify(
                            $conn, $username, 'student_deadline',
                            'Team: ' . $team . ($team === 1 ? ' deadline' : ' deadlines') . ' in the next 7 days',
                            'Students across the team reaching their deadline without a placement.',
                            'calendar.php', null, null, 'deadline_team:' . $week
                        ) ? 1 : 0;
                    }
                }
            }

            // Date reminders on custom date fields (includes/date_reminders.php)
            if (crm_table_exists($conn, 'custom_field_reminders')) {
                require_once __DIR__ . '/date_reminders.php';
                $made += dr_sweep($conn, $username, $isBoss, $today);
            }

            // Tasks due today and overdue (own list)
            if (function_exists('crm_tasks_ready') ? crm_tasks_ready($conn) : crm_table_exists($conn, 'tasks')) {
                $rows = notify_query(
                    $conn,
                    "SELECT id, title, due_date, contact_id FROM tasks
                      WHERE assigned_to = ? AND status <> 'done' AND due_date BETWEEN ? AND ?
                      ORDER BY due_date DESC, id DESC LIMIT 50",
                    'sss',
                    [$username, (new DateTimeImmutable($today))->modify('-' . NOTIFY_OVERDUE_DAYS . ' days')->format('Y-m-d'), $today]
                );
                foreach ($rows as $r) {
                    $id = (int) $r['id'];
                    $due = substr((string) $r['due_date'], 0, 10);
                    $overdue = $due < $today;
                    $made += notify(
                        $conn, $username, $overdue ? 'task_overdue' : 'task_due',
                        ($overdue ? 'Overdue: ' : 'Due today: ') . (string) $r['title'],
                        $overdue ? 'This task was due on ' . date('l j F', strtotime($due)) . '.' : 'This task is due today.',
                        'tasks.php', isset($r['contact_id']) ? (int) $r['contact_id'] : null, null,
                        ($overdue ? 'task_overdue:' : 'task_due:') . $id . ':' . $due
                    ) ? 1 : 0;
                }
            }

            if (random_int(1, 20) === 1) {
                notify_prune($conn, $username); // now and then is plenty
            }
        } catch (Throwable $e) {
            error_log('notify_sweep: ' . $e->getMessage());
        }
        return $made;
    }

    /* ── Event producers used by more than one place ── */

    /**
     * A student was marked as placed by $actor: tell their advisor (unless that
     * is who did it) and every boss. Once per student and placement date.
     */
    function notify_student_placed(mysqli $conn, int $contactId, string $actor): int
    {
        try {
            if (!notify_ready($conn)) {
                return 0;
            }
            $rows = notify_query(
                $conn,
                'SELECT id, name, surname, assigned_user, placement_date, placed_company, placed_job_title
                   FROM contacts WHERE id = ?',
                'i',
                [$contactId]
            );
            if (!$rows) {
                return 0;
            }
            $c = $rows[0];
            $name = notify_contact_name($c['name'] ?? null, $c['surname'] ?? null, $contactId);
            $date = substr((string) ($c['placement_date'] ?? ''), 0, 10);
            $job = trim(implode(' at ', array_filter([trim((string) ($c['placed_job_title'] ?? '')), trim((string) ($c['placed_company'] ?? ''))])));
            $body = 'Marked as placed by ' . $actor
                . ($date !== '' ? ' on ' . date('j F Y', strtotime($date)) : '')
                . ($job !== '' ? ' · ' . $job : '') . '.';
            $recipients = notify_bosses($conn);
            $advisor = trim((string) ($c['assigned_user'] ?? ''));
            if ($advisor !== '') {
                $recipients[] = $advisor;
            }
            return notify_many($conn, $recipients, 'student_placed', $name . ' has been placed', $body,
                'contact_preview.php?id=' . $contactId, $contactId, $actor, 'placed:' . $contactId . ':' . ($date !== '' ? $date : date('Y-m-d')));
        } catch (Throwable $e) {
            error_log('notify_student_placed: ' . $e->getMessage());
            return 0;
        }
    }

    /* ── Bell (top bar) ── */

    /**
     * The bell button and its dropdown, for the top bar's .user-actions (put it
     * just before .profile-menu-container; the theme switch goes in between).
     * The panel is filled by assets/js/notifications.js, loaded by crm_head_assets().
     */
    function crm_notification_bell(): string
    {
        static $printed = false;
        if ($printed || empty($_SESSION['username'])) {
            return '';
        }
        $printed = true;
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $token = session_status() === PHP_SESSION_ACTIVE ? CsrfToken::generate() : (string) ($_SESSION['_csrf_token'] ?? '');
        return '<div class="nb" data-notify-bell'
            . ' data-endpoint="../actions/process_notifications.php"'
            . ' data-page="notifications.php"'
            . ' data-csrf="' . $e($token) . '"'
            . ' data-user="' . $e($_SESSION['username']) . '">'
            . '<button type="button" class="nb-btn" id="nbButton" aria-haspopup="true" aria-expanded="false"'
            . ' aria-controls="nbPanel" aria-label="Alerts" title="Alerts">'
            . '<span class="nb-label">Alerts</span>'
            . '<span class="nb-badge" id="nbBadge" hidden></span>'
            . '</button>'
            . '<div class="nb-panel" id="nbPanel" role="dialog" aria-modal="false" aria-labelledby="nbTitle" tabindex="-1" hidden>'
            . '<div class="nb-panel__head">'
            . '<h2 class="nb-panel__title" id="nbTitle">Notifications</h2>'
            . '<button type="button" class="nb-link" id="nbMarkAll" disabled>Mark all read</button>'
            . '</div>'
            . '<div class="nb-panel__body" id="nbList" aria-live="polite"><p class="nb-state">Loading…</p></div>'
            . '<div class="nb-panel__foot"><a class="nb-viewall" href="notifications.php">View all notifications</a></div>'
            . '</div>'
            . '</div>';
    }
}
