<?php
/**
 * Advisor streaks, badges and monthly targets.
 *
 * Everything is worked out from data the CRM already has (notes, tasks,
 * students); nothing existing is changed. Off until the boss turns it on in
 * Settings → Targets & badges. New tables, created when first needed (or by
 * database/migrations/2027_01_05_badges.sql):
 *
 *   badge_settings   name => value (enabled, team_visible, min_note_words, off)
 *   advisor_targets  username => monthly placement target
 *   advisor_badges   badges earned: username, badge, period ('' or 'YYYY-MM'), seen_at
 *
 * Streaks count working days only: weekends and bank holidays neither break
 * nor add to them. Today never breaks a streak (the day isn't over yet).
 */
declare(strict_types=1);

require_once __DIR__ . '/bank_holidays.php';

/** key => label, what it is for, artwork, whether it can be earned once or every month. */
const BADGE_DEFS = [
    'first_placement' => ['label' => 'First placement', 'desc' => 'Your first student placed.', 'img' => 'first-placement.svg', 'monthly' => false],
    'target_met'      => ['label' => 'Target met', 'desc' => 'Reached your monthly placement target.', 'img' => 'target-met.svg', 'monthly' => true],
    'quick_responder' => ['label' => 'Quick responder', 'desc' => '10 new students in a row contacted within 24 hours.', 'img' => 'quick-responder.svg', 'monthly' => false],
    'note_keeper_5'   => ['label' => 'Note keeper (bronze)', 'desc' => 'A notes streak of 5 working days.', 'img' => 'note-keeper-5.svg', 'monthly' => false],
    'note_keeper_20'  => ['label' => 'Note keeper (silver)', 'desc' => 'A notes streak of 20 working days.', 'img' => 'note-keeper-20.svg', 'monthly' => false],
    'note_keeper_50'  => ['label' => 'Note keeper (gold)', 'desc' => 'A notes streak of 50 working days.', 'img' => 'note-keeper-50.svg', 'monthly' => false],
    'clean_slate'     => ['label' => 'Clean slate', 'desc' => 'Every task due in a month done on time.', 'img' => 'clean-slate.svg', 'monthly' => true],
    'fast_placer'     => ['label' => 'Fast placer', 'desc' => 'A student placed within 60 days of their start date.', 'img' => 'fast-placer.svg', 'monthly' => false],
];
const BADGE_QUICK_RUN = 10;      // students in a row
const BADGE_QUICK_HOURS = 24;
const BADGE_FAST_DAYS = 60;
const BADGE_LOOKBACK_DAYS = 400; // how far back streaks are worked out
const BADGE_NOTE_WORDS = [0, 2, 3, 5, 10]; // "notes shorter than N words don't count" choices

// ── Pure helpers (no database) ───────────────────────────────────────────

/** Monday to Friday and not a bank holiday. */
function badge_is_working_day(string $date, array $holidays): bool
{
    $dow = (int) date('N', strtotime($date));
    return $dow <= 5 && !isset($holidays[$date]);
}

function badge_word_count(string $text): int
{
    $text = trim(strip_tags($text));
    return $text === '' ? 0 : count(preg_split('/\s+/u', $text) ?: []);
}

/**
 * Notes streak from the set of dates with a note ('Y-m-d' => true).
 * current: working days in a row up to today (today counts only once it has a note).
 * best: the longest run in the dates given.
 */
function badge_notes_streak(array $days, string $today, array $holidays): array
{
    $current = 0;
    $d = new DateTimeImmutable($today);
    $first = true;
    for ($i = 0; $i < BADGE_LOOKBACK_DAYS; $i++, $d = $d->modify('-1 day')) {
        $k = $d->format('Y-m-d');
        if (!badge_is_working_day($k, $holidays)) {
            continue;
        }
        if (isset($days[$k])) {
            $current++;
        } elseif (!$first) {
            break;
        }
        $first = false;
    }
    $best = 0;
    $run = 0;
    if ($days) {
        $start = new DateTimeImmutable(min(array_keys($days)));
        $end = new DateTimeImmutable($today);
        for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            if (!badge_is_working_day($k, $holidays)) {
                continue;
            }
            if (isset($days[$k])) {
                $best = max($best, ++$run);
            } elseif ($k !== $today) {
                $run = 0;
            }
        }
    }
    return ['current' => $current, 'best' => max($best, $current)];
}

/**
 * Follow-up streak from tasks per due date ('Y-m-d' => ['due' => n, 'on_time' => n]).
 * A working day with tasks due counts when every one was done on time; a day
 * with none due doesn't break the streak; today only counts once all are done.
 */
function badge_followup_streak(array $byDay, string $today, array $holidays): int
{
    $streak = 0;
    $d = new DateTimeImmutable($today);
    for ($i = 0; $i < BADGE_LOOKBACK_DAYS; $i++, $d = $d->modify('-1 day')) {
        $k = $d->format('Y-m-d');
        if (!badge_is_working_day($k, $holidays) || empty($byDay[$k]['due'])) {
            continue;
        }
        $ok = (int) $byDay[$k]['on_time'] >= (int) $byDay[$k]['due'];
        if ($ok) {
            $streak++;
        } elseif ($k !== $today) {
            break;
        }
    }
    return $streak;
}

/** Longest and latest run of true values (students contacted in time, oldest first). */
function badge_runs(array $flags): array
{
    $best = 0;
    $run = 0;
    foreach ($flags as $f) {
        $run = $f ? $run + 1 : 0;
        $best = max($best, $run);
    }
    return ['best' => $best, 'current' => $run];
}

/** Which badges the numbers earn: [badge => [periods]]. */
function badge_earned_from(array $p, array $off = []): array
{
    $e = [];
    if ($p['placed_total'] > 0) {
        $e['first_placement'] = [''];
    }
    foreach ($p['target_months'] as $ym) {
        $e['target_met'][] = $ym;
    }
    if ($p['quick']['best'] >= BADGE_QUICK_RUN) {
        $e['quick_responder'] = [''];
    }
    foreach ([5, 20, 50] as $n) {
        if ($p['notes']['best'] >= $n) {
            $e['note_keeper_' . $n] = [''];
        }
    }
    foreach ($p['clean_months'] as $ym) {
        $e['clean_slate'][] = $ym;
    }
    if ($p['fast_placements'] > 0) {
        $e['fast_placer'] = [''];
    }
    return array_diff_key($e, array_flip($off));
}

/** "Locked: 6 of 10" style progress for a badge not earned yet. */
function badge_progress_text(string $badge, array $p): string
{
    switch ($badge) {
        case 'quick_responder':
            return min($p['quick']['current'], BADGE_QUICK_RUN) . ' of ' . BADGE_QUICK_RUN . ' in a row';
        case 'note_keeper_5':
        case 'note_keeper_20':
        case 'note_keeper_50':
            $n = (int) substr($badge, 12);
            return min($p['notes']['current'], $n) . ' of ' . $n . ' days';
        case 'target_met':
            return $p['month']['target'] > 0 ? $p['month']['placed'] . ' of ' . $p['month']['target'] . ' this month' : 'No target set';
        default:
            return 'Not yet';
    }
}

// ── Database ────────────────────────────────────────────────────────────

function badge_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->query("CREATE TABLE IF NOT EXISTS badge_settings (
        name VARCHAR(40) NOT NULL PRIMARY KEY,
        value VARCHAR(255) NOT NULL DEFAULT '',
        updated_by VARCHAR(50) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS advisor_targets (
        username VARCHAR(50) NOT NULL PRIMARY KEY,
        monthly_target INT NOT NULL DEFAULT 0,
        updated_by VARCHAR(50) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS advisor_badges (
        username VARCHAR(50) NOT NULL,
        badge VARCHAR(30) NOT NULL,
        period VARCHAR(7) NOT NULL DEFAULT '',
        earned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        seen_at DATETIME NULL DEFAULT NULL,
        PRIMARY KEY (username, badge, period)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function badge_table_exists(mysqli $conn, string $table): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $ok = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $ok;
}

/** @return array<int, array<string, mixed>> */
function badge_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('badges: ' . $conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function badge_exec(mysqli $conn, string $sql, string $types, array $params): int
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('badges: ' . $conn->error);
    }
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    return $n;
}

/** Settings with defaults: off, own badges only, every note counts, all badges on. */
function badge_settings(mysqli $conn): array
{
    $s = ['enabled' => false, 'team_visible' => false, 'min_note_words' => 0, 'off' => []];
    try {
        if (!badge_table_exists($conn, 'badge_settings')) {
            return $s;
        }
        foreach (badge_rows($conn, 'SELECT name, value FROM badge_settings') as $r) {
            $v = (string) $r['value'];
            switch ($r['name']) {
                case 'enabled':
                case 'team_visible':
                    $s[$r['name']] = $v === '1';
                    break;
                case 'min_note_words':
                    $s['min_note_words'] = in_array((int) $v, BADGE_NOTE_WORDS, true) ? (int) $v : 0;
                    break;
                case 'off':
                    $s['off'] = array_values(array_intersect(array_filter(explode(',', $v)), array_keys(BADGE_DEFS)));
                    break;
            }
        }
    } catch (Throwable $e) {
        error_log('badges: settings: ' . $e->getMessage());
    }
    return $s;
}

function badge_settings_save(mysqli $conn, array $s, string $by): void
{
    badge_ensure($conn);
    $values = [
        'enabled'        => !empty($s['enabled']) ? '1' : '0',
        'team_visible'   => !empty($s['team_visible']) ? '1' : '0',
        'min_note_words' => (string) (in_array((int) ($s['min_note_words'] ?? 0), BADGE_NOTE_WORDS, true) ? (int) $s['min_note_words'] : 0),
        'off'            => implode(',', array_values(array_intersect((array) ($s['off'] ?? []), array_keys(BADGE_DEFS)))),
    ];
    foreach ($values as $k => $v) {
        badge_exec($conn, 'INSERT INTO badge_settings (name, value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by)', 'sss', [$k, $v, $by]);
    }
}

function badge_enabled(mysqli $conn): bool
{
    return badge_settings($conn)['enabled'];
}

/** username => monthly target (0 = none). */
function badge_targets(mysqli $conn): array
{
    if (!badge_table_exists($conn, 'advisor_targets')) {
        return [];
    }
    $t = [];
    foreach (badge_rows($conn, 'SELECT username, monthly_target FROM advisor_targets') as $r) {
        $t[(string) $r['username']] = (int) $r['monthly_target'];
    }
    return $t;
}

function badge_target_save(mysqli $conn, string $username, int $target, string $by): void
{
    badge_ensure($conn);
    $target = max(0, min(999, $target));
    badge_exec($conn, 'INSERT INTO advisor_targets (username, monthly_target, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE monthly_target = VALUES(monthly_target), updated_by = VALUES(updated_by)', 'sis', [$username, $target, $by]);
}

/**
 * Advisors: every active user with students assigned or a target.
 * @return array<int, array{username:string, role:string}>
 */
function badge_advisors(mysqli $conn): array
{
    $targets = badge_targets($conn);
    $assigned = [];
    foreach (badge_rows($conn, "SELECT DISTINCT assigned_user FROM contacts WHERE assigned_user IS NOT NULL AND assigned_user <> ''") as $r) {
        $assigned[(string) $r['assigned_user']] = true;
    }
    $out = [];
    foreach (badge_rows($conn, 'SELECT username, role FROM users ORDER BY username') as $u) {
        $name = (string) $u['username'];
        if (isset($assigned[$name]) || !empty($targets[$name])) {
            $out[] = ['username' => $name, 'role' => (string) $u['role']];
        }
    }
    return $out;
}

/**
 * Work out one advisor's streaks and numbers. Read only.
 */
function badge_progress(mysqli $conn, string $username, array $settings, ?string $today = null): array
{
    $today = $today ?? date('Y-m-d');
    $holidays = crm_bank_holidays();
    $since = (new DateTimeImmutable($today))->modify('-' . BADGE_LOOKBACK_DAYS . ' days')->format('Y-m-d');

    // Notes streak
    $days = [];
    $minWords = (int) $settings['min_note_words'];
    if ($minWords > 0) {
        foreach (badge_rows($conn, 'SELECT DATE(date) AS d, content FROM notes WHERE created_by = ? AND date >= ? ORDER BY date', 'ss', [$username, $since]) as $r) {
            if ($r['d'] !== null && badge_word_count((string) $r['content']) >= $minWords) {
                $days[(string) $r['d']] = true;
            }
        }
    } else {
        foreach (badge_rows($conn, 'SELECT DISTINCT DATE(date) AS d FROM notes WHERE created_by = ? AND date >= ?', 'ss', [$username, $since]) as $r) {
            if ($r['d'] !== null) {
                $days[(string) $r['d']] = true;
            }
        }
    }
    $notes = badge_notes_streak($days, $today, $holidays);

    // Follow-up streak and clean months (tasks)
    $byDay = [];
    $months = [];
    if (badge_table_exists($conn, 'tasks')) {
        $rows = badge_rows(
            $conn,
            "SELECT due_date AS d, COUNT(*) AS due,
                    SUM(status = 'done' AND completed_at IS NOT NULL AND DATE(completed_at) <= due_date) AS on_time
               FROM tasks WHERE assigned_to = ? AND due_date BETWEEN ? AND ? GROUP BY due_date",
            'sss',
            [$username, $since, $today]
        );
        foreach ($rows as $r) {
            $byDay[(string) $r['d']] = ['due' => (int) $r['due'], 'on_time' => (int) $r['on_time']];
            $ym = substr((string) $r['d'], 0, 7);
            $months[$ym]['due'] = ($months[$ym]['due'] ?? 0) + (int) $r['due'];
            $months[$ym]['on_time'] = ($months[$ym]['on_time'] ?? 0) + (int) $r['on_time'];
        }
    }
    $thisMonth = substr($today, 0, 7);
    $cleanMonths = [];
    foreach ($months as $ym => $m) {
        // Only whole months that are over, and only when tasks were due.
        if ($ym < $thisMonth && $m['due'] > 0 && $m['on_time'] >= $m['due']) {
            $cleanMonths[] = $ym;
        }
    }
    sort($cleanMonths);

    // Placements
    $placed = badge_rows(
        $conn,
        "SELECT placement_date, start_date FROM contacts WHERE assigned_user = ? AND placed_transitioned = 'Placed'",
        's',
        [$username]
    );
    $fast = 0;
    $perMonth = [];
    foreach ($placed as $r) {
        $pd = (string) ($r['placement_date'] ?? '');
        if ($pd !== '' && $pd !== '0000-00-00') {
            $perMonth[substr($pd, 0, 7)] = ($perMonth[substr($pd, 0, 7)] ?? 0) + 1;
            $sd = (string) ($r['start_date'] ?? '');
            if ($sd !== '' && $sd !== '0000-00-00') {
                $gap = (int) floor((strtotime($pd) - strtotime($sd)) / 86400);
                if ($gap >= 0 && $gap <= BADGE_FAST_DAYS) {
                    $fast++;
                }
            }
        }
    }
    $target = badge_targets($conn)[$username] ?? 0;
    $lastMonth = (new DateTimeImmutable($thisMonth . '-01'))->modify('-1 month')->format('Y-m');
    $targetMonths = [];
    if ($target > 0) {
        foreach ([$lastMonth, $thisMonth] as $ym) {
            if (($perMonth[$ym] ?? 0) >= $target) {
                $targetMonths[] = $ym;
            }
        }
    }

    // Quick responder: new students (oldest first) with a note within 24 hours
    $flags = [];
    $cutoff = date('Y-m-d H:i:s', strtotime($today . ' ' . date('H:i:s')) - BADGE_QUICK_HOURS * 3600);
    $rows = badge_rows(
        $conn,
        "SELECT c.created_at, (SELECT MIN(n.date) FROM notes n WHERE n.contact_id = c.id) AS first_note
           FROM contacts c
          WHERE c.assigned_user = ? AND c.created_at IS NOT NULL AND c.created_at >= ?
          ORDER BY c.created_at, c.id",
        'ss',
        [$username, $since]
    );
    foreach ($rows as $r) {
        $created = strtotime((string) $r['created_at']);
        $first = $r['first_note'] !== null ? strtotime((string) $r['first_note']) : null;
        $inTime = $first !== null && $first - $created <= BADGE_QUICK_HOURS * 3600;
        if (!$inTime && $first === null && (string) $r['created_at'] > $cutoff) {
            continue; // still has time
        }
        $flags[] = $inTime;
    }

    return [
        'username'        => $username,
        'notes'           => $notes,
        'followup'        => badge_followup_streak($byDay, $today, $holidays),
        'month'           => ['label' => date('F', strtotime($today)), 'placed' => $perMonth[$thisMonth] ?? 0, 'target' => $target],
        'placed_total'    => count($placed),
        'fast_placements' => $fast,
        'quick'           => badge_runs($flags),
        'clean_months'    => $cleanMonths,
        'target_months'   => $targetMonths,
    ];
}

/** Stored badges: [['badge','period','earned_at','seen_at'], ...] newest first. */
function badge_stored(mysqli $conn, string $username): array
{
    if (!badge_table_exists($conn, 'advisor_badges')) {
        return [];
    }
    return badge_rows($conn, "SELECT badge, period, earned_at, seen_at FROM advisor_badges WHERE username = ? AND badge <> '_started' ORDER BY earned_at DESC, badge", 's', [$username]);
}

/**
 * Store newly earned badges. The first time an advisor is checked, what they
 * already deserve is stored quietly (no pop-up or alert for old work).
 * Returns the badges that are new now. Never throws.
 */
function badge_award(mysqli $conn, string $username, array $progress, array $settings): array
{
    try {
        badge_ensure($conn);
        $started = (bool) badge_rows($conn, "SELECT 1 FROM advisor_badges WHERE username = ? AND badge = '_started'", 's', [$username]);
        $new = [];
        foreach (badge_earned_from($progress, $settings['off']) as $badge => $periods) {
            foreach ($periods as $period) {
                $n = badge_exec(
                    $conn,
                    'INSERT IGNORE INTO advisor_badges (username, badge, period, seen_at) VALUES (?, ?, ?, ' . ($started ? 'NULL' : 'NOW()') . ')',
                    'sss',
                    [$username, $badge, $period]
                );
                if ($n > 0 && $started) {
                    $new[] = ['badge' => $badge, 'period' => $period];
                }
            }
        }
        if (!$started) {
            badge_exec($conn, "INSERT IGNORE INTO advisor_badges (username, badge, period, seen_at) VALUES (?, '_started', '', NOW())", 's', [$username]);
        }
        if ($new && function_exists('notify')) {
            foreach ($new as $b) {
                $def = BADGE_DEFS[$b['badge']];
                notify($conn, $username, 'badge_earned', 'New badge: ' . $def['label'], $def['desc'], 'Boss_dashboard.php', null, null,
                    'badge:' . $b['badge'] . ':' . $b['period']);
            }
        }
        return $new;
    } catch (Throwable $e) {
        error_log('badges: award: ' . $e->getMessage());
        return [];
    }
}

/** Badges earned but not celebrated yet. */
function badge_unseen(mysqli $conn, string $username, array $off = []): array
{
    if (!badge_table_exists($conn, 'advisor_badges')) {
        return [];
    }
    $rows = badge_rows($conn, "SELECT badge, period FROM advisor_badges WHERE username = ? AND seen_at IS NULL AND badge <> '_started' ORDER BY earned_at", 's', [$username]);
    return array_values(array_filter($rows, static fn($r) => isset(BADGE_DEFS[$r['badge']]) && !in_array($r['badge'], $off, true)));
}

function badge_mark_seen(mysqli $conn, string $username): int
{
    if (!badge_table_exists($conn, 'advisor_badges')) {
        return 0;
    }
    return badge_exec($conn, 'UPDATE advisor_badges SET seen_at = NOW() WHERE username = ? AND seen_at IS NULL', 's', [$username]);
}

/**
 * Everything the "My progress" card and the team view need for one advisor:
 * works out the numbers, stores new badges, and lists each badge as earned
 * (with how many times) or locked (with progress). Never throws: null on error.
 */
function badge_summary(mysqli $conn, string $username, array $settings, ?string $today = null): ?array
{
    try {
        $p = badge_progress($conn, $username, $settings, $today);
        badge_award($conn, $username, $p, $settings);
        $times = [];
        foreach (badge_stored($conn, $username) as $r) {
            $times[$r['badge']] = ($times[$r['badge']] ?? 0) + 1;
        }
        $badges = [];
        foreach (BADGE_DEFS as $key => $def) {
            if (in_array($key, $settings['off'], true)) {
                continue;
            }
            $badges[] = $def + [
                'key'    => $key,
                'earned' => isset($times[$key]),
                'times'  => $times[$key] ?? 0,
                'hint'   => isset($times[$key]) ? '' : badge_progress_text($key, $p),
            ];
        }
        $p['badges'] = $badges;
        $p['earned_count'] = count(array_filter($badges, static fn($b) => $b['earned']));
        return $p;
    } catch (Throwable $e) {
        error_log('badges: summary: ' . $e->getMessage());
        return null;
    }
}
