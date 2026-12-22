<?php
/**
 * Job market news.
 *
 * UK employment and careers stories from the last 7 days (includes/news.php,
 * cached for 30 minutes), a featured lead story, a searchable grid of
 * articles and a list of useful links for candidates.
 *
 *   ?refresh=1   fetch the news again now. Only allowed when the saved copy is
 *                at least 5 minutes old, so the news sites aren't hammered.
 */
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

$username = (string) $_SESSION['username'];
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/abort.php';
require_once __DIR__ . '/../includes/news.php';

if (!isset($conn) || !$conn) {
    abort(503, 'Database connection unavailable.');
}

// Rate limiting: 100 requests per 60 seconds per user (same as the other pages)
$limit = 100;
$timeWindow = 60;
$key = 'rate_limit_' . $username;
$currentTime = time();
if (!isset($_SESSION[$key]) || !is_array($_SESSION[$key])) {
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
unset($rateLimit);

/* ── Refresh now (at most once every 5 minutes, for everyone) ── */
const NEWS_MIN_REFRESH = 300;
if (isset($_GET['refresh'])) {
    $file = crm_job_news_cache_file();
    $age = is_file($file) ? time() - (int) filemtime($file) : PHP_INT_MAX;
    if ($age < NEWS_MIN_REFRESH) {
        $wait = (int) ceil((NEWS_MIN_REFRESH - $age) / 60);
        $_SESSION['news_flash'] = ['info', 'The news was updated less than 5 minutes ago. You can refresh again in ' . $wait . ' minute' . ($wait === 1 ? '' : 's') . '.'];
    } else {
        $before = is_file($file) ? (string) @file_get_contents($file) : '';
        $previous = json_decode($before, true);
        $fresh = crm_job_news(0);
        if (!$fresh['items'] && !empty($previous['items'])) {
            // Every source failed: keep the stories we already had
            @file_put_contents($file, $before, LOCK_EX);
            @touch($file);
            $_SESSION['news_flash'] = ['warn', "The news sites couldn't be reached just now, so you're seeing the last saved stories."];
        } else {
            $_SESSION['news_flash'] = ['ok', 'News updated.'];
        }
    }
    header('Location: news.php');
    exit;
}
$flash = $_SESSION['news_flash'] ?? null;
unset($_SESSION['news_flash']);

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

// Profile (from the database)
$userData = [];
$s = $conn->prepare('SELECT username, email, profile_pic, role FROM users WHERE username=?');
if ($s) {
    $s->bind_param('s', $username);
    $s->execute();
    $userData = $s->get_result()->fetch_assoc() ?: [];
    $s->close();
}
$profile_pic = !empty($userData['profile_pic']) ? (string) $userData['profile_pic'] : '../assets/img/ProfileLogo.jpg';
$homeLink    = 'Boss_dashboard.php';

/* ── The news ─────────────────────────────────────────── */
$news = crm_job_news();
$now = time();

/** Plain one-line text from feed HTML. */
function news_text($value, int $max): string
{
    $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim((string) preg_replace('/\s+/u', ' ', $text));
    if (mb_strlen($text) > $max) {
        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');
        $text = rtrim(mb_substr($cut, 0, $space !== false && $space > $max * 0.6 ? $space : $max), " ,.;:-") . '…';
    }
    return $text;
}

/** The link if it is an absolute http(s) URL, else ''. */
function news_safe_url($url): string
{
    $url = trim((string) $url);
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)) {
        return '';
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    $host = (string) parse_url($url, PHP_URL_HOST);
    return in_array($scheme, ['http', 'https'], true) && $host !== '' ? $url : '';
}

/** "12 min ago", "3 hours ago", "Yesterday", "Mon 14 Dec". */
function news_when(int $ts, int $now): string
{
    if ($ts <= 0) {
        return '';
    }
    $diff = $now - $ts;
    if ($diff < 60) {
        return 'Just now';
    }
    if ($diff < 3600) {
        return (int) floor($diff / 60) . ' min ago';
    }
    if ($diff < 86400 && date('Y-m-d', $ts) === date('Y-m-d', $now)) {
        $h = (int) floor($diff / 3600);
        return $h . ' hour' . ($h === 1 ? '' : 's') . ' ago';
    }
    if (date('Y-m-d', $ts) === date('Y-m-d', strtotime('yesterday', $now))) {
        return 'Yesterday, ' . date('H:i', $ts);
    }
    return date('D j M', $ts);
}

$items = [];
foreach ($news['items'] as $raw) {
    if (!is_array($raw)) {
        continue;
    }
    $title = news_text($raw['title'] ?? '', 220);
    if ($title === '') {
        continue;
    }
    $ts = (int) ($raw['ts'] ?? 0);
    if ($ts <= 0 && !empty($raw['published_at'])) {
        $ts = (int) strtotime((string) $raw['published_at']);
    }
    $items[] = [
        'title'  => $title,
        'url'    => news_safe_url($raw['url'] ?? ''),
        'desc'   => news_text($raw['description'] ?? '', 240),
        'source' => news_text($raw['source'] ?? '', 60) ?: 'News',
        'ts'     => $ts,
    ];
}
usort($items, static fn($a, $b) => $b['ts'] <=> $a['ts']);

$sources = [];
foreach ($items as $it) {
    $sources[$it['source']] = ($sources[$it['source']] ?? 0) + 1;
}
arsort($sources);
$sources = array_slice($sources, 0, 8, true);

$lead = $items[0] ?? null;
$rest = array_slice($items, 1);
$updatedAt = (int) ($news['cached_at'] ?? 0);
$canRefresh = !is_file(crm_job_news_cache_file()) || ($now - (int) @filemtime(crm_job_news_cache_file())) >= NEWS_MIN_REFRESH;

$usefulLinks = [
    ['https://nationalcareers.service.gov.uk/', 'bi-compass', 'National Careers Service', 'Careers advice, skills and course search'],
    ['https://findajob.dwp.gov.uk/', 'bi-search', 'Find a job (GOV.UK)', 'The government job board'],
    ['https://www.gov.uk/browse/working', 'bi-bank', 'Working, jobs & pensions', 'Rights, pay and contracts on GOV.UK'],
    ['https://www.acas.org.uk/', 'bi-shield-check', 'ACAS advice', 'Workplace rights and disputes'],
    ['https://www.citizensadvice.org.uk/work/', 'bi-people', 'Citizens Advice: Work', 'Help with problems at work'],
    ['https://www.prospects.ac.uk/', 'bi-mortarboard', 'Prospects careers', 'Graduate jobs and career guides'],
];

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$initials = static function (string $source): string {
    $words = preg_split('/[\s.\-]+/u', preg_replace('/^(the|www)\s+/iu', '', $source)) ?: [];
    $out = '';
    foreach ($words as $w) {
        if ($w !== '' && mb_strlen($out) < 2) {
            $out .= mb_strtoupper(mb_substr($w, 0, 1));
        }
    }
    return $out ?: 'N';
};
$searchText = static fn(array $it): string => mb_strtolower($it['title'] . ' ' . $it['desc'] . ' ' . $it['source']);

/** One article card (lead or grid). */
$card = static function (array $it, bool $lead) use ($e, $now, $initials, $searchText): void {
    $tag = $it['url'] !== '' ? 'a' : 'div';
    $attrs = $it['url'] !== '' ? ' href="' . $e($it['url']) . '" target="_blank" rel="noopener noreferrer"' : '';
    ?>
    <article class="nw-article<?= $lead ? ' nw-article--lead' : '' ?>" data-source="<?= $e($it['source']) ?>" data-search="<?= $e($searchText($it)) ?>">
        <<?= $tag ?> class="nw-article__link"<?= $attrs ?>>
            <div class="nw-article__top">
                <span class="nw-source"><span class="nw-source__mono" aria-hidden="true"><?= $e($initials($it['source'])) ?></span><?= $e($it['source']) ?></span>
                <?php if ($it['ts'] > 0): ?>
                    <time class="nw-article__time" datetime="<?= $e(date('c', $it['ts'])) ?>" title="<?= $e(date('j M Y, H:i', $it['ts'])) ?>"><?= $e(news_when($it['ts'], $now)) ?></time>
                <?php endif; ?>
            </div>
            <?php if ($lead): ?><span class="nw-lead-badge"><i class="bi bi-star" aria-hidden="true"></i> Latest story</span><?php endif; ?>
            <h3 class="nw-article__title"><?= $e($it['title']) ?></h3>
            <?php if ($it['desc'] !== ''): ?>
                <p class="nw-article__desc"><?= $e($it['desc']) ?></p>
            <?php endif; ?>
            <span class="nw-article__read">
                <?php if ($it['url'] !== ''): ?>
                    Read <span class="nw-sr">(opens in a new tab)</span><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                <?php else: ?>
                    <span class="nw-article__nolink">Link unavailable</span>
                <?php endif; ?>
            </span>
        </<?= $tag ?>>
    </article>
    <?php
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title>Job market news | ABS Recruitment</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?: time() ?>">
    <link rel="stylesheet" href="../assets/css/news.css?v=<?= @filemtime(__DIR__ . '/../assets/css/news.css') ?: time() ?>">
<?= crm_head_assets() ?>
</head>
<body>

<header class="top-nav">
    <div class="nav-content">
        <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open navigation menu" aria-expanded="false">
            <i class="bi bi-list"></i>
        </button>
        <a href="<?= $e($homeLink) ?>" class="brand-logo">
            <img src="../assets/img/ITOL_logo.png" alt="ABS Logo" onerror="this.style.display='none'">
        </a>
        <div class="user-actions">
            <span class="welcome-text">Welcome back, <strong><?= $e($username) ?></strong></span>
            <?= crm_notification_bell() ?>
            <div class="profile-menu-container">
                <img src="<?= $e($profile_pic) ?>" alt="Profile" class="nav-profile-pic" onclick="toggleProfileMenu()">
                <div id="profileDropdown" class="profile-dropdown">
                    <a href="javascript:void(0)" onclick="openProfilePopup()"><i class="bi bi-person"></i> My Profile</a>
                    <a href="logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a>
                </div>
            </div>
        </div>
    </div>
</header>
<?php render_profile_modal($userData ?? []); ?>

<?php crm_sidebar(); ?>

<main class="dashboard-container">
<div class="main-content nw-page">

    <section class="nw-header" aria-labelledby="nwTitle">
        <div>
            <h1 class="nw-header__title" id="nwTitle"><i class="bi bi-newspaper" aria-hidden="true"></i> Job market news</h1>
            <p class="nw-header__sub">UK employment and careers, this week</p>
        </div>
        <div class="nw-header__actions">
            <?php if ($updatedAt > 0): ?>
                <span class="nw-updated"><i class="bi bi-clock" aria-hidden="true"></i>
                    Updated <time datetime="<?= $e(date('c', $updatedAt)) ?>"><?= $e(date('j M, H:i', $updatedAt)) ?></time></span>
            <?php endif; ?>
            <a class="nw-btn<?= $canRefresh ? '' : ' is-waiting' ?>" id="refreshBtn" href="news.php?refresh=1"
               title="<?= $canRefresh ? 'Fetch the latest stories' : 'Updated in the last 5 minutes' ?>">
                <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Refresh
            </a>
        </div>
    </section>

    <?php if ($flash && in_array($flash[0] ?? '', ['ok', 'info', 'warn'], true)): ?>
        <div class="nw-flash nw-flash--<?= $e($flash[0]) ?>" role="status">
            <i class="bi <?= $flash[0] === 'ok' ? 'bi-check2-circle' : ($flash[0] === 'warn' ? 'bi-exclamation-triangle' : 'bi-info-circle') ?>" aria-hidden="true"></i>
            <span><?= $e($flash[1] ?? '') ?></span>
        </div>
    <?php endif; ?>

    <div class="nw-layout">
        <div class="nw-main">
            <?php if (!$items): ?>
                <section class="nw-card nw-empty" aria-live="polite">
                    <span class="nw-empty__icon" aria-hidden="true"><i class="bi <?= $news['error'] ? 'bi-exclamation-triangle' : 'bi-newspaper' ?>"></i></span>
                    <h2>No news to show right now</h2>
                    <p><?= $e($news['error'] ?: 'No job-market stories were found for this week.') ?></p>
                    <p class="nw-empty__hint">The news is checked every 30 minutes. Try again in a little while.</p>
                    <a class="nw-btn nw-btn--primary" href="news.php?refresh=1"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Try again</a>
                </section>
            <?php else: ?>
                <section class="nw-card nw-filters" aria-label="Filter stories">
                    <div class="nw-search">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <input type="search" id="nwSearch" placeholder="Search stories" aria-label="Search stories" maxlength="100" autocomplete="off">
                    </div>
                    <div class="nw-chips" role="group" aria-label="Source">
                        <button type="button" class="nw-chip is-active" data-source="" aria-pressed="true">All sources <span><?= count($items) ?></span></button>
                        <?php foreach ($sources as $src => $n): ?>
                            <button type="button" class="nw-chip" data-source="<?= $e($src) ?>" aria-pressed="false"><?= $e($src) ?> <span><?= (int) $n ?></span></button>
                        <?php endforeach; ?>
                    </div>
                    <p class="nw-count" id="nwCount" aria-live="polite"><?= count($items) ?> stories, newest first</p>
                </section>

                <div class="nw-lead" id="nwLead"><?php $card($lead, true); ?></div>

                <?php if ($rest): ?>
                    <div class="nw-grid" id="nwGrid">
                        <?php foreach ($rest as $it) { $card($it, false); } ?>
                    </div>
                <?php endif; ?>

                <section class="nw-card nw-empty nw-empty--filter" id="nwNoMatch" hidden>
                    <span class="nw-empty__icon" aria-hidden="true"><i class="bi bi-search" aria-hidden="true"></i></span>
                    <h2>No stories match</h2>
                    <p>Try a different word or show all sources.</p>
                    <button type="button" class="nw-btn" id="nwClear"><i class="bi bi-x-lg" aria-hidden="true"></i> Clear filters</button>
                </section>
            <?php endif; ?>
        </div>

        <aside class="nw-side">
            <section class="nw-card" aria-labelledby="linksTitle">
                <h2 class="nw-card__title" id="linksTitle"><i class="bi bi-link-45deg" aria-hidden="true"></i> Useful links</h2>
                <p class="nw-card__sub">Trusted advice to share with candidates</p>
                <ul class="nw-links">
                    <?php foreach ($usefulLinks as [$url, $icon, $label, $hint]): ?>
                        <li>
                            <a href="<?= $e($url) ?>" target="_blank" rel="noopener noreferrer" class="nw-links__item">
                                <span class="nw-links__icon" aria-hidden="true"><i class="bi <?= $e($icon) ?>"></i></span>
                                <span class="nw-links__text"><strong><?= $e($label) ?></strong><span><?= $e($hint) ?></span></span>
                                <i class="bi bi-box-arrow-up-right nw-links__ext" aria-hidden="true"></i>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <section class="nw-card nw-about" aria-labelledby="aboutTitle">
                <h2 class="nw-card__title" id="aboutTitle"><i class="bi bi-info-circle" aria-hidden="true"></i> About this feed</h2>
                <p>Stories about UK jobs, the labour market and careers from the last 7 days, gathered from Google News, FE News and other news sites.</p>
                <p>It updates by itself every 30 minutes. Stories open on the publisher's website.</p>
            </section>
        </aside>
    </div>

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
})();
</script>
<script>
(function () {
  'use strict';
  var search = document.getElementById('nwSearch');
  if (!search) return;
  var articles = Array.prototype.slice.call(document.querySelectorAll('.nw-article'));
  var chips = Array.prototype.slice.call(document.querySelectorAll('.nw-chip'));
  var count = document.getElementById('nwCount');
  var noMatch = document.getElementById('nwNoMatch');
  var lead = document.getElementById('nwLead');
  var grid = document.getElementById('nwGrid');
  var source = '';
  var total = articles.length;

  function apply() {
    var words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
    var shown = 0;
    articles.forEach(function (a) {
      var hay = a.dataset.search || '';
      var ok = (!source || a.dataset.source === source) && words.every(function (w) { return hay.indexOf(w) >= 0; });
      a.hidden = !ok;
      if (ok) shown++;
    });
    if (lead) lead.hidden = !lead.querySelector('.nw-article:not([hidden])');
    if (grid) grid.hidden = !grid.querySelector('.nw-article:not([hidden])');
    noMatch.hidden = shown > 0;
    var filtered = words.length || source;
    count.textContent = filtered
      ? shown + ' of ' + total + ' stories' + (source ? ' from ' + source : '')
      : total + ' stories, newest first';
  }

  chips.forEach(function (c) {
    c.addEventListener('click', function () {
      source = c.dataset.source;
      chips.forEach(function (o) {
        var on = o === c;
        o.classList.toggle('is-active', on);
        o.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      apply();
    });
  });
  search.addEventListener('input', apply);
  document.getElementById('nwClear').addEventListener('click', function () {
    search.value = '';
    chips[0].click();
    search.focus();
  });
})();
</script>
</body>
</html>
