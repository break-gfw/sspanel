<?php

declare(strict_types=1);

namespace App\Utils;

use function bin2hex;
use function is_string;
use function preg_match;
use function random_bytes;
use function time;
use function filter_var;
use function parse_url;
use const FILTER_VALIDATE_IP;

final class Cookie
{
    private static function isSecure(): bool
    {
        $cookieSecure = getenv('SSPANEL_COOKIE_SECURE');
        if ($cookieSecure !== false) {
            return filter_var($cookieSecure, FILTER_VALIDATE_BOOLEAN);
        }

        return str_starts_with((string) ($_ENV['baseUrl'] ?? 'https://'), 'https://');
    }

    public static function set(array $arg, int $time): void
    {
        foreach ($arg as $key => $value) {
            setcookie($key, $value, [
                'expires' => $time,
                'path' => '/',
                'secure' => self::isSecure(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    public static function setWithDomain(array $arg, int $time, string $domain): void
    {
        $domain = (string) parse_url('//' . $domain, PHP_URL_HOST);

        if ($domain === '' || $domain === 'localhost' || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            self::set($arg, $time);
            return;
        }

        foreach ($arg as $key => $value) {
            setcookie($key, $value, [
                'expires' => $time,
                'path' => '/',
                'domain' => $domain,
                'secure' => self::isSecure(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    public static function get(string $key): string
    {
        return $_COOKIE[$key] ?? '';
    }

    public static function setToken(string $key, int $ttl): string
    {
        $token = bin2hex(random_bytes(32));
        self::set([$key => $token], time() + $ttl);

        return $token;
    }

    public static function getToken(string $key): ?string
    {
        $token = $_COOKIE[$key] ?? null;

        return is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token) === 1 ? $token : null;
    }

    public static function forget(string $key): void
    {
        self::set([$key => ''], time() - 1);
    }
}
