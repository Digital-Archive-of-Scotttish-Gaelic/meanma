<?php

declare(strict_types=1);

namespace models;

use RuntimeException;

final class sessionsecurity
{
    public static function configureErrorHandling(): void
    {
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
        ini_set('log_errors', '1');
        error_reporting(E_ALL);
    }

    public static function secureCookieRequired(array $server): bool
    {
        $https = strtolower((string)($server['HTTPS'] ?? ''));
        $encrypted = !in_array($https, ['', 'off', '0'], true)
            || (string)($server['SERVER_PORT'] ?? '') === '443';

        return $encrypted || getenv('MEANMA_COOKIE_SECURE') !== '0';
    }

    public static function startSession(): void
    {
        $secure = self::secureCookieRequired($_SERVER);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            if (ini_get('session.use_strict_mode') !== '1'
                || !$params['httponly']
                || ($params['samesite'] ?? '') !== 'Lax'
                || ($secure && !$params['secure'])) {
                throw new RuntimeException('Session security must be configured before session startup');
            }
            return;
        }
        if (session_status() === PHP_SESSION_DISABLED || headers_sent()) {
            throw new RuntimeException('Secure session initialization is unavailable');
        }

        ini_set('session.use_strict_mode', '1');
        $params = array_replace(session_get_cookie_params(), [
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if (ini_get('session.use_strict_mode') !== '1' || !session_set_cookie_params($params) || !session_start()) {
            throw new RuntimeException('Secure session initialization failed');
        }

        $incoming = $_COOKIE[session_name()] ?? null;
        if (ini_get('session.use_cookies') && is_string($incoming) && hash_equals(session_id(), $incoming)) {
            setcookie(session_name(), session_id(), [
                'expires' => $params['lifetime'] > 0 ? time() + $params['lifetime'] : 0,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
}
