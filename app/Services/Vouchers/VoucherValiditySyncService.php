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
use UnexpectedValueException;

class VoucherValiditySyncService
{
    public function __construct(
        private readonly RouterConnectionFactory $connections,
        private readonly RouterApiRecorder $recorder,
        private readonly AuditLogger $audit,
    ) {}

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

                $this->recordLiveUsage($voucher, $activeSessions, $now, $correlationId);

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
            } catch (MikrotikException|UnexpectedValueException $exception) {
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
        $firstUsedAt = $now->copy();
        $expiresAt = $voucher->validity_seconds === null
            ? null
            : $firstUsedAt->copy()->addSeconds($voucher->validity_seconds);

        $updated = Voucher::query()
            ->whereKey($voucher->getKey())
            ->whereNull('first_used_at')
            ->where('provisioning_status', ProvisioningStatus::Provisioned->value)
            ->whereIn('lifecycle_status', [
                VoucherLifecycleStatus::Available->value,
                VoucherLifecycleStatus::Active->value,
                VoucherLifecycleStatus::Pending->value,
            ])
            ->update([
                'lifecycle_status' => VoucherLifecycleStatus::Active->value,
                'activated_at' => $firstUsedAt,
                'first_used_at' => $firstUsedAt,
                'expires_at' => $expiresAt,
                'last_synced_at' => $firstUsedAt,
            ]);

        if ($updated === 1) {
            $voucher->refresh();
            $this->audit->record('voucher.first_used', $voucher, correlationId: $correlationId);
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
        if (! in_array($voucher->lifecycle_status, [
            VoucherLifecycleStatus::Available,
            VoucherLifecycleStatus::Active,
            VoucherLifecycleStatus::Pending,
        ], true)) {
            return;
        }

        if (! $voucher->isExhausted() && ! $voucher->hasExhaustedTimeAllowance()) {
            return;
        }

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
     * Accumulate live RouterOS session counters between syncs.
     *
     * @param  array<int, array<string, mixed>>  $activeSessions
     */
    private function recordLiveUsage(
        Voucher $voucher,
        array $activeSessions,
        Carbon $now,
        string $correlationId,
    ): void {
        if ($activeSessions === [] || ! in_array($voucher->lifecycle_status, [
            VoucherLifecycleStatus::Available,
            VoucherLifecycleStatus::Active,
            VoucherLifecycleStatus::Pending,
        ], true)) {
            return;
        }

        $connectedSeconds = 0;
        $totalBytes = 0;

        foreach ($activeSessions as $session) {
            $connectedSeconds = max($connectedSeconds, $this->sessionConnectedSeconds($session));
            $totalBytes = max($totalBytes, $this->sessionTotalBytes($session));
        }

        $sessionId = (string) ($activeSessions[0]['.id'] ?? '');
        $metadata = is_array($voucher->metadata) ? $voucher->metadata : [];
        $lastSample = $metadata['live_usage_sample'] ?? null;

        $deltaSeconds = $connectedSeconds;
        $deltaBytes = $totalBytes;

        if (is_array($lastSample)
            && ($lastSample['session_id'] ?? null) === $sessionId
            && (int) ($lastSample['connected_seconds'] ?? 0) <= $connectedSeconds
        ) {
            $deltaSeconds = $connectedSeconds - (int) $lastSample['connected_seconds'];
            $deltaBytes = max(0, $totalBytes - (int) ($lastSample['total_bytes'] ?? 0));
        }

        $metadata['live_usage_sample'] = [
            'session_id' => $sessionId,
            'connected_seconds' => $connectedSeconds,
            'total_bytes' => $totalBytes,
            'seen_at' => $now->toIso8601String(),
        ];

        Voucher::query()
            ->whereKey($voucher->getKey())
            ->update([
                'time_used_seconds' => (int) $voucher->time_used_seconds + $deltaSeconds,
                'used_bytes' => (int) $voucher->used_bytes + $deltaBytes,
                'metadata' => $metadata,
                'last_synced_at' => $now,
            ]);

        $voucher->refresh();
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function sessionConnectedSeconds(array $session): int
    {
        $value = $session['connected_seconds'] ?? $session['uptime'] ?? $session['uptime-seconds'] ?? null;

        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        if (! is_string($value)) {
            return 0;
        }

        $seconds = 0;

        if (preg_match('/(\d+)\s*w/', $value, $weeks) === 1) {
            $seconds += (int) $weeks[1] * 604800;
        }

        if (preg_match('/(\d+)\s*d/', $value, $days) === 1) {
            $seconds += (int) $days[1] * 86400;
        }

        if (preg_match('/(\d+):(\d{1,2}):(\d{1,2})/', $value, $clock) === 1) {
            $seconds += (int) $clock[1] * 3600 + (int) $clock[2] * 60 + (int) $clock[3];
        } elseif (preg_match('/(\d{1,2}):(\d{1,2})/', $value, $clock) === 1) {
            $seconds += (int) $clock[1] * 60 + (int) $clock[2];
        }

        return $seconds;
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function sessionTotalBytes(array $session): int
    {
        foreach (['total_bytes', 'bytes-total'] as $key) {
            if (isset($session[$key]) && is_numeric($session[$key])) {
                return max(0, (int) $session[$key]);
            }
        }

        $rx = $session['rx_bytes'] ?? $session['bytes-in'] ?? $session['rx-bytes'] ?? 0;
        $tx = $session['tx_bytes'] ?? $session['bytes-out'] ?? $session['tx-bytes'] ?? 0;

        return max(0, (int) (is_numeric($rx) ? $rx : 0)) + max(0, (int) (is_numeric($tx) ? $tx : 0));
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
                    });
            });
    }

    private function elapsedMs(int $started): int
    {
        return max(0, (int) round((hrtime(true) - $started) / 1_000_000));
    }
}
