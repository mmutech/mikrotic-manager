<?php

namespace Tests\Feature\Routers;

use App\Services\Routers\RouterCertificateService;
use RuntimeException;
use Tests\TestCase;

class RouterCertificateServiceTest extends TestCase
{
    public function test_it_generates_a_certificate_with_dns_and_ip_subject_alternative_names(): void
    {
        $service = app(RouterCertificateService::class);

        $material = $service->generate(
            ['Portal.Example.Test.', '192.168.88.1', 'bad name'],
            ['192.168.88.1', 'not-an-ip', '192.168.88.1'],
        );

        $this->assertSame(['portal.example.test'], $material->dnsNames);
        $this->assertSame(['192.168.88.1'], $material->ipAddresses);
        $this->assertSame('portal.example.test', $material->commonName);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $material->fingerprint);
        $this->assertGreaterThan($material->validFrom, $material->validTo);

        $certificate = openssl_x509_read($material->certificatePem);
        $this->assertNotFalse($certificate);
        $this->assertTrue(openssl_x509_check_private_key($certificate, $material->privateKeyPem));

        $parsed = openssl_x509_parse($certificate);
        $this->assertSame('portal.example.test', $parsed['subject']['CN'] ?? null);
        $this->assertStringContainsString('DNS:portal.example.test', $parsed['extensions']['subjectAltName'] ?? '');
        $this->assertStringContainsString('IP Address:192.168.88.1', $parsed['extensions']['subjectAltName'] ?? '');

        $bundle = $material->pemBundle();
        $this->assertStringContainsString('-----BEGIN CERTIFICATE-----', $bundle);
        $this->assertStringContainsString('-----BEGIN PRIVATE KEY-----', $bundle);
        $this->assertLessThan(
            strpos($bundle, 'BEGIN PRIVATE KEY'),
            strpos($bundle, 'BEGIN CERTIFICATE'),
        );
    }

    public function test_it_renders_routeros_commands_with_the_private_key_and_https_bindings(): void
    {
        $service = app(RouterCertificateService::class);
        $material = $service->generate(['portal.example.test'], ['192.168.88.1']);

        $commands = $service->terminalCommands(
            $material,
            'netpilot-test',
            'hsprof 1',
            '10.0.0.0/8, 192.168.2.70',
        );

        $this->assertStringContainsString(
            '/certificate import name=netpilot-test trusted=no no-key-export=yes pem="-----BEGIN CERTIFICATE-----',
            $commands[0],
        );
        $this->assertStringContainsString('-----BEGIN PRIVATE KEY-----', $commands[0]);
        $this->assertContains('/ip service set www-ssl certificate=netpilot-test', $commands);
        $this->assertContains('/ip service set www-ssl address=10.0.0.0/8,192.168.2.70', $commands);
        $this->assertContains('/ip service enable www-ssl', $commands);
        $this->assertContains('/ip hotspot profile set [find name="hsprof 1"] ssl-certificate=netpilot-test', $commands);
        $this->assertContains('/certificate print detail where name=netpilot-test', $commands);
        $this->assertContains('/ip service print where name=www-ssl', $commands);
        $this->assertContains('/ip hotspot profile print detail where name="hsprof 1"', $commands);
    }

    public function test_it_rejects_missing_names_and_invalid_command_values(): void
    {
        $service = app(RouterCertificateService::class);

        $this->expectException(RuntimeException::class);
        $service->generate(['not a hostname'], ['not-an-ip']);
    }

    public function test_it_rejects_an_invalid_certificate_name(): void
    {
        $service = app(RouterCertificateService::class);
        $material = $service->generate(['portal.example.test'], []);

        $this->expectException(RuntimeException::class);
        $service->terminalCommands($material, 'bad name');
    }

    public function test_it_rejects_invalid_management_service_addresses(): void
    {
        $service = app(RouterCertificateService::class);
        $material = $service->generate(['portal.example.test'], []);

        $this->expectException(RuntimeException::class);
        $service->terminalCommands($material, 'netpilot-test', null, 'not-an-address');
    }
}
