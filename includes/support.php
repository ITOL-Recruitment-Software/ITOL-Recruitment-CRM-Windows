<?php
/**
 * Support tickets: whitelists, labels and input validation.
 *
 * Used by pages/support.php and actions/process_support.php. The validation
 * functions are pure (no database, no session) so tests/support/support_test.php
 * can check them directly.
 *
 * Tables: support_tickets and support_ticket_replies, created by
 * database/migrations/2026_12_22_departments_support_audit.sql.
 */

declare(strict_types=1);

if (!function_exists('support_categories')) {

    define('SUPPORT_SUBJECT_MIN', 3);
    define('SUPPORT_SUBJECT_MAX', 150);
    define('SUPPORT_MESSAGE_MIN', 10);
    define('SUPPORT_MESSAGE_MAX', 5000);
    define('SUPPORT_REPLY_MAX', 5000);
    define('SUPPORT_PAGE_URL_MAX', 255);

    /** Message shown when the migration has not been run on this database. */
    define('SUPPORT_NOT_SET_UP', "Support tickets aren't set up yet — ask an admin to run the database update.");

    /** category key => label */
    function support_categories(): array
    {
        return [
            'technical' => 'Technical issue',
            'account'   => 'Account or login',
            'bug'       => "Something isn't working",
            'data'      => 'Contacts or data',
            'feature'   => 'Feature request',
            'other'     => 'Other',
        ];
    }

    /** priority key => label */
    function support_priorities(): array
    {
        return [
            'low'    => 'Low',
            'normal' => 'Normal',
            'high'   => 'High',
            'urgent' => 'Urgent',
        ];
    }

    /** status key => label */
    function support_statuses(): array
    {
        return [
            'open'        => 'Open',
            'in_progress' => 'In progress',
            'resolved'    => 'Resolved',
            'closed'      => 'Closed',
        ];
    }

    function support_label(array $map, ?string $key): string
    {
        $key = (string) $key;
        return $map[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /** Length in characters (not bytes), so accents and emoji count once. */
    function support_strlen(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }

    /** Trim and normalise line endings. Non-strings become ''. */
    function support_clean_text($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        return trim(str_replace(["\r\n", "\r"], "\n", $value));
    }

    function support_is_boss(?string $role): bool
    {
        return strtolower(trim((string) $role)) === 'boss';
    }

    /**
     * Validate a new ticket.
     * @return array{errors: array<string,string>, values: array<string,?string>}
     *   errors is keyed by field name (subject, category, priority, message).
     */
    function support_validate_ticket(array $input): array
    {
        $errors = [];

        $subject  = support_clean_text($input['subject'] ?? '');
        $subject  = preg_replace('/\s+/u', ' ', $subject) ?? $subject; // one line
        $category = support_clean_text($input['category'] ?? '');
        $priority = support_clean_text($input['priority'] ?? '');
        $message  = support_clean_text($input['message'] ?? '');
        $pageUrl  = support_clean_text($input['page_url'] ?? '');

        $len = support_strlen($subject);
        if ($len < SUPPORT_SUBJECT_MIN) {
            $errors['subject'] = 'Enter a subject of at least ' . SUPPORT_SUBJECT_MIN . ' characters.';
        } elseif ($len > SUPPORT_SUBJECT_MAX) {
            $errors['subject'] = 'Keep the subject to ' . SUPPORT_SUBJECT_MAX . ' characters or fewer.';
        }

        if (!array_key_exists($category, support_categories())) {
            $errors['category'] = 'Choose a category.';
        }

        if ($priority === '') {
            $priority = 'normal';
        }
        if (!array_key_exists($priority, support_priorities())) {
            $errors['priority'] = 'Choose a priority.';
        }

        $len = support_strlen($message);
        if ($len < SUPPORT_MESSAGE_MIN) {
            $errors['message'] = 'Describe the problem in at least ' . SUPPORT_MESSAGE_MIN . ' characters.';
        } elseif ($len > SUPPORT_MESSAGE_MAX) {
            $errors['message'] = 'Keep the message to ' . SUPPORT_MESSAGE_MAX . ' characters or fewer.';
        }

        // Optional: the page the user came from. Only keep a plain path or http(s) URL.
        if ($pageUrl !== '') {
            if (support_strlen($pageUrl) > SUPPORT_PAGE_URL_MAX
                || !preg_match('#^(https?://|/)[^\s<>"\']*$#i', $pageUrl)) {
                $pageUrl = '';
            }
        }

        return [
            'errors' => $errors,
            'values' => [
                'subject'  => $subject,
                'category' => $category,
                'priority' => $priority,
                'message'  => $message,
                'page_url' => $pageUrl === '' ? null : $pageUrl,
            ],
        ];
    }

    /** Validate a reply. Returns null when fine, otherwise the error message. */
    function support_validate_reply($message): ?string
    {
        $message = support_clean_text($message);
        $len = support_strlen($message);
        if ($len < 1) {
            return 'Write a reply first.';
        }
        if ($len > SUPPORT_REPLY_MAX) {
            return 'Keep the reply to ' . SUPPORT_REPLY_MAX . ' characters or fewer.';
        }
        return null;
    }

    function support_valid_status($status): bool
    {
        return is_string($status) && array_key_exists($status, support_statuses());
    }

    /** A positive ticket id from input, or 0. */
    function support_ticket_id($value): int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', trim($value))) {
            $id = (int) trim($value);
            return $id <= 2147483647 ? $id : 0;
        }
        return 0;
    }

    /** True when this user may read and reply to the ticket. */
    function support_can_access(string $username, ?string $role, string $ticketOwner): bool
    {
        return support_is_boss($role) || ($username !== '' && hash_equals($ticketOwner, $username));
    }

    /**
     * The status a ticket should have after someone replies.
     * - A boss's reply never changes the status (they set it with the status select).
     * - When the ticket's owner (not a boss) replies to a resolved or closed
     *   ticket, it reopens as 'open' so the bosses see it again.
     */
    function support_status_after_reply(string $currentStatus, ?string $replierRole): string
    {
        if (!support_is_boss($replierRole) && in_array($currentStatus, ['resolved', 'closed'], true)) {
            return 'open';
        }
        return $currentStatus;
    }

    /**
     * Inbox filters from query/post input, cleaned to whitelisted values.
     * @return array{status: string, category: string, q: string}
     *   status is a status key, 'active' (open + in progress) or 'all'.
     */
    function support_inbox_filters(array $input): array
    {
        $status = is_string($input['status'] ?? null) ? $input['status'] : 'active';
        if ($status !== 'all' && $status !== 'active' && !support_valid_status($status)) {
            $status = 'active';
        }
        $category = is_string($input['category'] ?? null) ? $input['category'] : '';
        if (!array_key_exists($category, support_categories())) {
            $category = '';
        }
        $q = support_clean_text($input['q'] ?? '');
        $q = preg_replace('/\s+/u', ' ', $q) ?? '';
        if (support_strlen($q) > 100) {
            $q = function_exists('mb_substr') ? mb_substr($q, 0, 100, 'UTF-8') : substr($q, 0, 100);
        }
        return ['status' => $status, 'category' => $category, 'q' => $q];
    }

    /* ── Database helpers (need the tables; see support_schema_ready) ── */

    /**
     * True when both tables exist with every column the page uses. An older
     * Contact Support form created a smaller support_tickets table; until
     * database/migrations/2026_12_23_upgrade_old_support_tickets.sql runs on
     * it, the page shows "not set up" instead of failing.
     */
    function support_schema_ready(mysqli $conn): bool
    {
        if (!crm_table_exists($conn, 'support_tickets') || !crm_table_exists($conn, 'support_ticket_replies')) {
            return false;
        }
        foreach (['id', 'username', 'subject', 'category', 'priority', 'message', 'status', 'page_url', 'created_at', 'updated_at'] as $col) {
            if (!crm_column_exists($conn, 'support_tickets', $col)) {
                return false;
            }
        }
        return true;
    }

    /** One ticket row (with the owner's role), or null. */
    function support_fetch_ticket(mysqli $conn, int $id): ?array
    {
        $stmt = $conn->prepare(
            'SELECT t.id, t.username, t.subject, t.category, t.priority, t.message, t.status,
                    t.page_url, t.created_at, t.updated_at
               FROM support_tickets t WHERE t.id = ?'
        );
        if (!$stmt) {
            throw new RuntimeException('prepare failed');
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        return $row;
    }

    function support_fetch_replies(mysqli $conn, int $ticketId): array
    {
        $stmt = $conn->prepare(
            'SELECT r.id, r.username, r.message, r.created_at, u.role
               FROM support_ticket_replies r
               LEFT JOIN users u ON u.username = r.username
              WHERE r.ticket_id = ?
              ORDER BY r.created_at ASC, r.id ASC'
        );
        if (!$stmt) {
            throw new RuntimeException('prepare failed');
        }
        $stmt->bind_param('i', $ticketId);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while ($r = $res->fetch_assoc()) {
            $out[] = [
                'id'         => (int) $r['id'],
                'username'   => (string) $r['username'],
                'message'    => (string) $r['message'],
                'created_at' => (string) $r['created_at'],
                'is_boss'    => support_is_boss($r['role'] ?? null),
            ];
        }
        $stmt->close();
        return $out;
    }

    /** Ticket as sent to the browser. */
    function support_ticket_out(array $t, int $replyCount = 0): array
    {
        return [
            'id'             => (int) $t['id'],
            'username'       => (string) $t['username'],
            'subject'        => (string) $t['subject'],
            'category'       => (string) $t['category'],
            'category_label' => support_label(support_categories(), $t['category']),
            'priority'       => (string) $t['priority'],
            'priority_label' => support_label(support_priorities(), $t['priority']),
            'status'         => (string) $t['status'],
            'status_label'   => support_label(support_statuses(), $t['status']),
            'message'        => array_key_exists('message', $t) ? (string) $t['message'] : null,
            'page_url'       => isset($t['page_url']) ? (string) $t['page_url'] : null,
            'created_at'     => (string) $t['created_at'],
            'updated_at'     => (string) $t['updated_at'],
            'reply_count'    => (int) ($t['reply_count'] ?? $replyCount),
        ];
    }

    /**
     * List tickets. Boss: every ticket, filtered. Others: their own.
     * @return array{tickets: array, counts: array<string,int>}
     */
    function support_list(mysqli $conn, string $username, bool $isBoss, array $filters): array
    {
        $where = [];
        $types = '';
        $params = [];

        if (!$isBoss) {
            $where[] = 't.username = ?';
            $types .= 's';
            $params[] = $username;
        } else {
            if ($filters['category'] !== '') {
                $where[] = 't.category = ?';
                $types .= 's';
                $params[] = $filters['category'];
            }
            if ($filters['q'] !== '') {
                $where[] = '(t.subject LIKE ? OR t.username LIKE ?)';
                $types .= 'ss';
                $like = support_like($filters['q']);
                $params[] = $like;
                $params[] = $like;
            }
        }

        // Counts per status, for the inbox tabs (same filters, any status).
        $counts = ['open' => 0, 'in_progress' => 0, 'resolved' => 0, 'closed' => 0];
        $sql = 'SELECT t.status, COUNT(*) AS n FROM support_tickets t'
             . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
             . ' GROUP BY t.status';
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('prepare failed');
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $counts[(string) $r['status']] = (int) $r['n'];
        }
        $stmt->close();
        $counts['active'] = $counts['open'] + $counts['in_progress'];
        $counts['all'] = array_sum(array_intersect_key($counts, support_statuses()));

        if ($isBoss) {
            if ($filters['status'] === 'active') {
                $where[] = "t.status IN ('open','in_progress')";
            } elseif ($filters['status'] !== 'all') {
                $where[] = 't.status = ?';
                $types .= 's';
                $params[] = $filters['status'];
            }
        }

        $sql = "SELECT t.id, t.username, t.subject, t.category, t.priority, t.status,
                       t.created_at, t.updated_at,
                       (SELECT COUNT(*) FROM support_ticket_replies r WHERE r.ticket_id = t.id) AS reply_count
                  FROM support_tickets t"
             . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
             . ($isBoss
                    // Inbox: what needs doing first.
                    ? " ORDER BY FIELD(t.status, 'open', 'in_progress', 'resolved', 'closed'),
                                 FIELD(t.priority, 'urgent', 'high', 'normal', 'low'),
                                 t.updated_at DESC, t.id DESC"
                    // My tickets: most recently active first.
                    : ' ORDER BY t.updated_at DESC, t.id DESC')
             . ' LIMIT 200';
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('prepare failed');
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $tickets = [];
        while ($r = $res->fetch_assoc()) {
            $tickets[] = support_ticket_out($r);
        }
        $stmt->close();

        return ['tickets' => $tickets, 'counts' => $counts];
    }

    /** The ticket and its replies, for the detail popup. */
    function support_detail(mysqli $conn, array $ticket): array
    {
        $replies = support_fetch_replies($conn, (int) $ticket['id']);
        $attachments = [];
        if (function_exists('sa_list') && isset($ticket['id'])) {
            try {
                $attachments = sa_list($conn, (int) $ticket['id']);
            } catch (Throwable $e) {
                error_log('support: attachments: ' . $e->getMessage());
            }
        }
        return [
            'success'     => true,
            'ticket'      => support_ticket_out($ticket, count($replies)),
            'replies'     => $replies,
            'attachments' => $attachments,
        ];
    }

    /** Escape a search term for SQL LIKE (with the default \ escape). */
    function support_like(string $term): string
    {
        return '%' . addcslashes($term, '\\%_') . '%';
    }
}
