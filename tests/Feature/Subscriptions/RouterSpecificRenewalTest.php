<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\TransactionStatus;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class RouterSpecificRenewalTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_user_can_renew_an_expired_router_while_another_router_is_active(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $activeRouter = Router::factory()->create(['name' => 'Active Router']);
        $expiredRouter = Router::factory()->create(['name' => 'Expired Router']);
        $user->routers()->attach([$activeRouter->getKey(), $expiredRouter->getKey()]);

        $this->grantSubscription($user, 30, $activeRouter);
        Subscription::factory()->expired()->create([
            'user_id' => $user->id,
            'router_id' => $expiredRouter->getKey(),
        ]);

        $this->actingAs($user);

        Livewire::test('pages::subscriptions.index')
            ->assertSee('Active Router')
            ->assertSee('Expired Router')
            ->assertSee('Needs renewal')
            ->set('routerId', $expiredRouter->public_id)
            ->call('request')
            ->assertHasNoErrors()
            ->assertRedirect(route('subscription.payment', Subscription::query()
                ->where('user_id', $user->id)
                ->where('status', 'pending')
                ->firstOrFail()));

        $pending = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->firstOrFail();

        $this->assertSame($expiredRouter->getKey(), $pending->router_id);
        $this->assertTrue($user->fresh()->hasActiveSubscription($activeRouter));
        $this->assertFalse($user->fresh()->hasActiveSubscription($expiredRouter));
    }

    public function test_web_pending_request_for_one_router_does_not_block_another_router(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $routerA = Router::factory()->create(['name' => 'Router A']);
        $routerB = Router::factory()->create(['name' => 'Router B']);
        $user->routers()->attach([$routerA->getKey(), $routerB->getKey()]);

        Subscription::factory()->pending()->create([
            'user_id' => $user->id,
            'router_id' => $routerA->getKey(),
        ]);

        $this->actingAs($user);

        Livewire::test('pages::subscriptions.index')
            ->set('routerId', $routerB->public_id)
            ->call('request')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $user->id,
            'router_id' => $routerB->getKey(),
            'status' => 'pending',
        ]);
        $this->assertSame(
            2,
            Subscription::query()->where('user_id', $user->id)->where('status', 'pending')->count(),
        );
    }

    public function test_api_reports_router_states_and_allows_renewing_only_the_expired_router(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $activeRouter = Router::factory()->create(['name' => 'A Active Router']);
        $expiredRouter = Router::factory()->create(['name' => 'B Expired Router']);
        $user->routers()->attach([$activeRouter->getKey(), $expiredRouter->getKey()]);

        $this->grantSubscription($user, 30, $activeRouter);
        Subscription::factory()->expired()->create([
            'user_id' => $user->id,
            'router_id' => $expiredRouter->getKey(),
        ]);

        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/subscription')
            ->assertOk()
            ->assertJsonPath('data.has_active_subscription', true)
            ->assertJsonPath('data.needs_renewal', true)
            ->assertJsonPath('data.routers.0.name', 'A Active Router')
            ->assertJsonPath('data.routers.0.status', 'active')
            ->assertJsonPath('data.routers.1.name', 'B Expired Router')
            ->assertJsonPath('data.routers.1.status', 'needs_renewal');

        $this->withToken($token)
            ->postJson('/api/v1/subscription/request', [
                'router_id' => $expiredRouter->public_id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.status', 'pending')
            ->assertJsonPath('data.router.name', 'B Expired Router');

        $this->withToken($token)
            ->postJson('/api/v1/subscription/request', [
                'router_id' => $expiredRouter->public_id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('router_id');

        $this->withToken($token)
            ->postJson('/api/v1/subscription/request', [
                'router_id' => $activeRouter->public_id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('router_id');
    }

    public function test_api_approves_the_selected_pending_request_by_subscription_id(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $routerA = Router::factory()->create(['name' => 'Router A']);
        $routerB = Router::factory()->create(['name' => 'Router B']);
        $user->routers()->attach([$routerA->getKey(), $routerB->getKey()]);

        $pendingA = Subscription::factory()->pending()->create([
            'user_id' => $user->id,
            'router_id' => $routerA->getKey(),
        ]);
        $pendingB = Subscription::factory()->pending()->create([
            'user_id' => $user->id,
            'router_id' => $routerB->getKey(),
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        $token = $admin->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$user->id}/approve", [
                'subscription_id' => $pendingB->getKey(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.subscription.router.name', 'Router B');

        $this->assertSame('pending', $pendingA->fresh()->status);
        $this->assertSame('approved', $pendingB->fresh()->status);
        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $user->id,
            'router_id' => $routerB->getKey(),
            'status' => 'active',
        ]);
        $this->assertTrue($user->fresh()->hasActiveSubscription($routerB));
        $this->assertFalse($user->fresh()->hasActiveSubscription($routerA));
    }

    public function test_api_rejects_only_the_selected_pending_request(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $routerA = Router::factory()->create(['name' => 'Router A']);
        $routerB = Router::factory()->create(['name' => 'Router B']);
        $user->routers()->attach([$routerA->getKey(), $routerB->getKey()]);

        $pendingA = Subscription::factory()->pending()->create([
            'user_id' => $user->id,
            'router_id' => $routerA->getKey(),
        ]);
        $pendingB = Subscription::factory()->pending()->create([
            'user_id' => $user->id,
            'router_id' => $routerB->getKey(),
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('super-admin');
        $token = $admin->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/subscriptions/{$user->id}/reject", [
                'subscription_id' => $pendingB->getKey(),
            ])
            ->assertOk()
            ->assertJsonPath('data.rejected', 1);

        $this->assertSame('pending', $pendingA->fresh()->status);
        $this->assertSame('rejected', $pendingB->fresh()->status);
    }

    public function test_payment_activates_the_expired_router_without_changing_the_active_router(): void
    {
        Http::preventStrayRequests();
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $activeRouter = Router::factory()->create(['name' => 'Router A']);
        $expiredRouter = Router::factory()->create(['name' => 'Router B']);
        $user->routers()->attach([$activeRouter->getKey(), $expiredRouter->getKey()]);

        $active = $this->grantSubscription($user, 30, $activeRouter);
        $activeExpiresAt = $active->expires_at->copy();

        $pending = Subscription::factory()->pending()->create([
            'user_id' => $user->id,
            'router_id' => $expiredRouter->getKey(),
            'amount' => 1500,
            'currency' => 'NGN',
        ]);

        $transaction = Transaction::create([
            'reference' => 'SUB-ROUTER-B-TEST',
            'provider' => 'topify',
            'subscription_id' => $pending->getKey(),
            'router_id' => $expiredRouter->getKey(),
            'amount' => 1500,
            'currency' => 'NGN',
            'status' => TransactionStatus::Pending,
            'channel' => 'card',
            'metadata' => ['kind' => 'subscription', 'subscription_id' => $pending->getKey()],
        ]);

        Http::fake([
            'https://apipay.topify.ng/api/v1/transactions/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'reference' => $transaction->reference,
                    'channel' => 'card',
                    'amount' => (int) round((float) $transaction->amount * 100),
                    'currency' => $transaction->currency,
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->get(route('topify.callback', ['reference' => $transaction->reference]))
            ->assertRedirect(route('subscriptions.index'));

        $this->assertSame('active', $active->fresh()->status);
        $this->assertTrue($active->fresh()->expires_at->equalTo($activeExpiresAt));
        $this->assertSame('active', $pending->fresh()->status);
        $this->assertTrue($user->fresh()->hasActiveSubscription($activeRouter));
        $this->assertTrue($user->fresh()->hasActiveSubscription($expiredRouter));
    }
}
