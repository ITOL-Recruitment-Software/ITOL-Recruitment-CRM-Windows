<?php
/**
 * Team tasks: whitelists, labels, validation, permission rules, due-date
 * buckets and sorting, plus the database queries.
 *
 * Used by pages/tasks.php and actions/process_tasks.php (and available to the
 * dashboard and Calendar). Everything above the "Database helpers" line is
 * pure (no database, no session) so tests/tasks/tasks_test.php can check it.
 *
 * Table: tasks, created by database/migrations/2026_12_24_tasks.sql.
 *
 * Who can do what:
 *  - Everyone has their own list and can add tasks to it.
 *  - A boss (role 'boss') sees every task and can give tasks to any active user.
 *  - Everyone else sees, edits, completes and deletes only the tasks assigned
 *    to them, and can only assign to themselves.
 *  - A task can be linked to a student (contact). Staff may only link their own
 *    students (contacts.assigned_user = their username); bosses any student.
 */

declare(strict_types=1);

if (!function_exists('tasks_priorities')) {

    define('TASKS_TITLE_MAX', 200);
    define('TASKS_NOTES_MAX', 5000);
    define('TASKS_SEARCH_MAX', 100);
    define('TASKS_LIST_LIMIT', 300);

    /** Message shown when the migration has not been run on this database. */
    define('TASKS_NOT_SET_UP', "Tasks aren't set up yet — ask an admin to run the database update.");

    /** Message shown when an older tasks table with a different layout is in the way. */
    define('TASKS_OLD_TABLE', "The tasks table in the database is an older version — ask an admin to run database/migrations/2026_12_27_tasks_repair.sql.");

    /** priority key => label, lowest first */
    function tasks_priorities(): array
    {
        return [
            'low'    => 'Low',
            'normal' => 'Normal',
            'high'   => 'High',
            'urgent' => 'Urgent',
        ];
    }

    /** status key => label */
    function tasks_statuses(): array
    {
        return [
            'todo'        => 'To do',
            'in_progress' => 'In progress',
            'done'        => 'Done',
        ];
    }

    /** due bucket key => label, in the order they are shown */
    function tasks_buckets(): array
    {
        return [
            'overdue' => 'Overdue',
            'today'   => 'Today',
            'week'    => 'This week',
            'later'   => 'Later',
            'none'    => 'No due date',
        ];
    }

    /** sort key => label */
    function tasks_sorts(): array
    {
        return [
            'due'      => 'Due date',
            'priority' => 'Priority',
            'newest'   => 'Newest first',
        ];
    }

    /** view key => label */
    function tasks_views(bool $isBoss): array
    {
        return $isBoss
            ? ['mine' => 'My tasks', 'all' => 'All tasks', 'done' => 'Done']
            : ['mine' => 'My tasks', 'done' => 'Done'];
    }

    function tasks_label(array $map, ?string $key): string
    {
        $key = (string) $key;
        return $map[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /** Higher = more important. Unknown priorities count as normal. */
    function tasks_priority_rank(?string $priority): int
    {
        $rank = ['low' => 0, 'normal' => 1, 'high' => 2, 'urgent' => 3];
        return $rank[(string) $priority] ?? 1;
    }

    /** Length in characters (not bytes). */
    function tasks_strlen(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }

    /** Trim and normalise line endings. Non-strings become ''. */
    function tasks_clean_text($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        return trim(str_replace(["\r\n", "\r"], "\n", $value));
    }

    function tasks_is_boss(?string $role): bool
    {
        return strtolower(trim((string) $role)) === 'boss';
    }

    /** A positive id from input (int or digit string), or 0. */
    function tasks_id($value): int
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

    /** 'YYYY-MM-DD' that is a real calendar date, or null. */
    function tasks_parse_date($value): ?string
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $m)) {
            return null;
        }
        $y = (int) $m[1];
        if ($y < 2000 || $y > 2100 || !checkdate((int) $m[2], (int) $m[3], $y)) {
            return null;
        }
        return $m[0];
    }

    /** A username-shaped string (same characters the users table holds), or ''. */
    function tasks_clean_username($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        return ($value !== '' && strlen($value) <= 50 && preg_match('/^[^\s<>"\'\\\\](?:[^\t\r\n\x00-\x1f<>"\'\\\\]*[^\s<>"\'\\\\])?$/u', $value)) ? $value : '';
    }

    /**
     * Validate a task from the New / Edit popup.
     * Missing assignee means "me" ($username). The permission checks (may this
     * user assign to that person, link that student) are separate: see
     * tasks_can_assign() and tasks_can_link_contact().
     *
     * @return array{errors: array<string,string>, values: array}
     *   errors is keyed by field: title, notes, assigned_to, contact_id, due_date, priority.
     */
    function tasks_validate(array $input, string $username): array
    {
        $errors = [];

        $title = tasks_clean_text($input['title'] ?? '');
        $title = preg_replace('/\s+/u', ' ', $title) ?? $title; // one line
        $len = tasks_strlen($title);
        if ($len < 1) {
            $errors['title'] = 'Give the task a title.';
        } elseif ($len > TASKS_TITLE_MAX) {
            $errors['title'] = 'Keep the title to ' . TASKS_TITLE_MAX . ' characters or fewer.';
        }

        $notes = tasks_clean_text($input['notes'] ?? '');
        if (tasks_strlen($notes) > TASKS_NOTES_MAX) {
            $errors['notes'] = 'Keep the notes to ' . TASKS_NOTES_MAX . ' characters or fewer.';
        }

        $rawAssignee = $input['assigned_to'] ?? '';
        if ($rawAssignee === '' || $rawAssignee === null) {
            $assignee = $username;
        } else {
            $assignee = tasks_clean_username($rawAssignee);
            if ($assignee === '') {
                $errors['assigned_to'] = 'Choose who the task is for.';
            }
        }

        $contactId = null;
        $rawContact = $input['contact_id'] ?? '';
        if ($rawContact !== '' && $rawContact !== null && $rawContact !== '0') {
            $contactId = tasks_id($rawContact);
            if ($contactId === 0) {
                $contactId = null;
                $errors['contact_id'] = 'Choose a student from the list.';
            }
        }

        $due = null;
        $rawDue = $input['due_date'] ?? '';
        if (is_string($rawDue) && trim($rawDue) !== '') {
            $due = tasks_parse_date($rawDue);
            if ($due === null) {
                $errors['due_date'] = 'Enter a valid date.';
            }
        } elseif (!is_string($rawDue) && $rawDue !== null) {
            $errors['due_date'] = 'Enter a valid date.';
        }

        $priority = $input['priority'] ?? '';
        if ($priority === '' || $priority === null) {
            $priority = 'normal';
        }
        if (!is_string($priority) || !array_key_exists($priority, tasks_priorities())) {
            $errors['priority'] = 'Choose a priority.';
            $priority = 'normal';
        }

        return [
            'errors' => $errors,
            'values' => [
                'title'       => $title,
                'notes'       => $notes === '' ? null : $notes,
                'assigned_to' => $assignee,
                'contact_id'  => $contactId,
                'due_date'    => $due,
                'priority'    => $priority,
            ],
        ];
    }

    function tasks_valid_status($status): bool
    {
        return is_string($status) && array_key_exists($status, tasks_statuses());
    }

    /* ── Permission rules ── */

    /** May this user see and change (edit, complete, delete) a task assigned to $assignedTo? */
    function tasks_can_manage(string $username, ?string $role, string $assignedTo): bool
    {
        return tasks_is_boss($role) || ($username !== '' && hash_equals($assignedTo, $username));
    }

    /** May this user give a task to $assignee? (Whether $assignee is an active user is checked in the database.) */
    function tasks_can_assign(string $username, ?string $role, string $assignee): bool
    {
        if ($assignee === '' || $username === '') {
            return false;
        }
        return tasks_is_boss($role) || hash_equals($assignee, $username);
    }

    /** May this user link a student whose contacts.assigned_user is $contactOwner? */
    function tasks_can_link_contact(string $username, ?string $role, ?string $contactOwner): bool
    {
        if ($username === '') {
            return false;
        }
        return tasks_is_boss($role) || ($contactOwner !== null && hash_equals((string) $contactOwner, $username));
    }

    /**
     * completed_at after a status change: stamped when a task becomes done,
     * kept if it was already done, cleared when it is reopened.
     */
    function tasks_completed_at(string $newStatus, string $oldStatus, ?string $oldCompletedAt, string $now): ?string
    {
        if ($newStatus !== 'done') {
            return null;
        }
        if ($oldStatus === 'done' && $oldCompletedAt !== null && $oldCompletedAt !== '') {
            return $oldCompletedAt;
        }
        return $now;
    }

    /* ── Dates, buckets and sorting ── */

    /** Monday and Sunday (Y-m-d) of the week containing $today. */
    function tasks_week_range(string $today): array
    {
        $d = new DateTimeImmutable($today);
        $monday = $d->modify('-' . ((int) $d->format('N') - 1) . ' days');
        return [$monday->format('Y-m-d'), $monday->modify('+6 days')->format('Y-m-d')];
    }

    /**
     * Which group an open task goes in.
     * overdue: before today · today · week: after today up to Sunday ·
     * later: after this week · none: no due date.
     */
    function tasks_due_bucket(?string $due, string $today): string
    {
        if ($due === null || $due === '') {
            return 'none';
        }
        $due = substr($due, 0, 10);
        if ($due < $today) {
            return 'overdue';
        }
        if ($due === $today) {
            return 'today';
        }
        [, $sunday] = tasks_week_range($today);
        return $due <= $sunday ? 'week' : 'later';
    }

    /** Group for a finished task, by when it was completed. */
    function tasks_done_bucket(?string $completedAt, string $today): string
    {
        $day = substr((string) $completedAt, 0, 10);
        if ($day === $today) {
            return 'done_today';
        }
        [$monday] = tasks_week_range($today);
        return ($day !== '' && $day >= $monday) ? 'done_week' : 'done_earlier';
    }

    function tasks_done_buckets(): array
    {
        return [
            'done_today'   => 'Completed today',
            'done_week'    => 'Earlier this week',
            'done_earlier' => 'Before this week',
        ];
    }

    /** Short due label: "Today", "Tomorrow", "Yesterday", "3 days overdue", "Fri 25 Dec", "4 Jan 2027". */
    function tasks_due_label(?string $due, string $today): string
    {
        if ($due === null || $due === '') {
            return 'No date';
        }
        $d = new DateTimeImmutable(substr($due, 0, 10));
        $t = new DateTimeImmutable($today);
        $days = (int) $t->diff($d)->format('%r%a');
        if ($days === 0) {
            return 'Today';
        }
        if ($days === 1) {
            return 'Tomorrow';
        }
        if ($days === -1) {
            return 'Yesterday';
        }
        if ($days < 0) {
            return (-$days) . ' days overdue';
        }
        if ($days < 7) {
            return $d->format('D j M');
        }
        return $d->format('Y') === $t->format('Y') ? $d->format('j M') : $d->format('j M Y');
    }

    /**
     * Sort tasks (arrays with due_date, priority, created_at, id).
     *  due:      soonest first, no date last, then most important, then oldest
     *  priority: most important first, then soonest
     *  newest:   most recently added first
     */
    function tasks_sort(array $tasks, string $sort): array
    {
        $dueKey = static fn(array $t): string => ($t['due_date'] ?? null) ? substr((string) $t['due_date'], 0, 10) : '9999-12-31';
        usort($tasks, static function (array $a, array $b) use ($sort, $dueKey): int {
            $byDue  = strcmp($dueKey($a), $dueKey($b));
            $byPrio = tasks_priority_rank($b['priority'] ?? null) <=> tasks_priority_rank($a['priority'] ?? null);
            $byNew  = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
            $byId   = (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0);
            if ($sort === 'priority') {
                return $byPrio ?: ($byDue ?: $byId);
            }
            if ($sort === 'newest') {
                return $byNew ?: -$byId;
            }
            return $byDue ?: ($byPrio ?: $byId);
        });
        return $tasks;
    }

    /**
     * List filters from input, cleaned to whitelisted values.
     * @return array{view: string, assignee: string, priority: string, q: string, sort: string}
     */
    function tasks_filters(array $input, bool $isBoss): array
    {
        $view = is_string($input['view'] ?? null) ? $input['view'] : 'mine';
        if (!array_key_exists($view, tasks_views($isBoss))) {
            $view = 'mine';
        }
        $assignee = $isBoss && $view !== 'mine' ? tasks_clean_username($input['assignee'] ?? '') : '';
        $priority = is_string($input['priority'] ?? null) && array_key_exists($input['priority'], tasks_priorities())
            ? $input['priority'] : '';
        $q = tasks_clean_text($input['q'] ?? '');
        $q = preg_replace('/\s+/u', ' ', $q) ?? '';
        if (tasks_strlen($q) > TASKS_SEARCH_MAX) {
            $q = function_exists('mb_substr') ? mb_substr($q, 0, TASKS_SEARCH_MAX, 'UTF-8') : substr($q, 0, TASKS_SEARCH_MAX);
        }
        $sort = is_string($input['sort'] ?? null) && array_key_exists($input['sort'], tasks_sorts()) ? $input['sort'] : 'due';
        return ['view' => $view, 'assignee' => $assignee, 'priority' => $priority, 'q' => $q, 'sort' => $sort];
    }

    /** Escape a search term for SQL LIKE (with the default \ escape). */
    function tasks_like(string $term): string
    {
        return '%' . addcslashes($term, '\\%_') . '%';
    }

    /** "Amira Khan", or "Student #4" when the name is blank. */
    function tasks_contact_name(?string $name, ?string $surname, int $id): string
    {
        $full = trim(trim((string) $name) . ' ' . trim((string) $surname));
        return $full !== '' ? $full : 'Student #' . $id;
    }

    /** Task row (from tasks_select_sql) as sent to the browser. */
    function tasks_out(array $t, string $today): array
    {
        $status = (string) $t['status'];
        $contactId = isset($t['contact_id']) ? (int) $t['contact_id'] : 0;
        $due = isset($t['due_date']) && $t['due_date'] !== '' ? substr((string) $t['due_date'], 0, 10) : null;
        return [
            'id'             => (int) $t['id'],
            'title'          => (string) $t['title'],
            'notes'          => (string) ($t['notes'] ?? ''),
            'assigned_to'    => (string) $t['assigned_to'],
            'created_by'     => (string) $t['created_by'],
            'contact'        => $contactId > 0 && array_key_exists('c_id', $t) && $t['c_id'] !== null
                ? [
                    'id'         => $contactId,
                    'name'       => tasks_contact_name($t['c_name'] ?? null, $t['c_surname'] ?? null, $contactId),
                    'profile_id' => (string) ($t['c_profile_id'] ?? ''),
                ]
                : null,
            'due_date'       => $due,
            'due_label'      => tasks_due_label($due, $today),
            'priority'       => (string) $t['priority'],
            'priority_label' => tasks_label(tasks_priorities(), (string) $t['priority']),
            'status'         => $status,
            'status_label'   => tasks_label(tasks_statuses(), $status),
            'completed_at'   => isset($t['completed_at']) ? (string) $t['completed_at'] : null,
            'created_at'     => (string) $t['created_at'],
            'bucket'         => $status === 'done'
                ? tasks_done_bucket($t['completed_at'] ?? null, $today)
                : tasks_due_bucket($due, $today),
        ];
    }

    /* ── Database helpers (need the tasks table; see crm_table_exists) ── */

    function tasks_ready(mysqli $conn): bool
    {
        return function_exists('crm_tasks_ready') && crm_tasks_ready($conn);
    }

    function tasks_today(): string
    {
        return date('Y-m-d');
    }

    /** @param list<mixed> $params */
    function tasks_query(mysqli $conn, string $sql, string $types = '', array $params = []): array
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

    /** @param list<mixed> $params */
    function tasks_exec(mysqli $conn, string $sql, string $types, array $params): int
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('prepare failed');
        }
        $stmt->bind_param($types, ...$params);
        if (!$stmt->execute()) {
            throw new RuntimeException('write failed');
        }
        $id = (int) $stmt->insert_id;
        $stmt->close();
        return $id;
    }

    function tasks_select_sql(): string
    {
        return 'SELECT t.id, t.title, t.notes, t.assigned_to, t.created_by, t.contact_id, t.due_date,
                       t.priority, t.status, t.completed_at, t.created_at, t.updated_at,
                       c.id AS c_id, c.name AS c_name, c.surname AS c_surname, c.profile_id AS c_profile_id
                  FROM tasks t
                  LEFT JOIN contacts c ON c.id = t.contact_id';
    }

    function tasks_fetch(mysqli $conn, int $id): ?array
    {
        $rows = tasks_query($conn, tasks_select_sql() . ' WHERE t.id = ?', 'i', [$id]);
        return $rows[0] ?? null;
    }

    /** The user's role from the users table ('' when not found). */
    function tasks_user_role(mysqli $conn, string $username): ?string
    {
        $rows = tasks_query($conn, 'SELECT role FROM users WHERE username = ?', 's', [$username]);
        return $rows ? (string) ($rows[0]['role'] ?? '') : null;
    }

    /** Active users a boss can assign to: [{username, role}]. */
    function tasks_assignable_users(mysqli $conn): array
    {
        $rows = tasks_query(
            $conn,
            "SELECT username, role FROM users
              WHERE COALESCE(active, 1) = 1 AND username IS NOT NULL AND username <> ''
              ORDER BY username"
        );
        return array_map(static fn(array $r): array => ['username' => (string) $r['username'], 'role' => (string) $r['role']], $rows);
    }

    function tasks_user_is_active(mysqli $conn, string $username): bool
    {
        $rows = tasks_query($conn, 'SELECT 1 FROM users WHERE username = ? AND COALESCE(active, 1) = 1', 's', [$username]);
        return (bool) $rows;
    }

    /** contacts row (id, name, surname, profile_id, assigned_user) or null. */
    function tasks_fetch_contact(mysqli $conn, int $id): ?array
    {
        $rows = tasks_query($conn, 'SELECT id, name, surname, profile_id, assigned_user FROM contacts WHERE id = ?', 'i', [$id]);
        return $rows[0] ?? null;
    }

    /** Contact as sent to the browser, or null when this user may not link it. */
    function tasks_linkable_contact(mysqli $conn, int $id, string $username, ?string $role): ?array
    {
        $c = tasks_fetch_contact($conn, $id);
        if (!$c || !tasks_can_link_contact($username, $role, $c['assigned_user'] ?? null)) {
            return null;
        }
        return [
            'id'         => (int) $c['id'],
            'name'       => tasks_contact_name($c['name'] ?? null, $c['surname'] ?? null, (int) $c['id']),
            'profile_id' => (string) ($c['profile_id'] ?? ''),
        ];
    }

    /** Up to 10 students this user may link, matching name, surname or profile ID. */
    function tasks_search_contacts(mysqli $conn, string $username, ?string $role, string $q): array
    {
        $where = [];
        $types = '';
        $params = [];
        if (!tasks_is_boss($role)) {
            $where[] = 'assigned_user = ?';
            $types .= 's';
            $params[] = $username;
        }
        if ($q !== '') {
            $where[] = "(name LIKE ? OR surname LIKE ? OR CONCAT_WS(' ', name, surname) LIKE ? OR profile_id LIKE ?)";
            $like = tasks_like($q);
            $types .= 'ssss';
            array_push($params, $like, $like, $like, $like);
        }
        $rows = tasks_query(
            $conn,
            'SELECT id, name, surname, profile_id FROM contacts'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY name, surname, id LIMIT 10',
            $types,
            $params
        );
        return array_map(static fn(array $c): array => [
            'id'         => (int) $c['id'],
            'name'       => tasks_contact_name($c['name'] ?? null, $c['surname'] ?? null, (int) $c['id']),
            'profile_id' => (string) ($c['profile_id'] ?? ''),
        ], $rows);
    }

    /**
     * Tasks for the page, plus the summary counts and tab counts.
     * Staff: only tasks assigned to them, whatever the filters say.
     * @return array{tasks: array, summary: array<string,int>, counts: array<string,int>, today: string}
     */
    function tasks_list(mysqli $conn, string $username, bool $isBoss, array $filters, ?string $today = null): array
    {
        $today = $today ?? tasks_today();
        [$monday, $sunday] = tasks_week_range($today);
        $view = $filters['view'];

        // Who: my list, everyone (boss), or one person (boss filter).
        $scope = [];
        $scopeTypes = '';
        $scopeParams = [];
        if (!$isBoss || $view === 'mine') {
            $scope[] = 't.assigned_to = ?';
            $scopeTypes .= 's';
            $scopeParams[] = $username;
        } elseif ($filters['assignee'] !== '') {
            $scope[] = 't.assigned_to = ?';
            $scopeTypes .= 's';
            $scopeParams[] = $filters['assignee'];
        }

        // Summary cards for the people in view (ignores the search and priority filters).
        $summarySql = "SELECT
                SUM(t.status <> 'done' AND t.due_date < ?)                       AS overdue,
                SUM(t.status <> 'done' AND t.due_date = ?)                       AS today,
                SUM(t.status <> 'done' AND t.due_date > ? AND t.due_date <= ?)   AS week,
                SUM(t.status = 'done' AND t.completed_at >= ?)                   AS done_week
              FROM tasks t" . ($scope ? ' WHERE ' . implode(' AND ', $scope) : '');
        $row = tasks_query($conn, $summarySql, 'sssss' . $scopeTypes, array_merge([$today, $today, $today, $sunday, $monday . ' 00:00:00'], $scopeParams))[0] ?? [];
        $summary = [
            'overdue'   => (int) ($row['overdue'] ?? 0),
            'today'     => (int) ($row['today'] ?? 0),
            'week'      => (int) ($row['week'] ?? 0),
            'done_week' => (int) ($row['done_week'] ?? 0),
        ];

        // Tab counts: open tasks on my list, open tasks for everyone (boss), done.
        $countRow = tasks_query(
            $conn,
            "SELECT SUM(t.status <> 'done' AND t.assigned_to = ?) AS mine,
                    SUM(t.status <> 'done') AS open_all,
                    SUM(t.status = 'done' AND t.assigned_to = ?) AS done_mine,
                    SUM(t.status = 'done') AS done_all
               FROM tasks t" . ($isBoss ? '' : ' WHERE t.assigned_to = ?'),
            $isBoss ? 'ss' : 'sss',
            $isBoss ? [$username, $username] : [$username, $username, $username]
        )[0] ?? [];
        $counts = [
            'mine' => (int) ($countRow['mine'] ?? 0),
            'all'  => $isBoss ? (int) ($countRow['open_all'] ?? 0) : 0,
            'done' => $isBoss ? (int) ($countRow['done_all'] ?? 0) : (int) ($countRow['done_mine'] ?? 0),
        ];

        // The list itself.
        $where = $scope;
        $types = $scopeTypes;
        $params = $scopeParams;
        $where[] = $view === 'done' ? "t.status = 'done'" : "t.status <> 'done'";
        if ($filters['priority'] !== '') {
            $where[] = 't.priority = ?';
            $types .= 's';
            $params[] = $filters['priority'];
        }
        if ($filters['q'] !== '') {
            $like = tasks_like($filters['q']);
            $where[] = "(t.title LIKE ? OR t.notes LIKE ? OR c.name LIKE ? OR c.surname LIKE ?
                         OR CONCAT_WS(' ', c.name, c.surname) LIKE ? OR c.profile_id LIKE ?"
                     . ($isBoss ? ' OR t.assigned_to LIKE ?' : '') . ')';
            $n = $isBoss ? 7 : 6;
            $types .= str_repeat('s', $n);
            array_push($params, ...array_fill(0, $n, $like));
        }
        $sql = tasks_select_sql() . ' WHERE ' . implode(' AND ', $where)
             . ($view === 'done' ? ' ORDER BY t.completed_at DESC, t.id DESC' : ' ORDER BY t.due_date IS NULL, t.due_date, t.id')
             . ' LIMIT ' . TASKS_LIST_LIMIT;
        $rows = tasks_query($conn, $sql, $types, $params);
        if ($view !== 'done') {
            $rows = tasks_sort($rows, $filters['sort']);
        }
        $tasks = array_map(static fn(array $r): array => tasks_out($r, $today), $rows);

        return ['tasks' => $tasks, 'summary' => $summary, 'counts' => $counts, 'today' => $today];
    }
}
