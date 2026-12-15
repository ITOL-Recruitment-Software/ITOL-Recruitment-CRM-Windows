<?php
require_once '../config.php';

// Copy your fetchHtml function here temporarily
define('ABS_PROXY_URL', '');
define('ABS_MIN_DELAY', 0);
define('ABS_MAX_DELAY', 0);
define('ABS_MAX_RETRIES', 1);
define('ABS_TIMEOUT', 30);

const USER_AGENTS = [
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36',
];

function randomUA(): string { return USER_AGENTS[0]; }
function stealthDelay(): void {}

function fetchHtml(string $url): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => ['User-Agent: ' . randomUA()],
        CURLOPT_ENCODING       => '',
    ]);
    $html = curl_exec($ch);
    curl_close($ch);
    return (string)$html;
}

$html = fetchHtml('https://uk.indeed.com/jobs?q=developer&l=London');
echo strlen($html) . ' bytes<br><br>';
echo htmlspecialchars(substr($html, 0, 3000));

// Add this to debug_scrape.php after your existing code
$dom = new DOMDocument();
@$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
$xp = new DOMXPath($dom);

// Find all divs/lis/articles with 'job' in their class
$nodes = $xp->query("//*[contains(@class,'job') or contains(@class,'Job') or contains(@class,'result') or contains(@class,'Result')]");
echo "<br><br><strong>Elements with job/result in class (" . $nodes->length . " found):</strong><br>";
$seen = [];
foreach ($nodes as $n) {
    $cls = $n->getAttribute('class');
    $tag = $n->nodeName;
    $key = $tag . '|' . $cls;
    if (!isset($seen[$key])) {
        $seen[$key] = true;
        echo htmlspecialchars("<{$tag} class=\"{$cls}\">") . "<br>";
    }
}

// Also dump all data-* attributes to find job ID patterns
echo "<br><strong>Elements with data-jk or data-job attributes:</strong><br>";
$jk = $xp->query("//*[@data-jk or @data-job-id or @data-entity-key]");
echo $jk->length . " found<br>";
foreach ($jk as $n) {
    echo htmlspecialchars("<" . $n->nodeName . " class=\"" . $n->getAttribute('class') . "\" data-jk=\"" . $n->getAttribute('data-jk') . "\">") . "<br>";
}