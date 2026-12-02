<?php

namespace App\Support;

use InvalidArgumentException;

final class HotspotPurchaseWalledGarden
{
    public const HOSTS = [
        'netpilot.com.ng',
        'checkout.paystack.com',
    ];

    public const PORTS = [80, 443];

    public const PROTOCOL = 'tcp';

    public const COMMENT = 'MMUTech managed captive portal purchase access';

    public const ENDPOINT = '/rest/ip/hotspot/walled-garden';

    public const MAX_ADDITIONAL_HOSTS = 20;

    public const MAX_INPUT_BYTES = 4096;

    /**
     * @return array<int, string>
     */
    public static function parseAdditionalHosts(string $input): array
    {
        if (strlen($input) > self::MAX_INPUT_BYTES) {
            throw new InvalidArgumentException('Additional domains must fit within 4096 characters.');
        }

        $hosts = preg_split('/[\r\n,]+/', $input);

        if ($hosts === false) {
            throw new InvalidArgumentException('The additional domain list could not be read.');
        }

        return self::normalizeAdditionalHosts($hosts);
    }

    /**
     * @param  array<int, mixed>  $additionalHosts
     * @return array<int, string>
     */
    public static function hostsIncludingDefaults(array $additionalHosts): array
    {
        return [
            ...self::HOSTS,
            ...self::normalizeAdditionalHosts($additionalHosts),
        ];
    }

    /**
     * @param  array<int, mixed>  $additionalHosts
     * @return array<int, string>
     */
    private static function normalizeAdditionalHosts(array $additionalHosts): array
    {
        $hosts = [];

        foreach ($additionalHosts as $host) {
            if (! is_string($host)) {
                throw new InvalidArgumentException('Each additional entry must be a domain name.');
            }

            $host = strtolower(trim($host));

            if ($host === '' || in_array($host, self::HOSTS, true)) {
                continue;
            }

            if (! self::isValidDomain($host)) {
                throw new InvalidArgumentException(
                    'Enter domain names only (for example, billing.example.com). Do not include a URL, path, wildcard, or IP address.'
                );
            }

            $hosts[$host] = $host;
        }

        if (count($hosts) > self::MAX_ADDITIONAL_HOSTS) {
            throw new InvalidArgumentException('You can add up to 20 additional domains at a time.');
        }

        return array_values($hosts);
    }

    private static function isValidDomain(string $host): bool
    {
        return strlen($host) <= 253
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && preg_match(
                '/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i',
                $host,
            ) === 1;
    }
}
