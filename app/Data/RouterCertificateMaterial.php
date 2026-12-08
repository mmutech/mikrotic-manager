<?php

namespace App\Data;

use DateTimeImmutable;

final readonly class RouterCertificateMaterial
{
    /**
     * @param  array<int, string>  $dnsNames
     * @param  array<int, string>  $ipAddresses
     */
    public function __construct(
        public string $certificatePem,
        public string $privateKeyPem,
        public string $commonName,
        public array $dnsNames,
        public array $ipAddresses,
        public string $fingerprint,
        public DateTimeImmutable $validFrom,
        public DateTimeImmutable $validTo,
    ) {}

    /**
     * RouterOS accepts a certificate followed by its private key in one PEM
     * string, which keeps the terminal paste to a single import command.
     */
    public function pemBundle(): string
    {
        return rtrim($this->certificatePem)."\n".rtrim($this->privateKeyPem);
    }

    /**
     * @return array<int, string>
     */
    public function subjectAltNames(): array
    {
        return [
            ...array_map(static fn (string $name): string => 'DNS:'.$name, $this->dnsNames),
            ...array_map(static fn (string $ip): string => 'IP:'.$ip, $this->ipAddresses),
        ];
    }

    public function formattedFingerprint(): string
    {
        return strtoupper(implode(':', str_split($this->fingerprint, 2)));
    }
}
