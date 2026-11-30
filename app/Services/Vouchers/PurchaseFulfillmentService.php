<?php

namespace App\Services\Vouchers;

use App\Enums\ProvisioningStatus;
use App\Enums\PurchaseStatus;
use App\Jobs\ProvisionVoucherJob;
use App\Models\Purchase;
use App\Models\Voucher;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class PurchaseFulfillmentService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly VoucherGenerationService $generation,
    ) {}

    /**
     * Generate the vouchers for a paid purchase. Safe to call from both the
     * Paystack callback and webhook; duplicate calls do not duplicate vouchers.
     *
     * @return Collection<int, Voucher>
     */
    public function fulfill(Purchase $purchase): Collection
    {
        try {
            return DB::transaction(function () use ($purchase): Collection {
                $locked = Purchase::query()
                    ->whereKey($purchase->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $locked->loadMissing(['customer.user', 'plan', 'router']);

                $existing = $locked->vouchers()->get();
                $quantity = (int) $locked->quantity;

                if ($locked->status === PurchaseStatus::Fulfilled && $existing->count() >= $quantity) {
                    return $existing;
                }

                if (! in_array($locked->status, [
                    PurchaseStatus::Paid,
                    PurchaseStatus::Provisioning,
                    PurchaseStatus::Fulfilled,
                    PurchaseStatus::Failed,
                ], true)) {
                    throw new RuntimeException('Only paid purchases can be fulfilled.');
                }

                $locked->update(['status' => PurchaseStatus::Provisioning]);

                $missing = max(0, $quantity - $existing->count());
                $generated = new Collection;

                if ($missing > 0) {
                    $metadata = $locked->metadata ?? [];

                    $generated = $this->generation->generate(null, [
                        'router_id' => $locked->router_id,
                        'plan_id' => $locked->plan_id,
                        'quantity' => $missing,
                        'prefix' => $metadata['prefix'] ?? null,
                    ], purchase: $locked, source: 'purchase');
                }

                $locked->update([
                    'status' => PurchaseStatus::Fulfilled,
                    'fulfilled_at' => Carbon::now(),
                    'metadata' => array_merge($locked->metadata ?? [], [
                        'fulfilled_voucher_ids' => $existing->concat($generated)->modelKeys(),
                        'fulfillment_error' => null,
                    ]),
                ]);

                $actor = $locked->customer?->user;

                foreach ($generated as $voucher) {
                    $claimed = Voucher::query()
                        ->whereKey($voucher->getKey())
                        ->where('provisioning_status', ProvisioningStatus::Pending->value)
                        ->update(['provisioning_status' => ProvisioningStatus::Queued->value]);

                    if ($claimed === 1) {
                        ProvisionVoucherJob::dispatch(
                            $voucher->getKey(),
                            $actor?->getKey(),
                        )->afterCommit();
                    }
                }

                $this->audit->record('purchase.fulfilled', $locked, metadata: [
                    'voucher_count' => $existing->count() + $generated->count(),
                    'generated' => $generated->count(),
                ], actor: $actor);

                return $existing->concat($generated);
            });
        } catch (Throwable $exception) {
            $current = Purchase::query()->whereKey($purchase->getKey())->first();

            if ($current !== null && $current->status !== PurchaseStatus::Fulfilled) {
                $current->update([
                    'status' => PurchaseStatus::Failed,
                    'metadata' => array_merge($current->metadata ?? [], [
                        'fulfillment_error' => $exception->getMessage(),
                    ]),
                ]);
            }

            throw $exception;
        }
    }
}
