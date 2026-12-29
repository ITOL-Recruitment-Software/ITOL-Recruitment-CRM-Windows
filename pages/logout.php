<?php
// Sign out: forget the session on the server and remove the session cookie
// from the browser, then show the sign-in page with "You've signed out."
session_start();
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
header('Cache-Control: no-store');
header('Location: Login.php?signed_out=1');
exit();
