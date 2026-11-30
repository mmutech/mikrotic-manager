<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\SubscriptionType;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionPricingService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class SubscriptionServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_super_admin_can_activate(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('support');
        $target = User::factory()->create();
        $target->assignRole('network-admin');

        $this->actingAs($actor);

        $this->expectException(RuntimeException::class);
        app(SubscriptionService::class)->activate($target);
    }

    public function test_only_super_admin_can_deactivate(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('support');
        $target = User::factory()->create();
        $target->assignRole('network-admin');

        $this->actingAs($actor);

        $this->expectException(RuntimeException::class);
        app(SubscriptionService::class)->deactivate($target);
    }

    public function test_super_admin_can_activate_subscription(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');
        $router = Router::factory()->create();

        app(SubscriptionPricingService::class)->updatePrices([
            'monthly' => 1200,
            'yearly' => 15000,
        ], $actor);

        $this->actingAs($actor);

        $subscription = app(SubscriptionService::class)->activate($target, SubscriptionType::Monthly, router: $router);

        $this->assertSame($router->getKey(), $subscription->router_id);
        $this->assertSame('active', $subscription->status);
        $this->assertSame('monthly', $subscription->plan);
        $this->assertSame(SubscriptionType::Monthly, $subscription->type);
        $this->assertSame('1200.00', (string) $subscription->amount);
        $this->assertTrue($subscription->isActive());
        $this->assertSame(now()->addDays(30)->toDateString(), $subscription->expires_at->toDateString());
        $this->assertTrue($target->fresh()->hasActiveSubscription($router));
    }

    public function test_yearly_activation_uses_the_type_duration(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');
        $router = Router::factory()->create();

        $this->actingAs($actor);
        $subscription = app(SubscriptionService::class)->activate($target, SubscriptionType::Yearly, router: $router);

        $this->assertSame('yearly', $subscription->plan);
        $this->assertSame(SubscriptionType::Yearly, $subscription->type);
        $this->assertSame(365, $subscription->durationDays());
        $this->assertSame(now()->addDays(365)->toDateString(), $subscription->expires_at->toDateString());
    }

    public function test_activation_extends_from_existing_expiry(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');
        $router = Router::factory()->create();
        $current = Subscription::factory()->create([
            'user_id' => $target->id,
            'router_id' => $router->getKey(),
            'expires_at' => now()->addDays(10),
        ]);

        $this->actingAs($actor);
        $new = app(SubscriptionService::class)->activate($target, SubscriptionType::Monthly, router: $router);

        $this->assertSame(
            $current->expires_at->copy()->addDays(30)->toDateString(),
            $new->expires_at->toDateString(),
        );
        $this->assertSame(1, $target->subscriptions()->where('status', 'active')->count());
        $this->assertSame('expired', $current->fresh()->status);
    }

    public function test_activating_one_router_keeps_other_router_subscriptions_active(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');
        $firstRouter = Router::factory()->create();
        $secondRouter = Router::factory()->create();
        $first = Subscription::factory()->create([
            'user_id' => $target->id,
            'router_id' => $firstRouter->id,
            'expires_at' => now()->addDays(10),
        ]);
        $second = Subscription::factory()->create([
            'user_id' => $target->id,
            'router_id' => $secondRouter->id,
            'expires_at' => now()->addDays(5),
        ]);

        $this->actingAs($actor);
        $new = app(SubscriptionService::class)->activate(
            $target,
            SubscriptionType::Monthly,
            router: $firstRouter,
        );

        $this->assertSame($firstRouter->id, $new->router_id);
        $this->assertSame('expired', $first->fresh()->status);
        $this->assertSame('active', $second->fresh()->status);
        $this->assertTrue($target->fresh()->hasActiveSubscription($secondRouter));
    }

    public function test_activation_approves_pending_requests(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');
        $router = Router::factory()->create();
        $pending = Subscription::factory()->pending()->create([
            'user_id' => $target->id,
            'router_id' => $router->getKey(),
        ]);

        $this->actingAs($actor);
        app(SubscriptionService::class)->activate($target, router: $router);

        $this->assertSame('approved', $pending->fresh()->status);
    }

    public function test_activation_approves_only_requests_for_the_same_router(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');
        $firstRouter = Router::factory()->create();
        $otherRouter = Router::factory()->create();
        $first = Subscription::factory()->pending()->create([
            'user_id' => $target->id,
            'router_id' => $firstRouter->id,
        ]);
        $other = Subscription::factory()->pending()->create([
            'user_id' => $target->id,
            'router_id' => $otherRouter->id,
        ]);

        $this->actingAs($actor);
        app(SubscriptionService::class)->activate(
            $target,
            SubscriptionType::Monthly,
            router: $firstRouter,
        );

        $this->assertSame('approved', $first->fresh()->status);
        $this->assertSame('pending', $other->fresh()->status);
    }

    public function test_super_admin_can_deactivate(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');
        $subscription = Subscription::factory()->create(['user_id' => $target->id]);

        $this->actingAs($actor);
        $count = app(SubscriptionService::class)->deactivate($target);

        $this->assertSame(1, $count);
        $this->assertSame('expired', $subscription->fresh()->status);
        $this->assertFalse($target->fresh()->hasActiveSubscription());
    }

    public function test_activation_requires_a_router(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');

        $this->actingAs($actor);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A router is required');

        app(SubscriptionService::class)->activate($target);
    }

    public function test_deactivating_one_router_keeps_other_router_active(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');
        $firstRouter = Router::factory()->create();
        $secondRouter = Router::factory()->create();
        $first = Subscription::factory()->create([
            'user_id' => $target->id,
            'router_id' => $firstRouter->getKey(),
        ]);
        $second = Subscription::factory()->create([
            'user_id' => $target->id,
            'router_id' => $secondRouter->getKey(),
        ]);

        $this->actingAs($actor);
        $count = app(SubscriptionService::class)->deactivate($target, $firstRouter);

        $this->assertSame(1, $count);
        $this->assertSame('expired', $first->fresh()->status);
        $this->assertSame('active', $second->fresh()->status);
        $this->assertFalse($target->fresh()->hasActiveSubscription($firstRouter));
        $this->assertTrue($target->fresh()->hasActiveSubscription($secondRouter));
    }
}
