<?php
/**
 * Job-market news for the dashboard and the News page.
 *
 * Fetched in parallel from freenewsapi.ai, Google News and FE News, filtered to
 * the last 7 days, de-duplicated and cached for 30 minutes in the system temp
 * folder, so a page load waits at most about 3 seconds once every 30 minutes.
 *
 *   crm_job_news()             ['items' => [...], 'error' => ?string, 'cached_at' => int]
 *   crm_job_news_cached()      the same from the cache only (never waits on the network)
 *
 * Each item: title, url, description, published_at (ISO 8601 or null), source, ts.
 */

if (!function_exists('crm_job_news')) {

    function crm_job_news_cache_file(): string
    {
        return sys_get_temp_dir() . '/abs_dash_cache/job_news.json';
    }

    function crm_job_news_cached(): array
    {
        $file = crm_job_news_cache_file();
        $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (is_array($cached) && isset($cached['items']) && is_array($cached['items'])) {
            return [
                'items' => $cached['items'],
                'error' => $cached['error'] ?? null,
                'cached_at' => (int) ($cached['cached_at'] ?? filemtime($file)),
            ];
        }
        return ['items' => [], 'error' => null, 'cached_at' => 0];
    }

    function crm_job_news(int $ttl = 1800): array
    {
        $file = crm_job_news_cache_file();
        if (is_file($file) && (time() - (int) filemtime($file)) < $ttl) {
            $cached = crm_job_news_cached();
            if ($cached['cached_at'] > 0) {
                return $cached;
            }
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0755, true);
        }
        $newsCacheFile = $file;
        $newsItems = [];
        $newsError = null;
        try {
            $weekStart = strtotime('today -6 days');
            $collected = [];

            $q = urlencode('UK employment OR "labour market" OR "job market" OR "job vacancies" OR unemployment');
            $urls = [
                'api' => "https://freenewsapi.ai/v1/search?q={$q}&lang=en&date=7d&size=12&sort=date",
                'gnews' => 'https://news.google.com/rss/search?q='
                    . urlencode('UK job market OR UK employment OR "labour market" OR unemployment when:7d')
                    . '&hl=en-GB&gl=GB&ceid=GB:en',
                'fe' => 'https://www.fenews.co.uk/feed/',
            ];

            // Parallel fetch — total wait ≈ slowest source (max 3s), not 3× sequential
            $mh = curl_multi_init();
            $handles = [];
            foreach ($urls as $key => $url) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 3,
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_USERAGENT      => 'ABS-Recruitment-Dashboard/1.0',
                    CURLOPT_HTTPHEADER     => ['Accept: application/json, application/rss+xml, application/xml, text/xml, */*'],
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[$key] = $ch;
            }

            $running = null;
            do {
                curl_multi_exec($mh, $running);
                if ($running) {
                    curl_multi_select($mh, 0.2);
                }
            } while ($running > 0);

            $bodies = [];
            foreach ($handles as $key => $ch) {
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $raw  = curl_multi_getcontent($ch);
                $bodies[$key] = ($code >= 200 && $code < 300 && $raw) ? $raw : null;
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);

            // freenewsapi
            if (!empty($bodies['api'])) {
                $decoded = json_decode($bodies['api'], true);
                foreach (($decoded['results'] ?? []) as $item) {
                    $ts = !empty($item['published_at']) ? strtotime($item['published_at']) : 0;
                    if ($ts < $weekStart) continue;
                    $collected[] = [
                        'title'        => trim($item['title'] ?? 'Untitled'),
                        'url'          => $item['url'] ?? '#',
                        'description'  => $item['description'] ?? '',
                        'published_at' => $item['published_at'] ?? null,
                        'source'       => $item['host'] ?? ($item['sitename'] ?? 'News'),
                        'ts'           => $ts,
                    ];
                }
            }

            // Google News RSS
            if (!empty($bodies['gnews'])) {
                $xml = @simplexml_load_string($bodies['gnews']);
                if ($xml && isset($xml->channel->item)) {
                    foreach ($xml->channel->item as $item) {
                        $title = trim((string)$item->title);
                        if (preg_match('/\s+-\s+(.+)$/', $title, $m)) {
                            $source = trim($m[1]);
                            $title  = trim(preg_replace('/\s+-\s+.+$/', '', $title));
                        } else {
                            $source = (string)($item->source ?? 'Google News');
                        }
                        $pub = (string)($item->pubDate ?? '');
                        $ts  = $pub ? strtotime($pub) : 0;
                        if ($ts < $weekStart) continue;
                        $collected[] = [
                            'title'        => $title,
                            'url'          => (string)$item->link,
                            'description'  => strip_tags((string)($item->description ?? '')),
                            'published_at' => $pub ? date('c', $ts) : null,
                            'source'       => $source ?: 'Google News',
                            'ts'           => $ts,
                        ];
                    }
                }
            }

            // FE News RSS
            if (!empty($bodies['fe'])) {
                $xml = @simplexml_load_string($bodies['fe']);
                if ($xml && isset($xml->channel->item)) {
                    $keywords = ['job', 'employment', 'labour', 'labor', 'career', 'vacancy', 'unemployment', 'neet', 'employability', 'skills', 'apprentice'];
                    foreach ($xml->channel->item as $item) {
                        $title = trim((string)$item->title);
                        $desc  = strip_tags((string)($item->description ?? ''));
                        $hay   = strtolower($title . ' ' . $desc);
                        $match = false;
                        foreach ($keywords as $kw) {
                            if (strpos($hay, $kw) !== false) { $match = true; break; }
                        }
                        if (!$match) continue;
                        $pub = (string)($item->pubDate ?? '');
                        $ts  = $pub ? strtotime($pub) : 0;
                        if ($ts < $weekStart) continue;
                        $collected[] = [
                            'title'        => $title,
                            'url'          => (string)$item->link,
                            'description'  => $desc,
                            'published_at' => $pub ? date('c', $ts) : null,
                            'source'       => 'FE News',
                            'ts'           => $ts,
                        ];
                    }
                }
            }

            $seen = [];
            $unique = [];
            foreach ($collected as $row) {
                $key = strtolower(preg_replace('/[^a-z0-9]+/', '', $row['title']));
                if ($key === '' || isset($seen[$key])) continue;
                $seen[$key] = true;
                $unique[] = $row;
            }
            usort($unique, fn($a, $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
            $newsItems = array_slice($unique, 0, 30);

            if (empty($newsItems)) {
                $newsError = 'No job-market news found for this week.';
            }

            @file_put_contents($newsCacheFile, json_encode([
                'items' => $newsItems,
                'error' => $newsError,
                'cached_at' => time(),
            ]));
        } catch (Throwable $e) {
            $newsError = 'News temporarily unavailable.';
        }

        return ['items' => $newsItems, 'error' => $newsError, 'cached_at' => time()];
    }
}
