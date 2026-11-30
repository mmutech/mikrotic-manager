<?php

namespace App\Services\Vouchers;

use App\Enums\HotspotSessionStatus;
use App\Models\HotspotSession;
use App\Models\Voucher;
use App\Models\VoucherUsage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class VoucherUsageRecorderService
{
    /**
     * Turn the RouterOS active-session sample into durable session and usage
     * history. Counter deltas are calculated from the last stored sample, so
     * repeated polling never double counts and short sessions survive a poll.
     *
     * @param  array<int, array<string, mixed>>  $sessions
     */
    public function record(Voucher $voucher, array $sessions, Carbon $now, string $correlationId): void
    {
        $seenKeys = [];

        foreach ($sessions as $session) {
            if (! is_array($session) || ! $this->isSessionFor($session, $voucher->username)) {
                continue;
            }

            $sessionKey = $this->sessionKey($session, $voucher);
            $seenKeys[] = $sessionKey;

            $rxBytes = $this->counter($session, ['rx_bytes', 'bytes-in', 'rx-bytes']);
            $txBytes = $this->counter($session, ['tx_bytes', 'bytes-out', 'tx-bytes']);
            $connectedSeconds = $this->connectedSeconds($session);

            $existing = HotspotSession::query()
                ->where('router_id', $voucher->router_id)
                ->where('session_key', $sessionKey)
                ->first();

            $lastRxBytes = (int) ($existing?->last_rx_bytes ?? 0);
            $lastTxBytes = (int) ($existing?->last_tx_bytes ?? 0);
            $lastConnectedSeconds = (int) (is_array($existing?->metadata)
                ? ($existing->metadata['connected_seconds'] ?? 0)
                : 0);

            $counterReset = $rxBytes < $lastRxBytes || $txBytes < $lastTxBytes;

            $deltaBytes = $counterReset
                ? $rxBytes + $txBytes
                : max(0, $rxBytes - $lastRxBytes) + max(0, $txBytes - $lastTxBytes);

            $deltaSeconds = $connectedSeconds < $lastConnectedSeconds
                ? $connectedSeconds
                : max(0, $connectedSeconds - $lastConnectedSeconds);

            $hotspotSession = HotspotSession::query()->updateOrCreate([
                'router_id' => $voucher->router_id,
                'session_key' => $sessionKey,
            ], [
                'voucher_id' => $voucher->getKey(),
                'username' => $voucher->username,
                'status' => HotspotSessionStatus::Active,
                'ip_address' => $this->stringValue($session, ['ip', 'ip_address', 'address']),
                'mac_address' => $this->stringValue($session, ['mac', 'mac_address', 'mac-address']),
                'started_at' => $existing?->started_at
                    ?? $this->timestamp($session, ['started_at', 'started', 'since'])
                    ?? $now,
                'last_seen_at' => $now,
                'ended_at' => null,
                'rx_bytes' => $rxBytes,
                'tx_bytes' => $txBytes,
                'last_rx_bytes' => $rxBytes,
                'last_tx_bytes' => $txBytes,
                'metadata' => array_merge(
                    is_array($existing?->metadata) ? $existing->metadata : [],
                    [
                        'connected_seconds' => $connectedSeconds,
                        'last_correlation_id' => $correlationId,
                    ],
                ),
            ]);

            $sampleKey = hash('sha256', implode('|', [
                $voucher->router_id,
                $sessionKey,
                $rxBytes,
                $txBytes,
                $connectedSeconds,
                $now->format('U'),
            ]));

            $sample = VoucherUsage::query()->firstOrCreate([
                'sample_key' => $sampleKey,
            ], [
                'voucher_id' => $voucher->getKey(),
                'router_id' => $voucher->router_id,
                'hotspot_session_id' => $hotspotSession->getKey(),
                'sampled_at' => $now,
                'rx_bytes' => $rxBytes,
                'tx_bytes' => $txBytes,
                'total_bytes' => $rxBytes + $txBytes,
                'connected_seconds' => $connectedSeconds,
                'delta_bytes' => $deltaBytes,
                'delta_seconds' => $deltaSeconds,
                'counter_source' => 'active_session',
                'counter_reset' => $counterReset,
                'reconciliation_status' => 'reconciled',
                'raw' => $session,
                'created_at' => $now,
            ]);

            if (! $sample->wasRecentlyCreated) {
                continue;
            }

            Voucher::query()
                ->whereKey($voucher->getKey())
                ->update([
                    'used_bytes' => DB::raw('used_bytes + '.$deltaBytes),
                    'time_used_seconds' => DB::raw('time_used_seconds + '.$deltaSeconds),
                    'last_synced_at' => $now,
                ]);
        }

        $ended = HotspotSession::query()
            ->where('router_id', $voucher->router_id)
            ->where('voucher_id', $voucher->getKey())
            ->where('status', HotspotSessionStatus::Active->value)
            ->when($seenKeys !== [], fn ($query) => $query->whereNotIn('session_key', $seenKeys))
            ->update([
                'status' => HotspotSessionStatus::Ended->value,
                'ended_at' => $now,
                'last_seen_at' => $now,
            ]);

        if ($ended > 0 || $seenKeys !== []) {
            $voucher->refresh();
        }
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function isSessionFor(array $session, string $username): bool
    {
        foreach (['user', 'username', 'name'] as $key) {
            $value = $session[$key] ?? null;

            if (is_string($value) && strcasecmp($value, $username) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * RouterOS .id values are reused after a session ends, so include the
     * client identity where available when deriving the durable session key.
     *
     * @param  array<string, mixed>  $session
     */
    private function sessionKey(array $session, Voucher $voucher): string
    {
        $parts = [$voucher->username];

        foreach (['.id', 'id', 'session_id', 'session-id', 'ip', 'ip_address', 'mac', 'mac_address', 'started', 'since'] as $key) {
            $value = $session[$key] ?? null;

            if (is_scalar($value) && (string) $value !== '') {
                $parts[] = (string) $value;
            }
        }

        return hash('sha256', implode('|', $parts));
    }

    /**
     * @param  array<string, mixed>  $session
     * @param  array<int, string>  $keys
     */
    private function counter(array $session, array $keys): int
    {
        foreach ($keys as $key) {
            $value = $session[$key] ?? null;

            if (is_numeric($value)) {
                return max(0, (int) $value);
            }
        }

        return 0;
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function connectedSeconds(array $session): int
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
     * @param  array<int, string>  $keys
     */
    private function stringValue(array $session, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $session[$key] ?? null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $session
     * @param  array<int, string>  $keys
     */
    private function timestamp(array $session, array $keys): ?Carbon
    {
        foreach ($keys as $key) {
            $value = $session[$key] ?? null;

            if (! is_string($value) || $value === '') {
                continue;
            }

            try {
                return Carbon::parse($value);
            } catch (\Throwable) {
                // Ignore RouterOS timestamps this build cannot interpret.
            }
        }

        return null;
    }
}
