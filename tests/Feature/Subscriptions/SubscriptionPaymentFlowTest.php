<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\TransactionStatus;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class SubscriptionPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_requesting_a_subscription_redirects_to_payment_and_topify_activates_it(): void
    {
        Http::preventStrayRequests();

        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $router = Router::factory()->create(['name' => 'Payment Router']);
        $user->routers()->attach($router);

        $this->actingAs($user);

        $requestComponent = Livewire::test('pages::subscriptions.index')
            ->set('routerId', $router->public_id)
            ->set('type', 'yearly')
            ->call('request');

        $pending = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->latest()
            ->firstOrFail();

        $this->assertSame('yearly', $pending->type->value);
        $this->assertSame($router->getKey(), $pending->router_id);

        $requestComponent->assertRedirect(route('subscription.payment', $pending));

        Http::fake([
            'https://apipay.topify.ng/api/checkout/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'checkout_url' => 'https://apipay.topify.ng/checkout/subscription',
                    'access_code' => 'ACCESS-CODE',
                ],
            ]),
        ]);

        Livewire::test('pages::subscriptions.payment', ['subscription' => $pending])
            ->assertSee('Payment Router')
            ->assertSee('Yearly')
            ->assertSee('Pay NGN')
            ->call('pay')
            ->assertRedirect('https://apipay.topify.ng/checkout/subscription');

        $transaction = Transaction::query()
            ->where('subscription_id', $pending->getKey())
            ->latest()
            ->firstOrFail();

        $this->assertSame(TransactionStatus::Pending, $transaction->status);
        $this->assertSame('subscription', $transaction->metadata['kind']);
        $this->assertSame('https://apipay.topify.ng/checkout/subscription', $transaction->metadata['authorization_url']);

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

        $this->get(route('topify.callback', ['reference' => $transaction->reference]))
            ->assertRedirect(route('subscriptions.index'));

        $this->assertSame('active', $pending->fresh()->status);
        $this->assertSame(TransactionStatus::Paid, $transaction->fresh()->status);
        $this->assertTrue((bool) ($pending->fresh()->metadata['activated_by_payment'] ?? false));

        $this->assertSame(
            1,
            Subscription::query()->where('user_id', $user->id)->where('status', 'active')->count(),
        );
    }

    public function test_mobile_subscription_payment_uses_the_router_name_as_customer_name(): void
    {
        Http::preventStrayRequests();
        config()->set('services.topify.public', 'test-public-key');
        Http::fake([
            'https://apipay.topify.ng/api/checkout/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'checkout_url' => 'https://apipay.topify.ng/checkout/mobile-subscription',
                    'access_code' => 'ACCESS-CODE',
                ],
            ]),
        ]);

        $user = User::factory()->create();
        $user->assignRole('network-admin');
        $router = Router::factory()->create(['name' => 'Mobile Payment Router']);
        $user->routers()->attach($router);
        $subscription = Subscription::factory()->pending()->create([
            'user_id' => $user->getKey(),
            'router_id' => $router->getKey(),
            'amount' => 1000,
            'currency' => 'NGN',
        ]);

        $token = $user->createToken('mobile', ['*'])->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/subscription/{$subscription->getKey()}/payment")
            ->assertOk()
            ->assertJsonPath('data.payment.authorization_url', 'https://apipay.topify.ng/checkout/mobile-subscription');

        Http::assertSent(fn ($request): bool => $request['customer_name'] === 'Mobile Payment Router');
    }

    public function test_topify_webhook_activates_a_subscription_request(): void
    {
        Http::preventStrayRequests();
        config()->set('services.topify.webhook_secret', 'webhook-secret');

        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $router = Router::factory()->create();
        $user->routers()->attach($router);

        $pending = Subscription::factory()->pending()->create([
            'user_id' => $user->id,
            'router_id' => $router->getKey(),
            'amount' => 10000,
            'currency' => 'NGN',
        ]);

        $transaction = Transaction::create([
            'reference' => 'SUB-WEBHOOK-TEST',
            'provider' => 'topify',
            'subscription_id' => $pending->getKey(),
            'router_id' => $router->getKey(),
            'amount' => 10000,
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

        $payload = [
            'event' => 'charge.success',
            'data' => ['reference' => $transaction->reference],
        ];
        $signature = hash_hmac('sha512', json_encode($payload, JSON_THROW_ON_ERROR), 'webhook-secret');

        $this->postJson(route('webhooks.topify'), $payload, ['X-Topify-Signature' => $signature])
            ->assertOk();

        $this->assertSame('active', $pending->fresh()->status);
        $this->assertSame(TransactionStatus::Paid, $transaction->fresh()->status);
        $this->assertTrue((bool) ($pending->fresh()->metadata['activated_by_payment'] ?? false));
    }

    public function test_mobile_api_initializes_a_topify_checkout_for_a_pending_request(): void
    {
        Http::preventStrayRequests();
        config()->set('services.topify.public', 'pk_test_mobile');

        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $router = Router::factory()->create(['name' => 'Mobile Payment Router']);
        $user->routers()->attach($router);

        $pending = Subscription::factory()->pending()->create([
            'user_id' => $user->id,
            'router_id' => $router->getKey(),
            'amount' => 1500,
            'currency' => 'NGN',
        ]);

        Http::fake([
            'https://apipay.topify.ng/api/checkout/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'checkout_url' => 'https://apipay.topify.ng/checkout/mobile-subscription',
                    'access_code' => 'ACCESS-MOBILE',
                ],
            ]),
        ]);

        $token = $user->createToken('phpunit', ['*'])->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/subscription/{$pending->getKey()}/payment")
            ->assertOk()
            ->assertJsonPath(
                'data.payment.authorization_url',
                'https://apipay.topify.ng/checkout/mobile-subscription',
            );

        $transaction = Transaction::query()
            ->where('subscription_id', $pending->getKey())
            ->latest()
            ->firstOrFail();

        $this->assertSame(TransactionStatus::Pending, $transaction->status);
        $this->assertSame(
            'https://apipay.topify.ng/checkout/mobile-subscription',
            $transaction->metadata['authorization_url'],
        );

        Http::assertSent(function (ClientRequest $request): bool {
            return $request->url() === 'https://apipay.topify.ng/api/checkout/initialize'
                && $request['amount'] === 150000
                && $request['public_key'] === 'pk_test_mobile'
                && $request->hasHeader('Authorization', 'Bearer pk_test_mobile');
        });
    }

    public function test_mobile_subscription_payment_is_private_to_the_request_owner(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('network-admin');

        $router = Router::factory()->create();
        $pending = Subscription::factory()->pending()->create([
            'user_id' => $owner->id,
            'router_id' => $router->getKey(),
            'amount' => 1500,
            'currency' => 'NGN',
        ]);

        $other = User::factory()->create();
        $other->assignRole('network-admin');

        $this->withToken($other->createToken('phpunit', ['*'])->plainTextToken)
            ->postJson("/api/v1/subscription/{$pending->getKey()}/payment")
            ->assertForbidden();
    }

    public function test_mobile_subscription_payment_rejects_a_request_that_is_not_pending(): void
    {
        $user = User::factory()->create();
        $user->assignRole('network-admin');

        $subscription = Subscription::factory()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'amount' => 1500,
            'currency' => 'NGN',
        ]);

        $this->withToken($user->createToken('phpunit', ['*'])->plainTextToken)
            ->postJson("/api/v1/subscription/{$subscription->getKey()}/payment")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('subscription');
    }

    public function test_a_subscription_payment_page_is_private_to_its_owner(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('network-admin');

        $router = Router::factory()->create();
        $owner->routers()->attach($router);

        $pending = Subscription::factory()->pending()->create([
            'user_id' => $owner->id,
            'router_id' => $router->getKey(),
        ]);

        $other = User::factory()->create();
        $other->assignRole('network-admin');

        $this->actingAs($other)
            ->get(route('subscription.payment', $pending))
            ->assertForbidden();
    }
}
