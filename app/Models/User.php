<?php

namespace App\Models;

use App\Enums\UserStatus;
use App\Support\Roles;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    /**
     * Roles and permissions are defined with the `web` guard on every surface,
     * including token-authenticated API requests. Sanctum makes `sanctum` the
     * default guard for a request, so pin the model to `web` to keep Spatie's
     * permission lookups consistent.
     */
    public function guardName(): string
    {
        return 'web';
    }

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'status',
        'last_login_at',
        'password_changed_at',
        'must_change_password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'must_change_password' => 'boolean',
            'notifications_enabled' => 'boolean',
        ];
    }

    public function customer(): HasOne
    {
        return $this->hasOne(Customer::class);
    }

    /** @return HasMany<PushToken> */
    public function pushTokens(): HasMany
    {
        return $this->hasMany(PushToken::class);
    }

    public function routers(): BelongsToMany
    {
        return $this->belongsToMany(Router::class)
            ->withPivot('granted_by')
            ->withTimestamps();
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'actor_id')
            ->where('actor_type', self::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function activeSubscription(?Router $router = null): ?Subscription
    {
        $query = $this->subscriptions()
            ->where('status', 'active')
            ->where('expires_at', '>', now());

        if ($router !== null) {
            $query->where(function ($query) use ($router): void {
                $query->whereNull('router_id')
                    ->orWhere('router_id', $router->getKey());
            });
        }

        return $query->latest('expires_at')->first();
    }

    public function requiresSubscription(): bool
    {
        return $this->hasRole(Roles::SUBSCRIBERS);
    }

    /**
     * Network administrators and sales agents must hold a valid subscription
     * to operate because their router access is subscription-bound.
     */
    public function hasActiveSubscription(?Router $router = null): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }
        if (! $this->requiresSubscription()) {
            return true;
        }

        return $this->activeSubscription($router) !== null;
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active && ! $this->trashed();
    }

    public function isInactive(): bool
    {
        return ! $this->isActive();
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super-admin');
    }

    /**
     * Super administrators can reach every router. Everyone else needs an
     * explicit assignment in router_user (defence in depth on top of policies).
     */
    public function canAccessRouter(Router $router): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if (! $router->exists) {
            return false;
        }

        return $this->routers()->whereKey($router->getKey())->exists()
            && $this->hasActiveSubscription($router);
    }

    public function accessibleRouterIds(): array
    {
        if ($this->isSuperAdmin()) {
            return [];
        }

        return Router::query()->visibleTo($this)->pluck('routers.id')->all();
    }

    /** @return array<int, string> */
    public function roleLabels(): array
    {
        return $this->roles->pluck('name')->map(
            fn (string $name): string => str($name)->replace('-', ' ')->title()->toString()
        )->all();
    }

    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim($this->name)) ?: [];
        $initials = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : 'U';
    }
}
