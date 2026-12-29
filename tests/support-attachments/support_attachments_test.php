<?php
/** Screen recordings on support tickets. Run: php tests/support-attachments/support_attachments_test.php */
declare(strict_types=1);

require __DIR__ . '/../../includes/support_attachments.php';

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

// ── New uploads ─────────────────────────────────────────────────
[$v, $e] = sa_validate_start(['mime' => 'video/webm;codecs=vp9', 'size' => '1000', 'duration' => '75', 'file_name' => 'Screen recording 2026-12-29.webm']);
$check($e === null && $v['mime'] === 'video/webm' && $v['ext'] === 'webm' && $v['expected'] === 1000 && $v['duration'] === 75, 'a WebM recording is accepted');
$check($v['file_name'] === 'Screen recording 2026-12-29.webm', 'name kept');
[$v, $e] = sa_validate_start(['mime' => 'video/mp4', 'size' => 10]);
$check($e === null && $v['ext'] === 'mp4' && $v['duration'] === null && $v['file_name'] === 'Screen recording.mp4', 'MP4 accepted, default name');
[$v, $e] = sa_validate_start(['mime' => 'text/plain', 'size' => 2000]);
$check($e === null && $v['file_name'] === 'App log.txt', 'app log accepted');
foreach (['text/html', 'image/svg+xml', 'application/x-php', 'application/octet-stream', ''] as $bad) {
    $check(sa_validate_start(['mime' => $bad, 'size' => 10])[1] !== null, "refuses $bad");
}
$check(sa_validate_start(['mime' => 'video/webm', 'size' => 0])[1] !== null, 'refuses empty');
$check(sa_validate_start(['mime' => 'video/webm', 'size' => SA_MAX_BYTES + 1])[1] !== null, 'refuses over 60 MB');
$check(sa_validate_start(['mime' => 'video/webm', 'size' => SA_MAX_BYTES])[1] === null, '60 MB is fine');
$check(sa_validate_start(['mime' => 'text/plain', 'size' => SA_LOG_MAX_BYTES + 1])[1] !== null, 'refuses a huge log');

// ── Names can't escape or run ───────────────────────────────────
$check(sa_clean_name('../../evil.php', 'webm') === 'evil.webm', 'path and extension stripped');
$check(sa_clean_name('Clip <1> "x"?*|.webm', 'webm') === 'Clip 1 x.webm', 'odd characters removed');
$check(sa_clean_name('C:\\Users\\me\\Clip.webm', 'webm') === 'Clip.webm', 'Windows path stripped');
$check(sa_clean_name('...', 'mp4') === 'Screen recording.mp4', 'empty name gets a default');
$check(mb_strlen(sa_clean_name(str_repeat('a', 400), 'webm')) <= SA_NAME_MAX, 'long names shortened');

// ── File contents must match the type ───────────────────────────
$check(sa_magic_ok("\x1A\x45\xDF\xA3\x9F\x42\x86\x81", 'video/webm'), 'WebM header recognised');
$check(!sa_magic_ok('<script>alert(1)</script>', 'video/webm'), 'HTML pretending to be WebM refused');
$check(sa_magic_ok("\x00\x00\x00\x20ftypisom", 'video/mp4'), 'MP4 header recognised');
$check(!sa_magic_ok("\x1A\x45\xDF\xA3", 'video/mp4'), 'WebM is not MP4');
$check(sa_magic_ok("2026-12-29 INFO [app] Started — ok\n", 'text/plain'), 'UTF-8 log fine');
$check(!sa_magic_ok("MZ\x00\x90\x00", 'text/plain') && !sa_magic_ok("\xff\xfe\xfa", 'text/plain'), 'binary log refused');

// ── Seeking in the video (Range) ────────────────────────────────
$check(sa_range('bytes=0-99', 1000) === [0, 99], 'range');
$check(sa_range('bytes=900-', 1000) === [900, 999], 'open range');
$check(sa_range('bytes=-100', 1000) === [900, 999], 'last bytes');
$check(sa_range('bytes=500-5000', 1000) === [500, 999], 'range clipped to the file');
$check(sa_range('bytes=1000-', 1000) === null && sa_range('bytes=5-1', 1000) === null && sa_range('items=0-1', 1000) === null && sa_range(null, 1000) === null && sa_range('bytes=-', 1000) === null, 'bad ranges ignored');

// ── Wiring and safety ───────────────────────────────────────────
$api = $src('actions/process_support.php');
$check(str_contains($api, "case 'attach_start'") && str_contains($api, "case 'attach_chunk'") && str_contains($api, "case 'attach_finish'"), 'upload actions');
$check(preg_match("/case 'attach_start'.*?support_can_access\(/s", $api) === 1, 'only the ticket owner or a boss can attach');
$check(preg_match("/case 'attach_finish'.*?hash_equals\(\(string\) \\\$row\['username'\], \\\$username\)/s", $api) === 1, 'only the uploader can add pieces');
$check(str_contains($api, 'is_uploaded_file('), 'pieces must be real uploads');
$dl = $src('actions/support_attachment.php');
$check(str_contains($dl, 'support_can_access(') && str_contains($dl, "(int) \$row['complete'] !== 1") && str_contains($dl, 'nosniff') && str_contains($dl, 'sandbox'), 'download checks access, finished uploads only, safe headers');
$tok = $src('actions/support_token.php');
$check(str_contains($tok, "!== 'GET'") && !str_contains($tok, 'Access-Control'), 'token: GET only, no CORS');
$check(str_contains($src('actions/uploads/.htaccess'), 'Require all denied'), 'files are never served directly');
$check(str_starts_with(sa_dir(), $root . '/actions/uploads/'), 'stored under actions/uploads');
$inc = $src('includes/support_attachments.php');
$check(!preg_match('/\b(ALTER|DROP|TRUNCATE)\b/i', $inc) && !preg_match('/(UPDATE|DELETE FROM|INSERT INTO)\s+(support_tickets|support_ticket_replies|users|contacts)\b/i', $inc), 'never changes tickets, replies, users or students');
$mig = $src('database/migrations/2027_01_06_support_attachments.sql');
$check(substr_count($mig, 'CREATE TABLE IF NOT EXISTS') === 1 && !preg_match('/^\s*(ALTER|DROP|UPDATE|DELETE|INSERT)\b/mi', $mig), 'migration only adds one table');
$page = $src('pages/support.php');
$check(str_contains($page, 'function recording(a)') && str_contains($page, "data.attachments || []"), 'ticket view shows recordings');
$check(!str_contains($src('desktop/recorder/recorder-ui.js'), 'innerHTML'), 'recorder window uses DOM calls only');

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
