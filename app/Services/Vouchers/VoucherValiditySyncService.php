<?php

namespace App\Services\Vouchers;

use App\Enums\ProvisioningStatus;
use App\Enums\RouterErrorCategory;
use App\Enums\RouterStatus;
use App\Enums\VoucherLifecycleStatus;
use App\Exceptions\RouterProbeException;
use App\Models\Router;
use App\Models\Voucher;
use App\Services\AuditLogger;
use App\Services\RouterApiRecorder;
use App\Services\RouterConnectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mivo\LaravelMikrotikRos7\Services\HotspotManager;
use Mivo\MikrotikRos7\Client;
use Mivo\MikrotikRos7\Exceptions\MikrotikException;
use Throwable;
use UnexpectedValueException;

class VoucherValiditySyncService
{
    public function __construct(
        private readonly RouterConnectionFactory $connections,
        private readonly RouterApiRecorder $recorder,
        private readonly AuditLogger $audit,
        private readonly ?VoucherUsageRecorderService $usageRecorder = null,
    ) {}

    public function activate(Voucher $voucher, ?Carbon $when = null, ?string $correlationId = null): bool
    {
        $when ??= Carbon::now();
        $correlationId ??= (string) Str::uuid();
        $firstUsedAt = $voucher->first_used_at ?? $when;
        $expiresAt = $voucher->firstUseExpiresAt($firstUsedAt, $when) ?? $voucher->expires_at;

        $updated = Voucher::query()
            ->whereKey($voucher->getKey())
            ->where('provisioning_status', ProvisioningStatus::Provisioned->value)
            ->whereIn('lifecycle_status', [
                VoucherLifecycleStatus::Available->value,
                VoucherLifecycleStatus::Active->value,
                VoucherLifecycleStatus::Pending->value,
            ])
            ->update([
                'lifecycle_status' => VoucherLifecycleStatus::Active->value,
                'activated_at' => $voucher->activated_at ?? $when,
                'first_used_at' => $firstUsedAt,
                'expires_at' => $expiresAt,
                'last_synced_at' => $when,
            ]);

        if ($updated === 1) {
            $voucher->refresh();
            $this->audit->record('voucher.first_used', $voucher, correlationId: $correlationId);

            return true;
        }

        return false;
    }

    public function sync(): void
    {
        $now = Carbon::now();

        $this->expireStatuses($now);

        Router::query()
            ->whereNotIn('status', [RouterStatus::Disabled->value, RouterStatus::Archived->value])
            ->whereHas('vouchers', fn (Builder $query): Builder => $this->eligibleVouchers($query, $now))
            ->orderBy('id')
            ->chunkById(100, function ($routers) use ($now): void {
                foreach ($routers as $router) {
                    $this->syncRouter($router, $now);
                }
            });
    }

    private function expireStatuses(Carbon $now): void
    {
        $correlationId = (string) Str::uuid();

        Voucher::query()
            ->whereIn('lifecycle_status', [
                VoucherLifecycleStatus::Available->value,
                VoucherLifecycleStatus::Active->value,
                VoucherLifecycleStatus::Pending->value,
                VoucherLifecycleStatus::Exhausted->value,
            ])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->chunkById(100, function ($vouchers) use ($now, $correlationId): void {
                foreach ($vouchers as $voucher) {
                    $updated = Voucher::query()
                        ->whereKey($voucher->getKey())
                        ->whereIn('lifecycle_status', [
                            VoucherLifecycleStatus::Available->value,
                            VoucherLifecycleStatus::Active->value,
                            VoucherLifecycleStatus::Pending->value,
                            VoucherLifecycleStatus::Exhausted->value,
                        ])
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<=', $now)
                        ->update([
                            'lifecycle_status' => VoucherLifecycleStatus::Expired,
                            'last_synced_at' => $now,
                        ]);

                    if ($updated === 1) {
                        $voucher->refresh();
                        $this->audit->record('voucher.expired', $voucher, correlationId: $correlationId);
                    }
                }
            });
    }

    private function syncRouter(Router $router, Carbon $now): void
    {
        $correlationId = (string) Str::uuid();
        $started = hrtime(true);

        try {
            $client = $this->connections->make($router);
            $hotspot = new HotspotManager($client);
            $activeSessions = $hotspot->getActive();
        } catch (RouterProbeException|MikrotikException $exception) {
            $this->recorder->failure(
                $router,
                'GET',
                '/rest/ip/hotspot/active',
                $this->elapsedMs($started),
                RouterErrorCategory::Unknown,
                $exception->getMessage(),
                null,
                [],
                [],
                $correlationId,
            );
            Log::error('Unable to read active hotspot sessions for voucher validity sync.', [
                'router_id' => $router->getKey(),
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $this->recorder->success(
            $router,
            'GET',
            '/rest/ip/hotspot/active',
            $this->elapsedMs($started),
            200,
            [],
            ['count' => count($activeSessions)],
            $correlationId,
        );

        $sessionsByUsername = [];

        foreach ($activeSessions as $session) {
            $username = $session['user'] ?? null;

            if ($username !== null) {
                $sessionsByUsername[$username][] = $session;
            }
        }

        $vouchers = $this->eligibleVouchers(
            $router->vouchers()->getQuery(),
            $now,
        )->get();

        foreach ($vouchers as $voucher) {
            try {
                $activeSessions = $sessionsByUsername[$voucher->username] ?? [];

                if ($voucher->first_used_at === null && $activeSessions !== []) {
                    $this->recordFirstUse($voucher, $now, $correlationId);
                }

                $voucher->refresh();

                $this->usageRecorder()->record($voucher, $activeSessions, $now, $correlationId);

                if ($voucher->expires_at !== null && $voucher->expires_at->lte($now)) {
                    $this->expireVoucher(
                        $voucher,
                        $activeSessions,
                        $client,
                        $hotspot,
                        $now,
                        $correlationId,
                    );

                    continue;
                }

                $this->exhaustVoucherIfNeeded(
                    $voucher,
                    $activeSessions,
                    $client,
                    $hotspot,
                    $now,
                    $correlationId,
                );
            } catch (Throwable $exception) {
                Log::error('Unable to synchronize voucher validity.', [
                    'router_id' => $router->getKey(),
                    'voucher_id' => $voucher->getKey(),
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    private function recordFirstUse(Voucher $voucher, Carbon $now, string $correlationId): void
    {
        if ($voucher->shouldActivateOnFirstUse()) {
            $this->activate($voucher, $now, $correlationId);

            return;
        }

        // Manually activated plans still keep a durable first-use timestamp,
        // but they wait for an explicit activation instead of going live on
        // the first observed session.
        $updated = Voucher::query()
            ->whereKey($voucher->getKey())
            ->whereNull('first_used_at')
            ->update([
                'first_used_at' => $now,
                'last_synced_at' => $now,
            ]);

        if ($updated === 1) {
            $voucher->refresh();
            $this->audit->record('voucher.first_use_recorded', $voucher, correlationId: $correlationId);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $activeSessions
     */
    private function expireVoucher(
        Voucher $voucher,
        array $activeSessions,
        Client $client,
        HotspotManager $hotspot,
        Carbon $now,
        string $correlationId,
    ): void {
        $this->disconnectAndRemoveUser($voucher, $activeSessions, $client, $hotspot, $correlationId);

        $updated = Voucher::query()
            ->whereKey($voucher->getKey())
            ->where('provisioning_status', ProvisioningStatus::Provisioned->value)
            ->where('lifecycle_status', VoucherLifecycleStatus::Expired->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->update([
                'provisioning_status' => ProvisioningStatus::Removed->value,
                'last_synced_at' => $now,
            ]);

        if ($updated === 1) {
            $voucher->refresh();
            $this->audit->record('voucher.expired', $voucher, correlationId: $correlationId);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $activeSessions
     */
    private function exhaustVoucherIfNeeded(
        Voucher $voucher,
        array $activeSessions,
        Client $client,
        HotspotManager $hotspot,
        Carbon $now,
        string $correlationId,
    ): void {
        if ($voucher->provisioning_status !== ProvisioningStatus::Provisioned) {
            return;
        }

        $isRetry = $voucher->lifecycle_status === VoucherLifecycleStatus::Exhausted;

        if (! $isRetry && ! in_array($voucher->lifecycle_status, [
            VoucherLifecycleStatus::Available,
            VoucherLifecycleStatus::Active,
            VoucherLifecycleStatus::Pending,
        ], true)) {
            return;
        }

        if (! $isRetry && ! $voucher->isExhausted() && ! $voucher->hasExhaustedTimeAllowance()) {
            return;
        }

        if (! $isRetry) {
            $updated = Voucher::query()
                ->whereKey($voucher->getKey())
                ->whereIn('lifecycle_status', [
                    VoucherLifecycleStatus::Available->value,
                    VoucherLifecycleStatus::Active->value,
                    VoucherLifecycleStatus::Pending->value,
                ])
                ->update([
                    'lifecycle_status' => VoucherLifecycleStatus::Exhausted->value,
                    'last_synced_at' => $now,
                ]);

            if ($updated !== 1) {
                return;
            }

            $voucher->refresh();
            $this->audit->record('voucher.exhausted', $voucher, correlationId: $correlationId);
        }

        $this->disconnectAndRemoveUser($voucher, $activeSessions, $client, $hotspot, $correlationId);

        Voucher::query()
            ->whereKey($voucher->getKey())
            ->where('provisioning_status', ProvisioningStatus::Provisioned->value)
            ->where('lifecycle_status', VoucherLifecycleStatus::Exhausted->value)
            ->update([
                'provisioning_status' => ProvisioningStatus::Removed->value,
                'last_synced_at' => $now,
            ]);

        $voucher->refresh();
    }

    /**
     * @param  array<int, array<string, mixed>>  $activeSessions
     */
    private function disconnectAndRemoveUser(
        Voucher $voucher,
        array $activeSessions,
        Client $client,
        HotspotManager $hotspot,
        string $correlationId,
    ): void {
        foreach ($activeSessions as $session) {
            $sessionId = $session['.id'] ?? null;

            if (! is_string($sessionId) || ! preg_match('/\A[\w.*-]+\z/D', $sessionId)) {
                throw new UnexpectedValueException('An active hotspot session has an invalid RouterOS ID.');
            }

            $started = hrtime(true);

            try {
                $client->delete('/rest/ip/hotspot/active/'.$sessionId);
            } catch (MikrotikException $exception) {
                $this->recordApiFailure(
                    $voucher->router,
                    'DELETE',
                    '/rest/ip/hotspot/active/'.$sessionId,
                    $started,
                    $exception,
                    $voucher->username,
                    $correlationId,
                );

                throw $exception;
            }

            $this->recorder->success(
                $voucher->router,
                'DELETE',
                '/rest/ip/hotspot/active/'.$sessionId,
                $this->elapsedMs($started),
                200,
                ['name' => $voucher->username],
                [],
                $correlationId,
            );
        }

        $started = hrtime(true);

        try {
            $hotspot->removeUser($voucher->username);
        } catch (MikrotikException $exception) {
            $this->recordApiFailure(
                $voucher->router,
                'DELETE',
                '/rest/ip/hotspot/user',
                $started,
                $exception,
                $voucher->username,
                $correlationId,
            );

            throw $exception;
        }

        $this->recorder->success(
            $voucher->router,
            'DELETE',
            '/rest/ip/hotspot/user',
            $this->elapsedMs($started),
            200,
            ['name' => $voucher->username],
            [],
            $correlationId,
        );
    }

    private function recordApiFailure(
        Router $router,
        string $method,
        string $endpoint,
        int $started,
        MikrotikException $exception,
        string $username,
        string $correlationId,
    ): void {
        $this->recorder->failure(
            $router,
            $method,
            $endpoint,
            $this->elapsedMs($started),
            RouterErrorCategory::Unknown,
            $exception->getMessage(),
            null,
            ['name' => $username],
            [],
            $correlationId,
        );
    }

    private function eligibleVouchers(Builder $query, Carbon $now): Builder
    {
        return $query
            ->where('provisioning_status', ProvisioningStatus::Provisioned->value)
            ->where(function (Builder $query) use ($now): void {
                $query->whereIn('lifecycle_status', [
                    VoucherLifecycleStatus::Available->value,
                    VoucherLifecycleStatus::Active->value,
                    VoucherLifecycleStatus::Pending->value,
                ])
                    ->orWhere(function (Builder $query) use ($now): void {
                        $query->where('lifecycle_status', VoucherLifecycleStatus::Expired->value)
                            ->whereNotNull('expires_at')
                            ->where('expires_at', '<=', $now);
                    })
                    ->orWhere('lifecycle_status', VoucherLifecycleStatus::Exhausted->value);
            });
    }

    private function usageRecorder(): VoucherUsageRecorderService
    {
        return $this->usageRecorder ?? app(VoucherUsageRecorderService::class);
    }

    private function elapsedMs(int $started): int
    {
        return max(0, (int) round((hrtime(true) - $started) / 1_000_000));
    }
}
