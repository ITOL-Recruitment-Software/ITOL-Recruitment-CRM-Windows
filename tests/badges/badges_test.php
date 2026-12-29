<?php
/** Streaks, badges and targets. Run: php tests/badges/badges_test.php */
declare(strict_types=1);

require __DIR__ . '/../../includes/badges.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $what\n";
    }
};
$root = dirname(__DIR__, 2);
$src = static fn(string $rel): string => (string) file_get_contents($root . '/' . $rel);
$hol = ['2026-12-25' => 'Christmas Day', '2026-12-28' => 'Boxing Day (substitute)'];
$set = static fn(array $d): array => array_fill_keys($d, true);

// ── Working days ────────────────────────────────────────────────
$check(badge_is_working_day('2026-12-29', $hol) && !badge_is_working_day('2026-12-26', $hol) && !badge_is_working_day('2026-12-25', $hol), 'weekends and bank holidays are not working days');
$check(badge_word_count('') === 0 && badge_word_count(' ok ') === 1 && badge_word_count("Called Ben\nabout <b>CV</b>") === 4, 'word count');

// ── Notes streak ────────────────────────────────────────────────
// Tue 29 Dec; Fri 25 and Mon 28 are bank holidays, 26–27 the weekend.
$s = badge_notes_streak($set(['2026-12-22', '2026-12-23', '2026-12-24', '2026-12-29']), '2026-12-29', $hol);
$check($s['current'] === 4, 'holidays and weekend do not break the streak');
$s = badge_notes_streak($set(['2026-12-22', '2026-12-23', '2026-12-24']), '2026-12-29', $hol);
$check($s['current'] === 3, 'no note yet today: streak still runs');
$s = badge_notes_streak($set(['2026-12-21', '2026-12-23', '2026-12-24']), '2026-12-29', $hol);
$check($s['current'] === 2 && $s['best'] === 2, 'a missed working day breaks it');
$s = badge_notes_streak($set(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-14', '2026-12-24']), '2026-12-29', $hol);
$check($s['current'] === 1 && $s['best'] === 6, 'best streak remembered');
$check(badge_notes_streak([], '2026-12-29', $hol) === ['current' => 0, 'best' => 0], 'no notes');
$check(badge_notes_streak($set(['2026-12-26']), '2026-12-29', $hol)['current'] === 0, 'weekend notes do not count');

// ── Follow-up streak ────────────────────────────────────────────
$days = [
    '2026-12-17' => ['due' => 1, 'on_time' => 0],
    '2026-12-21' => ['due' => 2, 'on_time' => 2],
    '2026-12-23' => ['due' => 1, 'on_time' => 1],
];
$check(badge_followup_streak($days, '2026-12-29', $hol) === 2, 'days with tasks all on time; days with none skipped; a late one stops it');
$check(badge_followup_streak($days + ['2026-12-29' => ['due' => 1, 'on_time' => 0]], '2026-12-29', $hol) === 2, 'today not done yet does not break it');
$check(badge_followup_streak($days + ['2026-12-29' => ['due' => 1, 'on_time' => 1]], '2026-12-29', $hol) === 3, 'today done counts');
$check(badge_followup_streak($days + ['2026-12-24' => ['due' => 1, 'on_time' => 0]], '2026-12-29', $hol) === 0, 'late yesterday breaks it');

// ── Runs and badges ─────────────────────────────────────────────
$check(badge_runs([true, true, false, true]) === ['best' => 2, 'current' => 1], 'runs');
$p = ['placed_total' => 1, 'target_months' => ['2026-12'], 'quick' => ['best' => 10, 'current' => 3], 'notes' => ['best' => 20, 'current' => 4],
      'clean_months' => ['2026-10', '2026-11'], 'fast_placements' => 0, 'month' => ['label' => 'December', 'placed' => 1, 'target' => 1]];
$e = badge_earned_from($p);
$check(array_keys($e) === ['first_placement', 'target_met', 'quick_responder', 'note_keeper_5', 'note_keeper_20', 'clean_slate'], 'earned badges');
$check($e['clean_slate'] === ['2026-10', '2026-11'] && $e['target_met'] === ['2026-12'], 'monthly badges per month');
$check(!isset(badge_earned_from($p, ['clean_slate'])['clean_slate']), 'badges turned off are not awarded');
$check(badge_progress_text('note_keeper_50', $p) === '4 of 50 days' && badge_progress_text('quick_responder', $p) === '3 of 10 in a row', 'locked progress');
$check(count(BADGE_DEFS) === 8, 'eight badges');
foreach (BADGE_DEFS as $k => $d) {
    $svg = $src('assets/img/badges/' . $d['img']);
    $check(str_starts_with(ltrim($svg), '<svg') && !preg_match('/<script|on\w+=|javascript:/i', $svg), "$k artwork exists and is safe");
}

// ── Wiring and safety ───────────────────────────────────────────
$inc = $src('includes/badges.php');
$check(!preg_match('/\b(ALTER|DROP|TRUNCATE)\b/i', $inc) && !preg_match('/(UPDATE|DELETE FROM|INSERT INTO)\s+(notes|tasks|contacts|users)\b/i', $inc), 'never changes notes, tasks, students or users');
$check(str_contains($inc, "'enabled' => false"), 'off by default');
$mig = $src('database/migrations/2027_01_05_badges.sql');
$check(substr_count($mig, 'CREATE TABLE IF NOT EXISTS') === 3 && !preg_match('/^\s*(ALTER|DROP|UPDATE|DELETE|INSERT)\b/mi', $mig), 'migration only adds three tables');
$dash = $src('pages/Boss_dashboard.php');
$check(str_contains($dash, "if (\$bdSettings['enabled'])") && str_contains($dash, 'badge_progress_card('), 'dashboard card only when turned on');
$check(str_contains($src('pages/reports.php'), "id=\"badges\""), 'team view in Reports');
$check(str_contains($src('pages/settings.php'), "'bd_save'") && str_contains($src('pages/settings.php'), "'bd_targets'"), 'Settings tab');
$check(str_contains($src('actions/badges_seen.php'), 'CsrfToken::verify'), 'seen action checks CSRF');
$check(!str_contains($src('assets/js/badges.js'), 'innerHTML'), 'badges.js uses DOM calls only');
$check(str_contains($src('includes/notifications.php'), "'badge_earned'"), 'badge alert type');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
