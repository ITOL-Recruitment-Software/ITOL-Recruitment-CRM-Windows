<?php

declare(strict_types=1);

/**
 * Simple CSRF token helper for forms and AJAX.
 */
class CsrfToken
{
    private const SESSION_KEY = '_csrf_token';

    public static function generate(): string
    {
        if (empty($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::SESSION_KEY];
    }

    public static function get(): string
    {
        return self::generate();
    }

    public static function field(): string
    {
        $token = htmlspecialchars(self::generate(), ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="csrf_token" value="' . $token . '">';
    }

    public static function validate(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }
        $sessionToken = $_SESSION[self::SESSION_KEY] ?? '';
        return is_string($sessionToken) && $sessionToken !== '' && hash_equals($sessionToken, $token);
    }

    public static function verify(?string $token): void
    {
        self::requireValid($token);
    }

    public static function requireValid(?string $token = null): void
    {
        $token = $token ?? ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!self::validate(is_string($token) ? $token : null)) {
            http_response_code(403);
            die('Invalid or missing CSRF token.');
        }
    }

    public static function rotate(): string
    {
        $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        return $_SESSION[self::SESSION_KEY];
    }
}
