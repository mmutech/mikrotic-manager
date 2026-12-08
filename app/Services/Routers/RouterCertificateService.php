<?php

namespace App\Services\Routers;

use App\Data\RouterCertificateMaterial;
use DateTimeImmutable;
use RuntimeException;

/**
 * Generates a self-signed TLS certificate for a router and renders the
 * RouterOS terminal commands that install it. The private key is created on
 * demand for the operator's paste block and is never persisted by NetPilot.
 */
final class RouterCertificateService
{
    private const DEFAULT_VALIDITY_DAYS = 825;

    private const MAX_VALIDITY_DAYS = 3650;

    private const DEFAULT_KEY_SIZE = 2048;

    /**
     * @param  array<int, string>  $dnsNames
     * @param  array<int, string>  $ipAddresses
     */
    public function generate(array $dnsNames, array $ipAddresses): RouterCertificateMaterial
    {
        $dnsNames = $this->normalizeDnsNames($dnsNames);
        $ipAddresses = $this->normalizeIpAddresses($ipAddresses);

        if ($dnsNames === [] && $ipAddresses === []) {
            throw new RuntimeException('A DNS name or IP address is required to generate a router certificate.');
        }

        $commonName = $dnsNames[0] ?? $ipAddresses[0];
        $validityDays = $this->validityDays();
        $keySize = $this->keySize();
        $configurationPath = tempnam(sys_get_temp_dir(), 'netpilot-openssl-');

        if ($configurationPath === false) {
            throw new RuntimeException('A temporary OpenSSL configuration could not be created.');
        }

        try {
            if (file_put_contents($configurationPath, $this->opensslConfiguration($commonName, $dnsNames, $ipAddresses)) === false) {
                throw new RuntimeException('The temporary OpenSSL configuration could not be written.');
            }

            $options = [
                'config' => $configurationPath,
                'digest_alg' => 'sha256',
                'private_key_bits' => $keySize,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ];

            $privateKey = @openssl_pkey_new($options);
            if ($privateKey === false) {
                throw new RuntimeException($this->opensslFailure('The certificate private key could not be generated.'));
            }

            $request = @openssl_csr_new(
                ['commonName' => $commonName],
                $privateKey,
                $options + ['req_extensions' => 'v3_req'],
            );
            if ($request === false) {
                throw new RuntimeException($this->opensslFailure('The certificate request could not be generated.'));
            }

            $certificate = @openssl_csr_sign(
                $request,
                null,
                $privateKey,
                $validityDays,
                $options + ['x509_extensions' => 'v3_req'],
                random_int(1, 0x7FFFFFFF),
            );
            if ($certificate === false) {
                throw new RuntimeException($this->opensslFailure('The certificate could not be signed.'));
            }

            if (! openssl_x509_export($certificate, $certificatePem)) {
                throw new RuntimeException($this->opensslFailure('The certificate could not be exported.'));
            }

            if (! openssl_pkey_export($privateKey, $privateKeyPem, null, $options)) {
                throw new RuntimeException($this->opensslFailure('The certificate private key could not be exported.'));
            }

            $parsed = openssl_x509_parse($certificate);
            $fingerprint = openssl_x509_fingerprint($certificate, 'sha256');

            if (! is_array($parsed) || ! is_string($fingerprint)) {
                throw new RuntimeException('The generated certificate details could not be read.');
            }
        } finally {
            @unlink($configurationPath);
        }

        return new RouterCertificateMaterial(
            certificatePem: $certificatePem,
            privateKeyPem: $privateKeyPem,
            commonName: $commonName,
            dnsNames: $dnsNames,
            ipAddresses: $ipAddresses,
            fingerprint: $fingerprint,
            validFrom: (new DateTimeImmutable)->setTimestamp((int) ($parsed['validFrom_time_t'] ?? time())),
            validTo: (new DateTimeImmutable)->setTimestamp((int) ($parsed['validTo_time_t'] ?? time())),
        );
    }

    /**
     * @return array<int, string>
     */
    public function terminalCommands(
        RouterCertificateMaterial $material,
        string $certificateName,
        ?string $hotspotProfile = null,
        ?string $serviceAddresses = null,
    ): array {
        $certificateName = $this->normalizeCertificateName($certificateName);
        $addresses = $this->normalizeServiceAddresses($serviceAddresses);
        $profileName = $hotspotProfile === null ? '' : trim($hotspotProfile);

        if ($profileName !== '' && preg_match('/[\x00-\x1F\x7F]/', $profileName) === 1) {
            throw new RuntimeException('The HotSpot profile name contains unsupported characters.');
        }

        $commands = [
            '/certificate import name='.$certificateName
                .' trusted=no no-key-export=yes pem="'.$material->pemBundle().'"',
            '/ip service set www-ssl certificate='.$certificateName,
        ];

        if ($addresses !== []) {
            $commands[] = '/ip service set www-ssl address='.implode(',', $addresses);
        }

        $commands[] = '/ip service enable www-ssl';

        if ($profileName !== '') {
            $commands[] = '/ip hotspot profile set [find name='
                .$this->terminalValue($profileName).'] ssl-certificate='.$certificateName;
        }

        $commands[] = '/certificate print detail where name='.$certificateName;
        $commands[] = '/ip service print where name=www-ssl';

        if ($profileName !== '') {
            $commands[] = '/ip hotspot profile print detail where name='.$this->terminalValue($profileName);
        }

        return $commands;
    }

    /**
     * @param  array<int, mixed>  $dnsNames
     * @return array<int, string>
     */
    private function normalizeDnsNames(array $dnsNames): array
    {
        $normalized = [];

        foreach ($dnsNames as $dnsName) {
            if (! is_string($dnsName)) {
                continue;
            }

            $dnsName = strtolower(rtrim(trim($dnsName), '.'));

            if ($dnsName === '' || strlen($dnsName) > 253 || filter_var($dnsName, FILTER_VALIDATE_IP) !== false) {
                continue;
            }

            $valid = true;
            foreach (explode('.', $dnsName) as $label) {
                if (strlen($label) > 63
                    || preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $label) !== 1) {
                    $valid = false;
                    break;
                }
            }

            if ($valid) {
                $normalized[] = $dnsName;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array<int, mixed>  $ipAddresses
     * @return array<int, string>
     */
    private function normalizeIpAddresses(array $ipAddresses): array
    {
        $normalized = [];

        foreach ($ipAddresses as $ipAddress) {
            if (! is_string($ipAddress) || filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
                continue;
            }

            $packed = @inet_pton($ipAddress);
            if ($packed === false) {
                continue;
            }

            $normalized[] = (string) inet_ntop($packed);
        }

        return array_values(array_unique($normalized));
    }

    private function normalizeCertificateName(string $certificateName): string
    {
        $certificateName = trim($certificateName);

        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D', $certificateName) !== 1) {
            throw new RuntimeException('The certificate name must be 1 to 64 letters, numbers, dots, dashes, or underscores.');
        }

        return $certificateName;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeServiceAddresses(?string $serviceAddresses): array
    {
        $addresses = [];

        foreach (preg_split('/[,\s]+/', trim((string) $serviceAddresses)) ?: [] as $address) {
            if ($address === '') {
                continue;
            }

            [$ip, $prefix] = array_pad(explode('/', $address, 2), 2, null);

            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException('The www-ssl address list must contain only IP addresses or CIDR ranges.');
            }

            if ($prefix !== null) {
                $maxPrefix = str_contains($ip, ':') ? 128 : 32;

                if (! ctype_digit($prefix) || (int) $prefix < 0 || (int) $prefix > $maxPrefix) {
                    throw new RuntimeException('The www-ssl address list contains an invalid CIDR prefix.');
                }
            }

            $addresses[] = $address;
        }

        return array_values(array_unique($addresses));
    }

    /**
     * @param  array<int, string>  $dnsNames
     * @param  array<int, string>  $ipAddresses
     */
    private function opensslConfiguration(string $commonName, array $dnsNames, array $ipAddresses): string
    {
        $alternativeNames = [];

        foreach ($dnsNames as $index => $dnsName) {
            $alternativeNames[] = 'DNS.'.($index + 1).' = '.$dnsName;
        }

        foreach ($ipAddresses as $index => $ipAddress) {
            $alternativeNames[] = 'IP.'.($index + 1).' = '.$ipAddress;
        }

        $alternativeNameBlock = implode("\n", $alternativeNames);

        return <<<CNF
[req]
distinguished_name = req_distinguished_name
prompt = no
x509_extensions = v3_req

[req_distinguished_name]
CN = {$commonName}

[v3_req]
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature, keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = @alt_names

[alt_names]
{$alternativeNameBlock}
CNF;
    }

    private function validityDays(): int
    {
        $validityDays = (int) config('mmutech.router_certificate.validity_days', self::DEFAULT_VALIDITY_DAYS);

        return max(1, min(self::MAX_VALIDITY_DAYS, $validityDays));
    }

    private function keySize(): int
    {
        $keySize = (int) config('mmutech.router_certificate.key_size', self::DEFAULT_KEY_SIZE);

        return in_array($keySize, [2048, 3072, 4096], true) ? $keySize : self::DEFAULT_KEY_SIZE;
    }

    private function opensslFailure(string $message): string
    {
        $errors = [];

        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return $errors === [] ? $message : $message.' '.implode(' ', $errors);
    }

    private function terminalValue(string $value): string
    {
        if (preg_match('~\A[A-Za-z0-9._:/,!* -]+\z~D', $value) === 1 && ! str_contains($value, ' ')) {
            return $value;
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }
}
