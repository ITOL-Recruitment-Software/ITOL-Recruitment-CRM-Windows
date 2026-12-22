<?php
/**
 * Calendar helpers for pages/calendar.php.
 *
 * Pure functions (tested in tests/calendar/calendar_test.php):
 *   cal_event_types()             the five event types, in display order
 *   cal_parse_month / view / staff  validate the query string
 *   cal_month_grid('2026-12')     Monday-first weeks with leading/trailing days
 *   cal_event(...)                one normalised event {date,type,title,url,meta,tone}
 *   cal_deadline_tone / cal_task_tone
 *   cal_filter_types, cal_group_by_date, cal_count_by_type, cal_holiday_events
 *
 * Database:
 *   cal_load_events($conn, $from, $to, $user)   events between two dates; $user
 *   null = everyone (bosses), otherwise only that advisor's students and tasks.
 *
 * Event sources: bank holidays (includes/bank_holidays.php), student deadlines
 * (contacts.end_date, active and not placed), course starts (contacts.start_date),
 * placements (contacts.placement_date, placed), task due dates (tasks.due_date).
 */

if (!function_exists('cal_event_types')) {

    /** type => [label, icon, plural] in display order. */
    function cal_event_types(): array
    {
        return [
            'holiday'   => ['label' => 'Bank holiday', 'icon' => 'bi-flag',            'plural' => 'Bank holidays'],
            'deadline'  => ['label' => 'Deadline',     'icon' => 'bi-alarm',           'plural' => 'Deadlines'],
            'task'      => ['label' => 'Task due',     'icon' => 'bi-check2-square',   'plural' => 'Tasks due'],
            'start'     => ['label' => 'Start',        'icon' => 'bi-mortarboard',     'plural' => 'Starts'],
            'placement' => ['label' => 'Placement',    'icon' => 'bi-trophy',          'plural' => 'Placements'],
        ];
    }

    /** True for a real Y-m-d date. */
    function cal_is_date(?string $ymd): bool
    {
        if (!is_string($ymd) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** "YYYY-MM" from the query string, or the month of $today when missing/invalid/out of range. */
    function cal_parse_month($value, string $today): string
    {
        $fallback = substr($today, 0, 7);
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})$/', $value, $m)) {
            return $fallback;
        }
        $y = (int) $m[1];
        $mo = (int) $m[2];
        if ($mo < 1 || $mo > 12 || $y < 2000 || $y > 2100) {
            return $fallback;
        }
        return sprintf('%04d-%02d', $y, $mo);
    }

    /** 'month' or 'agenda'; null when not given or invalid (the page then picks a default). */
    function cal_parse_view($value): ?string
    {
        return in_array($value, ['month', 'agenda'], true) ? $value : null;
    }

    /** A plausible username from the query string, or '' (everyone). */
    function cal_parse_staff($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        // Same rule as tasks_clean_username(): spaces inside a name are fine
        // ("Darren van der velde"); the caller also checks it is a real user.
        return (strlen($value) <= 50
            && preg_match('/^[^\s<>"\'\\\\](?:[^\t\r\n\x00-\x1f<>"\'\\\\]*[^\s<>"\'\\\\])?$/u', $value)) ? $value : '';
    }

    /** "2026-12" moved by $delta months. */
    function cal_shift_month(string $ym, int $delta): string
    {
        $d = new DateTimeImmutable($ym . '-01');
        return $d->modify(($delta >= 0 ? '+' : '') . $delta . ' month')->format('Y-m');
    }

    /** "December 2026". */
    function cal_month_label(string $ym): string
    {
        return (new DateTimeImmutable($ym . '-01'))->format('F Y');
    }

    /**
     * Monday-first weeks covering the month, padded with the days of the
     * previous/next month. Each day: date, day (1-31), in_month, is_today, is_weekend.
     */
    function cal_month_grid(string $ym, string $today): array
    {
        $first = new DateTimeImmutable($ym . '-01');
        $lead = (int) $first->format('N') - 1;           // Monday = 0
        $start = $first->modify('-' . $lead . ' day');
        $last = $first->modify('last day of this month');
        $trail = 7 - (int) $last->format('N');            // Sunday = 0
        $end = $last->modify('+' . $trail . ' day');

        $weeks = [];
        $week = [];
        for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
            $ymd = $d->format('Y-m-d');
            $week[] = [
                'date'       => $ymd,
                'day'        => (int) $d->format('j'),
                'in_month'   => $d->format('Y-m') === $ym,
                'is_today'   => $ymd === $today,
                'is_weekend' => (int) $d->format('N') >= 6,
            ];
            if (count($week) === 7) {
                $weeks[] = $week;
                $week = [];
            }
        }
        return $weeks;
    }

    /** [first shown date, last shown date] of a month grid. */
    function cal_grid_range(array $weeks): array
    {
        if (!$weeks) {
            return ['', ''];
        }
        $lastWeek = $weeks[count($weeks) - 1];
        return [$weeks[0][0]['date'], $lastWeek[count($lastWeek) - 1]['date']];
    }

    /** Whole days from $today to $date (negative = in the past). */
    function cal_days_between(string $today, string $date): int
    {
        $a = new DateTimeImmutable($today);
        $b = new DateTimeImmutable($date);
        return (int) $a->diff($b)->format('%r%a');
    }

    /** overdue (past) | soon (0-7 days) | near (8-14) | later. */
    function cal_deadline_tone(string $date, string $today): string
    {
        $days = cal_days_between($today, $date);
        if ($days < 0) {
            return 'overdue';
        }
        if ($days <= 7) {
            return 'soon';
        }
        if ($days <= 14) {
            return 'near';
        }
        return 'later';
    }

    /** done | overdue | urgent (high/urgent priority) | normal. */
    function cal_task_tone(string $due, string $status, string $priority, string $today): string
    {
        if ($status === 'done') {
            return 'done';
        }
        if ($due < $today) {
            return 'overdue';
        }
        if (in_array($priority, ['high', 'urgent'], true)) {
            return 'urgent';
        }
        return 'normal';
    }

    /** One event, or null when the date or type is invalid. Text is trimmed to one line. */
    function cal_event(string $date, string $type, string $title, string $url = '', string $meta = '', string $tone = ''): ?array
    {
        if (!cal_is_date($date) || !isset(cal_event_types()[$type])) {
            return null;
        }
        $clean = static fn(string $s, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $s)), 0, $max);
        $title = $clean($title, 120);
        if ($title === '') {
            $title = cal_event_types()[$type]['label'];
        }
        // Only links inside the CRM (relative page links) are allowed.
        if ($url !== '' && !preg_match('/^[A-Za-z0-9_]+\.php(\?[A-Za-z0-9_=&%.-]*)?$/', $url)) {
            $url = '';
        }
        return [
            'date'  => $date,
            'type'  => $type,
            'title' => $title,
            'url'   => $url,
            'meta'  => $clean($meta, 160),
            'tone'  => preg_match('/^[a-z_]{0,20}$/', $tone) ? $tone : '',
        ];
    }

    /** Bank holidays between two dates as events. */
    function cal_holiday_events(array $holidays, string $from, string $to): array
    {
        $out = [];
        foreach ($holidays as $ymd => $name) {
            if ($ymd >= $from && $ymd <= $to && ($ev = cal_event((string) $ymd, 'holiday', (string) $name, '', 'England & Wales', 'holiday'))) {
                $out[] = $ev;
            }
        }
        return $out;
    }

    /** Only events whose type is in $types (unknown types ignored). */
    function cal_filter_types(array $events, array $types): array
    {
        $types = array_flip(array_intersect($types, array_keys(cal_event_types())));
        return array_values(array_filter($events, static fn($e) => isset($types[$e['type']])));
    }

    /** ['Y-m-d' => [events...]] by date, within a day ordered by type then title. */
    function cal_group_by_date(array $events): array
    {
        $order = array_flip(array_keys(cal_event_types()));
        usort($events, static function ($a, $b) use ($order) {
            return [$a['date'], $order[$a['type']] ?? 99, strtolower($a['title'])]
               <=> [$b['date'], $order[$b['type']] ?? 99, strtolower($b['title'])];
        });
        $out = [];
        foreach ($events as $e) {
            $out[$e['date']][] = $e;
        }
        return $out;
    }

    /** type => count for events between two dates (every type present, zero if none). */
    function cal_count_by_type(array $events, string $from, string $to): array
    {
        $out = array_fill_keys(array_keys(cal_event_types()), 0);
        foreach ($events as $e) {
            if ($e['date'] >= $from && $e['date'] <= $to && isset($out[$e['type']])) {
                $out[$e['type']]++;
            }
        }
        return $out;
    }

    /** Merge event lists, dropping exact duplicates (from overlapping ranges). */
    function cal_merge_events(array ...$lists): array
    {
        $seen = [];
        $out = [];
        foreach ($lists as $list) {
            foreach ($list as $e) {
                $k = $e['date'] . '|' . $e['type'] . '|' . $e['url'] . '|' . $e['title'];
                if (!isset($seen[$k])) {
                    $seen[$k] = true;
                    $out[] = $e;
                }
            }
        }
        return $out;
    }

    /* ── Database ─────────────────────────────────────────── */

    /** Rows from a prepared statement, [] on any failure. */
    function cal_fetch(mysqli $conn, string $sql, string $types, array $params): array
    {
        try {
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                return [];
            }
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            error_log('calendar: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Every event between $from and $to (Y-m-d, inclusive).
     * $user: null for everyone, else only contacts assigned to and tasks for that username.
     * Bank holidays are the same for everyone.
     */
    function cal_load_events(mysqli $conn, string $from, string $to, ?string $user, string $today, ?array $holidays = null): array
    {
        if (!cal_is_date($from) || !cal_is_date($to) || $from > $to) {
            return [];
        }
        $events = cal_holiday_events($holidays ?? (function_exists('crm_bank_holidays') ? crm_bank_holidays() : []), $from, $to);

        $userSql = $user === null ? '' : ' AND c.assigned_user = ?';
        $types = $user === null ? 'ss' : 'sss';
        $params = $user === null ? [$from, $to] : [$from, $to, $user];
        $name = static fn(array $r): string => trim(($r['name'] ?? '') . ' ' . ($r['surname'] ?? '')) ?: 'Student #' . (int) $r['id'];
        $metaFor = static function (array $r, string $extra = '') use ($user): string {
            $bits = [];
            if (!empty($r['course'])) {
                $bits[] = $r['course'];
            }
            if ($extra !== '') {
                $bits[] = $extra;
            }
            if ($user === null && !empty($r['assigned_user'])) {
                $bits[] = $r['assigned_user'];
            }
            return implode(' · ', $bits);
        };
        $cols = 'c.id, c.name, c.surname, c.course, c.assigned_user';

        // Deadlines: active students who aren't placed yet
        foreach (cal_fetch($conn,
            "SELECT $cols, c.end_date AS d FROM contacts c
              WHERE c.end_date BETWEEN ? AND ? AND c.active = 1
                AND (c.placed_transitioned IS NULL OR c.placed_transitioned <> 'Placed')$userSql
              ORDER BY c.end_date, c.id", $types, $params) as $r) {
            $tone = cal_deadline_tone($r['d'], $today);
            $days = cal_days_between($today, $r['d']);
            $left = $days < 0 ? abs($days) . ' day' . (abs($days) === 1 ? '' : 's') . ' overdue'
                  : ($days === 0 ? 'Due today' : $days . ' day' . ($days === 1 ? '' : 's') . ' left');
            if ($ev = cal_event($r['d'], 'deadline', $name($r), 'contact_preview.php?id=' . (int) $r['id'], $metaFor($r, $left), $tone)) {
                $events[] = $ev;
            }
        }

        // Course starts
        foreach (cal_fetch($conn,
            "SELECT $cols, c.start_date AS d FROM contacts c
              WHERE c.start_date BETWEEN ? AND ?$userSql
              ORDER BY c.start_date, c.id", $types, $params) as $r) {
            if ($ev = cal_event($r['d'], 'start', $name($r), 'contact_preview.php?id=' . (int) $r['id'], $metaFor($r), 'start')) {
                $events[] = $ev;
            }
        }

        // Placements
        foreach (cal_fetch($conn,
            "SELECT $cols, c.placement_date AS d, c.placed_company, c.placed_job_title FROM contacts c
              WHERE c.placement_date BETWEEN ? AND ? AND c.placed_transitioned = 'Placed'$userSql
              ORDER BY c.placement_date, c.id", $types, $params) as $r) {
            $job = trim(implode(' at ', array_filter([(string) ($r['placed_job_title'] ?? ''), (string) ($r['placed_company'] ?? '')])));
            $r['course'] = '';
            if ($ev = cal_event($r['d'], 'placement', $name($r), 'contact_preview.php?id=' . (int) $r['id'], $metaFor($r, $job), 'placement')) {
                $events[] = $ev;
            }
        }

        // Tasks
        if (function_exists('crm_tasks_ready') && crm_tasks_ready($conn)) {
            $taskUserSql = $user === null ? '' : ' AND t.assigned_to = ?';
            foreach (cal_fetch($conn,
                "SELECT t.id, t.title, t.due_date AS d, t.priority, t.status, t.assigned_to,
                        c.name, c.surname
                   FROM tasks t LEFT JOIN contacts c ON c.id = t.contact_id
                  WHERE t.due_date BETWEEN ? AND ?$taskUserSql
                  ORDER BY t.due_date, t.id", $types, $params) as $r) {
                $bits = [];
                $status = (string) $r['status'];
                $bits[] = ['todo' => 'To do', 'in_progress' => 'In progress', 'done' => 'Done'][$status] ?? ucfirst($status);
                if (in_array($r['priority'], ['high', 'urgent'], true)) {
                    $bits[] = ucfirst((string) $r['priority']);
                }
                $student = trim(($r['name'] ?? '') . ' ' . ($r['surname'] ?? ''));
                if ($student !== '') {
                    $bits[] = $student;
                }
                if ($user === null) {
                    $bits[] = (string) $r['assigned_to'];
                }
                $tone = cal_task_tone($r['d'], $status, (string) $r['priority'], $today);
                if ($ev = cal_event($r['d'], 'task', (string) $r['title'], 'tasks.php', implode(' · ', $bits), $tone)) {
                    $events[] = $ev;
                }
            }
        }

        return $events;
    }
}
