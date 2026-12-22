<?php
/**
 * GitHub activity for tech students (Data Analysis, Coding, AI Engineering).
 *
 * Used by actions/github_profile.php, the "GitHub students" tab on
 * pages/contacts.php and the GitHub card on pages/contact_preview.php.
 *
 *   github_username_from_url($url)         'octocat' from any GitHub profile/repo link, or null
 *   github_is_tech_course($course)         true for Data / Coding / AI_Engineer
 *   github_profile_summary($user, $force)  cached-or-fetched summary (see github_fetch_live())
 *   github_profile_cached($user)           the cache only, never touches the network
 *   github_compact($summary)               the small version shown on the student cards
 *
 * Network: only https://api.github.com/ and https://github.com/, only with a
 * validated username in the path, 5 second timeouts, no redirects followed.
 * An optional GITHUB_TOKEN (config/.env) raises the API limit from 60 to 5,000
 * requests an hour and turns on exact language bytes; it is only ever sent to
 * api.github.com and never printed or logged.
 *
 * Cache: sys_get_temp_dir()/abs_dash_cache/github/<username>.json, fresh for
 * 6 hours. When GitHub fails or is rate limited the old data is served with
 * `error` / `rate_limited` set. A network attempt is made at most once every
 * 10 minutes per username (forced refreshes included).
 *
 * Everything above the "Network and cache" line is pure and unit tested in
 * tests/github/github_test.php.
 */

if (!function_exists('github_username_from_url')) {

    define('GITHUB_CACHE_TTL', 21600); // 6 hours
    define('GITHUB_REFRESH_GAP', 600);   // 10 minutes between network attempts per username
    define('GITHUB_HTTP_TIMEOUT', 5);
    define('GITHUB_LANG_REPOS', 12);    // repos asked for exact language bytes (token only)
    define('GITHUB_LANG_TOP', 8);     // languages listed before "Other"
    define('GITHUB_PAYLOAD_VERSION', 1);

    /* ───────────────────────── Courses ───────────────────────── */

    /** Course code => label, for the courses whose students have GitHub work. */
    function github_course_labels(): array
    {
        return ['Data' => 'Data Analysis', 'Coding' => 'Coding', 'AI_Engineer' => 'AI Engineering'];
    }

    /** Every spelling of the tech courses that may be stored in contacts.course (for SQL IN lists). */
    function github_course_db_values(): array
    {
        return ['Data', 'Data Analysis', 'Coding', 'AI_Engineer', 'AI Engineer', 'AI_Engineering', 'AI Engineering'];
    }

    /** Canonical course code ('Data', 'Coding', 'AI_Engineer') or null for any other course. */
    function github_course_code(?string $course): ?string
    {
        $key = strtolower(preg_replace('/[\s_-]+/', ' ', trim((string) $course)));
        $map = [
            'data' => 'Data', 'data analysis' => 'Data', 'data analytics' => 'Data',
            'coding' => 'Coding',
            'ai engineer' => 'AI_Engineer', 'ai engineering' => 'AI_Engineer',
        ];
        return $map[$key] ?? null;
    }

    function github_is_tech_course(?string $course): bool
    {
        return github_course_code($course) !== null;
    }

    function github_course_label(?string $course): string
    {
        $code = github_course_code($course);
        return $code !== null ? github_course_labels()[$code] : trim((string) $course);
    }

    /* ───────────────────────── Usernames ───────────────────────── */

    /** First path segments on github.com that are not user profiles. */
    function github_reserved_names(): array
    {
        return [
            'about', 'account', 'apps', 'blog', 'business', 'codespaces', 'collections', 'contact',
            'copilot', 'customer-stories', 'dashboard', 'enterprise', 'events', 'explore', 'features',
            'gist', 'github', 'issues', 'join', 'login', 'logout', 'marketplace', 'new', 'notifications',
            'organizations', 'orgs', 'pricing', 'pulls', 'readme', 'search', 'security', 'sessions',
            'settings', 'signup', 'site', 'sponsors', 'stars', 'team', 'teams', 'topics', 'trending',
            'users', 'watching', 'pages', 'resources', 'solutions', 'education', 'nonprofit', 'premium-support',
        ];
    }

    function github_valid_username(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9]|-(?=[A-Za-z0-9])){0,38}$/', $name)
            && !in_array(strtolower($name), github_reserved_names(), true);
    }

    /**
     * The username from a GitHub link as people type it:
     * https://github.com/user, github.com/user/, http://www.github.com/user?tab=repositories,
     * a bare "user" or "@user", or a repo link https://github.com/user/repo.
     * Returns null for anything that is not a GitHub profile (other sites, orgs/…, settings, …).
     */
    function github_username_from_url(?string $value): ?string
    {
        $v = trim((string) $value);
        if ($v === '' || strlen($v) > 255) {
            return null;
        }
        // Bare username, optionally with a leading @
        if (preg_match('/^@?([A-Za-z0-9-]+)$/', $v, $m)) {
            return github_valid_username($m[1]) ? $m[1] : null;
        }
        if (!preg_match('#^(?:https?://)?(?:www\.)?github\.com(?::443)?(/[^?\#]*)?(?:[?\#].*)?$#i', $v, $m)) {
            return null;
        }
        $parts = array_values(array_filter(explode('/', $m[1] ?? ''), static fn ($p) => $p !== ''));
        if (!$parts) {
            return null;
        }
        $first = rawurldecode($parts[0]);
        if (strtolower($first) === 'users' && isset($parts[1])) {   // github.com/users/name/…
            $first = rawurldecode($parts[1]);
        }
        $first = ltrim($first, '@');
        return github_valid_username($first) ? $first : null;
    }

    /** True only for https URLs on github.com / api.github.com (the only hosts we ever call). */
    function github_url_allowed(string $url): bool
    {
        $p = parse_url($url);
        return is_array($p)
            && ($p['scheme'] ?? '') === 'https'
            && in_array(strtolower($p['host'] ?? ''), ['github.com', 'api.github.com'], true)
            && !isset($p['user']) && !isset($p['pass']) && !isset($p['port']);
    }

    /* ───────────────────────── Languages ───────────────────────── */

    /** GitHub's own colours for common languages (linguist), grey for anything else. */
    function github_language_color(string $language): string
    {
        static $colors = [
            'Python' => '#3572A5', 'JavaScript' => '#f1e05a', 'TypeScript' => '#3178c6',
            'Jupyter Notebook' => '#DA5B0B', 'HTML' => '#e34c26', 'CSS' => '#663399', 'SQL' => '#e38c00',
            'TSQL' => '#e38c00', 'PLpgSQL' => '#336790', 'R' => '#198CE7', 'Java' => '#b07219', 'C#' => '#178600',
            'C++' => '#f34b7d', 'C' => '#555555', 'PHP' => '#4F5D95', 'Go' => '#00ADD8', 'Rust' => '#dea584',
            'Shell' => '#89e051', 'Kotlin' => '#A97BFF', 'Swift' => '#F05138', 'Ruby' => '#701516',
            'Dart' => '#00B4AB', 'Vue' => '#41b883', 'SCSS' => '#c6538c', 'PowerShell' => '#012456',
            'Svelte' => '#ff3e00', 'Scala' => '#c22d40', 'Julia' => '#a270ba', 'MATLAB' => '#e16737',
            'Dockerfile' => '#384d54', 'Makefile' => '#427819', 'Lua' => '#000080', 'Perl' => '#0298c3',
            'Haskell' => '#5e5086', 'Elixir' => '#6e4a7e', 'Objective-C' => '#438eff', 'Astro' => '#ff5a03',
            'Less' => '#1d365d', 'Batchfile' => '#C1F12E', 'HCL' => '#844FBA', 'Solidity' => '#AA6746',
            'Visual Basic .NET' => '#945db7', 'VBA' => '#867db1', 'Markdown' => '#083fa1', 'TeX' => '#3D6117',
            'Groovy' => '#4298b8', 'Clojure' => '#db5855', 'F#' => '#b845fc', 'Zig' => '#ec915c',
            'Other' => '#9ca3af',
        ];
        return $colors[$language] ?? '#9ca3af';
    }

    /**
     * Language mix over the user's own (non-fork) repos.
     *  - $bytesByRepo given (repo name => [language => bytes], from /repos/{u}/{r}/languages):
     *    exact bytes for those repos;
     *  - otherwise each repo's primary `language`, weighted by its `size` (KB).
     * Returns [['name', 'percent', 'color'], …] biggest first, with the tail after $top
     * and anything under 0.5% merged into "Other". Percentages have one decimal place.
     */
    function github_aggregate_languages(array $repos, array $bytesByRepo = [], int $top = GITHUB_LANG_TOP): array
    {
        $totals = [];
        if ($bytesByRepo) {
            foreach ($bytesByRepo as $langs) {
                if (!is_array($langs)) continue;
                foreach ($langs as $name => $bytes) {
                    if (!is_string($name) || $name === '' || !is_numeric($bytes) || $bytes <= 0) continue;
                    $totals[$name] = ($totals[$name] ?? 0) + (float) $bytes;
                }
            }
        } else {
            foreach ($repos as $r) {
                if (!is_array($r) || !empty($r['fork'])) continue;
                $name = $r['language'] ?? null;
                if (!is_string($name) || $name === '') continue;
                $totals[$name] = ($totals[$name] ?? 0) + max(1, (float) ($r['size'] ?? 0));
            }
        }
        $sum = array_sum($totals);
        if ($sum <= 0) {
            return [];
        }
        uksort($totals, static function ($a, $b) use ($totals) {
            return $totals[$b] <=> $totals[$a] ?: strcmp((string) $a, (string) $b);
        });
        $out = [];
        $other = 0.0;
        $i = 0;
        foreach ($totals as $name => $value) {
            // Slivers under 0.5% would show as "0%": they go into Other.
            if ($i++ < $top && $value / $sum >= 0.005) {
                $out[] = ['name' => (string) $name, 'value' => $value];
            } else {
                $other += $value;
            }
        }
        if ($other > 0) {
            $out[] = ['name' => 'Other', 'value' => $other];
        }
        return array_map(static fn ($l) => [
            'name' => $l['name'],
            'percent' => round($l['value'] / $sum * 100, 1),
            'color' => github_language_color($l['name']),
        ], $out);
    }

    /** "Mostly Python and SQL" (one language when it is 60% or more). '' when unknown. */
    function github_language_line(array $languages): string
    {
        $names = [];
        foreach ($languages as $l) {
            if (($l['name'] ?? '') === 'Other') continue;
            $names[] = $l;
        }
        if (!$names) {
            return '';
        }
        if (count($names) === 1 || $names[0]['percent'] >= 60) {
            return 'Mostly ' . $names[0]['name'];
        }
        return 'Mostly ' . $names[0]['name'] . ' and ' . $names[1]['name'];
    }

    /* ───────────────────────── Contribution calendar ───────────────────────── */

    /**
     * Parse the HTML from https://github.com/users/{u}/contributions.
     * Returns ['days' => ['YYYY-MM-DD' => ['c' => count, 'l' => level 0-4]], 'total' => ?int]
     * or null when no day cells were found.
     */
    function github_parse_contributions(string $html): ?array
    {
        if (!preg_match_all('/<td\b[^>]*\bdata-date="(\d{4}-\d{2}-\d{2})"[^>]*>/i', $html, $cells, PREG_SET_ORDER)) {
            return null;
        }
        // Tooltips: <tool-tip for="contribution-day-component-0-0" …>3 contributions on May 5th.</tool-tip>
        $tips = [];
        if (preg_match_all('/<tool-tip\b[^>]*\bfor="([^"]+)"[^>]*>(.*?)<\/tool-tip>/is', $html, $tm, PREG_SET_ORDER)) {
            foreach ($tm as $t) {
                $tips[$t[1]] = trim(html_entity_decode(strip_tags($t[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        $days = [];
        foreach ($cells as $cell) {
            $tag = $cell[0];
            $date = $cell[1];
            $level = preg_match('/\bdata-level="(\d)"/', $tag, $lm) ? max(0, min(4, (int) $lm[1])) : 0;
            $count = null;
            if (preg_match('/\bid="([^"]+)"/', $tag, $im) && isset($tips[$im[1]])) {
                $count = github_count_from_text($tips[$im[1]]);
            }
            if ($count === null && preg_match('/\bdata-count="(\d+)"/', $tag, $cm)) {   // older markup
                $count = (int) $cm[1];
            }
            if ($count === null) {
                $count = $level > 0 ? 1 : 0;   // level known, count not: at least it was active
            }
            if (!github_valid_date($date)) continue;
            $days[$date] = ['c' => $count, 'l' => $count === 0 ? 0 : max(1, $level)];
        }
        if (!$days) {
            return null;
        }
        ksort($days);
        $total = null;
        if (preg_match('/([\d,]+)\s+contributions?\s*(?:<[^>]*>\s*)*in the last year/i', $html, $hm)) {
            $total = (int) str_replace(',', '', $hm[1]);
        }
        return ['days' => $days, 'total' => $total];
    }

    /** 3 from "3 contributions on May 5th.", 0 from "No contributions on …", null if neither. */
    function github_count_from_text(string $text): ?int
    {
        if (preg_match('/^\s*no\s+contributions?/i', $text)) {
            return 0;
        }
        if (preg_match('/^\s*([\d,]+)\s+contributions?/i', $text, $m)) {
            return (int) str_replace(',', '', $m[1]);
        }
        return null;
    }

    function github_valid_date(string $d): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) return false;
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Fallback when the calendar can't be read: day counts from the public events
     * feed (GitHub keeps the last 90 days). Pushes count their commits, other
     * contribution events count 1. Levels are assigned like GitHub (quartiles).
     */
    function github_days_from_events(array $events, string $today, int $window = 90): array
    {
        $from = date('Y-m-d', strtotime($today . ' -' . ($window - 1) . ' days'));
        $counts = [];
        foreach ($events as $e) {
            if (!is_array($e) || empty($e['created_at']) || empty($e['type'])) continue;
            $ts = strtotime((string) $e['created_at']);
            if ($ts === false) continue;
            $d = gmdate('Y-m-d', $ts);
            if ($d < $from || $d > $today) continue;
            $type = (string) $e['type'];
            $p = is_array($e['payload'] ?? null) ? $e['payload'] : [];
            $n = 0;
            if ($type === 'PushEvent') {
                $n = (int) ($p['distinct_size'] ?? $p['size'] ?? 1);
                if ($n < 1) $n = 1;
            } elseif (in_array($type, ['PullRequestEvent', 'IssuesEvent'], true)) {
                $n = (($p['action'] ?? 'opened') === 'opened') ? 1 : 0;
            } elseif (in_array($type, ['CreateEvent', 'PullRequestReviewEvent', 'CommitCommentEvent', 'IssueCommentEvent', 'PullRequestReviewCommentEvent'], true)) {
                $n = 1;
            }
            if ($n > 0) {
                $counts[$d] = ($counts[$d] ?? 0) + $n;
            }
        }
        $days = [];
        for ($t = strtotime($from); ($d = date('Y-m-d', $t)) <= $today; $t = strtotime($d . ' +1 day')) {
            $days[$d] = ['c' => $counts[$d] ?? 0, 'l' => 0];
        }
        return github_assign_levels($days);
    }

    /** Levels 1-4 by quartile of the non-zero counts (GitHub's own scheme). */
    function github_assign_levels(array $days): array
    {
        $nonZero = array_values(array_filter(array_map(static fn ($d) => (int) $d['c'], $days)));
        if (!$nonZero) {
            return $days;
        }
        sort($nonZero);
        $q = static function (float $p) use ($nonZero): int {
            return $nonZero[(int) floor($p * (count($nonZero) - 1))];
        };
        [$q1, $q2, $q3] = [$q(0.25), $q(0.5), $q(0.75)];
        foreach ($days as $date => $d) {
            $c = (int) $d['c'];
            $days[$date]['l'] = $c <= 0 ? 0 : ($c <= $q1 ? 1 : ($c <= $q2 ? 2 : ($c <= $q3 ? 3 : 4)));
        }
        return $days;
    }

    /**
     * Totals and streaks from day counts.
     * The current streak counts back from today, or from yesterday when nothing
     * has happened yet today (so a streak isn't "lost" first thing in the morning).
     */
    function github_calendar_stats(array $days, string $today): array
    {
        ksort($days);
        $total = 0;
        $longest = 0;
        $run = 0;
        $prev = null;
        $busiest = null;
        $last = null;
        foreach ($days as $date => $d) {
            if ($date > $today) continue;
            $c = (int) ($d['c'] ?? 0);
            $total += $c;
            if ($c > 0) {
                $run = ($prev !== null && $prev === date('Y-m-d', strtotime($date . ' -1 day'))) ? $run + 1 : 1;
                $prev = $date;
                $longest = max($longest, $run);
                $last = $date;
                if ($busiest === null || $c > $busiest['count']) {
                    $busiest = ['date' => $date, 'count' => $c];
                }
            }
        }
        $current = 0;
        $cursor = $today;
        if ((int) ($days[$cursor]['c'] ?? 0) === 0) {
            $cursor = date('Y-m-d', strtotime($today . ' -1 day'));
        }
        while ((int) ($days[$cursor]['c'] ?? 0) > 0) {
            $current++;
            $cursor = date('Y-m-d', strtotime($cursor . ' -1 day'));
        }
        return [
            'total' => $total,
            'current_streak' => $current,
            'longest_streak' => $longest,
            'busiest' => $busiest,
            'last_contribution' => $last,
        ];
    }

    /**
     * Weeks × days for the heatmap: $weeks columns ending with the week holding
     * $end, each 7 cells Sunday→Saturday. A cell is [date, count, level], or null
     * after $end or before the data starts (when $fillMissing is false).
     * Also returns month labels: [['week' => index, 'label' => 'Jan'], …].
     */
    function github_calendar_weeks(array $days, string $end, int $weeks = 53, bool $fillMissing = true): array
    {
        $endTs = strtotime($end . ' 12:00:00');
        $startTs = strtotime('-' . ((int) date('w', $endTs) + 7 * ($weeks - 1)) . ' days', $endTs);
        $firstData = $days ? min(array_keys($days)) : $end;
        $grid = [];
        $months = [];
        $lastMonth = null;
        for ($w = 0; $w < $weeks; $w++) {
            $col = [];
            for ($d = 0; $d < 7; $d++) {
                $date = date('Y-m-d', strtotime('+' . ($w * 7 + $d) . ' days', $startTs));
                if ($date > $end || (!$fillMissing && !isset($days[$date]) && $date < $firstData)) {
                    $col[] = null;
                    continue;
                }
                $c = (int) ($days[$date]['c'] ?? 0);
                $l = (int) ($days[$date]['l'] ?? 0);
                $col[] = [$date, $c, $c > 0 ? max(1, min(4, $l)) : 0];
            }
            $grid[] = $col;
            $firstDate = date('Y-m-d', strtotime('+' . ($w * 7) . ' days', $startTs));
            $month = substr($firstDate, 0, 7);
            if ($month !== $lastMonth) {
                $months[] = ['week' => $w, 'label' => date('M', strtotime($firstDate))];
                $lastMonth = $month;
            }
        }
        // A label squeezed into the first column (less than 2 weeks before the next) would overlap.
        if (count($months) > 1 && $months[1]['week'] - $months[0]['week'] < 3) {
            array_shift($months);
        }
        return ['weeks' => $grid, 'months' => $months, 'start' => date('Y-m-d', $startTs), 'end' => $end];
    }

    /**
     * Calendar block of the summary from parsed days.
     * $source: 'calendar' (full year from github.com) or 'events' (last 90 days only, partial).
     */
    function github_calendar_block(array $days, string $today, string $source, ?int $headlineTotal = null): array
    {
        $end = $today;
        if ($days) {
            $max = max(array_keys($days));
            // GitHub renders the calendar in the user's time zone, which may be a day ahead.
            if ($max > $end && $max <= date('Y-m-d', strtotime($today . ' +1 day'))) {
                $end = $max;
            }
        }
        $stats = github_calendar_stats($days, $end);
        $grid = github_calendar_weeks($days, $end, 53, $source !== 'events');
        if ($source === 'calendar' && $headlineTotal !== null) {
            $stats['total'] = $headlineTotal;
        }
        return $stats + $grid + ['source' => $source, 'partial' => $source !== 'calendar'];
    }

    /* ───────────────────────── Summary shape ───────────────────────── */

    /** Most recently pushed repos (own repos first, forks only if there's nothing else). */
    function github_recent_repos(array $repos, int $limit = 5): array
    {
        $own = array_values(array_filter($repos, static fn ($r) => is_array($r) && empty($r['fork'])));
        $list = $own ?: array_values(array_filter($repos, 'is_array'));
        usort($list, static fn ($a, $b) => strcmp((string) ($b['pushed_at'] ?? ''), (string) ($a['pushed_at'] ?? '')));
        $out = [];
        foreach (array_slice($list, 0, $limit) as $r) {
            $lang = is_string($r['language'] ?? null) ? $r['language'] : null;
            $url = (string) ($r['html_url'] ?? '');
            $out[] = [
                'name' => (string) ($r['name'] ?? ''),
                'description' => mb_substr((string) ($r['description'] ?? ''), 0, 200),
                'language' => $lang,
                'color' => $lang ? github_language_color($lang) : null,
                'stars' => (int) ($r['stargazers_count'] ?? 0),
                'forks' => (int) ($r['forks_count'] ?? 0),
                'pushed_at' => $r['pushed_at'] ?? null,
                'html_url' => github_url_allowed($url) ? $url : null,
                'fork' => !empty($r['fork']),
            ];
        }
        return $out;
    }

    /** Only the profile fields we show. */
    function github_profile_fields(array $p): array
    {
        $avatar = (string) ($p['avatar_url'] ?? '');
        $avatarOk = (bool) preg_match('#^https://avatars\.githubusercontent\.com/#', $avatar);
        return [
            'login' => (string) ($p['login'] ?? ''),
            'name' => isset($p['name']) ? mb_substr((string) $p['name'], 0, 120) : null,
            'avatar_url' => $avatarOk ? $avatar : null,
            'bio' => isset($p['bio']) ? mb_substr((string) $p['bio'], 0, 300) : null,
            'public_repos' => (int) ($p['public_repos'] ?? 0),
            'followers' => (int) ($p['followers'] ?? 0),
            'following' => (int) ($p['following'] ?? 0),
            'created_at' => $p['created_at'] ?? null,
            'html_url' => 'https://github.com/' . rawurlencode((string) ($p['login'] ?? '')),
        ];
    }

    /** The small version for the student cards (last 12 weeks, top 3 languages). */
    function github_compact(array $s): array
    {
        $cal = $s['calendar'] ?? null;
        $recent = [];
        if (is_array($cal) && !empty($cal['weeks'])) {
            foreach (array_slice($cal['weeks'], -12) as $week) {
                $recent[] = array_map(static fn ($c) => $c === null ? null : [$c[0], $c[1], $c[2]], $week);
            }
        }
        $lastPush = null;
        foreach (($s['recent_repos'] ?? []) as $r) {
            if (!empty($r['pushed_at']) && ($lastPush === null || $r['pushed_at'] > $lastPush)) {
                $lastPush = $r['pushed_at'];
            }
        }
        $lastActive = $cal['last_contribution'] ?? null;
        if ($lastPush !== null && ($lastActive === null || substr($lastPush, 0, 10) > $lastActive)) {
            $lastActive = substr($lastPush, 0, 10);
        }
        return [
            'username' => $s['username'] ?? null,
            'status' => $s['status'] ?? 'error',
            'avatar_url' => $s['profile']['avatar_url'] ?? null,
            'name' => $s['profile']['name'] ?? null,
            'html_url' => $s['profile']['html_url'] ?? (isset($s['username']) ? 'https://github.com/' . $s['username'] : null),
            'total' => is_array($cal) ? (int) ($cal['total'] ?? 0) : null,
            'partial' => is_array($cal) ? (bool) ($cal['partial'] ?? false) : true,
            'weeks' => $recent,
            'languages' => array_slice(array_values(array_filter($s['languages'] ?? [], static fn ($l) => $l['name'] !== 'Other')), 0, 3),
            'last_active' => $lastActive,
            'fetched_at' => $s['fetched_at'] ?? null,
            'rate_limited' => !empty($s['rate_limited']),
            'error' => $s['error'] ?? null,
        ];
    }

    /* ───────────────────────── Cache rules (pure) ───────────────────────── */

    /** Fresh = fetched successfully (or "not found") less than $ttl seconds ago. */
    function github_cache_is_fresh(?array $payload, int $now, int $ttl = GITHUB_CACHE_TTL): bool
    {
        if (!is_array($payload) || (int) ($payload['v'] ?? 0) !== GITHUB_PAYLOAD_VERSION) return false;
        $fetched = (int) ($payload['fetched_at'] ?? 0);
        return $fetched > 0 && ($now - $fetched) < $ttl && empty($payload['error']);
    }

    /** Seconds until the network may be tried again for this username (0 = now). */
    function github_refresh_wait(?array $payload, int $now, int $gap = GITHUB_REFRESH_GAP): int
    {
        $attempt = is_array($payload) ? (int) ($payload['attempted_at'] ?? 0) : 0;
        if ($attempt <= 0) return 0;
        return max(0, $gap - ($now - $attempt));
    }

    /* ───────────────────────── Network and cache ───────────────────────── */

    function github_token(): string
    {
        $t = $_ENV['GITHUB_TOKEN'] ?? getenv('GITHUB_TOKEN') ?: '';
        return is_string($t) ? trim($t) : '';
    }

    function github_cache_dir(): string
    {
        return sys_get_temp_dir() . '/abs_dash_cache/github';
    }

    function github_cache_file(string $username): string
    {
        return github_cache_dir() . '/' . strtolower($username) . '.json';
    }

    function github_cache_read(string $username): ?array
    {
        if (!github_valid_username($username)) return null;
        $file = github_cache_file($username);
        if (!is_file($file)) return null;
        $data = json_decode((string) @file_get_contents($file), true);
        return is_array($data) && (int) ($data['v'] ?? 0) === GITHUB_PAYLOAD_VERSION ? $data : null;
    }

    function github_cache_write(string $username, array $payload): void
    {
        if (!github_valid_username($username)) return;
        $dir = github_cache_dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = github_cache_file($username);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
            @rename($tmp, $file);
        } else {
            @unlink($tmp);
        }
    }

    /**
     * Replace the HTTP layer (tests only): fn(array $requests): array with the
     * same shape as github_http_multi(). Pass null to restore curl.
     */
    function github_set_transport(?callable $transport): void
    {
        $GLOBALS['__github_transport'] = $transport;
    }

    /**
     * GET several GitHub URLs in parallel.
     * $requests: key => url. Returns key => ['status' => int (0 = network error), 'body' => string, 'headers' => [lowercase name => value]].
     * URLs that aren't https://github.com/ or https://api.github.com/ are refused (status 0).
     */
    function github_http_multi(array $requests): array
    {
        $out = [];
        foreach ($requests as $key => $url) {
            if (!is_string($url) || !github_url_allowed($url)) {
                $out[$key] = ['status' => 0, 'body' => '', 'headers' => []];
                unset($requests[$key]);
            }
        }
        if (!$requests) return $out;

        $transport = $GLOBALS['__github_transport'] ?? null;
        if (is_callable($transport)) {
            return $out + $transport($requests);
        }
        if (!function_exists('curl_multi_init')) {
            foreach ($requests as $key => $_) $out[$key] = ['status' => 0, 'body' => '', 'headers' => []];
            return $out;
        }

        $token = github_token();
        $mh = curl_multi_init();
        $handles = [];
        $headers = [];
        foreach ($requests as $key => $url) {
            $isApi = str_starts_with($url, 'https://api.github.com/');
            $h = ['User-Agent: ITOL-Recruitment-CRM'];
            if ($isApi) {
                $h[] = 'Accept: application/vnd.github+json';
                $h[] = 'X-GitHub-Api-Version: 2022-11-28';
                if ($token !== '') $h[] = 'Authorization: Bearer ' . $token;
            } else {
                $h[] = 'Accept: text/html';
            }
            $headers[$key] = [];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => GITHUB_HTTP_TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => $h,
                CURLOPT_ENCODING => '',
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers, $key): int {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $headers[$key][strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($line);
                },
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }
        $running = null;
        do {
            curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 0.2);
        } while ($running > 0);
        foreach ($handles as $key => $ch) {
            $out[$key] = [
                'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'body' => (string) curl_multi_getcontent($ch),
                'headers' => $headers[$key] ?? [],
            ];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    /** True when a response is GitHub saying "rate limit exceeded". */
    function github_is_rate_limited(array $res): bool
    {
        $status = (int) ($res['status'] ?? 0);
        if ($status === 429) return true;
        if ($status !== 403) return false;
        if (($res['headers']['x-ratelimit-remaining'] ?? null) === '0') return true;
        return stripos((string) ($res['body'] ?? ''), 'rate limit') !== false;
    }

    /**
     * Fetch everything for one username from GitHub (no cache).
     * Returns the summary:
     *   v, username, status ('ok' | 'not_found' | 'error'), fetched_at, attempted_at,
     *   rate_limited, error, token_used, profile, languages, languages_source ('bytes' | 'primary'),
     *   language_line, calendar (see github_calendar_block, or null), recent_repos.
     */
    function github_fetch_live(string $username, ?string $today = null): array
    {
        $now = time();
        $today = $today ?? date('Y-m-d');
        $base = [
            'v' => GITHUB_PAYLOAD_VERSION, 'username' => $username, 'status' => 'error',
            'fetched_at' => 0, 'attempted_at' => $now, 'rate_limited' => false, 'error' => null,
            'token_used' => github_token() !== '', 'profile' => null, 'languages' => [],
            'languages_source' => 'primary', 'language_line' => '', 'calendar' => null, 'recent_repos' => [],
        ];
        if (!github_valid_username($username)) {
            return ['status' => 'error', 'error' => 'Invalid GitHub username.'] + $base;
        }
        $u = rawurlencode($username);
        $res = github_http_multi([
            'profile' => "https://api.github.com/users/{$u}",
            'repos' => "https://api.github.com/users/{$u}/repos?per_page=100&sort=pushed&type=owner",
            'calendar' => "https://github.com/users/{$u}/contributions",
        ]);

        $p = $res['profile'];
        if ($p['status'] === 404) {
            return ['status' => 'not_found', 'fetched_at' => $now, 'error' => null] + $base;
        }
        if ($p['status'] !== 200 || !is_array($profile = json_decode($p['body'], true))) {
            $limited = github_is_rate_limited($p);
            return [
                'rate_limited' => $limited,
                'error' => $limited ? 'GitHub rate limit reached. Try again later.'
                    : ($p['status'] === 0 ? 'GitHub could not be reached.' : 'GitHub answered with an error (' . $p['status'] . ').'),
            ] + $base;
        }

        $out = $base;
        $out['status'] = 'ok';
        $out['fetched_at'] = $now;
        $out['profile'] = github_profile_fields($profile);
        if ($out['profile']['login'] !== '') {
            $out['username'] = $out['profile']['login'];
        }

        $repos = [];
        if ($res['repos']['status'] === 200 && is_array($decoded = json_decode($res['repos']['body'], true))) {
            $repos = array_values(array_filter($decoded, 'is_array'));
        } elseif (github_is_rate_limited($res['repos'])) {
            $out['rate_limited'] = true;
        }

        // Languages: exact bytes with a token, primary language by size without.
        $bytes = [];
        if ($out['token_used'] && $repos) {
            $own = array_values(array_filter($repos, static fn ($r) => empty($r['fork']) && !empty($r['name'])));
            usort($own, static fn ($a, $b) => strcmp((string) ($b['pushed_at'] ?? ''), (string) ($a['pushed_at'] ?? '')));
            $reqs = [];
            foreach (array_slice($own, 0, GITHUB_LANG_REPOS) as $r) {
                if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/', (string) $r['name'])) continue;
                $reqs[(string) $r['name']] = "https://api.github.com/repos/{$u}/" . rawurlencode((string) $r['name']) . '/languages';
            }
            foreach (github_http_multi($reqs) as $name => $lr) {
                if ($lr['status'] === 200 && is_array($l = json_decode($lr['body'], true))) {
                    $bytes[$name] = $l;
                }
            }
        }
        $out['languages'] = github_aggregate_languages($repos, $bytes);
        $out['languages_source'] = $bytes ? 'bytes' : 'primary';
        $out['language_line'] = github_language_line($out['languages']);
        $out['recent_repos'] = github_recent_repos($repos);

        // Contribution calendar, falling back to the public events feed.
        $parsed = $res['calendar']['status'] === 200 ? github_parse_contributions($res['calendar']['body']) : null;
        if ($parsed !== null) {
            $out['calendar'] = github_calendar_block($parsed['days'], $today, 'calendar', $parsed['total']);
        } else {
            $ev = github_http_multi(['events' => "https://api.github.com/users/{$u}/events/public?per_page=100"])['events'];
            if ($ev['status'] === 200 && is_array($events = json_decode($ev['body'], true))) {
                $out['calendar'] = github_calendar_block(github_days_from_events($events, $today), $today, 'events');
            } elseif (github_is_rate_limited($ev)) {
                $out['rate_limited'] = true;
            }
        }
        return $out;
    }

    /** The cache only (null when this username has never been fetched). */
    function github_profile_cached(string $username): ?array
    {
        $c = github_cache_read($username);
        if ($c !== null) {
            $c['from_cache'] = true;
            $c['stale'] = !github_cache_is_fresh($c, time());
        }
        return $c;
    }

    /**
     * Cached-or-fetched summary. $force skips the 6-hour freshness, but the
     * network is still tried at most once per 10 minutes per username. When the
     * attempt fails, the last good data is returned with error / rate_limited set.
     * Adds: from_cache (bool), stale (bool), refresh_wait (seconds until a refresh is allowed).
     */
    function github_profile_summary(string $username, bool $force = false): array
    {
        $now = time();
        $cached = github_cache_read($username);
        $wait = github_refresh_wait($cached, $now);
        $useCache = $cached !== null && ($wait > 0 || (!$force && github_cache_is_fresh($cached, $now)));
        if ($useCache) {
            return $cached + ['from_cache' => true, 'stale' => !github_cache_is_fresh($cached, $now), 'refresh_wait' => $wait];
        }

        $lock = null;
        if (!is_dir(github_cache_dir())) @mkdir(github_cache_dir(), 0700, true);
        $lockFile = github_cache_file($username) . '.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock) {
            flock($lock, LOCK_EX);   // another request may be fetching the same user: wait for it
            $again = github_cache_read($username);
            if ($again !== null && github_refresh_wait($again, time()) > 0) {
                flock($lock, LOCK_UN);
                fclose($lock);
                return $again + ['from_cache' => true, 'stale' => !github_cache_is_fresh($again, time()), 'refresh_wait' => github_refresh_wait($again, time())];
            }
        }

        $live = github_fetch_live($username);
        if ($live['status'] === 'error' && $cached !== null && ($cached['status'] ?? '') !== 'error') {
            // Keep the last good data; remember the failure and when we tried.
            $payload = array_merge($cached, [
                'attempted_at' => $live['attempted_at'],
                'rate_limited' => $live['rate_limited'],
                'error' => $live['error'],
            ]);
        } else {
            $payload = $live;
        }
        github_cache_write($username, $payload);
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $fromCache = $payload !== $live;
        return $payload + [
            'from_cache' => $fromCache,
            'stale' => $fromCache,
            'refresh_wait' => GITHUB_REFRESH_GAP,
        ];
    }
}
