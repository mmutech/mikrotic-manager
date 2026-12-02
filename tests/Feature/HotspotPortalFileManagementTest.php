<?php

namespace Tests\Feature;

use App\Contracts\RouterGateway;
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
            ->with($router, 'hotspot/login.html', $pushedContents, $this->isType('string'));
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
}
