<?php

namespace Tests\Feature\Portal;

use App\Enums\ProvisioningStatus;
use App\Enums\PurchaseStatus;
use App\Enums\RouterStatus;
use App\Enums\TransactionStatus;
use App\Enums\VoucherLifecycleStatus;
use App\Jobs\ProvisionVoucherJob;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Purchase;
use App\Models\Router;
use App\Models\RouterPlanProfile;
use App\Models\Transaction;
use App\Models\Voucher;
use App\Services\Payments\TopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PortalPurchaseFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_portal_lists_only_active_plans_with_a_hotspot_mapping(): void
    {
        $router = Router::factory()->online()->create();
        $otherRouter = Router::factory()->online()->create();
        [$plan, $inactive, $unmapped, $otherPlan] = $this->plansForPortal($router, $otherRouter);

        $response = $this->get(route('portal.show', $router->public_id));

        $response->assertOk();
        $response->assertSee($plan->name);
        $response->assertDontSee($inactive->name);
        $response->assertDontSee($unmapped->name);
        $response->assertDontSee($otherPlan->name);
        $response->assertSee('HotSpot Context Test');
    }

    public function test_disabled_and_archived_routers_are_not_publicly_sellable(): void
    {
        foreach ([RouterStatus::Disabled, RouterStatus::Archived] as $status) {
            $router = Router::factory()->create(['status' => $status]);

            $this->get(route('portal.show', $router->public_id))->assertNotFound();
        }
    }

    public function test_checkout_creates_a_pending_purchase_and_redirects_to_topify(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://apipay.topify.ng/api/checkout/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'checkout_url' => 'https://apipay.topify.ng/checkout/test-checkout',
                    'access_code' => 'test-access-code',
                ],
            ]),
        ]);

        $router = Router::factory()->online()->create();
        $plan = Plan::factory()->create([
            'router_id' => $router->getKey(),
            'price' => 1500,
            'currency' => 'NGN',
        ]);
        $this->mapPlan($router, $plan);

        $response = $this->post(route('portal.checkout', $router->public_id), [
            'name' => 'Portal Buyer',
            'email' => 'buyer@example.test',
            'phone' => '08012345678',
            'plan_public_id' => $plan->public_id,
            'quantity' => 2,
            'hotspot_login_url' => 'http://192.168.88.1/login',
            'hotspot_orig_url' => 'http://example.com/welcome',
        ]);

        $response->assertRedirect('https://apipay.topify.ng/checkout/test-checkout');

        $customer = Customer::query()->where('email', 'buyer@example.test')->firstOrFail();
        $purchase = Purchase::query()->firstOrFail();

        $this->assertSame(PurchaseStatus::PendingPayment, $purchase->status);
        $this->assertSame($customer->getKey(), $purchase->customer_id);
        $this->assertSame($plan->getKey(), $purchase->plan_id);
        $this->assertSame($router->getKey(), $purchase->router_id);
        $this->assertSame(2, $purchase->quantity);
        $this->assertSame('3000.00', $purchase->total_amount);
        $this->assertSame('portal', $purchase->metadata['source']);
        $this->assertSame('http://192.168.88.1/login', $purchase->metadata['hotspot']['login_url']);
        $this->assertNotNull($purchase->metadata['portal_callback_url']);

        $transaction = Transaction::query()->where('purchase_id', $purchase->getKey())->firstOrFail();
        $this->assertSame(TransactionStatus::Pending, $transaction->status);
        $this->assertSame('3000.00', $transaction->amount);
        $this->assertSame('NGN', $transaction->currency);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://apipay.topify.ng/api/checkout/initialize'
                && ($data['public_key'] ?? null) === (string) config('services.topify.public')
                && ($data['amount'] ?? null) === 300000
                && str_starts_with((string) ($data['reference'] ?? ''), 'TPY-')
                && str_contains((string) ($data['callback_url'] ?? ''), '/portal/purchases/');
        });
    }

    public function test_checkout_does_not_store_an_untrusted_hotspot_login_url(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://apipay.topify.ng/api/checkout/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'checkout_url' => 'https://apipay.topify.ng/checkout/test-checkout',
                    'access_code' => 'test-access-code',
                ],
            ]),
        ]);

        $router = Router::factory()->online()->create();
        $plan = Plan::factory()->create(['router_id' => $router->getKey()]);
        $this->mapPlan($router, $plan);

        $this->post(route('portal.checkout', $router->public_id), [
            'name' => 'Phishing Target',
            'email' => 'target@example.test',
            'plan_public_id' => $plan->public_id,
            'quantity' => 1,
            'hotspot_login_url' => 'https://attacker.example/collect',
        ])->assertRedirect('https://apipay.topify.ng/checkout/test-checkout');

        $purchase = Purchase::query()->firstOrFail();

        $this->assertArrayNotHasKey('hotspot', $purchase->metadata);
        $this->assertSame('portal', $purchase->metadata['source']);
    }

    public function test_checkout_initialization_failure_reverts_the_purchase_and_transaction(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://apipay.topify.ng/api/checkout/initialize' => Http::response([
                'status' => false,
                'message' => 'Gateway unavailable',
            ], 503),
        ]);

        $router = Router::factory()->online()->create();
        $plan = Plan::factory()->create(['router_id' => $router->getKey()]);
        $this->mapPlan($router, $plan);

        $response = $this->from(route('portal.show', $router->public_id))
            ->post(route('portal.checkout', $router->public_id), [
                'name' => 'Failed Buyer',
                'email' => 'failed@example.test',
                'plan_public_id' => $plan->public_id,
                'quantity' => 1,
            ]);

        $response->assertRedirect(route('portal.show', $router->public_id));
        $response->assertSessionHasErrors('payment');

        $purchase = Purchase::query()->firstOrFail();
        $transaction = Transaction::query()->firstOrFail();

        $this->assertSame(PurchaseStatus::Failed, $purchase->status);
        $this->assertSame('Gateway unavailable', $purchase->metadata['payment_failure_reason']);
        $this->assertSame(TransactionStatus::Failed, $transaction->status);
        $this->assertSame('Gateway unavailable', $transaction->failure_reason);
        $this->assertSame(0, $purchase->vouchers()->count());
    }

    public function test_topify_callback_accepts_appended_reference_and_fulfills_the_purchase(): void
    {
        Http::preventStrayRequests();
        Bus::fake();

        [$purchase, $transaction] = $this->pendingPortalPurchase();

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

        $callback = URL::temporarySignedRoute('portal.purchases.callback', now()->addHour(), [
            'purchase' => $purchase->public_id,
        ]);

        $response = $this->get($callback.'&reference='.$transaction->reference.'&status=successful');

        $response->assertRedirectContains('/portal/purchases/'.$purchase->public_id);

        $purchase->refresh();

        $this->assertSame(PurchaseStatus::Fulfilled, $purchase->status);
        $this->assertSame(TransactionStatus::Paid, $transaction->fresh()->status);
        $this->assertSame(1, $purchase->vouchers()->count());
        Bus::assertDispatchedTimes(ProvisionVoucherJob::class, 1);
    }

    public function test_signed_receipt_and_status_expose_all_provisioned_vouchers(): void
    {
        [$purchase, $transaction] = $this->pendingPortalPurchase(metadata: [
            'hotspot' => [
                'login_url' => 'http://192.168.88.1/login',
                'orig_url' => 'http://example.com/welcome',
            ],
        ]);

        $purchase->update([
            'status' => PurchaseStatus::Fulfilled,
            'fulfilled_at' => now(),
        ]);
        $transaction->update(['status' => TransactionStatus::Paid]);

        foreach (['FIRST123', 'SECOND456'] as $username) {
            Voucher::factory()->create([
                'router_id' => $purchase->router_id,
                'plan_id' => $purchase->plan_id,
                'customer_id' => $purchase->customer_id,
                'purchase_id' => $purchase->getKey(),
                'username' => $username,
                'password' => 'secret-'.$username,
                'lifecycle_status' => VoucherLifecycleStatus::Available,
                'provisioning_status' => ProvisioningStatus::Provisioned,
            ]);
        }

        $showUrl = URL::temporarySignedRoute('portal.purchases.show', now()->addHour(), [
            'purchase' => $purchase->public_id,
        ]);

        $this->get($showUrl)
            ->assertOk()
            ->assertSee('FIRST123')
            ->assertSee('SECOND456')
            ->assertSee('http://192.168.88.1/login', false)
            ->assertSee('Connect to Wi-Fi');

        $statusUrl = URL::temporarySignedRoute('portal.purchases.status', now()->addHour(), [
            'purchase' => $purchase->public_id,
        ]);

        $this->getJson($statusUrl)
            ->assertOk()
            ->assertJsonPath('state', 'ready')
            ->assertJsonPath('can_connect', true)
            ->assertJsonPath('connect_url', 'http://192.168.88.1/login')
            ->assertJsonCount(2, 'vouchers')
            ->assertJsonPath('vouchers.0.username', 'FIRST123');

        $this->get(route('portal.purchases.show', $purchase->public_id))->assertForbidden();
    }

    public function test_abandoned_payment_cancels_the_purchase_without_creating_vouchers(): void
    {
        Http::preventStrayRequests();

        [$purchase, $transaction] = $this->pendingPortalPurchase();

        Http::fake([
            'https://apipay.topify.ng/api/v1/transactions/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'expired',
                    'reference' => $transaction->reference,
                ],
            ]),
        ]);

        app(TopifyService::class)->verify($transaction->reference);

        $this->assertSame(TransactionStatus::Abandoned, $transaction->fresh()->status);
        $this->assertSame(PurchaseStatus::Cancelled, $purchase->fresh()->status);
        $this->assertSame(0, $purchase->fresh()->vouchers()->count());
        $this->assertStringContainsString('expired', (string) $purchase->fresh()->metadata['payment_failure_reason']);
    }

    /**
     * @return array{0: Plan, 1: Plan, 2: Plan, 3: Plan}
     */
    private function plansForPortal(Router $router, Router $otherRouter): array
    {
        $plan = Plan::factory()->create([
            'router_id' => $router->getKey(),
            'name' => 'HotSpot Context Test',
        ]);
        $this->mapPlan($router, $plan);

        $inactive = Plan::factory()->create([
            'router_id' => $router->getKey(),
            'name' => 'Inactive Portal Plan',
            'is_active' => false,
        ]);
        $this->mapPlan($router, $inactive);

        $unmapped = Plan::factory()->create([
            'router_id' => $router->getKey(),
            'name' => 'Unmapped Portal Plan',
        ]);

        $otherPlan = Plan::factory()->create([
            'router_id' => $otherRouter->getKey(),
            'name' => 'Other Router Portal Plan',
        ]);
        $this->mapPlan($otherRouter, $otherPlan);

        return [$plan, $inactive, $unmapped, $otherPlan];
    }

    private function mapPlan(Router $router, Plan $plan): void
    {
        RouterPlanProfile::query()->create([
            'router_id' => $router->getKey(),
            'plan_id' => $plan->getKey(),
            'hotspot_profile' => 'default',
        ]);
    }

    /**
     * @return array{0: Purchase, 1: Transaction}
     */
    private function pendingPortalPurchase(array $metadata = []): array
    {
        $router = Router::factory()->online()->create();
        $plan = Plan::factory()->create([
            'router_id' => $router->getKey(),
            'price' => 1500,
            'currency' => 'NGN',
        ]);
        $this->mapPlan($router, $plan);
        $customer = Customer::factory()->create();

        $purchase = Purchase::create([
            'customer_id' => $customer->getKey(),
            'plan_id' => $plan->getKey(),
            'router_id' => $router->getKey(),
            'quantity' => 1,
            'unit_price' => 1500,
            'total_amount' => 1500,
            'currency' => 'NGN',
            'status' => PurchaseStatus::PendingPayment,
            'metadata' => array_merge([
                'source' => 'portal',
                'portal' => true,
            ], $metadata),
        ]);

        $transaction = Transaction::create([
            'reference' => 'TPY-PORTAL-'.strtoupper(bin2hex(random_bytes(6))),
            'provider' => 'topify',
            'customer_id' => $customer->getKey(),
            'purchase_id' => $purchase->getKey(),
            'plan_id' => $plan->getKey(),
            'router_id' => $router->getKey(),
            'amount' => 1500,
            'currency' => 'NGN',
            'status' => TransactionStatus::Pending,
            'channel' => 'card',
            'metadata' => ['purchase_public_id' => $purchase->public_id],
        ]);

        return [$purchase, $transaction];
    }
}
