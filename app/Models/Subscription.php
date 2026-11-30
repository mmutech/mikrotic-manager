<?php

namespace App\Models;

use App\Enums\SubscriptionType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subscription extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'router_id',
        'active_router_key',
        'plan',
        'type',
        'status',
        'starts_at',
        'expires_at',
        'amount',
        'currency',
        'metadata',
    ];

    protected static function booted(): void
    {
        static::saving(function (Subscription $subscription): void {
            $subscription->active_router_key = $subscription->status === 'active' && $subscription->router_id !== null
                ? $subscription->user_id.':'.$subscription->router_id
                : null;
        });
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'amount' => 'decimal:2',
            'type' => SubscriptionType::class,
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    /**
     * @return HasMany<Transaction>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->expires_at !== null && $this->expires_at->isFuture();
    }

    /**
     * An active subscription enters its renewal window in the final days
     * before expiry. Users may request a renewal during this window.
     */
    public function isExpiringSoon(): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        $windowDays = max(0, (int) config('mmutech.subscription.renewal_window_days', 7));

        return $this->expires_at->lte(now()->addDays($windowDays));
    }

    public function typeLabel(): string
    {
        return $this->type->label();
    }

    public function durationDays(): int
    {
        return $this->type->days();
    }

    public function daysRemaining(): int
    {
        if ($this->expires_at === null) {
            return 0;
        }

        return max(0, (int) now()->diffInDays($this->expires_at, false));
    }
}
