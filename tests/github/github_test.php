<?php
/**
 * Tests for the pure helpers in includes/github.php (no network, no database).
 * Run: php tests/github/github_test.php — exits non-zero on failure.
 */
declare(strict_types=1);
require __DIR__ . '/../../includes/github.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) { $failures++; fwrite(STDERR, "FAIL: $what\n"); }
};

// ── Usernames from messy links ──────────────────────────────
$good = [
    'https://github.com/octocat' => 'octocat',
    'github.com/octocat/' => 'octocat',
    'http://www.github.com/octo-cat?tab=repositories' => 'octo-cat',
    'https://GitHub.com/OctoCat#readme' => 'OctoCat',
    'octocat' => 'octocat',
    '@octocat' => 'octocat',
    '  https://github.com/octocat  ' => 'octocat',
    'https://github.com/octocat/hello-world' => 'octocat',
    'https://github.com/octocat/hello-world/tree/main/src' => 'octocat',
    'https://github.com/users/octocat/contributions' => 'octocat',
    'www.github.com/a' => 'a',
    'https://github.com/' . str_repeat('a', 39) => str_repeat('a', 39),
];
foreach ($good as $in => $want) {
    $check(github_username_from_url($in) === $want, "username from '$in'");
}
$bad = [
    '', '   ', 'https://github.com', 'https://github.com/', 'https://github.com/orgs/acme', 'https://github.com/settings/profile',
    'https://github.com/features', 'https://github.com/explore', 'https://github.com/login', 'https://github.com/search?q=x',
    'https://gitlab.com/octocat', 'https://github.com.evil.com/octocat', 'https://evil.com/github.com/octocat',
    'https://github.com/-octocat', 'https://github.com/octocat-', 'https://github.com/octo--cat', 'octo cat', 'octo_cat',
    'https://github.com/' . str_repeat('a', 40), 'javascript:alert(1)', 'https://user@github.com/octocat',
    'ftp://github.com/octocat', 'https://gist.github.com/octocat', 'https://github.com/../../etc/passwd',
];
foreach ($bad as $in) {
    $check(github_username_from_url($in) === null, "rejected '$in'");
}
$check(github_username_from_url(null) === null, 'null rejected');
$check(github_url_allowed('https://api.github.com/users/x') && github_url_allowed('https://github.com/users/x/contributions'), 'GitHub hosts allowed');
$check(!github_url_allowed('http://api.github.com/users/x') && !github_url_allowed('https://evil.com/') && !github_url_allowed('https://github.com:8443/x')
    && !github_url_allowed('https://u:p@github.com/x') && !github_url_allowed('https://api.github.com.evil.com/x'), 'other hosts refused');

// Refused URLs never reach the transport
$called = [];
github_set_transport(static function (array $reqs) use (&$called) { $called = $reqs; return array_map(fn () => ['status' => 200, 'body' => '{}', 'headers' => []], $reqs); });
$r = github_http_multi(['a' => 'https://evil.com/x', 'b' => 'https://api.github.com/users/x']);
$check($r['a']['status'] === 0 && array_keys($called) === ['b'], 'transport only sees allowed URLs');
github_set_transport(null);

// ── Courses ─────────────────────────────────────────────────
$check(github_course_labels() === ['Data' => 'Data Analysis', 'Coding' => 'Coding', 'AI_Engineer' => 'AI Engineering'], 'course labels');
foreach (['Data', 'data', 'Data Analysis', 'Coding', 'AI_Engineer', 'AI Engineer', 'ai_engineering'] as $c) {
    $check(github_is_tech_course($c), "tech course: $c");
}
foreach (['BA', 'Cyber', 'IT', 'PM', '', null, 'Database'] as $c) {
    $check(!github_is_tech_course($c), 'not a tech course: ' . var_export($c, true));
}
$check(github_course_label('AI_Engineer') === 'AI Engineering' && github_course_label('Data') === 'Data Analysis' && github_course_label('BA') === 'BA', 'course label lookup');
foreach (github_course_db_values() as $v) {
    $check(github_is_tech_course($v), "db value maps to a tech course: $v");
}

// ── Languages ───────────────────────────────────────────────
$repos = [
    ['name' => 'a', 'language' => 'Python', 'size' => 600, 'fork' => false],
    ['name' => 'b', 'language' => 'SQL', 'size' => 300, 'fork' => false],
    ['name' => 'c', 'language' => 'Python', 'size' => 0, 'fork' => false],
    ['name' => 'd', 'language' => 'Go', 'size' => 99999, 'fork' => true],      // forks ignored
    ['name' => 'e', 'language' => null, 'size' => 50, 'fork' => false],       // no language ignored
    ['name' => 'f', 'language' => 'HTML', 'size' => 99, 'fork' => false],
];
$langs = github_aggregate_languages($repos);
$check(array_column($langs, 'name') === ['Python', 'SQL', 'HTML'], 'languages by size, forks ignored');
$check($langs[0]['percent'] === 60.1 && $langs[1]['percent'] === 30.0 && $langs[2]['percent'] === 9.9, 'percentages: ' . json_encode(array_column($langs, 'percent')));
$check($langs[0]['color'] === '#3572A5' && github_language_color('Klingon') === '#9ca3af', 'colours and grey fallback');
$check(github_language_line($langs) === 'Mostly Python', 'one dominant language');
$check(github_language_line([['name' => 'Python', 'percent' => 50], ['name' => 'SQL', 'percent' => 30]]) === 'Mostly Python and SQL', 'two languages');
$check(github_language_line([]) === '' && github_aggregate_languages([]) === [], 'no languages');

$bytes = ['r1' => ['Python' => 7000, 'Jupyter Notebook' => 2000], 'r2' => ['Python' => 1000]];
$byBytes = github_aggregate_languages($repos, $bytes);
$check(array_column($byBytes, 'name') === ['Python', 'Jupyter Notebook'] && $byBytes[0]['percent'] === 80.0 && $byBytes[1]['percent'] === 20.0, 'exact bytes win over primary language');

$many = [];
foreach (['A' => 50, 'B' => 40, 'C' => 30, 'D' => 25, 'E' => 20, 'F' => 15, 'G' => 10, 'H' => 8, 'I' => 1, 'J' => 1] as $n => $s) {
    $many[] = ['name' => $n, 'language' => $n, 'size' => $s];
}
$m = github_aggregate_languages($many);
$check(count($m) === 9 && $m[8]['name'] === 'Other' && $m[8]['percent'] === 1.0 && $m[7]['name'] === 'H', 'tail goes into Other');
$check(abs(array_sum(array_column($m, 'percent')) - 100) < 0.6, 'percentages add up to ~100');
$check(github_language_line($m) === 'Mostly A and B', 'Other is never "mostly"');
$sliver = github_aggregate_languages([['language' => 'Python', 'size' => 998], ['language' => 'Shell', 'size' => 2]]);
$check(array_column($sliver, 'name') === ['Python', 'Other'] && $sliver[1]['percent'] === 0.2, 'languages under 0.5% go into Other');

// ── Contribution calendar parsing ───────────────────────────
$fixture = <<<'HTML'
<div class="js-yearly-contributions">
<h2 id="js-contribution-activity-description" class="f4 text-normal mb-2">
      1,234
      contributions
        in the last year
</h2>
<table class="ContributionCalendar-grid js-calendar-graph-table" role="grid">
<tbody>
<tr style="height: 10px">
  <td class="ContributionCalendar-label" style="position: relative"><span class="sr-only">Sunday</span></td>
  <td tabindex="0" data-ix="0" aria-selected="false" aria-describedby="contribution-graph-legend-level-0" style="width: 10px" data-date="2026-12-13" id="contribution-day-component-0-0" data-level="0" role="gridcell" data-view-component="true" class="ContributionCalendar-day"></td>
  <td tabindex="0" data-ix="1" data-date="2026-12-20" id="contribution-day-component-0-1" data-level="2" role="gridcell" class="ContributionCalendar-day"></td>
</tr>
<tr style="height: 10px">
  <td tabindex="0" data-ix="0" data-date="2026-12-14" id="contribution-day-component-1-0" data-level="1" role="gridcell" class="ContributionCalendar-day"></td>
  <td tabindex="0" data-ix="1" data-date="2026-12-21" id="contribution-day-component-1-1" data-level="4" role="gridcell" class="ContributionCalendar-day"></td>
</tr>
<tr style="height: 10px">
  <td tabindex="0" data-ix="0" data-date="2026-12-15" id="contribution-day-component-2-0" data-level="3" role="gridcell" class="ContributionCalendar-day"></td>
  <td tabindex="0" data-ix="1" data-date="2026-12-22" id="contribution-day-component-2-1" data-level="1" role="gridcell" class="ContributionCalendar-day"></td>
</tr>
</tbody>
</table>
<tool-tip id="tooltip-1" for="contribution-day-component-0-0" popover="manual" data-direction="n" data-type="label" class="sr-only position-absolute">No contributions on December 13th.</tool-tip>
<tool-tip id="tooltip-2" for="contribution-day-component-0-1" popover="manual" class="sr-only position-absolute">5 contributions on December 20th.</tool-tip>
<tool-tip id="tooltip-3" for="contribution-day-component-1-0" popover="manual" class="sr-only position-absolute">1 contribution on December 14th.</tool-tip>
<tool-tip id="tooltip-4" for="contribution-day-component-1-1" popover="manual" class="sr-only position-absolute">1,024 contributions on December 21st.</tool-tip>
<tool-tip id="tooltip-5" for="contribution-day-component-2-0" popover="manual" class="sr-only position-absolute">9 contributions on December 15th.</tool-tip>
<tool-tip id="tooltip-6" for="contribution-day-component-2-1" popover="manual" class="sr-only position-absolute">2 contributions on December 22nd.</tool-tip>
</div>
HTML;
$parsed = github_parse_contributions($fixture);
$check(is_array($parsed) && count($parsed['days']) === 6, 'six days parsed');
$check($parsed['total'] === 1234, 'headline total parsed');
$check($parsed['days']['2026-12-13'] === ['c' => 0, 'l' => 0], 'no contributions day');
$check($parsed['days']['2026-12-20'] === ['c' => 5, 'l' => 2], 'count from tooltip, level from cell');
$check($parsed['days']['2026-12-21']['c'] === 1024, 'thousands separator');
$check(array_keys($parsed['days']) === ['2026-12-13', '2026-12-14', '2026-12-15', '2026-12-20', '2026-12-21', '2026-12-22'], 'days sorted');
$check(github_parse_contributions('<html><body>Not found</body></html>') === null, 'no cells → null');
$check(github_count_from_text('No contributions on May 5th.') === 0 && github_count_from_text('1 contribution on May 5th') === 1 && github_count_from_text('hello') === null, 'tooltip text');
$noTips = github_parse_contributions('<td data-date="2026-01-02" data-level="3"></td><td data-date="2026-01-03" data-level="0"></td><td data-date="2026-02-30" data-level="1"></td>');
$check($noTips['days']['2026-01-02'] === ['c' => 1, 'l' => 3] && $noTips['days']['2026-01-03']['c'] === 0 && !isset($noTips['days']['2026-02-30']) && $noTips['total'] === null, 'cells without tooltips, impossible dates skipped');

// ── Streaks ─────────────────────────────────────────────────
$d = static function (array $counts): array {
    $out = [];
    foreach ($counts as $date => $c) $out[$date] = ['c' => $c, 'l' => $c ? 1 : 0];
    return $out;
};
$s = github_calendar_stats($parsed['days'], '2026-12-22');
$check($s['current_streak'] === 3 && $s['longest_streak'] === 3, 'streaks from fixture: ' . json_encode($s));
$check($s['total'] === 1041 && $s['busiest'] === ['date' => '2026-12-21', 'count' => 1024] && $s['last_contribution'] === '2026-12-22', 'total, busiest, last');
// Nothing yet today: streak counts from yesterday
$s = github_calendar_stats($d(['2026-12-20' => 1, '2026-12-21' => 2, '2026-12-22' => 0]), '2026-12-22');
$check($s['current_streak'] === 2, 'streak alive when today is empty');
// Gap yesterday and today: streak broken
$s = github_calendar_stats($d(['2026-12-19' => 1, '2026-12-20' => 2, '2026-12-21' => 0, '2026-12-22' => 0]), '2026-12-22');
$check($s['current_streak'] === 0 && $s['longest_streak'] === 2 && $s['last_contribution'] === '2026-12-20', 'streak broken by a gap');
// Longest across a month and year boundary, with a missing (absent) day breaking it
$s = github_calendar_stats($d(['2025-12-30' => 1, '2025-12-31' => 1, '2026-01-01' => 1, '2026-01-02' => 1, '2026-01-04' => 1]), '2026-03-01');
$check($s['longest_streak'] === 4 && $s['current_streak'] === 0, 'longest over new year, absent day breaks');
$s = github_calendar_stats([], '2026-12-22');
$check($s === ['total' => 0, 'current_streak' => 0, 'longest_streak' => 0, 'busiest' => null, 'last_contribution' => null], 'empty calendar');
// Future days ignored
$s = github_calendar_stats($d(['2026-12-22' => 1, '2026-12-23' => 5]), '2026-12-22');
$check($s['total'] === 1 && $s['current_streak'] === 1, 'future days ignored');

// ── Grid ────────────────────────────────────────────────────
$g = github_calendar_weeks($parsed['days'], '2026-12-22');
$check(count($g['weeks']) === 53 && count($g['weeks'][0]) === 7, '53 weeks × 7 days');
$check($g['weeks'][52][0][0] === '2026-12-20' && $g['weeks'][52][2] === ['2026-12-22', 2, 1] && $g['weeks'][52][3] === null, 'last week ends today (Tuesday)');
$check($g['weeks'][0][0][0] === '2025-12-21' && $g['start'] === '2025-12-21', 'first column starts on a Sunday a year back');
$check($g['weeks'][51][1] === ['2026-12-14', 1, 1] && $g['weeks'][10][3] === [$g['weeks'][10][3][0], 0, 0], 'cells carry counts, missing days are zero');
$labels = array_column($g['months'], 'label');
$check(count($labels) >= 12 && count($labels) <= 13 && $labels[0] === 'Jan' && end($labels) === 'Dec', 'month labels: ' . implode(',', $labels));
$weeksIdx = array_column($g['months'], 'week');
$check($weeksIdx === array_values(array_unique($weeksIdx)) && $weeksIdx[0] >= 0, 'month labels in order');
$partial = github_calendar_weeks($d(['2026-12-01' => 1]), '2026-12-22', 53, false);
$check($partial['weeks'][0][0] === null && $partial['weeks'][49][2] === ['2026-12-01', 1, 1], 'partial grid leaves the unknown past empty');

$block = github_calendar_block($parsed['days'], '2026-12-22', 'calendar', 1234);
$check($block['total'] === 1234 && $block['partial'] === false && $block['source'] === 'calendar', 'headline total wins for the full calendar');

// Events fallback
$events = [
    ['type' => 'PushEvent', 'created_at' => '2026-12-22T10:00:00Z', 'payload' => ['size' => 3, 'distinct_size' => 2]],
    ['type' => 'PushEvent', 'created_at' => '2026-12-21T10:00:00Z', 'payload' => []],
    ['type' => 'PullRequestEvent', 'created_at' => '2026-12-21T11:00:00Z', 'payload' => ['action' => 'closed']],
    ['type' => 'IssuesEvent', 'created_at' => '2026-12-20T11:00:00Z', 'payload' => ['action' => 'opened']],
    ['type' => 'WatchEvent', 'created_at' => '2026-12-19T11:00:00Z', 'payload' => []],
    ['type' => 'PushEvent', 'created_at' => '2026-01-01T11:00:00Z', 'payload' => ['size' => 9]],   // older than 90 days
];
$ev = github_days_from_events($events, '2026-12-22');
$check(count($ev) === 90 && $ev['2026-12-22']['c'] === 2 && $ev['2026-12-21']['c'] === 1 && $ev['2026-12-20']['c'] === 1 && $ev['2026-12-19']['c'] === 0, 'events → day counts');
$check($ev['2026-12-22']['l'] === 4 && $ev['2026-12-21']['l'] >= 1 && $ev['2026-12-19']['l'] === 0, 'event levels by quartile');
$evBlock = github_calendar_block($ev, '2026-12-22', 'events');
$check($evBlock['partial'] === true && $evBlock['total'] === 4 && $evBlock['current_streak'] === 3, 'events calendar is partial');

// ── Compact card data ───────────────────────────────────────
$summary = [
    'username' => 'octocat', 'status' => 'ok', 'fetched_at' => 1, 'profile' => ['avatar_url' => 'https://avatars.githubusercontent.com/u/1', 'name' => 'Octo', 'html_url' => 'https://github.com/octocat'],
    'languages' => $m, 'calendar' => $block, 'recent_repos' => [['pushed_at' => '2026-12-22T09:00:00Z']],
];
$c = github_compact($summary);
$check(count($c['weeks']) === 12 && $c['total'] === 1234 && count($c['languages']) === 3 && $c['last_active'] === '2026-12-22', 'compact summary');
$check(github_recent_repos([['name' => 'old', 'pushed_at' => '2020-01-01T00:00:00Z'], ['name' => 'new', 'pushed_at' => '2026-01-01T00:00:00Z', 'html_url' => 'https://evil.com/x'], ['name' => 'fork', 'fork' => true, 'pushed_at' => '2027-01-01T00:00:00Z']])[0]['name'] === 'new', 'recent repos newest first, forks skipped');
$check(github_recent_repos([['name' => 'new', 'html_url' => 'https://evil.com/x']])[0]['html_url'] === null, 'repo links must be GitHub');
$check(github_profile_fields(['login' => 'x', 'avatar_url' => 'https://evil.com/a.png'])['avatar_url'] === null, 'avatar must be GitHub-hosted');

// ── Cache rules ─────────────────────────────────────────────
$now = 1_800_000_000;
$fresh = ['v' => GITHUB_PAYLOAD_VERSION, 'fetched_at' => $now - 3600, 'attempted_at' => $now - 3600, 'error' => null];
$check(github_cache_is_fresh($fresh, $now), '1 hour old is fresh');
$check(!github_cache_is_fresh(['fetched_at' => $now - 6 * 3600] + $fresh, $now), '6 hours old is stale');
$check(github_cache_is_fresh(['fetched_at' => $now - 6 * 3600 + 1] + $fresh, $now), 'just under 6 hours is fresh');
$check(!github_cache_is_fresh(['error' => 'GitHub could not be reached.'] + $fresh, $now), 'a failed refresh is not fresh');
$check(!github_cache_is_fresh(['v' => 0] + $fresh, $now) && !github_cache_is_fresh(null, $now), 'old format / missing not fresh');
$check(github_refresh_wait(['attempted_at' => $now - 60], $now) === 540, 'refresh waits 10 minutes from the last attempt');
$check(github_refresh_wait(['attempted_at' => $now - 600], $now) === 0 && github_refresh_wait(null, $now) === 0, 'refresh allowed after 10 minutes / with no cache');
$check(github_cache_file('OctoCat') === github_cache_dir() . '/octocat.json', 'cache file per lower-case username');

// ── Fetch with a fake transport (no network) ────────────────
$calls = 0;
github_set_transport(static function (array $reqs) use (&$calls, $fixture) {
    $out = [];
    foreach ($reqs as $k => $url) {
        $calls++;
        if (str_ends_with($url, '/users/ghost-user')) { $out[$k] = ['status' => 404, 'body' => '{"message":"Not Found"}', 'headers' => []]; continue; }
        if (str_contains($url, '/users/limited')) { $out[$k] = ['status' => 403, 'body' => '{"message":"API rate limit exceeded"}', 'headers' => ['x-ratelimit-remaining' => '0']]; continue; }
        if (str_ends_with($url, '/users/octocat')) { $out[$k] = ['status' => 200, 'body' => json_encode(['login' => 'octocat', 'name' => 'The Octocat', 'public_repos' => 8, 'avatar_url' => 'https://avatars.githubusercontent.com/u/583231']), 'headers' => []]; continue; }
        if (str_contains($url, '/repos?')) { $out[$k] = ['status' => 200, 'body' => json_encode([['name' => 'Hello', 'language' => 'Python', 'size' => 10, 'pushed_at' => '2026-12-01T00:00:00Z', 'html_url' => 'https://github.com/octocat/Hello']]), 'headers' => []]; continue; }
        if (str_ends_with($url, '/contributions')) { $out[$k] = ['status' => 200, 'body' => $fixture, 'headers' => []]; continue; }
        $out[$k] = ['status' => 500, 'body' => '', 'headers' => []];
    }
    return $out;
});
$live = github_fetch_live('octocat', '2026-12-22');
$check($live['status'] === 'ok' && $live['profile']['name'] === 'The Octocat' && $live['calendar']['total'] === 1234 && $live['languages'][0]['name'] === 'Python' && $live['recent_repos'][0]['name'] === 'Hello', 'live fetch builds the summary');
$check(github_fetch_live('ghost-user', '2026-12-22')['status'] === 'not_found', '404 → not_found');
$lim = github_fetch_live('limited', '2026-12-22');
$check($lim['status'] === 'error' && $lim['rate_limited'] === true, 'rate limit detected');
github_set_transport(null);

echo "$checks checks, $failures failures\n";
exit($failures === 0 ? 0 : 1);
