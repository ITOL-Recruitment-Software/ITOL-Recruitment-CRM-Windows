<?php
/**
 * Markup for streaks and badges (includes/badges.php): the badge pictures,
 * the "My progress" card and the new-badge pop-up. Styles: assets/css/badges.css.
 */
declare(strict_types=1);

require_once __DIR__ . '/badges.php';

function badge_e($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** One badge picture: in colour when earned, greyed out with its progress when not. */
function badge_icon(array $b, string $size = 'md'): string
{
    $title = $b['label'] . ': ' . $b['desc'] . ($b['earned'] ? ($b['times'] > 1 ? ' Earned ' . $b['times'] . ' times.' : ' Earned.') : ' Locked: ' . $b['hint'] . '.');
    return '<span class="bd-badge bd-badge--' . badge_e($size) . ($b['earned'] ? ' is-earned' : ' is-locked') . '" title="' . badge_e($title) . '">'
        . '<img src="../assets/img/badges/' . badge_e($b['img']) . '" alt="' . badge_e($b['label'] . ($b['earned'] ? '' : ' (locked)')) . '" width="56" height="65" loading="lazy">'
        . ($b['times'] > 1 ? '<span class="bd-times">×' . (int) $b['times'] . '</span>' : '')
        . '</span>';
}

/** The three numbers: notes streak, follow-up streak, this month's target. */
function badge_stats(array $p): string
{
    $days = static fn(int $n): string => $n . ' ' . ($n === 1 ? 'day' : 'days');
    $m = $p['month'];
    $target = $m['target'] > 0 ? $m['placed'] . ' of ' . $m['target'] . ' placed' : $m['placed'] . ' placed (no target set)';
    return '<div class="bd-side"><dl class="bd-stats">'
        . '<div><dt>Notes streak</dt><dd>' . badge_e($days($p['notes']['current'])) . ($p['notes']['best'] > $p['notes']['current'] ? ' <span>best ' . (int) $p['notes']['best'] . '</span>' : '') . '</dd></div>'
        . '<div><dt>Follow-up streak</dt><dd>' . badge_e($days($p['followup'])) . '</dd></div>'
        . '<div><dt>' . badge_e($m['label']) . ' target</dt><dd>' . badge_e($target) . '</dd></div>'
        . '</dl>'
        . ($m['target'] > 0 ? '<div class="bd-bar" role="progressbar" aria-label="' . badge_e($m['label']) . ' target" aria-valuemin="0" aria-valuemax="' . (int) $m['target'] . '" aria-valuenow="' . (int) min($m['placed'], $m['target']) . '"><span style="width:' . (int) min(100, round(100 * $m['placed'] / $m['target'])) . '%"></span></div>' : '') . '</div>';
}

function badge_progress_card(array $p, bool $teamLink): string
{
    $icons = '';
    foreach ($p['badges'] as $b) {
        $icons .= badge_icon($b, 'sm');
    }
    return '<section class="dash-panel home-card bd-card" id="myProgress" aria-labelledby="bdTitle">'
        . '<header class="home-card__head"><h3 id="bdTitle">My progress <span class="bd-count">' . (int) $p['earned_count'] . ' of ' . count($p['badges']) . ' badges</span></h3>'
        . ($teamLink ? '<a class="home-card__link" href="reports.php#badges">Team badges</a>' : '')
        . '</header>'
        . '<div class="bd-body"><div class="bd-icons">' . $icons . '</div>' . badge_stats($p) . '</div>'
        . '<p class="bd-note">Streaks count working days only: weekends and bank holidays don\'t break them.</p>'
        . '</section>';
}

/** Pop-up for badges earned since last time. */
function badge_celebration(array $unseen, string $csrf): string
{
    if (!$unseen) {
        return '';
    }
    $items = '';
    foreach ($unseen as $u) {
        $def = BADGE_DEFS[$u['badge']];
        $when = $u['period'] !== '' ? ' (' . date('F Y', strtotime($u['period'] . '-01')) . ')' : '';
        $items .= '<li class="bd-new"><img src="../assets/img/badges/' . badge_e($def['img']) . '" alt="" width="84" height="98">'
            . '<div><strong>' . badge_e($def['label'] . $when) . '</strong><span>' . badge_e($def['desc']) . '</span></div></li>';
    }
    $title = count($unseen) === 1 ? 'New badge!' : count($unseen) . ' new badges!';
    return '<div id="badgeModal" class="crm-modal bd-modal" hidden role="dialog" aria-modal="true" aria-labelledby="bdModalTitle" data-csrf="' . badge_e($csrf) . '">'
        . '<div class="crm-modal__dialog bd-modal__dialog">'
        . '<div class="bd-confetti" aria-hidden="true">' . str_repeat('<i></i>', 18) . '</div>'
        . '<h2 class="bd-modal__title" id="bdModalTitle">' . badge_e($title) . '</h2>'
        . '<ul class="bd-new-list">' . $items . '</ul>'
        . '<div class="bd-modal__foot"><button type="button" class="crm-btn crm-btn--primary" id="badgeSeen">Nice!</button></div>'
        . '</div></div>';
}
