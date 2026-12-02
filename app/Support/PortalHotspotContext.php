<?php

namespace App\Support;

use App\Models\Router;
use Illuminate\Http\Request;

/**
 * Normalizes the small amount of RouterOS HotSpot context a visitor can carry
 * from the login page into the public portal. Never trust the query string:
 * the login URL is only rendered back as a link when its host is approved.
 */
final class PortalHotspotContext
{
    private const MAX_URL_LENGTH = 2048;

    /**
     * @return array{login_url:string,orig_url:?string}|null
     */
    public static function fromRequest(Request $request, Router $router): ?array
    {
        return self::fromArray([
            'login_url' => $request->query('login_url'),
            'orig_url' => $request->query('orig_url'),
        ], $router);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{login_url:string,orig_url:?string}|null
     */
    public static function fromArray(array $data, Router $router): ?array
    {
        $loginUrl = self::safeUrl($data['login_url'] ?? null);

        if ($loginUrl === null || ! self::hostIsAllowed($router, (string) parse_url($loginUrl, PHP_URL_HOST))) {
            return null;
        }

        $origUrl = self::safeUrl($data['orig_url'] ?? null);

        return [
            'login_url' => $loginUrl,
            'orig_url' => $origUrl,
        ];
    }

    private static function safeUrl(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || strlen($value) > self::MAX_URL_LENGTH || preg_match('/[\r\n]/', $value)) {
            return null;
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($value);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $value;
    }

    private static function hostIsAllowed(Router $router, string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));

        if ($host === '') {
            return false;
        }

        $configured = (array) config('mmutech.portal.allowed_login_hosts', []);
        $routerHost = strtolower(rtrim((string) $router->host, '.'));

        if (in_array($host, $configured, true) || ($routerHost !== '' && $host === $routerHost)) {
            return true;
        }

        // A deployment can explicitly lock this down by setting
        // PORTAL_ALLOWED_LOGIN_HOSTS. With no list, allow local hotspots only.
        return $configured === [] && self::isLocalHost($host);
    }

    private static function isLocalHost(string $host): bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.local')) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
