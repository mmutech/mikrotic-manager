<?php

namespace App\Jobs;

use App\Enums\ProvisioningStatus;
use App\Enums\VoucherLifecycleStatus;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Vouchers\VoucherProvisioningService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProvisionVoucherJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int,int> */
    public array $backoff = [5, 15, 60];

    public int $timeout = 60;

    public function __construct(
        public readonly int $voucherId,
        public readonly ?int $actorId = null,
    ) {}

    public function handle(VoucherProvisioningService $service): void
    {
        $voucher = Voucher::find($this->voucherId);
        if (! $voucher) {
            return;
        }
        $actor = $this->actorId ? User::find($this->actorId) : null;
        if ($actor) {
            auth()->setUser($actor);
        }
        $service->provision($voucher);

        if ($actor) {
            SendPushNotificationJob::dispatch(
                [$actor->getKey()],
                'Voucher provisioned',
                "Voucher {$voucher->username} has been provisioned.",
                ['screen' => 'vouchers', 'kind' => 'voucher_provisioned', 'voucher_id' => $voucher->public_id],
            );
        }
    }

    public function failed(?Throwable $exception): void
    {
        $voucher = Voucher::find($this->voucherId);
        if ($voucher && in_array($voucher->provisioning_status, [
            ProvisioningStatus::Queued,
            ProvisioningStatus::Provisioning,
        ], true)) {
            $lifecycleStatus = in_array($voucher->lifecycle_status, [
                VoucherLifecycleStatus::Available,
                VoucherLifecycleStatus::Pending,
            ], true)
                ? VoucherLifecycleStatus::Pending
                : $voucher->lifecycle_status;

            $voucher->update([
                'lifecycle_status' => $lifecycleStatus,
                'provisioning_status' => ProvisioningStatus::Failed,
                'provisioning_error' => $exception?->getMessage() ?: 'Voucher provisioning failed after all attempts.',
            ]);
        }

        if ($actor = $this->actorId ? User::find($this->actorId) : null) {
            $label = $voucher?->username ?: 'Voucher';

            SendPushNotificationJob::dispatch(
                [$actor->getKey()],
                'Voucher provisioning failed',
                "Voucher {$label} could not be provisioned. Open vouchers to review the error.",
                ['screen' => 'vouchers', 'kind' => 'voucher_provision_failed'],
            );
        }
    }
}
