<?php

namespace Tests\Feature;

use App\Contracts\RouterGateway;
use App\Exceptions\RouterProbeException;
use App\Models\Router;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class HotspotPortalFileManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_pushes_a_selected_captive_portal_file_to_the_router(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create();
        $contents = "const portalBaseUrl = 'http://netpilot.com.ng/portal/'; const routerPublicId = '__NETPILOT_ROUTER_PUBLIC_ID__';";
        $pushedContents = sprintf(
            "const portalBaseUrl = 'http://netpilot.com.ng/portal/'; const routerPublicId = \"%s\";",
            $router->public_id,
        );

        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->once())
            ->method('uploadHotspotPortalFile')
            ->with(
                $this->callback(fn (Router $configuredRouter): bool => $configuredRouter->is($router)),
                'hotspot/login.html',
                $pushedContents,
                $this->isType('string'),
            );
        $this->app->instance(RouterGateway::class, $gateway);

        $this->actingAs($user);

        Livewire::test('pages::routers.show', ['router' => $router])
            ->set('hotspotPortalFileName', 'login.html')
            ->set('hotspotPortalFileContents', $contents)
            ->call('pushHotspotPortalFile')
            ->assertHasNoErrors()
            ->assertDispatched('app-alert');

        $this->assertDatabaseHas('audit_logs', [
            'auditable_id' => $router->getKey(),
            'action' => 'router.hotspot_portal_file_pushed',
        ]);
    }

    public function test_it_rejects_a_portal_file_name_outside_the_known_templates(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create();

        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->never())->method('uploadHotspotPortalFile');
        $this->app->instance(RouterGateway::class, $gateway);

        $this->actingAs($user);

        Livewire::test('pages::routers.show', ['router' => $router])
            ->set('hotspotPortalFileContents', '<html></html>')
            ->set('hotspotPortalFileName', '../.env')
            ->call('pushHotspotPortalFile')
            ->assertHasErrors(['hotspotPortalFileName']);
    }

    public function test_it_configures_and_audits_guest_purchase_access(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create();

        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->once())
            ->method('configureHotspotPurchaseWalledGarden')
            ->with(
                $this->callback(fn (Router $configuredRouter): bool => $configuredRouter->is($router)),
                $this->isType('string'),
                ['billing.example.com'],
            )
            ->willReturn([
                'portal' => ['status' => 'passed', 'message' => 'Portal access verified.'],
            ]);
        $this->app->instance(RouterGateway::class, $gateway);

        $this->actingAs($user);

        Livewire::test('pages::routers.show', ['router' => $router])
            ->set('hotspotPurchaseAdditionalDomains', 'billing.example.com')
            ->call('allowHotspotPurchaseAccess')
            ->assertHasNoErrors()
            ->assertDispatched('app-alert');

        $this->assertDatabaseHas('audit_logs', [
            'auditable_id' => $router->getKey(),
            'action' => 'router.hotspot_purchase_walled_garden_configured',
        ]);
    }

    public function test_it_surfaces_and_audits_a_walled_garden_conflict(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create();

        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->once())
            ->method('configureHotspotPurchaseWalledGarden')
            ->with(
                $this->callback(fn (Router $configuredRouter): bool => $configuredRouter->is($router)),
                $this->isType('string'),
                [],
            )
            ->willThrowException(RouterProbeException::configuration('An existing rule blocks checkout.'));
        $this->app->instance(RouterGateway::class, $gateway);

        $this->actingAs($user);

        Livewire::test('pages::routers.show', ['router' => $router])
            ->call('allowHotspotPurchaseAccess')
            ->assertHasNoErrors()
            ->assertDispatched('app-alert', title: 'Purchase access not enabled', type: 'error');

        $this->assertDatabaseHas('audit_logs', [
            'auditable_id' => $router->getKey(),
            'action' => 'router.hotspot_purchase_walled_garden_failed',
        ]);
    }

    public function test_it_rejects_urls_in_additional_guest_access_domains(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $router = Router::factory()->create();

        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->never())->method('configureHotspotPurchaseWalledGarden');
        $this->app->instance(RouterGateway::class, $gateway);

        $this->actingAs($user);

        Livewire::test('pages::routers.show', ['router' => $router])
            ->set('hotspotPurchaseAdditionalDomains', 'https://billing.example.com/checkout')
            ->call('allowHotspotPurchaseAccess')
            ->assertHasErrors(['hotspotPurchaseAdditionalDomains']);
    }
}
