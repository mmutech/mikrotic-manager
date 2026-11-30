<?php

namespace Database\Factories;

use App\Enums\SubscriptionType;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
{
    protected $model = Subscription::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'router_id' => null,
            'plan' => SubscriptionType::Monthly->value,
            'type' => SubscriptionType::Monthly,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDays(30),
            'amount' => 0,
            'currency' => 'NGN',
            // Factory rows represent pre-router subscriptions so existing tests
            // and seeders keep the grandfathered global coverage.
            'metadata' => ['legacy_global' => true],
        ];
    }

    public function yearly(): static
    {
        return $this->state(fn () => [
            'plan' => SubscriptionType::Yearly->value,
            'type' => SubscriptionType::Yearly,
            'expires_at' => now()->addDays(SubscriptionType::Yearly->days()),
        ]);
    }

    public function pending(): static
    {
        return $this->state(fn () => [
            'status' => 'pending',
            'starts_at' => null,
            'expires_at' => null,
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn () => [
            'status' => 'expired',
            'starts_at' => now()->subDays(60),
            'expires_at' => now()->subDays(30),
        ]);
    }
}
