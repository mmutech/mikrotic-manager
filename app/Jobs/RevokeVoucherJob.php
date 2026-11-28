<?php

namespace App\Jobs;

use App\Enums\ProvisioningStatus;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Vouchers\VoucherProvisioningService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RevokeVoucherJob implements ShouldQueue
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
        $service->revoke($voucher);

        if ($actor) {
            SendPushNotificationJob::dispatch(
                [$actor->getKey()],
                'Voucher revoked',
                "Voucher {$voucher->username} has been revoked.",
                ['screen' => 'vouchers', 'kind' => 'voucher_revoked', 'voucher_id' => $voucher->public_id],
            );
        }
    }

    public function failed(?Throwable $exception): void
    {
        $voucher = Voucher::find($this->voucherId);

        if ($voucher && in_array($voucher->provisioning_status, [
            ProvisioningStatus::Disabling,
            ProvisioningStatus::Disabled,
            ProvisioningStatus::Removing,
        ], true)) {
            $voucher->update([
                'provisioning_status' => ProvisioningStatus::RevocationFailed,
                'provisioning_error' => $exception?->getMessage() ?: 'Voucher revocation failed after all attempts.',
            ]);
        }

        if ($actor = $this->actorId ? User::find($this->actorId) : null) {
            $label = $voucher?->username ?: 'Voucher';

            SendPushNotificationJob::dispatch(
                [$actor->getKey()],
                'Voucher revocation failed',
                "Voucher {$label} could not be revoked. Open vouchers to review the error.",
                ['screen' => 'vouchers', 'kind' => 'voucher_revoke_failed'],
            );
        }
    }
}
