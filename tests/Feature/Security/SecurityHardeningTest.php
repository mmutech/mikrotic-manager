<?php

namespace Tests\Feature\Security;

use App\Enums\TransactionStatus;
use App\Models\Customer;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Payments\TopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_users_cannot_verify_or_refund_transactions_outside_their_routers(): void
    {
        $user = User::factory()->create();
        $user->assignRole('finance');

        $assignedRouter = Router::factory()->create();
        $otherRouter = Router::factory()->create();
        $user->routers()->attach($assignedRouter);

        $assignedTransaction = Transaction::factory()->create(['router_id' => $assignedRouter->getKey()]);
        $otherTransaction = Transaction::factory()->create(['router_id' => $otherRouter->getKey()]);

        $this->assertTrue($user->can('verify', $assignedTransaction));
        $this->assertTrue($user->can('refund', $assignedTransaction));

        $this->assertFalse($user->can('verify', $otherTransaction));
        $this->assertFalse($user->can('refund', $otherTransaction));
    }

    public function test_support_users_cannot_edit_customers_outside_their_routers(): void
    {
        $user = User::factory()->create();
        $user->assignRole('support');

        $assignedRouter = Router::factory()->create();
        $otherRouter = Router::factory()->create();
        $user->routers()->attach($assignedRouter);

        $assignedCustomer = Customer::factory()->create();
        $otherCustomer = Customer::factory()->create();

        Transaction::factory()->create([
            'customer_id' => $assignedCustomer->getKey(),
            'router_id' => $assignedRouter->getKey(),
        ]);
        Transaction::factory()->create([
            'customer_id' => $otherCustomer->getKey(),
            'router_id' => $otherRouter->getKey(),
        ]);

        $this->assertTrue($user->can('update', $assignedCustomer));
        $this->assertTrue($user->can('delete', $assignedCustomer));

        $this->assertFalse($user->can('update', $otherCustomer));
        $this->assertFalse($user->can('delete', $otherCustomer));
    }

    public function test_password_reset_requests_never_reveal_whether_an_account_exists(): void
    {
        Notification::fake();

        $user = User::factory()->create(['email' => 'known@example.test']);

        foreach ([$user->email, $user->email, 'unknown@example.test'] as $email) {
            Livewire::test('pages::auth.forgot-password')
                ->set('email', $email)
                ->call('sendResetLink')
                ->assertSet('sent', true)
                ->assertHasNoErrors()
                ->assertDontSee('requested recently');
        }
    }

    public function test_topify_amount_mismatch_does_not_mark_a_transaction_paid(): void
    {
        Http::preventStrayRequests();

        [$subscription, $transaction] = $this->pendingSubscriptionTransaction(amount: 10000);

        Http::fake([
            'https://apipay.topify.ng/api/v1/transactions/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'reference' => $transaction->reference,
                    'amount' => 100,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        app(TopifyService::class)->verify($transaction->reference);

        $this->assertSame(TransactionStatus::Pending, $transaction->fresh()->status);
        $this->assertSame('amount_mismatch', $transaction->fresh()->metadata['verification_error'] ?? null);
        $this->assertSame('pending', $subscription->fresh()->status);
    }

    public function test_topify_currency_mismatch_does_not_mark_a_transaction_paid(): void
    {
        Http::preventStrayRequests();

        [$subscription, $transaction] = $this->pendingSubscriptionTransaction(amount: 10000);

        Http::fake([
            'https://apipay.topify.ng/api/v1/transactions/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'reference' => $transaction->reference,
                    'amount' => 1000000,
                    'currency' => 'USD',
                ],
            ]),
        ]);

        app(TopifyService::class)->verify($transaction->reference);

        $this->assertSame(TransactionStatus::Pending, $transaction->fresh()->status);
        $this->assertSame('currency_mismatch', $transaction->fresh()->metadata['verification_error'] ?? null);
        $this->assertSame('pending', $subscription->fresh()->status);
    }

    public function test_topify_verification_without_an_amount_does_not_mark_a_transaction_paid(): void
    {
        Http::preventStrayRequests();

        [$subscription, $transaction] = $this->pendingSubscriptionTransaction(amount: 10000);

        Http::fake([
            'https://apipay.topify.ng/api/v1/transactions/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'reference' => $transaction->reference,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        app(TopifyService::class)->verify($transaction->reference);

        $this->assertSame(TransactionStatus::Pending, $transaction->fresh()->status);
        $this->assertSame('amount_mismatch', $transaction->fresh()->metadata['verification_error'] ?? null);
        $this->assertSame('pending', $subscription->fresh()->status);
    }

    /**
     * @return array{0: Subscription, 1: Transaction}
     */
    private function pendingSubscriptionTransaction(float $amount): array
    {
        $user = User::factory()->create();
        $router = Router::factory()->create();

        $subscription = Subscription::factory()->pending()->create([
            'user_id' => $user->getKey(),
            'router_id' => $router->getKey(),
            'amount' => $amount,
            'currency' => 'NGN',
        ]);

        $transaction = Transaction::create([
            'reference' => 'SUB-SECURITY-'.strtoupper(bin2hex(random_bytes(6))),
            'provider' => 'topify',
            'subscription_id' => $subscription->getKey(),
            'router_id' => $router->getKey(),
            'amount' => $amount,
            'currency' => 'NGN',
            'status' => TransactionStatus::Pending,
            'channel' => 'card',
            'metadata' => ['kind' => 'subscription'],
        ]);

        return [$subscription, $transaction];
    }
}
