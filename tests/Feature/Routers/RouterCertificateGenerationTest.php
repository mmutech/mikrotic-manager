<?php

namespace Tests\Feature\Routers;

use App\Models\AuditLog;
use App\Models\Router;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RouterCertificateGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_generates_certificate_commands_for_an_authorized_administrator(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create(['host' => '192.168.88.1']);

        $this->actingAs($user);

        $component = Livewire::test('pages::routers.show', ['router' => $router])
            ->set('hotspotPortalProfiles', [[
                'name' => 'hsprof1',
                'dns_name' => 'portal.example.test',
                'login_by' => ['http-chap', 'cookie'],
                'http_cookie_lifetime' => null,
            ]])
            ->set('hotspotPortalProfile', 'hsprof1')
            ->set('certificatePrivateIp', '192.168.88.1')
            ->set('managementCidrs', '10.0.0.0/8')
            ->call('generateCertificateCommands')
            ->assertHasNoErrors();

        $commands = $component->get('certificateCommands');
        $details = $component->get('certificateDetails');

        $this->assertNotEmpty($commands);
        $this->assertStringContainsString('/certificate import name=netpilot-', $commands[0]);
        $this->assertStringContainsString('pem="-----BEGIN CERTIFICATE-----', $commands[0]);
        $this->assertStringContainsString('-----BEGIN PRIVATE KEY-----', $commands[0]);
        $this->assertContains('/ip service set www-ssl address=10.0.0.0/8', $commands);
        $this->assertContains('/ip service enable www-ssl', $commands);
        $this->assertContains('/ip hotspot profile set [find name=hsprof1] ssl-certificate='.$details['name'], $commands);

        $this->assertIsArray($details);
        $this->assertSame('portal.example.test', $details['common_name']);
        $this->assertContains('DNS:portal.example.test', $details['alt_names']);
        $this->assertContains('IP:192.168.88.1', $details['alt_names']);
        $this->assertNotEmpty($details['fingerprint']);
        $this->assertNotEmpty($details['valid_to']);

        $log = AuditLog::query()
            ->where('action', 'router.certificate_commands_generated')
            ->where('auditable_id', $router->getKey())
            ->sole();

        $this->assertSame($details['name'], $log->metadata['certificate_name']);
        $this->assertSame('portal.example.test', $log->metadata['common_name']);
        $this->assertArrayNotHasKey('private_key', $log->metadata);
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($log->metadata, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('BEGIN CERTIFICATE', json_encode($log->metadata, JSON_THROW_ON_ERROR));
    }

    public function test_it_falls_back_to_the_app_host_when_the_router_has_no_dns_name(): void
    {
        config(['app.url' => 'https://netpilot.example.com']);

        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create(['host' => '10.20.1.10']);

        $this->actingAs($user);

        $details = Livewire::test('pages::routers.show', ['router' => $router])
            ->call('generateCertificateCommands')
            ->assertHasNoErrors()
            ->get('certificateDetails');

        $this->assertIsArray($details);
        $this->assertSame('netpilot.example.com', $details['common_name']);
        $this->assertContains('DNS:netpilot.example.com', $details['alt_names']);
        $this->assertContains('IP:10.20.1.10', $details['alt_names']);
    }

    public function test_it_requires_a_dns_name_or_ip_address_before_generating(): void
    {
        config(['app.url' => '']);

        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create(['host' => '']);

        $this->actingAs($user);

        Livewire::test('pages::routers.show', ['router' => $router])
            ->call('generateCertificateCommands')
            ->assertHasErrors(['certificateCommands'])
            ->assertSet('certificateCommands', []);
    }

    public function test_a_viewer_without_update_permission_cannot_generate_certificate_commands(): void
    {
        $user = User::factory()->create();
        $user->assignRole('sales-agent');
        $this->grantSubscription($user);
        $router = Router::factory()->create();
        $router->users()->attach($user->id);

        $this->actingAs($user);

        $component = Livewire::test('pages::routers.show', ['router' => $router])
            ->call('generateCertificateCommands');

        $component->assertForbidden();
    }
}
