<?php

namespace Tests\Feature\Vouchers;

use App\Enums\ProvisioningStatus;
use App\Enums\PurchaseStatus;
use App\Enums\TransactionStatus;
use App\Enums\VoucherLifecycleStatus;
use App\Jobs\ProvisionVoucherJob;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Purchase;
use App\Models\Router;
use App\Models\RouterPlanProfile;
use App\Models\Transaction;
use App\Services\Payments\TopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PurchaseFulfillmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_payment_generates_and_queues_purchase_vouchers_only_once(): void
    {
        Http::preventStrayRequests();
        Bus::fake();

        [$purchase, $transaction] = $this->paidPurchase(quantity: 2);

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

        app(TopifyService::class)->verify($transaction->reference);

        $purchase = $purchase->fresh();
        $this->assertSame(PurchaseStatus::Fulfilled, $purchase->status);
        $this->assertNotNull($purchase->fulfilled_at);
        $this->assertSame(2, $purchase->vouchers()->count());

        $voucher = $purchase->vouchers()->firstOrFail();
        $this->assertSame($purchase->getKey(), $voucher->purchase_id);
        $this->assertSame($purchase->customer_id, $voucher->customer_id);
        $this->assertSame(ProvisioningStatus::Queued, $voucher->provisioning_status);
        $this->assertSame(VoucherLifecycleStatus::Pending, $voucher->lifecycle_status);
        Bus::assertDispatchedTimes(ProvisionVoucherJob::class, 2);

        app(TopifyService::class)->verify($transaction->reference);

        $this->assertSame(2, $purchase->fresh()->vouchers()->count());
        Bus::assertDispatchedTimes(ProvisionVoucherJob::class, 2);
    }

    public function test_failed_fulfilment_is_recorded_and_a_later_callback_can_retry(): void
    {
        Http::preventStrayRequests();
        Bus::fake();

        [$purchase, $transaction] = $this->paidPurchase(quantity: 1);
        RouterPlanProfile::query()
            ->where('plan_id', $purchase->plan_id)
            ->where('router_id', $purchase->router_id)
            ->delete();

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

        try {
            app(TopifyService::class)->verify($transaction->reference);
            $this->fail('Fulfilment should fail when the plan has no RouterOS profile mapping.');
        } catch (ValidationException) {
            // Expected: the purchase records the failure for a later retry.
        }

        $this->assertSame(PurchaseStatus::Failed, $purchase->fresh()->status);
        $this->assertStringContainsString(
            'profile',
            (string) ($purchase->fresh()->metadata['fulfillment_error'] ?? ''),
        );
        $this->assertSame(0, $purchase->fresh()->vouchers()->count());

        RouterPlanProfile::query()->create([
            'router_id' => $purchase->router_id,
            'plan_id' => $purchase->plan_id,
            'hotspot_profile' => 'default',
        ]);

        app(TopifyService::class)->verify($transaction->reference);

        $this->assertSame(PurchaseStatus::Fulfilled, $purchase->fresh()->status);
        $this->assertSame(1, $purchase->fresh()->vouchers()->count());
        Bus::assertDispatchedTimes(ProvisionVoucherJob::class, 1);
    }

    /**
     * @return array{0: Purchase, 1: Transaction}
     */
    private function paidPurchase(int $quantity): array
    {
        $router = Router::factory()->create();
        $plan = Plan::factory()->create([
            'router_id' => $router->getKey(),
            'price' => 1500,
        ]);
        RouterPlanProfile::query()->create([
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'hotspot_profile' => 'default',
        ]);
        $customer = Customer::factory()->create();

        $purchase = Purchase::create([
            'customer_id' => $customer->getKey(),
            'plan_id' => $plan->getKey(),
            'router_id' => $router->getKey(),
            'quantity' => $quantity,
            'unit_price' => 1500,
            'total_amount' => 1500 * $quantity,
            'currency' => 'NGN',
            'status' => PurchaseStatus::Paid,
        ]);

        $transaction = Transaction::create([
            'reference' => 'TPY-PURCHASE-'.strtoupper(bin2hex(random_bytes(6))),
            'provider' => 'topify',
            'customer_id' => $customer->getKey(),
            'purchase_id' => $purchase->getKey(),
            'plan_id' => $plan->getKey(),
            'router_id' => $router->getKey(),
            'amount' => $purchase->total_amount,
            'currency' => 'NGN',
            'status' => TransactionStatus::Pending,
            'channel' => 'card',
            'metadata' => ['kind' => 'purchase'],
        ]);

        return [$purchase, $transaction];
    }
}
