<?php
// Sign out: forget the session on the server, remove the session cookie and
// the "Keep me signed in" cookie from the browser, mark the sign-in as ended
// (Sign-in & security), then show the sign-in page with "You've signed out."
session_start();
$sid = $_SESSION['auth_sid'] ?? null;
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $p['path'],
        'domain' => $p['domain'],
        'secure' => $p['secure'],
        'httponly' => $p['httponly'],
        'samesite' => $p['samesite'] ?: 'Lax',
    ]);
}
session_destroy();

$rememberCookie = isset($_COOKIE['itol_remember']) ? (string) $_COOKIE['itol_remember'] : null;
if ($sid !== null || $rememberCookie !== null) {
    // Needs the database. The session is already gone, so nothing here can
    // stop the sign-out.
    require_once __DIR__ . '/../config/config.php';
    require_once __DIR__ . '/../includes/user_sessions.php';
    us_remember_forget_cookie();
    if (isset($conn) && $conn instanceof mysqli) {
        us_sign_out($conn, $sid, $rememberCookie);
    }
}

header('Cache-Control: no-store');
header('Location: Login.php?signed_out=1');
exit();
