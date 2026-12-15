<?php
// REMOVED: ini_set display_errors / error_reporting — these break JSON
// output in production by prepending PHP warnings to the response.
// Use your server's error log instead (log_errors = On in php.ini).

session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../middleware/CsrfToken.php';

try {
    // 1. Authentication
    if (!isset($_SESSION['username'])) {
        http_response_code(401);
        throw new Exception('Unauthorized');
    }

    // 2. Method check
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        throw new Exception('Invalid request method');
    }

    // 3. CSRF verification — was completely missing in the original
    $submittedToken = $_POST['csrf_token']
        ?? $_SERVER['HTTP_X_CSRF_TOKEN']
        ?? null;

    CsrfToken::verify($submittedToken); // throws on failure → caught below

    // 4. DB connection guard
    if (!isset($conn)) {
        http_response_code(500);
        throw new Exception('No database connection');
    }

    $username = $_SESSION['username'];

    // 5. Input validation
    $newEmail    = trim($_POST['email'] ?? '');
    $newPic      = trim($_POST['pic']   ?? '');
    $newPassword = trim($_POST['password'] ?? '');

    // Reject blank or malformed email addresses
    if (empty($newEmail) || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        throw new Exception('A valid email address is required');
    }

    // Pic is optional — allow empty (clears the custom pic, falls back to default)
    // But if provided, it must look like a URL to prevent arbitrary string storage
    if ($newPic !== '' && !filter_var($newPic, FILTER_VALIDATE_URL)) {
        http_response_code(400);
        throw new Exception('Profile picture must be a valid URL or left blank');
    }

    // 6. Update — two paths depending on whether a new password was supplied
    if (!empty($newPassword)) {
        // Enforce a minimum password length before hashing
        if (strlen($newPassword) < 8) {
            http_response_code(400);
            throw new Exception('Password must be at least 8 characters');
        }

        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

        $stmt = $conn->prepare(
            "UPDATE users SET email = ?, profile_pic = ?, password = ? WHERE username = ?"
        );
        $stmt->bind_param("ssss", $newEmail, $newPic, $hashedPassword, $username);
    } else {
        $stmt = $conn->prepare(
            "UPDATE users SET email = ?, profile_pic = ? WHERE username = ?"
        );
        $stmt->bind_param("sss", $newEmail, $newPic, $username);
    }

    $stmt->execute();

    // Rotate CSRF token after a successful state-changing operation
    CsrfToken::rotate();

    echo json_encode([
        'success'       => true,
        'affected_rows' => $stmt->affected_rows,
    ]);

    $stmt->close();

} catch (Exception $e) {
    // http_response_code already set above where relevant;
    // default to 400 for anything that slipped through without one.
    if (http_response_code() === 200) {
        http_response_code(400);
    }
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
?>