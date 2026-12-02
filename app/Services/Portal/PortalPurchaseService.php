<?php

namespace App\Services\Portal;

use App\Enums\PurchaseStatus;
use App\Enums\TransactionStatus;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Purchase;
use App\Models\Router;
use App\Models\Transaction;
use App\Models\Voucher;
use App\Services\Payments\PaystackService;
use App\Support\PortalHotspotContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PortalPurchaseService
{
    public function __construct(private readonly PaystackService $paystack) {}

    /** @return array{router: Router, plans: Collection<int, Plan>} */
    public function plansForRouter(Router $router): array
    {
        $plans = Plan::query()
            ->where('router_id', $router->getKey())
            ->where('is_active', true)
            ->whereHas('profileMappings', fn ($q) => $q->where('router_id', $router->getKey())->whereNotNull('hotspot_profile'))
            ->orderBy('price')
            ->get();

        return ['router' => $router, 'plans' => $plans];
    }

    /**
     * @param  array{name:string,email:string,phone?:string|null,plan_public_id:string,quantity?:int|string,hotspot_login_url?:string|null,hotspot_orig_url?:string|null}  $data
     * @return array{purchase: Purchase, authorization_url: string}
     */
    public function checkout(Router $router, array $data): array
    {
        $plan = Plan::query()
            ->where('router_id', $router->getKey())
            ->where('is_active', true)
            ->where('public_id', $data['plan_public_id'])
            ->first();

        if (! $plan) {
            throw ValidationException::withMessages(['plan_public_id' => 'Selected plan is not available.']);
        }

        $hasMapping = $plan->profileMappings()
            ->where('router_id', $router->getKey())
            ->whereNotNull('hotspot_profile')
            ->exists();

        if (! $hasMapping) {
            throw ValidationException::withMessages(['plan_public_id' => 'Selected plan is not ready for purchase.']);
        }

        $quantity = max(1, min(10, (int) ($data['quantity'] ?? 1)));
        $email = strtolower(trim($data['email']));
        $name = trim($data['name']);
        $phone = trim((string) ($data['phone'] ?? '')) ?: null;

        if ($name === '' || $email === '') {
            throw ValidationException::withMessages(['name' => 'Name and email are required.']);
        }

        $hotspot = PortalHotspotContext::fromArray([
            'login_url' => $data['hotspot_login_url'] ?? null,
            'orig_url' => $data['hotspot_orig_url'] ?? null,
        ], $router);

        $metadata = [
            'source' => 'portal',
            'portal' => true,
        ];

        if ($hotspot !== null) {
            $metadata['hotspot'] = $hotspot;
        }

        // Keep the database transaction around the local writes only. The
        // Paystack HTTP request happens afterwards so a slow or failed gateway
        // cannot hold a transaction open or roll back the failure history.
        $purchase = DB::transaction(function () use ($router, $plan, $quantity, $email, $name, $phone, $metadata): Purchase {
            $customer = Customer::query()->where('email', $email)->first();

            if (! $customer) {
                $customer = Customer::create([
                    'code' => 'CUST-'.strtoupper(Str::random(8)),
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'status' => 'active',
                ]);
            } else {
                $customer->fill([
                    'name' => $name,
                    'phone' => $phone ?: $customer->phone,
                ])->save();
            }

            return $this->paystack->createPurchase($customer, $plan, $router, $quantity, $metadata);
        });

        $callbackUrl = URL::temporarySignedRoute('portal.purchases.callback', now()->addHours(
            max(1, (int) config('mmutech.portal.callback_lifetime_hours', 2)),
        ), [
            'purchase' => $purchase->public_id,
        ]);

        try {
            $result = $this->paystack->initialize($purchase, $callbackUrl);
        } catch (Throwable $exception) {
            // PaystackService records the failed transaction and reverts the
            // pending purchase. Return a user-facing validation message.
            Log::error('portal.checkout.initialization_failed', [
                'purchase' => $purchase->public_id,
                'error' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'payment' => 'Payment could not be started. Please try again or contact support.',
            ]);
        }

        $purchase->update([
            'metadata' => array_merge($purchase->metadata ?? [], [
                'portal_callback_url' => $callbackUrl,
                'paystack_reference' => $result['reference'] ?? null,
            ]),
        ]);

        return [
            'purchase' => $purchase->fresh(),
            'authorization_url' => (string) $result['authorization_url'],
        ];
    }

    /** @return array<string,mixed> */
    public function status(Purchase $purchase): array
    {
        $purchase->loadMissing(['plan', 'router', 'transaction', 'vouchers']);
        $vouchers = $purchase->vouchers()->orderBy('id')->get();
        $transaction = $purchase->transaction;
        $state = $this->state($purchase, $transaction, $vouchers);
        $hotspot = $purchase->metadata['hotspot'] ?? null;
        $connectUrl = $state === 'ready' && is_array($hotspot) && is_string($hotspot['login_url'] ?? null)
            ? $hotspot['login_url']
            : null;

        $failureReason = $purchase->metadata['payment_failure_reason']
            ?? $purchase->metadata['fulfillment_error']
            ?? $vouchers->first()?->provisioning_error
            ?? $transaction?->failure_reason;

        return [
            'state' => $state,
            'purchase_public_id' => $purchase->public_id,
            'purchase_status' => $purchase->status->value,
            'purchase_status_label' => $purchase->status->label(),
            'transaction_status' => $transaction?->status?->value,
            'failure_reason' => $failureReason,
            'vouchers' => $vouchers->map(fn (Voucher $voucher): array => [
                'public_id' => $voucher->public_id,
                'username' => $voucher->username,
                'password' => $voucher->password,
                'lifecycle_status' => $voucher->lifecycle_status?->value,
                'lifecycle_label' => $voucher->lifecycle_status?->label(),
                'provisioning_status' => $voucher->provisioning_status?->value,
                'provisioning_label' => $voucher->provisioning_status?->label(),
            ])->values()->all(),
            'connect_url' => $connectUrl,
            'can_connect' => $connectUrl !== null,
        ];
    }

    /**
     * @param  Collection<int, Voucher>  $vouchers
     */
    private function state(Purchase $purchase, ?Transaction $transaction, Collection $vouchers): string
    {
        if ($purchase->status === PurchaseStatus::Fulfilled) {
            if ($vouchers->isEmpty()) {
                return 'fulfillment_failed';
            }

            $provisioningStatuses = $vouchers
                ->map(fn (Voucher $voucher): ?string => $voucher->provisioning_status?->value)
                ->all();

            if (array_intersect($provisioningStatuses, ['failed', 'revocation_failed']) !== []) {
                return 'provisioning_failed';
            }

            if (count(array_filter($provisioningStatuses, fn (?string $status): bool => $status === 'provisioned')) === $vouchers->count()) {
                return 'ready';
            }

            return 'provisioning';
        }

        if (in_array($purchase->status, [PurchaseStatus::Paid, PurchaseStatus::Provisioning], true)) {
            return 'provisioning';
        }

        if (in_array($purchase->status, [PurchaseStatus::Failed, PurchaseStatus::Cancelled, PurchaseStatus::Refunded], true)) {
            if ($purchase->status === PurchaseStatus::Failed && $transaction?->status === TransactionStatus::Paid) {
                return 'fulfillment_failed';
            }

            return 'failed';
        }

        return 'pending';
    }
}
