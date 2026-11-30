<?php

namespace App\Models;

use App\Enums\ProvisioningStatus;
use App\Enums\VoucherLifecycleStatus;
use App\Support\HasPublicId;
use Database\Factories\VoucherFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Voucher extends Model
{
    /** @use HasFactory<VoucherFactory> */
    use HasFactory, HasPublicId;

    protected $fillable = [
        'router_id',
        'plan_id',
        'hotspot_profile',
        'customer_id',
        'purchase_id',
        'generated_by',
        'username',
        'password',
        'data_allowance_bytes',
        'time_allowance_seconds',
        'upload_speed_kbps',
        'download_speed_kbps',
        'validity_seconds',
        'validity_starts',
        'activation_policy',
        'expiry_policy',
        'lifecycle_status',
        'provisioning_status',
        'activated_at',
        'first_used_at',
        'expires_at',
        'last_synced_at',
        'provisioned_at',
        'revoked_at',
        'revoked_by',
        'used_bytes',
        'time_used_seconds',
        'router_user_id',
        'provisioning_error',
        'notes',
        'metadata',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'lifecycle_status' => VoucherLifecycleStatus::class,
            'provisioning_status' => ProvisioningStatus::class,
            'data_allowance_bytes' => 'integer',
            'time_allowance_seconds' => 'integer',
            'upload_speed_kbps' => 'integer',
            'download_speed_kbps' => 'integer',
            'validity_seconds' => 'integer',
            'used_bytes' => 'integer',
            'time_used_seconds' => 'integer',
            'activated_at' => 'datetime',
            'first_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'provisioned_at' => 'datetime',
            'revoked_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(HotspotSession::class);
    }

    public function usageRecords(): HasMany
    {
        return $this->hasMany(VoucherUsage::class);
    }

    public function scopeUsable(Builder $query): Builder
    {
        return $query->whereIn('lifecycle_status', [
            VoucherLifecycleStatus::Available->value,
            VoucherLifecycleStatus::Active->value,
            VoucherLifecycleStatus::Pending->value,
        ]);
    }

    public function scopeExpiringBefore(Builder $query, \DateTimeInterface $date): Builder
    {
        return $query->whereNotNull('expires_at')->where('expires_at', '<=', $date);
    }

    public function remainingBytes(): ?int
    {
        if ($this->data_allowance_bytes === null) {
            return null;
        }

        return max(0, (int) $this->data_allowance_bytes - (int) $this->used_bytes);
    }

    public function isExhausted(): bool
    {
        return $this->data_allowance_bytes !== null
            && $this->used_bytes >= $this->data_allowance_bytes;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Snapshot first, then plan default, then a safe legacy fallback. Vouchers
     * created before activation_policy existed must continue to auto-activate.
     */
    public function activationPolicy(): string
    {
        $value = $this->normalizePolicy($this->activation_policy);

        if ($value !== null) {
            return $value === 'manual' ? 'manual' : 'auto';
        }

        $planValue = $this->normalizePolicy($this->plan?->activation_policy);

        return $planValue === 'manual' ? 'manual' : 'auto';
    }

    public function shouldActivateOnFirstUse(): bool
    {
        return $this->activationPolicy() !== 'manual';
    }

    public function validityStarts(): string
    {
        $value = $this->normalizePolicy($this->validity_starts)
            ?? $this->normalizePolicy($this->plan?->validity_starts)
            ?? 'first_use';

        return in_array($value, ['purchase', 'first_use', 'activation'], true)
            ? $value
            : 'first_use';
    }

    public function expiryPolicy(): string
    {
        $value = $this->normalizePolicy($this->expiry_policy)
            ?? $this->normalizePolicy($this->plan?->expiry_policy)
            ?? 'calendar';

        return $value === 'rolling' ? 'rolling' : 'calendar';
    }

    /**
     * Expiry created by the first observed use. Purchase-based validity keeps
     * the expiry snapshotted at issuance instead.
     */
    public function firstUseExpiresAt(Carbon $firstUsedAt, ?Carbon $activatedAt = null): ?Carbon
    {
        if ($this->validity_seconds === null || (int) $this->validity_seconds <= 0
            || $this->expiryPolicy() === 'rolling') {
            return null;
        }

        $starts = $this->validityStarts();

        if (! in_array($starts, ['first_use', 'activation'], true)) {
            return null;
        }

        $startAt = $starts === 'activation' ? ($activatedAt ?? $firstUsedAt) : $firstUsedAt;

        return $startAt->copy()->addSeconds((int) $this->validity_seconds);
    }

    /**
     * Expiry snapshotted when a voucher is generated. Only purchase-based
     * calendar validity can be fixed before the customer first uses it.
     *
     * @param  array{validity_seconds?: int|string|null, validity_starts?: string|null, expiry_policy?: string|null}  $plan
     */
    public static function snapshotExpiry(array $plan, Carbon $issuedAt): ?Carbon
    {
        $validitySeconds = $plan['validity_seconds'] ?? null;
        $validityStarts = strtolower(trim((string) ($plan['validity_starts'] ?? 'first_use')));
        $expiryPolicy = strtolower(trim((string) ($plan['expiry_policy'] ?? 'calendar')));

        if ($validitySeconds === null || (int) $validitySeconds <= 0 || $expiryPolicy === 'rolling') {
            return null;
        }

        return $validityStarts === 'purchase'
            ? $issuedAt->copy()->addSeconds((int) $validitySeconds)
            : null;
    }

    public function isUsable(): bool
    {
        if (! $this->lifecycle_status->isUsable()) {
            return false;
        }

        if ($this->provisioning_status !== ProvisioningStatus::Provisioned) {
            return false;
        }

        return ! $this->isExpired()
            && ! $this->isExhausted()
            && ! $this->hasExhaustedTimeAllowance();
    }

    public function canBeProvisioned(): bool
    {
        if (! $this->lifecycle_status->isUsable()) {
            return false;
        }

        return ! $this->isExpired()
            && ! $this->isExhausted()
            && ! $this->hasExhaustedTimeAllowance();
    }

    public function canBePrinted(): bool
    {
        if ($this->provisioning_status !== ProvisioningStatus::Provisioned
            || ! $this->lifecycle_status->isUsable()) {
            return false;
        }

        return ! $this->isExpired()
            && ! $this->isExhausted()
            && ! $this->hasExhaustedTimeAllowance();
    }

    public function quotaLabel(): string
    {
        if ($this->data_allowance_bytes === null) {
            return 'Unlimited data';
        }

        return self::formatBytes(max(0, (int) $this->data_allowance_bytes));
    }

    public static function formatDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $remainingSeconds = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%dh %dm %ds', $hours, $minutes, $remainingSeconds);
        }

        if ($minutes > 0) {
            return sprintf('%dm %ds', $minutes, $remainingSeconds);
        }

        return $remainingSeconds.'s';
    }

    public static function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = 0;
        $value = (float) max(0, $bytes);

        while ($value >= 1024 && $power < count($units) - 1) {
            $value /= 1024;
            $power++;
        }

        return number_format($value, $value >= 10 ? 0 : 1).' '.$units[$power];
    }

    public function hasExhaustedTimeAllowance(): bool
    {
        return $this->time_allowance_seconds !== null
            && $this->time_allowance_seconds > 0
            && $this->time_used_seconds >= $this->time_allowance_seconds;
    }

    /**
     * Voucher credentials are only decrypted through this explicit accessor.
     * List screens never call it.
     */
    public function plainPassword(): ?string
    {
        return $this->password;
    }

    private function normalizePolicy(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return strtolower(trim($value));
    }

    /** @return array<string, mixed> */
    public function auditSnapshot(): array
    {
        return collect($this->attributesToArray())
            ->except(['password', 'router_user_id'])
            ->all();
    }
}
