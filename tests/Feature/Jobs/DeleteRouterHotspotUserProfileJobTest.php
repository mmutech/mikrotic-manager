<?php

namespace Tests\Feature\Jobs;

use App\Contracts\RouterGateway;
use App\Jobs\DeleteRouterHotspotUserProfileJob;
use App\Models\Plan;
use App\Models\Router;
use App\Models\RouterJob;
use App\Models\RouterPlanProfile;
use App\Models\User;
use App\Services\RouterJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteRouterHotspotUserProfileJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_deletes_a_profile_and_succeeds_the_tracked_job(): void
    {
        $router = Router::factory()->create();
        $routerJob = $this->createRouterJob($router, [
            'profile_id' => '*1',
            'profile_name' => 'staff-access',
            'expected_rate_limit' => '512k/2048k',
            'expected_shared_users' => 2,
        ]);
        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->once())
            ->method('deleteHotspotUserProfile')
            ->with(
                $this->callback(fn (Router $configuredRouter): bool => $configuredRouter->is($router)),
                '*1',
                'staff-access',
                '512k/2048k',
                2,
                $routerJob->correlation_id,
            );

        (new DeleteRouterHotspotUserProfileJob(
            routerId: $router->getKey(),
            routerJobId: $routerJob->getKey(),
            correlationId: $routerJob->correlation_id,
        ))->handle($gateway, app(RouterJobService::class));

        $this->assertSame('succeeded', $routerJob->refresh()->status->value);
    }

    public function test_it_treats_an_empty_optional_rate_limit_as_unlimited(): void
    {
        $router = Router::factory()->create();
        $routerJob = $this->createRouterJob($router, [
            'profile_id' => '*3',
            'profile_name' => 'guest-access',
            'expected_rate_limit' => '',
            'expected_shared_users' => 1,
        ]);
        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->once())
            ->method('deleteHotspotUserProfile')
            ->with(
                $this->callback(fn (Router $configuredRouter): bool => $configuredRouter->is($router)),
                '*3',
                'guest-access',
                null,
                1,
                $routerJob->correlation_id,
            );

        (new DeleteRouterHotspotUserProfileJob(
            routerId: $router->getKey(),
            routerJobId: $routerJob->getKey(),
            correlationId: $routerJob->correlation_id,
        ))->handle($gateway, app(RouterJobService::class));

        $this->assertSame('succeeded', $routerJob->refresh()->status->value);
    }

    public function test_it_refuses_to_delete_a_profile_linked_to_a_router_plan(): void
    {
        $router = Router::factory()->create();
        RouterPlanProfile::query()->create([
            'router_id' => $router->getKey(),
            'plan_id' => Plan::factory()->create()->getKey(),
            'hotspot_profile' => 'staff-access',
        ]);
        $routerJob = $this->createRouterJob($router, [
            'profile_id' => '*1',
            'profile_name' => 'staff-access',
            'expected_rate_limit' => '512k/2048k',
            'expected_shared_users' => 2,
        ]);
        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->never())->method('deleteHotspotUserProfile');

        (new DeleteRouterHotspotUserProfileJob(
            routerId: $router->getKey(),
            routerJobId: $routerJob->getKey(),
            correlationId: $routerJob->correlation_id,
        ))->handle($gateway, app(RouterJobService::class));

        $routerJob->refresh();
        $this->assertSame('failed', $routerJob->status->value);
        $this->assertSame(
            'The Hotspot user profile is linked to a router plan. Unlink it from the plan before deleting it.',
            $routerJob->error_message,
        );
    }

    public function test_it_fails_invalid_profile_settings_without_contacting_the_router(): void
    {
        $router = Router::factory()->create();
        $routerJob = $this->createRouterJob($router, [
            'profile_id' => 'invalid',
            'profile_name' => 'invalid name',
            'expected_rate_limit' => '512k',
            'expected_shared_users' => 0,
        ]);
        $gateway = $this->createMock(RouterGateway::class);
        $gateway->expects($this->never())->method('deleteHotspotUserProfile');

        (new DeleteRouterHotspotUserProfileJob(
            routerId: $router->getKey(),
            routerJobId: $routerJob->getKey(),
            correlationId: $routerJob->correlation_id,
        ))->handle($gateway, app(RouterJobService::class));

        $routerJob->refresh();
        $this->assertSame('failed', $routerJob->status->value);
        $this->assertSame('Hotspot user profile deletion configuration is invalid or incomplete.', $routerJob->error_message);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createRouterJob(Router $router, array $payload): RouterJob
    {
        return app(RouterJobService::class)->create(
            router: $router,
            type: 'delete_hotspot_user_profile',
            actor: User::factory()->create(),
            payload: $payload,
        );
    }
}
