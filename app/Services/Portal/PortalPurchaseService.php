<?php

namespace App\Services\Portal;

use App\Enums\PurchaseStatus;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Purchase;
use App\Models\Router;
use App\Services\Payments\PaystackService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PortalPurchaseService
{
    public function __construct(private readonly PaystackService $paystack) {}

    /** @return array{router: Router, plans: \Illuminate\Support\Collection<int, Plan>} */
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
     * @param  array{name:string,email:string,phone?:string|null,plan_public_id:string,quantity?:int|string}  $data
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

        $hasMapping = $plan->profileMappings()->where('router_id', $router->getKey())->whereNotNull('hotspot_profile')->exists();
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

        return DB::transaction(function () use ($router, $plan, $quantity, $email, $name, $phone): array {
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
                $customer->fill(['name' => $name, 'phone' => $phone ?: $customer->phone])->save();
            }

            $purchase = $this->paystack->createPurchase($customer, $plan, $router, $quantity, [
                'source' => 'portal',
                'portal' => true,
            ]);

            $callbackUrl = URL::temporarySignedRoute('portal.purchases.callback', now()->addHours(2), [
                'purchase' => $purchase->public_id,
            ]);

            $result = $this->paystack->initialize($purchase, $callbackUrl);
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
        });
    }

    /** @return array<string,mixed> */
    public function status(Purchase $purchase): array
    {
        $purchase->loadMissing(['plan', 'router', 'transaction', 'vouchers']);
        $voucher = $purchase->vouchers()->latest()->first();
        $tx = $purchase->transaction;

        $state = match ($purchase->status) {
            PurchaseStatus::Fulfilled => $voucher?->provisioning_status?->value === 'provisioned' ? 'ready' : 'provisioning',
            PurchaseStatus::Paid, PurchaseStatus::Provisioning => 'provisioning',
            PurchaseStatus::Failed, PurchaseStatus::Cancelled, PurchaseStatus::Refunded => 'failed',
            default => 'pending',
        };

        return [
            'state' => $state,
            'purchase_status' => $purchase->status->value,
            'purchase_status_label' => $purchase->status->label(),
            'transaction_status' => $tx?->status?->value,
            'failure_reason' => $purchase->metadata['payment_failure_reason'] ?? $tx?->failure_reason,
            'voucher' => $voucher ? [
                'public_id' => $voucher->public_id,
                'username' => $voucher->username,
                'password' => $voucher->password,
                'provisioning_status' => $voucher->provisioning_status?->value,
                'provisioning_label' => $voucher->provisioning_status?->label(),
            ] : null,
            'can_connect' => $state === 'ready' && $voucher !== null,
        ];
    }
}
