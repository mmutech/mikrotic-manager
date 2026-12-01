<?php

namespace Tests\Feature\Routers;

use App\Contracts\RouterGateway;
use App\Enums\RouterJobStatus;
use App\Jobs\ConfigureRouterHotspotServerProfileJob;
use App\Models\Router;
use App\Models\RouterJob;
use App\Models\User;
use App\Services\RouterJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

class RouterHotspotServerProfileConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_queues_captive_portal_profile_configuration_after_discovery(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create(['identity' => 'Branch-HQ']);
        $this->mockHotspotDiscoveryGateway();
        Bus::fake();

        $this->actingAs($user);

        Livewire::test('pages::routers.show', ['router' => $router])
            ->call('discoverHotspotServerSettings')
            ->assertHasNoErrors()
            ->set('hotspotPortalProfile', 'default')
            ->set('hotspotPortalDnsName', 'portal.branch.test')
            ->set('hotspotPortalLoginBy', ['http-chap', 'cookie'])
            ->set('hotspotPortalCookieLifetime', '3650d 00:00:00')
            ->call('openHotspotPortalProfileConfirmation')
            ->assertSet('confirmationDialog', 'hotspot_portal_profile')
            ->call('configureHotspotPortalProfile')
            ->assertSet('confirmationDialog', '')
            ->assertHasNoErrors();

        Bus::assertDispatched(ConfigureRouterHotspotServerProfileJob::class);
        $job = RouterJob::query()
            ->where('router_id', $router->getKey())
            ->where('type', 'configure_hotspot_server_profile')
            ->firstOrFail();

        $this->assertSame(RouterJobStatus::Queued, $job->status);
        $this->assertSame([
            'name' => 'default',
            'dns_name' => 'portal.branch.test',
            'login_by' => 'http-chap,cookie',
            'http_cookie_lifetime' => '3650d 00:00:00',
        ], $job->payload);
    }

    public function test_it_generates_terminal_commands_without_queueing_a_job(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create(['identity' => 'Branch-HQ']);
        $this->mockHotspotDiscoveryGateway();
        Bus::fake();

        $this->actingAs($user);

        Livewire::test('pages::routers.show', ['router' => $router])
            ->call('discoverHotspotServerSettings')
            ->set('hotspotPortalProfile', 'default')
            ->set('hotspotPortalDnsName', 'portal.branch.test')
            ->set('hotspotPortalLoginBy', ['http-chap', 'cookie'])
            ->set('hotspotPortalCookieLifetime', '3650d 00:00:00')
            ->call('generateHotspotPortalCommands')
            ->assertHasNoErrors()
            ->assertSet('hotspotPortalCommands.0', '/ip hotspot profile set [find name=default] login-by=http-chap,cookie dns-name=portal.branch.test http-cookie-lifetime="3650d 00:00:00"');

        Bus::assertNotDispatched(ConfigureRouterHotspotServerProfileJob::class);
        $this->assertDatabaseMissing('router_jobs', [
            'router_id' => $router->getKey(),
            'type' => 'configure_hotspot_server_profile',
        ]);
    }

    public function test_it_requires_discovery_before_configuring_captive_portal_profile(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create();

        $this->actingAs($user);

        Livewire::test('pages::routers.show', ['router' => $router])
            ->call('configureHotspotPortalProfile')
            ->assertHasErrors(['hotspotPortalConfiguration']);

        $this->assertDatabaseMissing('router_jobs', [
            'router_id' => $router->getKey(),
            'type' => 'configure_hotspot_server_profile',
        ]);
    }

    public function test_the_job_configures_profile_and_stores_verification(): void
    {
        $router = Router::factory()->create(['identity' => 'Branch-HQ']);
        $configuration = [
            'name' => 'default',
            'dns_name' => 'portal.branch.test',
            'login_by' => 'http-chap,cookie',
            'http_cookie_lifetime' => '3650d 00:00:00',
        ];
        $checks = [
            'hotspot_profile' => ['status' => 'passed', 'message' => 'Exists.'],
            'hotspot_profile_login' => ['status' => 'passed', 'message' => 'Login read back.'],
            'hotspot_profile_dns_name' => ['status' => 'passed', 'message' => 'DNS read back.'],
            'hotspot_profile_cookie' => ['status' => 'passed', 'message' => 'Cookie read back.'],
        ];
        $job = RouterJob::create([
            'router_id' => $router->getKey(),
            'type' => 'configure_hotspot_server_profile',
            'status' => RouterJobStatus::Queued,
            'payload' => $configuration,
            'correlation_id' => 'correlation-id',
        ]);
        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->once())
            ->method('configureHotspotServerProfile')
            ->with(
                $this->callback(fn (Router $requestedRouter): bool => $requestedRouter->is($router)),
                $configuration,
                $this->isType('string'),
            )
            ->willReturn($checks);

        (new ConfigureRouterHotspotServerProfileJob($router->getKey(), $job->getKey(), 'correlation-id'))
            ->handle($gateway, app(RouterJobService::class));

        $job->refresh();
        $this->assertSame(RouterJobStatus::Succeeded, $job->status);
        $this->assertEquals($configuration, $job->payload['configuration']);
        $this->assertEquals($checks, $job->payload['verification']);
    }

    public function test_the_job_fails_when_verification_finds_a_mismatch(): void
    {
        $router = Router::factory()->create(['identity' => 'Branch-HQ']);
        $job = RouterJob::create([
            'router_id' => $router->getKey(),
            'type' => 'configure_hotspot_server_profile',
            'status' => RouterJobStatus::Queued,
            'payload' => [
                'name' => 'default',
                'dns_name' => 'portal.branch.test',
                'login_by' => 'http-chap,cookie',
                'http_cookie_lifetime' => '3650d 00:00:00',
            ],
        ]);
        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->once())
            ->method('configureHotspotServerProfile')
            ->willReturn([
                'hotspot_profile_dns_name' => ['status' => 'failed', 'message' => 'Mismatch read back.'],
            ]);

        (new ConfigureRouterHotspotServerProfileJob($router->getKey(), $job->getKey()))
            ->handle($gateway, app(RouterJobService::class));

        $job->refresh();
        $this->assertSame(RouterJobStatus::Failed, $job->status);
        $this->assertSame('configuration_verification', $job->error_category);
    }

    private function mockHotspotDiscoveryGateway(): void
    {
        $gateway = $this->createMock(RouterGateway::class);
        $gateway->method('routerInterfaces')->willReturn([
            ['name' => 'bridge-lan', 'type' => 'bridge', 'running' => true, 'disabled' => false],
        ]);
        $gateway->method('ipPools')->willReturn([
            ['name' => 'Branch-HQ', 'ranges' => '192.168.10.20-192.168.10.200'],
        ]);
        $gateway->method('hotspotProfiles')->willReturn([
            ['name' => 'default', 'dns-name' => '', 'login-by' => 'http-chap', 'http-cookie-lifetime' => '3d 00:00:00'],
        ]);
        $gateway->method('hotspotServers')->willReturn([]);
        $this->app->instance(RouterGateway::class, $gateway);
    }
}
