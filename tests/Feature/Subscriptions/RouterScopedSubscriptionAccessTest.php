<?php

namespace Tests\Feature\Subscriptions;

use App\Models\Plan;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RouterScopedSubscriptionAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_subscription_for_one_router_does_not_authorize_another_router(): void
    {
        [$user, $activeRouter, $otherRouter] = $this->subscriberWithTwoRouters();
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/routers/'.$activeRouter->public_id)
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/routers/'.$otherRouter->public_id)
            ->assertForbidden()
            ->assertJsonPath('error', 'subscription_inactive_for_router')
            ->assertJsonPath('router', $otherRouter->public_id);

        $this->withToken($token)
            ->getJson('/api/v1/vouchers?router='.$activeRouter->public_id)
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/vouchers?router='.$otherRouter->public_id)
            ->assertForbidden()
            ->assertJsonPath('error', 'subscription_inactive_for_router');

        $this->withToken($token)
            ->postJson('/api/v1/routers/'.$otherRouter->public_id.'/test')
            ->assertForbidden()
            ->assertJsonPath('error', 'subscription_inactive_for_router');
    }

    public function test_generation_and_bulk_voucher_actions_are_checked_per_router(): void
    {
        [$user, $activeRouter, $otherRouter] = $this->subscriberWithTwoRouters();
        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $otherPlan = Plan::factory()->create(['router_id' => $otherRouter->getKey()]);
        $activeVoucher = Voucher::factory()->create([
            'router_id' => $activeRouter->getKey(),
            'username' => 'ACTVOUCH',
        ]);
        $otherVoucher = Voucher::factory()->create([
            'router_id' => $otherRouter->getKey(),
            'username' => 'OTHVOUCH',
        ]);

        $this->withToken($token)
            ->postJson('/api/v1/vouchers/generate', [
                'router_id' => $otherRouter->public_id,
                'plan_id' => $otherPlan->public_id,
                'quantity' => 1,
            ])
            ->assertForbidden()
            ->assertJsonPath('error', 'subscription_inactive_for_router');

        $this->withToken($token)
            ->postJson('/api/v1/vouchers/provision', [
                'voucher_ids' => [$activeVoucher->public_id, $otherVoucher->public_id],
            ])
            ->assertForbidden()
            ->assertJsonPath('error', 'subscription_inactive_for_router');
    }

    public function test_web_lists_only_show_routers_with_an_active_subscription(): void
    {
        [$user, $activeRouter, $otherRouter] = $this->subscriberWithTwoRouters();

        Plan::factory()->create([
            'router_id' => $activeRouter->getKey(),
            'name' => 'Active Router Plan',
        ]);
        Plan::factory()->create([
            'router_id' => $otherRouter->getKey(),
            'name' => 'Other Router Plan',
        ]);
        Voucher::factory()->create([
            'router_id' => $activeRouter->getKey(),
            'username' => 'ACTIVEV1',
        ]);
        Voucher::factory()->create([
            'router_id' => $otherRouter->getKey(),
            'username' => 'OTHERV1',
        ]);

        $this->actingAs($user);

        Livewire::test('pages::plans.index')
            ->assertSee('Active Router Plan')
            ->assertDontSee('Other Router Plan');

        Livewire::test('pages::vouchers.index')
            ->assertSee('ACTIVEV1')
            ->assertDontSee('OTHERV1');
    }

    public function test_web_middleware_redirects_when_the_target_router_is_not_subscribed(): void
    {
        [$user, $activeRouter, $otherRouter] = $this->subscriberWithTwoRouters();

        $this->actingAs($user)
            ->get('/routers/'.$activeRouter->public_id)
            ->assertOk();

        $this->actingAs($user)
            ->get('/routers/'.$otherRouter->public_id)
            ->assertRedirect(route('subscriptions.index'))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, $otherRouter->name));
    }

    public function test_unmarked_null_router_subscription_does_not_cover_a_router(): void
    {
        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create();
        $user->routers()->attach($router);

        Subscription::factory()->create([
            'user_id' => $user->getKey(),
            'router_id' => null,
            'metadata' => [],
        ]);

        $this->assertFalse($user->fresh()->hasActiveSubscription($router));
        $this->assertFalse(
            Router::query()->visibleTo($user)->whereKey($router->getKey())->exists(),
        );

        Subscription::factory()->create([
            'user_id' => $user->getKey(),
            'router_id' => null,
            'metadata' => ['legacy_global' => true],
        ]);

        $this->assertTrue($user->fresh()->hasActiveSubscription($router));
        $this->assertTrue(
            Router::query()->visibleTo($user)->whereKey($router->getKey())->exists(),
        );
    }

    public function test_database_rejects_two_active_subscriptions_for_the_same_router(): void
    {
        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create();

        Subscription::factory()->create([
            'user_id' => $user->getKey(),
            'router_id' => $router->getKey(),
        ]);

        $this->expectException(QueryException::class);

        Subscription::factory()->create([
            'user_id' => $user->getKey(),
            'router_id' => $router->getKey(),
        ]);
    }

    public function test_admin_activation_and_deactivation_require_a_router(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        $token = $admin->createToken('phpunit', ['*'])->plainTextToken;
        $target = User::factory()->create();
        $target->assignRole('network-admin');
        $router = Router::factory()->create();

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$target->id}/activate", ['type' => 'monthly'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('router_id');

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$target->id}/deactivate")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('router_id');

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$target->id}/activate", [
                'type' => 'monthly',
                'router_id' => $router->public_id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.router_id', $router->getKey());

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$target->id}/deactivate", [
                'router_id' => $router->public_id,
            ])
            ->assertOk()
            ->assertJsonPath('data.deactivated', 1)
            ->assertJsonPath('data.router.public_id', $router->public_id);

        $this->assertFalse($target->fresh()->hasActiveSubscription($router));
    }

    /**
     * @return array{User, Router, Router}
     */
    private function subscriberWithTwoRouters(): array
    {
        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $activeRouter = Router::factory()->create(['name' => 'Active Router']);
        $otherRouter = Router::factory()->create(['name' => 'Other Router']);
        $user->routers()->attach([$activeRouter->getKey(), $otherRouter->getKey()]);

        Subscription::factory()->create([
            'user_id' => $user->getKey(),
            'router_id' => $activeRouter->getKey(),
        ]);

        return [$user, $activeRouter, $otherRouter];
    }
}
