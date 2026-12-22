<?php
declare(strict_types=1);

require_once __DIR__ . '/CsrfToken.php';

/**
 * Middleware
 *
 * Drop-in guard for state-changing requests (POST / PUT / PATCH / DELETE).
 * Call Middleware::run() at the top of any script that handles form
 * submissions or AJAX writes.
 *
 * Accepts the token from either:
 *   - POST field:      csrf_token
 *   - Request header:  X-CSRF-Token   (useful for fetch/AJAX/JSON APIs)
 *
 * On failure it logs the attempt and terminates the request with 403.
 * Logging is intentionally minimal (method + path + IP) — avoid logging
 * full request bodies, cookies, or the token values themselves.
 */
final class Middleware
{
    private const PROTECTED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public static function run(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if (!in_array($method, self::PROTECTED_METHODS, true)) {
            return;
        }

        self::verifyCsrf($method);
    }

    private static function verifyCsrf(string $method): void
    {
        $token = self::extractToken();

        if (!CsrfToken::validate($token)) {
            self::logFailure($method);
            self::reject();
        }
    }

    private static function extractToken(): ?string
    {
        if (!empty($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
            return $_POST['csrf_token'];
        }

        $header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (is_string($header) && $header !== '') {
            return $header;
        }

        // Fallback: JSON body with a csrf_token field, common for fetch() APIs
        // that send Content-Type: application/json instead of form encoding.
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            $raw = file_get_contents('php://input');
            if ($raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && !empty($decoded['csrf_token'])) {
                    return (string) $decoded['csrf_token'];
                }
            }
        }

        return null;
    }

    private static function logFailure(string $method): void
    {
        $ip   = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $path = $_SERVER['REQUEST_URI'] ?? 'unknown';

        // Intentionally does not log the submitted token value.
        error_log(sprintf(
            '[CSRF] Rejected %s request to %s from IP %s',
            $method,
            $path,
            $ip
        ));
    }

    private static function reject(): void
    {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'error'   => 'CSRF token validation failed.',
        ]);
        exit;
    }
}
