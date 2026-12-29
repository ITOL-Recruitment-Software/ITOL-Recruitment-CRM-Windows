<?php
/**
 * Serve a support ticket attachment (a screen recording) to the ticket's owner
 * or a boss (includes/support_attachments.php). GET id. Supports Range
 * requests so the video player can jump around.
 */
declare(strict_types=1);
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/departments.php';
require_once __DIR__ . '/../includes/support.php';
require_once __DIR__ . '/../includes/support_attachments.php';

$deny = static function (int $code, string $text): never {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $text;
    exit;
};

if (!isset($_SESSION['username']) || !is_string($_SESSION['username']) || $_SESSION['username'] === '') {
    $deny(401, 'Please sign in.');
}
$username = (string) $_SESSION['username'];
session_write_close();

$stmt = $conn->prepare('SELECT role FROM users WHERE username = ?');
$stmt->bind_param('s', $username);
$stmt->execute();
$role = (string) ($stmt->get_result()->fetch_assoc()['role'] ?? '');
$stmt->close();

$id = (int) ($_GET['id'] ?? 0);
$row = $id > 0 && sa_table_ready($conn) ? sa_get($conn, $id) : null;
$ticket = $row ? support_fetch_ticket($conn, (int) $row['ticket_id']) : null;
// Same answer whether it doesn't exist or isn't theirs.
if (!$row || (int) $row['complete'] !== 1 || !$ticket || !support_can_access($username, $role, (string) $ticket['username'])) {
    $deny(404, 'Not found.');
}
$path = sa_path($row);
if (!is_file($path)) {
    $deny(404, 'Not found.');
}

$size = (int) filesize($path);
$range = sa_range($_SERVER['HTTP_RANGE'] ?? null, $size);
header('Content-Type: ' . ($row['mime'] === 'text/plain' ? 'text/plain; charset=utf-8' : (isset(SA_TYPES[$row['mime']]) ? $row['mime'] : 'application/octet-stream')));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Accept-Ranges: bytes');
header("Content-Disposition: inline; filename=\"" . addcslashes((string) $row['file_name'], '"\\') . '"');
header("Content-Security-Policy: default-src 'none'; media-src 'self'; sandbox");
[$start, $end] = $range ?? [0, $size - 1];
if ($range) {
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
} elseif (isset($_SERVER['HTTP_RANGE'])) {
    http_response_code(416);
    header("Content-Range: bytes */$size");
    exit;
}
header('Content-Length: ' . ($end - $start + 1));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    exit;
}
$fh = fopen($path, 'rb');
fseek($fh, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fh)) {
    $buf = fread($fh, min(65536, $left));
    if ($buf === false) {
        break;
    }
    echo $buf;
    $left -= strlen($buf);
}
fclose($fh);
