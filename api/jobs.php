<?php
/**
 * ╔══════════════════════════════════════════════════════════════════╗
 * ║ ABS Recruitment — Secure Job Scraper API (api/jobs.php)         ║
 * ║ Sources: Adzuna · Reed · Arbeitnow · freehire · The Muse        ║
 * ║          USAJOBS · Jooble · LinkedIn · Indeed · Totaljobs       ║
 * ║          CV-Library · Glassdoor                                 ║
 * ╚══════════════════════════════════════════════════════════════════╝
 */
declare(strict_types=1);

// ─────────────────────────────────────────────────────────────────────
// 1. Security headers
// ─────────────────────────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

define('ABS_ALLOWED_ORIGIN', getenv('ABS_CORS_ORIGIN') ?: '*');

require_once "../config.php";

// ─────────────────────────────────────────────────────────────────────
// 2. Rate limiting (file-based, per real IP)
// ─────────────────────────────────────────────────────────────────────
define('ABS_RATE_LIMIT', 20);
define('ABS_RATE_WINDOW', 60);
define('ABS_RATE_DIR', sys_get_temp_dir() . '/abs_rl/');

function getRealIp(): string
{
    $trusted = getenv('TRUSTED_PROXY_IP') ?: '';
    if ($trusted && ($_SERVER['REMOTE_ADDR'] ?? '') === $trusted) {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $h) {
            if (!empty($_SERVER[$h])) {
                $ip = trim(explode(',', $_SERVER[$h])[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
            }
        }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function checkRateLimit(): void
{
    if (!is_dir(ABS_RATE_DIR)) {
        @mkdir(ABS_RATE_DIR, 0700, true);
    }
    $ip   = getRealIp();
    $file = ABS_RATE_DIR . md5($ip) . '.json';
    $now  = time();
    $data = ['hits' => [], 'blocked_until' => 0];

    if (file_exists($file)) {
        $raw = @file_get_contents($file);
        if ($raw) $data = json_decode($raw, true) ?? $data;
    }

    if (($data['blocked_until'] ?? 0) > $now) {
        http_response_code(429);
        header('Retry-After: ' . ($data['blocked_until'] - $now));
        die(json_encode(['success' => false, 'error' => 'Rate limit exceeded. Try again later.']));
    }

    $data['hits'] = array_values(array_filter(
        $data['hits'] ?? [],
        fn($t) => ($t >= ($now - ABS_RATE_WINDOW))
    ));

    if (count($data['hits']) >= ABS_RATE_LIMIT) {
        $data['blocked_until'] = $now + ABS_RATE_WINDOW;
        file_put_contents($file, json_encode($data), LOCK_EX);
        http_response_code(429);
        header('Retry-After: ' . ABS_RATE_WINDOW);
        die(json_encode(['success' => false, 'error' => 'Rate limit exceeded. Try again later.']));
    }

    $data['hits'][] = $now;
    file_put_contents($file, json_encode($data), LOCK_EX);
}
checkRateLimit();

// ─────────────────────────────────────────────────────────────────────
// 3. Input validation
// ─────────────────────────────────────────────────────────────────────
function sanitiseText(string $input, int $maxLen = 100): string
{
    $stripped = strip_tags($input);
    $clean    = preg_replace('/[^\p{L}\p{N}\s\-_.,&]/u', '', $stripped);
    return mb_substr(trim($clean), 0, $maxLen);
}

$allowedSources = [
    'reed', 'indeed', 'totaljobs', 'cvlibrary', 'cv-library',
    'glassdoor', 'adzuna',
    'arbeitnow', 'freehire', 'themuse', 'usajobs', 'jooble',
];

$allowedLocs = [
    'London', 'Manchester', 'Birmingham', 'Remote', 'Leeds',
    'Bristol', 'Edinburgh', 'Glasgow', 'Liverpool', 'Sheffield',
    'Nottingham', 'Cardiff', 'United States', 'Remote',
];

$keyword  = sanitiseText($_GET['keyword']  ?? 'software developer', 80);
$location = sanitiseText($_GET['location'] ?? 'London', 60);

if (!in_array($location, $allowedLocs, true)) {
    $location = 'London';
}
if ($keyword === '') $keyword = 'software developer';

$rawSources = $_GET['sources'] ?? 'adzuna,reed,arbeitnow,freehire,themuse,usajobs,jooble';
$sources = array_filter(
    array_map('trim', explode(',', strtolower($rawSources))),
    fn($s) => in_array($s, $allowedSources, true)
);
if (empty($sources)) {
    $sources = ['adzuna', 'reed', 'arbeitnow', 'freehire'];
}

// ─────────────────────────────────────────────────────────────────────
// 4. Config / credentials
// ─────────────────────────────────────────────────────────────────────
define('ABS_PROXY_URL', getenv('ABS_PROXY_URL') ?: '');
define('ABS_MIN_DELAY', 1.2);
define('ABS_MAX_DELAY', 3.2);
define('ABS_MAX_RETRIES', 2);
define('ABS_TIMEOUT', 30);

// Adzuna
if (!defined('ADZUNA_APP_ID'))  define('ADZUNA_APP_ID',  getenv('ADZUNA_APP_ID')  ?: '');
if (!defined('ADZUNA_APP_KEY')) define('ADZUNA_APP_KEY', getenv('ADZUNA_APP_KEY') ?: '');

// The Muse
if (!defined('THEMUSE_API_KEY')) define('THEMUSE_API_KEY', getenv('THEMUSE_API_KEY') ?: '');

// USAJOBS
if (!defined('USAJOBS_API_KEY')) define('USAJOBS_API_KEY', getenv('USAJOBS_API_KEY') ?: '');
if (!defined('USAJOBS_EMAIL'))   define('USAJOBS_EMAIL',   getenv('USAJOBS_EMAIL')   ?: '');

// Jooble
if (!defined('JOOBLE_API_KEY'))  define('JOOBLE_API_KEY',  getenv('JOOBLE_API_KEY')  ?: '');

// ─────────────────────────────────────────────────────────────────────
// 5. User-Agents + helpers
// ─────────────────────────────────────────────────────────────────────
const USER_AGENTS = [
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.5; rv:128.0) Gecko/20100101 Firefox/128.0',
    'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36',
];

function randomUA(): string
{
    return USER_AGENTS[array_rand(USER_AGENTS)];
}

function stealthDelay(): void
{
    $us = (int)((ABS_MIN_DELAY + (mt_rand() / mt_getrandmax()) * (ABS_MAX_DELAY - ABS_MIN_DELAY)) * 1_000_000);
    usleep($us);
}

function fetchHtml(string $url, array $extraHeaders = []): string
{
    $ua = randomUA();
    $headers = array_merge([
        'User-Agent: ' . $ua,
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'Accept-Language: en-GB,en;q=0.9',
        'Accept-Encoding: gzip, deflate, br',
        'Cache-Control: max-age=0',
        'Upgrade-Insecure-Requests: 1',
        'Sec-Fetch-Dest: document',
        'Sec-Fetch-Mode: navigate',
        'Sec-Fetch-Site: none',
        'Sec-Fetch-User: ?1',
        'DNT: 1',
        'Connection: keep-alive',
        'Referer: https://www.google.com/',
    ], $extraHeaders);

    $attempt = 0;
    $lastError = 'Unknown error';

    while ($attempt <= ABS_MAX_RETRIES) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => ABS_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_ENCODING       => '',
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2_0,
        ];

        if (ABS_PROXY_URL !== '') {
            $opts[CURLOPT_PROXY] = ABS_PROXY_URL;
            $opts[CURLOPT_PROXYTYPE] = CURLPROXY_HTTP;
            $opts[CURLOPT_HTTPPROXYTUNNEL] = true;
            if (str_starts_with(strtolower(ABS_PROXY_URL), 'socks5')) {
                $opts[CURLOPT_PROXYTYPE] = CURLPROXY_SOCKS5_HOSTNAME;
                unset($opts[CURLOPT_HTTPPROXYTUNNEL]);
            }
        }

        curl_setopt_array($ch, $opts);
        $html = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($html !== false && $code >= 200 && $code < 400) {
            stealthDelay();
            return (string)$html;
        }

        $lastError = "HTTP {$code} – {$err}";
        $attempt++;
        if ($attempt <= ABS_MAX_RETRIES) usleep(900_000);
    }

    throw new RuntimeException("Fetch failed after " . ABS_MAX_RETRIES . " retries [{$lastError}]");
}

function makeId(string $url): string
{
    if (preg_match('/\/(\d{6,})(?:\/|$|\?)/', $url, $m)) return $m[1];
    return substr(md5($url), 0, 12);
}

function isRemote(string $location): string
{
    return preg_match('/remote|hybrid|work from home|wfh|home.?based/i', $location)
        ? 'Remote / Hybrid'
        : 'On-site';
}

function cleanText(?string $t): string
{
    return $t ? trim(preg_replace('/\s+/', ' ', $t)) : '';
}

function buildJob(array $fields): array
{
    return [
        'id'       => makeId($fields['url']),
        'title'    => cleanText($fields['title'] ?? ''),
        'company'  => cleanText($fields['company'] ?? ''),
        'location' => cleanText($fields['location'] ?? ''),
        'salary'   => cleanText($fields['salary'] ?? '') ?: 'Not Listed',
        'type'     => cleanText($fields['type'] ?? '') ?: 'Unknown',
        'posted'   => cleanText($fields['posted'] ?? ''),
        'logo'     => filter_var($fields['logo'] ?? '', FILTER_VALIDATE_URL) ? $fields['logo'] : '',
        'url'      => $fields['url'],
        'remote'   => $fields['remote'] ?? isRemote($fields['location'] ?? ''),
        'source'   => $fields['source'],
    ];
}

function xq(DOMXPath $xpath, string $query, DOMNode $ctx): string
{
    return cleanText($xpath->query($query, $ctx)->item(0)?->textContent ?? '');
}

// ─────────────────────────────────────────────────────────────────────
// 6. Official / free APIs
// ─────────────────────────────────────────────────────────────────────

function scrapeAdzuna(string $keyword, string $location): array
{
    if (ADZUNA_APP_ID === '' || ADZUNA_APP_KEY === '') {
        throw new RuntimeException('Adzuna credentials not configured');
    }

    $url = 'https://api.adzuna.com/v1/api/jobs/gb/search/1?' . http_build_query([
        'app_id'           => ADZUNA_APP_ID,
        'app_key'          => ADZUNA_APP_KEY,
        'what'             => $keyword,
        'where'            => $location,
        'results_per_page' => 50,
        'content-type'     => 'application/json',
        'sort_by'          => 'date',
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: ABS-Recruitment/1.0'],
    ]);
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $code !== 200) {
        throw new RuntimeException("Adzuna API error HTTP {$code}");
    }

    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['results'])) {
        throw new RuntimeException('Adzuna returned unexpected response');
    }

    $jobs = [];
    $seen = [];
    foreach ($data['results'] as $item) {
        $title   = $item['title'] ?? '';
        $company = $item['company']['display_name'] ?? '';
        $loc     = $item['location']['display_name'] ?? '';
        $salary  = '';
        if (!empty($item['salary_min']) || !empty($item['salary_max'])) {
            $min = $item['salary_min'] ?? null;
            $max = $item['salary_max'] ?? null;
            if ($min && $max) {
                $salary = '£' . number_format((float)$min) . ' - £' . number_format((float)$max);
            } elseif ($min) {
                $salary = 'From £' . number_format((float)$min);
            } elseif ($max) {
                $salary = 'Up to £' . number_format((float)$max);
            }
        }
        $posted  = $item['created'] ?? '';
        $urlPath = $item['redirect_url'] ?? '';
        $type    = 'Unknown';
        if (!empty($item['contract_time'])) {
            $ct = strtolower($item['contract_time']);
            if (str_contains($ct, 'full')) $type = 'Full-time';
            elseif (str_contains($ct, 'part')) $type = 'Part-time';
        }

        if (!$title || !$urlPath || isset($seen[$urlPath])) continue;
        $seen[$urlPath] = true;

        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'salary'   => $salary ?: 'Not Listed',
            'type'     => $type,
            'posted'   => $posted,
            'url'      => $urlPath,
            'source'   => 'Adzuna',
        ]);
    }
    return $jobs;
}

function scrapeArbeitnow(string $keyword, string $location): array
{
    $base = (stripos($location, 'london') !== false || stripos($location, 'uk') !== false)
        ? 'https://www.arbeitnow.co.uk/api/job-board-api'
        : 'https://www.arbeitnow.com/api/job-board-api';

    $url  = $base . '?page=1';
    $raw  = fetchHtml($url);
    $data = json_decode($raw, true);

    if (!is_array($data) || empty($data['data'])) return [];

    $jobs = [];
    $seen = [];
    foreach ($data['data'] as $item) {
        $title   = $item['title'] ?? '';
        $company = $item['company_name'] ?? '';
        $loc     = $item['location'] ?? '';
        $urlPath = $item['url'] ?? '';
        $posted  = isset($item['created_at']) ? date('Y-m-d', (int)$item['created_at']) : '';
        $remote  = !empty($item['remote']) ? 'Remote / Hybrid' : 'On-site';
        $type    = is_array($item['job_types'] ?? null) ? implode(', ', $item['job_types']) : 'Unknown';

        if (!$title || !$urlPath || isset($seen[$urlPath])) continue;
        if ($keyword && stripos($title . ' ' . $company, $keyword) === false) continue;

        $seen[$urlPath] = true;
        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'type'     => $type,
            'posted'   => $posted,
            'url'      => $urlPath,
            'source'   => 'Arbeitnow',
            'remote'   => $remote,
        ]);
    }
    return $jobs;
}

function scrapeFreehire(string $keyword, string $location): array
{
    $params = ['q' => $keyword, 'limit' => 50];
    if ($location && strtolower($location) !== 'remote') {
        $params['location'] = $location;
    }

    $url  = 'https://freehire.me/api/v1/jobs?' . http_build_query($params);
    $raw  = fetchHtml($url);
    $data = json_decode($raw, true);

    $items = $data['data'] ?? $data['jobs'] ?? (is_array($data) ? $data : []);
    if (!is_array($items)) return [];

    $jobs = [];
    $seen = [];
    foreach ($items as $item) {
        $title   = $item['title'] ?? $item['name'] ?? '';
        $company = $item['company']['name'] ?? $item['company_name'] ?? $item['company'] ?? '';
        $loc     = $item['location'] ?? (is_array($item['locations'] ?? null) ? ($item['locations'][0] ?? '') : '');
        $urlPath = $item['url'] ?? $item['apply_url'] ?? $item['slug'] ?? '';
        if ($urlPath && !str_starts_with($urlPath, 'http')) {
            $urlPath = 'https://freehire.me/jobs/' . ltrim($urlPath, '/');
        }
        $posted = $item['posted_at'] ?? $item['created_at'] ?? '';
        $salary = $item['salary'] ?? '';

        if (!$title || !$urlPath || isset($seen[$urlPath])) continue;
        $seen[$urlPath] = true;

        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => is_string($company) ? $company : '',
            'location' => is_array($loc) ? implode(', ', $loc) : (string)$loc,
            'salary'   => $salary,
            'posted'   => $posted,
            'url'      => $urlPath,
            'source'   => 'freehire',
        ]);
    }
    return $jobs;
}

function scrapeTheMuse(string $keyword, string $location): array
{
    if (THEMUSE_API_KEY === '') {
        throw new RuntimeException('The Muse API key not configured');
    }

    $params = [
        'page'    => 1,
        'api_key' => THEMUSE_API_KEY,
    ];
    if ($keyword)  $params['category'] = 'Software Engineering';
    if ($location) $params['location'] = $location;

    $url  = 'https://www.themuse.com/api/public/jobs?' . http_build_query($params);
    $raw  = fetchHtml($url);
    $data = json_decode($raw, true);

    $items = $data['results'] ?? $data['jobs'] ?? [];
    if (!is_array($items)) return [];

    $jobs = [];
    $seen = [];
    foreach ($items as $item) {
        $title   = $item['name'] ?? $item['title'] ?? '';
        $company = $item['company']['name'] ?? '';
        $locs    = $item['locations'] ?? [];
        $loc     = is_array($locs) ? implode(', ', array_column($locs, 'name')) : '';
        $urlPath = $item['refs']['landing_page'] ?? $item['landing_page'] ?? '';
        $posted  = $item['publication_date'] ?? '';
        $type    = $item['type'] ?? 'Unknown';

        if (!$title || !$urlPath || isset($seen[$urlPath])) continue;
        $seen[$urlPath] = true;

        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'type'     => $type,
            'posted'   => $posted,
            'url'      => $urlPath,
            'source'   => 'The Muse',
        ]);
    }
    return $jobs;
}

function scrapeUSAJobs(string $keyword, string $location): array
{
    if (USAJOBS_API_KEY === '' || USAJOBS_EMAIL === '') {
        throw new RuntimeException('USAJOBS credentials not configured');
    }

    $params = [
        'Keyword'        => $keyword,
        'LocationName'   => $location ?: 'United States',
        'ResultsPerPage' => 50,
        'Page'           => 1,
    ];

    $url = 'https://data.usajobs.gov/api/search?' . http_build_query($params);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => [
            'Host: data.usajobs.gov',
            'User-Agent: ' . USAJOBS_EMAIL,
            'Authorization-Key: ' . USAJOBS_API_KEY,
            'Accept: application/json',
        ],
    ]);
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $code !== 200) {
        throw new RuntimeException("USAJOBS HTTP {$code}");
    }

    $data  = json_decode($raw, true);
    $items = $data['SearchResult']['SearchResultItems'] ?? [];
    if (!is_array($items)) return [];

    $jobs = [];
    $seen = [];
    foreach ($items as $item) {
        $desc    = $item['MatchedObjectDescriptor'] ?? [];
        $title   = $desc['PositionTitle'] ?? '';
        $company = $desc['OrganizationName'] ?? 'US Federal Government';
        $loc     = $desc['PositionLocationDisplay'] ?? '';
        $urlPath = $desc['PositionURI'] ?? '';
        $posted  = $desc['PublicationStartDate'] ?? '';
        $salary  = '';
        if (!empty($desc['PositionRemuneration'][0])) {
            $sal = $desc['PositionRemuneration'][0];
            $salary = trim(($sal['MinimumRange'] ?? '') . ' - ' . ($sal['MaximumRange'] ?? '') . ' ' . ($sal['Description'] ?? ''));
        }

        if (!$title || !$urlPath || isset($seen[$urlPath])) continue;
        $seen[$urlPath] = true;

        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'salary'   => $salary,
            'posted'   => $posted,
            'url'      => $urlPath,
            'source'   => 'USAJOBS',
        ]);
    }
    return $jobs;
}

function scrapeJooble(string $keyword, string $location): array
{
    if (JOOBLE_API_KEY === '') {
        throw new RuntimeException('Jooble API key not configured');
    }

    $url  = 'https://jooble.org/api/' . JOOBLE_API_KEY;
    $body = json_encode([
        'keywords' => $keyword,
        'location' => $location,
        'page'     => '1',
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
        ],
    ]);
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $code !== 200) {
        throw new RuntimeException("Jooble HTTP {$code}");
    }

    $data  = json_decode($raw, true);
    $items = $data['jobs'] ?? [];
    if (!is_array($items)) return [];

    $jobs = [];
    $seen = [];
    foreach ($items as $item) {
        $title   = $item['title'] ?? '';
        $company = $item['company'] ?? '';
        $loc     = $item['location'] ?? '';
        $salary  = $item['salary'] ?? '';
        $urlPath = $item['link'] ?? '';
        $posted  = $item['updated'] ?? '';
        $type    = $item['type'] ?? 'Unknown';

        if (!$title || !$urlPath || isset($seen[$urlPath])) continue;
        $seen[$urlPath] = true;

        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'salary'   => $salary,
            'type'     => $type,
            'posted'   => $posted,
            'url'      => $urlPath,
            'source'   => 'Jooble',
        ]);
    }
    return $jobs;
}

// ─────────────────────────────────────────────────────────────────────
// 7. HTML scrapers (Reed + others kept for compatibility)
// ─────────────────────────────────────────────────────────────────────

function scrapeReed(string $keyword, string $location): array
{
    $slugK = strtolower(preg_replace('/\s+/', '-', $keyword));
    $slugL = strtolower(preg_replace('/\s+/', '-', $location));
    $url   = "https://www.reed.co.uk/jobs/{$slugK}-jobs-in-{$slugL}";

    $html = fetchHtml($url);
    $dom  = new DOMDocument();
    @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp   = new DOMXPath($dom);

    $cards = $xp->query("//*[contains(@data-testid,'job-card') and not(contains(@data-testid,'job-card-'))]");
    if ($cards->length === 0) {
        $cards = $xp->query("//article[contains(@class,'job-result') or contains(@class,'job-card')]");
    }

    $jobs = [];
    $seen = [];
    foreach ($cards as $card) {
        $title   = xq($xp, ".//*[@data-testid='job-card-title'] | .//h2 | .//h3", $card);
        $company = xq($xp, ".//*[@data-testid='job-card-company'] | .//*[contains(@class,'gtmJobListingPostedBy')]", $card);
        $loc     = xq($xp, ".//*[@data-testid='job-card-location'] | .//*[contains(@class,'location')]", $card);
        $salary  = xq($xp, ".//*[@data-testid='job-card-salary'] | .//*[contains(@class,'salary')]", $card);
        $posted  = xq($xp, ".//*[@data-testid='job-card-date'] | .//*[contains(@class,'date')]", $card);
        $type    = xq($xp, ".//*[@data-testid='job-card-job-type']", $card);
        $link    = $xp->query(".//a[@data-testid='job-card-title-link'] | .//a[contains(@href,'/jobs/')]", $card)->item(0);
        $path    = $link ? $link->getAttribute('href') : '';
        $logo    = (string)($xp->query(".//img", $card)->item(0)?->getAttribute('src') ?? '');

        if (!$title || !$path) continue;
        $jobUrl = str_starts_with($path, 'http') ? $path : 'https://www.reed.co.uk' . $path;
        if (isset($seen[$jobUrl])) continue;
        $seen[$jobUrl] = true;

        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'salary'   => $salary,
            'type'     => $type,
            'posted'   => $posted,
            'logo'     => $logo,
            'url'      => $jobUrl,
            'source'   => 'Reed',
        ]);
    }
    return $jobs;
}
/*
function scrapeLinkedIn(string $keyword, string $location): array
{
    $url = 'https://www.linkedin.com/jobs/search/?' . http_build_query([
        'keywords' => $keyword,
        'location' => $location,
    ]);
    $html = fetchHtml($url);
    $dom  = new DOMDocument();
    @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp   = new DOMXPath($dom);
    $cards = $xp->query("//div[contains(@class,'base-card')]");

    $jobs = [];
    $seen = [];
    foreach ($cards as $card) {
        $title   = xq($xp, ".//h3", $card);
        $company = xq($xp, ".//h4", $card);
        $loc     = xq($xp, ".//*[contains(@class,'job-search-card__location')]", $card);
        $posted  = xq($xp, ".//time", $card);
        $link    = $xp->query(".//a[contains(@class,'base-card__full-link') or @href]", $card)->item(0);
        $href    = $link ? preg_replace('/\?.*$/', '', $link->getAttribute('href')) : '';
        $logo    = (string)($xp->query(".//img", $card)->item(0)?->getAttribute('src') ?? '');

        if (!$title || !$href) continue;
        if (!str_starts_with($href, 'http')) $href = 'https://www.linkedin.com' . $href;
        if (isset($seen[$href])) continue;
        $seen[$href] = true;

        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'posted'   => $posted,
            'logo'     => $logo,
            'url'      => $href,
            'source'   => 'LinkedIn',
        ]);
    }
    return $jobs;
}
*/
/*
function scrapeIndeed(string $keyword, string $location): array
{
    $url = 'https://uk.indeed.com/jobs?' . http_build_query([
        'q'       => $keyword,
        'l'       => $location,
        'sort'    => 'date',
        'fromage' => 7,
        'limit'   => 50,
    ]);
    $html = fetchHtml($url);
    // Keep it simple – DOM fallback only for brevity
    $dom = new DOMDocument();
    @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp  = new DOMXPath($dom);

    $cards = $xp->query("//div[contains(@class,'job_seen_beacon')] | //div[@data-jk] | //li[contains(@class,'css-5lfssg')]");
    $jobs  = [];
    $seen  = [];

    foreach ($cards as $card) {
        $titleNode = $xp->query(".//h2[contains(@class,'jobTitle')]//a | .//a[contains(@class,'jcs-JobTitle')] | .//a[@data-jk]", $card)->item(0);
        $title     = $titleNode ? cleanText($titleNode->textContent ?: $titleNode->getAttribute('title')) : '';
        $company   = xq($xp, ".//span[contains(@class,'companyName')] | .//*[@data-testid='company-name']", $card);
        $loc       = xq($xp, ".//div[contains(@class,'companyLocation')] | .//*[@data-testid='text-location']", $card);
        $salary    = xq($xp, ".//div[contains(@class,'salary-snippet')] | .//*[contains(@class,'salary')]", $card) ?: 'Not Listed';
        $posted    = xq($xp, ".//span[contains(@class,'date')] | .//*[@data-testid='myJobsStateDate']", $card);
        $jk        = $card->getAttribute('data-jk') ?: ($titleNode?->getAttribute('data-jk') ?? '');
        $href      = $titleNode ? $titleNode->getAttribute('href') : '';

        if ($href && !str_starts_with($href, 'http')) $href = 'https://uk.indeed.com' . $href;
        if (!$href && $jk) $href = "https://uk.indeed.com/viewjob?jk={$jk}";
        if (!$title || !$href) continue;

        $href = preg_replace('/[?&].*$/', '', $href);
        if (isset($seen[$href])) continue;
        $seen[$href] = true;

        $job = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'salary'   => $salary,
            'posted'   => $posted,
            'url'      => $href,
            'source'   => 'Indeed',
        ]);
        if ($jk) $job['id'] = $jk;
        $jobs[] = $job;
    }
    return $jobs;
}
*/
function scrapeTotaljobs(string $keyword, string $location): array
{
    $url = 'https://www.totaljobs.com/jobs/search?' . http_build_query([
        'keywords' => $keyword,
        'location' => $location,
        'page'     => 1,
    ]);
    $html = fetchHtml($url);
    $dom  = new DOMDocument();
    @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp   = new DOMXPath($dom);

    $jobs = [];
    $seen = [];

    // JSON-LD first
    if (preg_match_all('/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $ldMatches)) {
        foreach ($ldMatches[1] as $raw) {
            $data = json_decode(trim($raw), true);
            if (!is_array($data)) continue;
            $items = $data['@graph'] ?? (($data['@type'] ?? '') === 'JobPosting' ? [$data] : []);
            foreach ($items as $item) {
                if (($item['@type'] ?? '') !== 'JobPosting') continue;
                $title   = $item['title'] ?? '';
                $company = $item['hiringOrganization']['name'] ?? '';
                $loc     = $item['jobLocation']['address']['addressLocality']
                        ?? $item['jobLocation']['address']['addressRegion']
                        ?? ($item['jobLocation']['name'] ?? '');
                $urlPath = $item['url'] ?? '';
                $posted  = $item['datePosted'] ?? '';
                if (!$title || !$urlPath) continue;
                if (!str_starts_with($urlPath, 'http')) $urlPath = 'https://www.totaljobs.com' . $urlPath;
                if (isset($seen[$urlPath])) continue;
                $seen[$urlPath] = true;
                $jobs[] = buildJob([
                    'title'    => $title,
                    'company'  => $company,
                    'location' => $loc,
                    'posted'   => $posted,
                    'url'      => $urlPath,
                    'source'   => 'Totaljobs',
                ]);
            }
        }
    }

    if (count($jobs) >= 5) return $jobs;

    // DOM fallback
    $cards = $xp->query("//article[contains(@class,'job')] | //div[contains(@class,'job-item')] | //li[contains(@class,'lister__item')] | //div[contains(@data-testid,'job-card')]");
    if ($cards) {
        foreach ($cards as $card) {
            $title   = xq($xp, ".//h2 | .//h3 | .//a[contains(@class,'job-title')]", $card);
            $company = xq($xp, ".//*[contains(@class,'company')] | .//*[contains(@class,'employer')]", $card);
            $loc     = xq($xp, ".//*[contains(@class,'location')]", $card);
            $salary  = xq($xp, ".//*[contains(@class,'salary')]", $card);
            $posted  = xq($xp, ".//*[contains(@class,'date') or contains(@class,'posted')]", $card);
            $link    = $xp->query(".//a[contains(@href,'/job/') or contains(@class,'job-title')]", $card)->item(0);
            $path    = $link ? $link->getAttribute('href') : '';
            if (!$title || !$path) continue;
            $jobUrl = str_starts_with($path, 'http') ? $path : 'https://www.totaljobs.com' . $path;
            $jobUrl = preg_replace('/[?&].*$/', '', $jobUrl);
            if (isset($seen[$jobUrl])) continue;
            $seen[$jobUrl] = true;
            $jobs[] = buildJob([
                'title'    => $title,
                'company'  => $company,
                'location' => $loc,
                'salary'   => $salary,
                'posted'   => $posted,
                'url'      => $jobUrl,
                'source'   => 'Totaljobs',
            ]);
        }
    }
    return $jobs;
}
*/
/*
function scrapeCvLibrary(string $keyword, string $location): array
{
    $slugK = strtolower(preg_replace('/\s+/', '-', $keyword));
    $slugL = strtolower(preg_replace('/\s+/', '-', $location));
    try {
        $html = fetchHtml("https://www.cv-library.co.uk/{$slugK}-jobs-in-{$slugL}");
    } catch (Throwable) {
        $html = fetchHtml('https://www.cv-library.co.uk/search-jobs?' . http_build_query([
            'q' => $keyword, 'location' => $location,
        ]));
    }

    $dom = new DOMDocument();
    @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp  = new DOMXPath($dom);
    $cards = $xp->query("//article[contains(@class,'job')] | //div[contains(@class,'job__item')] | //li[contains(@class,'results__item')]");

    $jobs = [];
    $seen = [];
    foreach ($cards as $card) {
        $title   = xq($xp, ".//h2 | .//h3 | .//a[contains(@class,'job__title')]", $card);
        $company = xq($xp, ".//*[contains(@class,'company') or contains(@class,'employer')]", $card);
        $loc     = xq($xp, ".//*[contains(@class,'location')]", $card);
        $salary  = xq($xp, ".//*[contains(@class,'salary')]", $card);
        $posted  = xq($xp, ".//*[contains(@class,'date') or contains(@class,'posted')]", $card);
        $link    = $xp->query(".//a[contains(@href,'/job/')]", $card)->item(0);
        $path    = $link ? $link->getAttribute('href') : '';
        if (!$title || !$path) continue;
        $jobUrl = str_starts_with($path, 'http') ? $path : 'https://www.cv-library.co.uk' . $path;
        if (isset($seen[$jobUrl])) continue;
        $seen[$jobUrl] = true;
        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'salary'   => $salary,
            'posted'   => $posted,
            'url'      => $jobUrl,
            'source'   => 'CV-Library',
        ]);
    }
    return $jobs;
}
*/
/*
function scrapeGlassdoor(string $keyword, string $location): array
{
    $url = 'https://www.glassdoor.co.uk/Job/jobs.htm?' . http_build_query([
        'sc.keyword'  => $keyword,
        'locKeyword'  => $location,
    ]);
    $html = fetchHtml($url);
    $dom  = new DOMDocument();
    @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp   = new DOMXPath($dom);
    $cards = $xp->query("//li[contains(@class,'react-job-listing')] | //article[contains(@class,'job')] | //div[contains(@class,'JobCard')]");

    $jobs = [];
    $seen = [];
    foreach ($cards as $card) {
        $title   = xq($xp, ".//a[contains(@class,'jobLink')] | .//h2 | .//h3", $card);
        $company = xq($xp, ".//*[contains(@class,'employerName')] | .//*[contains(@class,'company')]", $card);
        $loc     = xq($xp, ".//*[contains(@class,'location')]", $card);
        $salary  = xq($xp, ".//*[contains(@class,'salary')]", $card);
        $posted  = xq($xp, ".//*[contains(@class,'job-age') or contains(@class,'posted')]", $card);
        $link    = $xp->query(".//a[contains(@href,'/job-listing/') or contains(@class,'jobLink')]", $card)->item(0);
        $path    = $link ? $link->getAttribute('href') : '';
        if (!$title || !$path) continue;
        $jobUrl = str_starts_with($path, 'http') ? $path : 'https://www.glassdoor.co.uk' . $path;
        if (isset($seen[$jobUrl])) continue;
        $seen[$jobUrl] = true;
        $jobs[] = buildJob([
            'title'    => $title,
            'company'  => $company,
            'location' => $loc,
            'salary'   => $salary,
            'posted'   => $posted,
            'url'      => $jobUrl,
            'source'   => 'Glassdoor',
        ]);
    }
    return $jobs;
}
*/
// ─────────────────────────────────────────────────────────────────────
// 8. Dispatch & aggregate
// ─────────────────────────────────────────────────────────────────────
$sourceMap = [
    'linkedin'   => 'scrapeLinkedIn',
    'reed'       => 'scrapeReed',
    'indeed'     => 'scrapeIndeed',
    'totaljobs'  => 'scrapeTotaljobs',
    'cvlibrary'  => 'scrapeCvLibrary',
    'cv-library' => 'scrapeCvLibrary',
    'glassdoor'  => 'scrapeGlassdoor',
    'adzuna'     => 'scrapeAdzuna',
    'arbeitnow'  => 'scrapeArbeitnow',
    'freehire'   => 'scrapeFreehire',
    'themuse'    => 'scrapeTheMuse',
    'usajobs'    => 'scrapeUSAJobs',
    'jooble'     => 'scrapeJooble',
];

$errors    = [];
$allJobs   = [];
$breakdown = array_fill_keys([
    'linkedin', 'reed', 'indeed', 'totaljobs', 'cvlibrary',
    'glassdoor', 'adzuna', 'arbeitnow', 'freehire', 'themuse', 'usajobs', 'jooble'
], 0);

try {
    foreach ($sources as $src) {
        if (!isset($sourceMap[$src])) continue;
        $fn = $sourceMap[$src];
        $breakdownKey = ($src === 'cv-library') ? 'cvlibrary' : $src;

        try {
            $result = $fn($keyword, $location);
            $allJobs = array_merge($allJobs, $result);
            $breakdown[$breakdownKey] = ($breakdown[$breakdownKey] ?? 0) + count($result);
        } catch (Throwable $e) {
            error_log("[ABS Jobs] {$src} error: " . $e->getMessage());
            $errors[] = [
                'source' => ucfirst(str_replace('-', ' ', $src)),
                'error'  => 'Could not retrieve jobs from this source',
            ];
        }
    }

    // Deduplicate by URL
    $unique = [];
    foreach ($allJobs as $job) {
        $unique[$job['url']] = $job;
    }
    $allJobs = array_values($unique);

    echo json_encode([
        'success'   => true,
        'search'    => [
            'keyword'  => $keyword,
            'location' => $location,
            'sources'  => array_values($sources),
        ],
        'total'     => count($allJobs),
        'breakdown' => $breakdown,
        'scrapedAt' => date('c'),
        'proxyUsed' => ABS_PROXY_URL !== '',
        'errors'    => $errors ?: null,
        'jobs'      => $allJobs,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

} catch (Throwable $e) {
    error_log('[ABS Jobs] Fatal: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Internal server error']);
}