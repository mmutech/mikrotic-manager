<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\TransactionStatus;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class SubscriptionPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_requesting_a_subscription_redirects_to_payment_and_paystack_activates_it(): void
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
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.test/subscription',
                    'access_code' => 'ACCESS-CODE',
                ],
            ]),
        ]);

        Livewire::test('pages::subscriptions.payment', ['subscription' => $pending])
            ->assertSee('Payment Router')
            ->assertSee('Yearly')
            ->assertSee('Pay NGN')
            ->call('pay')
            ->assertRedirect('https://checkout.paystack.test/subscription');

        $transaction = Transaction::query()
            ->where('subscription_id', $pending->getKey())
            ->latest()
            ->firstOrFail();

        $this->assertSame(TransactionStatus::Pending, $transaction->status);
        $this->assertSame('subscription', $transaction->metadata['kind']);
        $this->assertSame('https://checkout.paystack.test/subscription', $transaction->metadata['authorization_url']);

        Http::fake([
            'https://api.paystack.co/transaction/verify/*' => Http::response([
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

        $this->get(route('paystack.callback', ['reference' => $transaction->reference]))
            ->assertRedirect(route('subscriptions.index'));

        $this->assertSame('active', $pending->fresh()->status);
        $this->assertSame(TransactionStatus::Paid, $transaction->fresh()->status);
        $this->assertTrue((bool) ($pending->fresh()->metadata['activated_by_payment'] ?? false));

        $this->assertSame(
            1,
            Subscription::query()->where('user_id', $user->id)->where('status', 'active')->count(),
        );
    }

    public function test_paystack_webhook_activates_a_subscription_request(): void
    {
        Http::preventStrayRequests();
        config()->set('services.paystack.webhook_secret', 'webhook-secret');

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
            'provider' => 'paystack',
            'subscription_id' => $pending->getKey(),
            'router_id' => $router->getKey(),
            'amount' => 10000,
            'currency' => 'NGN',
            'status' => TransactionStatus::Pending,
            'channel' => 'card',
            'metadata' => ['kind' => 'subscription', 'subscription_id' => $pending->getKey()],
        ]);

        Http::fake([
            'https://api.paystack.co/transaction/verify/*' => Http::response([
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

        $this->postJson(route('webhooks.paystack'), $payload, ['X-Paystack-Signature' => $signature])
            ->assertOk();

        $this->assertSame('active', $pending->fresh()->status);
        $this->assertSame(TransactionStatus::Paid, $transaction->fresh()->status);
        $this->assertTrue((bool) ($pending->fresh()->metadata['activated_by_payment'] ?? false));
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
