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

        app(SubscriptionPricingService::class)->updatePrices([
            'monthly' => 1200,
            'yearly' => 15000,
        ], $actor);

        $this->actingAs($actor);

        $subscription = app(SubscriptionService::class)->activate($target, SubscriptionType::Monthly);

        $this->assertSame('active', $subscription->status);
        $this->assertSame('monthly', $subscription->plan);
        $this->assertSame(SubscriptionType::Monthly, $subscription->type);
        $this->assertSame('1200.00', (string) $subscription->amount);
        $this->assertTrue($subscription->isActive());
        $this->assertSame(now()->addDays(30)->toDateString(), $subscription->expires_at->toDateString());
        $this->assertTrue($target->fresh()->hasActiveSubscription());
    }

    public function test_yearly_activation_uses_the_type_duration(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');
        $target = User::factory()->create();
        $target->assignRole('network-admin');

        $this->actingAs($actor);
        $subscription = app(SubscriptionService::class)->activate($target, SubscriptionType::Yearly);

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
        $current = Subscription::factory()->create([
            'user_id' => $target->id,
            'expires_at' => now()->addDays(10),
        ]);

        $this->actingAs($actor);
        $new = app(SubscriptionService::class)->activate($target, SubscriptionType::Monthly);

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
        $pending = Subscription::factory()->pending()->create(['user_id' => $target->id]);

        $this->actingAs($actor);
        app(SubscriptionService::class)->activate($target);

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
}
