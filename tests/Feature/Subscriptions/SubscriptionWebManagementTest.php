<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\SubscriptionType;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SubscriptionWebManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_the_requested_plan_and_can_activate_it(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');

        $subscriber = User::factory()->create();
        $subscriber->assignRole('network-admin');

        $router = Router::factory()->create(['name' => 'Branch Router']);
        $subscriber->routers()->attach($router);

        Subscription::factory()->create([
            'user_id' => $subscriber->id,
            'router_id' => $router->getKey(),
            'type' => SubscriptionType::Monthly,
            'plan' => SubscriptionType::Monthly->value,
            'amount' => 1500,
        ]);

        $pending = Subscription::factory()->pending()->create([
            'user_id' => $subscriber->id,
            'router_id' => $router->getKey(),
            'type' => SubscriptionType::Yearly,
            'plan' => SubscriptionType::Yearly->value,
            'amount' => 15000,
            'currency' => 'NGN',
        ]);

        $this->actingAs($admin);

        Livewire::test('pages::subscriptions.manage')
            ->assertSee('Active until')
            ->assertSee('Pending · Yearly')
            ->assertSee('Branch Router');

        Livewire::test('pages::subscriptions.user', ['user' => $subscriber])
            ->assertSee('Requested by '.$subscriber->name)
            ->assertSee('Yearly · 365 days')
            ->assertSee('15,000.00')
            ->assertSee('Activate requested plan')
            ->assertSee('Reject request')
            ->call('approvePending', $pending->getKey());

        $this->assertSame('approved', $pending->fresh()->status);
        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $subscriber->id,
            'router_id' => $router->getKey(),
            'status' => 'active',
            'plan' => SubscriptionType::Yearly->value,
        ]);
    }

    public function test_admin_can_reject_one_request_without_touching_another_router_request(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');

        $subscriber = User::factory()->create();
        $subscriber->assignRole('sales-agent');

        $mainRouter = Router::factory()->create(['name' => 'Main Router']);
        $branchRouter = Router::factory()->create(['name' => 'Branch Router']);

        $mainRequest = Subscription::factory()->pending()->create([
            'user_id' => $subscriber->id,
            'router_id' => $mainRouter->getKey(),
            'type' => SubscriptionType::Monthly,
            'plan' => SubscriptionType::Monthly->value,
            'amount' => 1500,
        ]);
        $branchRequest = Subscription::factory()->pending()->create([
            'user_id' => $subscriber->id,
            'router_id' => $branchRouter->getKey(),
            'type' => SubscriptionType::Yearly,
            'plan' => SubscriptionType::Yearly->value,
            'amount' => 15000,
        ]);

        $this->actingAs($admin);

        Livewire::test('pages::subscriptions.user', ['user' => $subscriber])
            ->assertSee('Main Router')
            ->assertSee('Branch Router')
            ->call('rejectPending', $mainRequest->getKey());

        $this->assertSame('rejected', $mainRequest->fresh()->status);
        $this->assertSame('pending', $branchRequest->fresh()->status);
    }
}
