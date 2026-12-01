<?php

namespace App\Support;

use App\Exceptions\RouterProbeException;

final class HotspotServerProfileConfiguration
{
    public const DEFAULT_COOKIE_LIFETIME = '3650d 00:00:00';

    public const MIN_COOKIE_LIFETIME_SECONDS = 315360000;

    /** @var array<int, string> */
    public const ALLOWED_LOGIN_METHODS = [
        'cookie',
        'http-chap',
        'http-pap',
        'https',
        'mac-cookie',
    ];

    /**
     * @param  array<string, mixed>  $configuration
     * @return array{name: string, dns_name: ?string, login_by: string, http_cookie_lifetime: ?string}
     */
    public static function normalize(array $configuration): array
    {
        $name = $configuration['name'] ?? null;
        $name = is_string($name) ? trim($name) : '';

        if ($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw RouterProbeException::configuration('Select a valid HotSpot server profile.');
        }

        $dnsName = $configuration['dns_name'] ?? null;
        $dnsName = is_string($dnsName) ? trim($dnsName) : '';
        $dnsName = $dnsName === '' ? null : $dnsName;

        if ($dnsName !== null && (
            mb_strlen($dnsName) > 253
            || preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?\z/D', $dnsName) !== 1
            || str_contains($dnsName, '..')
        )) {
            throw RouterProbeException::configuration('The captive portal DNS name must be a valid hostname.');
        }

        $loginBy = $configuration['login_by'] ?? [];
        if (is_string($loginBy)) {
            $loginBy = array_map('trim', explode(',', $loginBy));
        }

        if (! is_array($loginBy)) {
            throw RouterProbeException::configuration('Select at least one HotSpot login method.');
        }

        $loginMethods = [];
        foreach ($loginBy as $method) {
            if (! is_string($method)) {
                continue;
            }

            $method = trim($method);
            if ($method === '') {
                continue;
            }

            if (! in_array($method, self::ALLOWED_LOGIN_METHODS, true)) {
                throw RouterProbeException::configuration("Unsupported HotSpot login method: {$method}.");
            }

            if (! in_array($method, $loginMethods, true)) {
                $loginMethods[] = $method;
            }
        }

        if ($loginMethods === []) {
            throw RouterProbeException::configuration('Select at least one HotSpot login method.');
        }

        if (array_intersect(['http-chap', 'http-pap', 'https', 'mac-cookie'], $loginMethods) === []) {
            throw RouterProbeException::configuration('Select at least one HTTP, HTTPS, or MAC cookie login method.');
        }

        $cookieLifetime = null;
        if (in_array('cookie', $loginMethods, true)) {
            $cookieLifetime = $configuration['http_cookie_lifetime'] ?? self::DEFAULT_COOKIE_LIFETIME;
            $cookieLifetime = is_string($cookieLifetime) ? trim($cookieLifetime) : self::DEFAULT_COOKIE_LIFETIME;
            if ($cookieLifetime === '') {
                $cookieLifetime = self::DEFAULT_COOKIE_LIFETIME;
            }

            // RouterOS accepts duration formats like 3650d 00:00:00 / 1d / 01:00:00.
            if (preg_match('/\A(?:(\d+)w)?(?:(\d+)d)?(?:\s*(\d{1,3}):(\d{2}):(\d{2}))?\z/D', $cookieLifetime, $matches) !== 1
                || $cookieLifetime === '00:00:00') {
                throw RouterProbeException::configuration('The cookie lifetime must be a valid RouterOS duration, such as 3650d 00:00:00.');
            }

            $seconds = ((int) ($matches[1] ?? 0) * 604800)
                + ((int) ($matches[2] ?? 0) * 86400)
                + ((int) ($matches[3] ?? 0) * 3600)
                + ((int) ($matches[4] ?? 0) * 60)
                + (int) ($matches[5] ?? 0);
            if ($seconds < 60) {
                throw RouterProbeException::configuration('The cookie lifetime must be at least one minute.');
            }
        }

        return [
            'name' => $name,
            'dns_name' => $dnsName,
            'login_by' => implode(',', $loginMethods),
            'http_cookie_lifetime' => $cookieLifetime,
        ];
    }

    /**
     * @param  array{name: string, dns_name: ?string, login_by: string, http_cookie_lifetime: ?string}  $configuration
     * @return array<string, string>
     */
    public static function desiredSettings(array $configuration): array
    {
        $settings = [
            'login-by' => $configuration['login_by'],
            'dns-name' => $configuration['dns_name'] ?? '',
        ];

        if ($configuration['http_cookie_lifetime'] !== null) {
            $settings['http-cookie-lifetime'] = $configuration['http_cookie_lifetime'];
        }

        return $settings;
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<int, string>
     */
    public static function terminalCommands(array $configuration): array
    {
        $normalized = self::normalize($configuration);
        $settings = self::desiredSettings($normalized);

        $arguments = ['[find name='.self::terminalValue($normalized['name']).']'];
        foreach ($settings as $key => $value) {
            $arguments[] = $key.'='.self::terminalValue($value);
        }

        return [
            '/ip hotspot profile set '.implode(' ', $arguments),
            '/ip hotspot profile print detail where name='.self::terminalValue($normalized['name']),
        ];
    }

    private static function terminalValue(string $value): string
    {
        if (preg_match('~\A[A-Za-z0-9._:/,!* -]+\z~D', $value) === 1 && ! str_contains($value, ' ')) {
            return $value;
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }
}
