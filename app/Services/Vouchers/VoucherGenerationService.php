<?php

namespace App\Services\Vouchers;

use App\Enums\ProvisioningStatus;
use App\Enums\VoucherLifecycleStatus;
use App\Models\Plan;
use App\Models\Purchase;
use App\Models\Router;
use App\Models\RouterPlanProfile;
use App\Models\User;
use App\Models\Voucher;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class VoucherGenerationService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Generate vouchers from a plan snapshot. Every caller uses this service so
     * web, API, and paid purchases share the same validation and collision rules.
     *
     * @param  array{router_id: int|string, plan_id: int|string, quantity: int|string, prefix?: string|null}  $data
     * @return Collection<int, Voucher>
     */
    public function generate(
        ?User $actor,
        array $data,
        ?Purchase $purchase = null,
        string $source = 'manual',
    ): Collection {
        $router = $this->resolveRouter($actor, $data['router_id']);
        $plan = $this->resolvePlan($router, $data['plan_id']);

        if ($purchase !== null
            && ((int) $purchase->router_id !== (int) $router->getKey()
                || (int) $purchase->plan_id !== (int) $plan->getKey())) {
            throw ValidationException::withMessages([
                'purchase' => 'This purchase does not match the selected router and plan.',
            ]);
        }

        $mapping = $plan->profileMappings()
            ->where('router_id', $router->getKey())
            ->first();

        if ($mapping === null || blank($mapping->hotspot_profile)) {
            throw ValidationException::withMessages([
                'plan_id' => 'Map this plan to an existing RouterOS HotSpot user profile before generating vouchers.',
            ]);
        }

        $this->assertPlanIsUsable($plan);

        $quantity = (int) $data['quantity'];

        if ($quantity < 1 || $quantity > 100) {
            throw ValidationException::withMessages([
                'quantity' => 'Generate between 1 and 100 vouchers at a time.',
            ]);
        }

        $rawPrefix = trim((string) ($data['prefix'] ?? ''));

        if ($rawPrefix !== '' && preg_match('/\A[A-Z0-9]{1,10}\z/D', strtoupper($rawPrefix)) !== 1) {
            throw ValidationException::withMessages([
                'prefix' => 'The prefix may contain up to 10 letters or numbers.',
            ]);
        }

        $prefix = $rawPrefix === '' ? '' : strtoupper($rawPrefix).'-';
        $issuedAt = Carbon::now();
        $expiresAt = Voucher::snapshotExpiry([
            'validity_seconds' => $plan->validity_seconds,
            'validity_starts' => $plan->validity_starts,
            'expiry_policy' => $plan->expiry_policy,
        ], $issuedAt);

        $vouchers = DB::transaction(function () use (
            $actor,
            $expiresAt,
            $issuedAt,
            $mapping,
            $plan,
            $prefix,
            $purchase,
            $quantity,
            $router,
        ): Collection {
            $created = new Collection;
            $reserved = [];

            for ($index = 0; $index < $quantity; $index++) {
                $voucher = $this->createVoucher(
                    actor: $actor,
                    expiresAt: $expiresAt,
                    mapping: $mapping,
                    plan: $plan,
                    prefix: $prefix,
                    purchase: $purchase,
                    reserved: $reserved,
                    router: $router,
                    issuedAt: $issuedAt,
                );

                $reserved[$voucher->username] = true;
                $created->push($voucher);
            }

            return $created;
        });

        $this->audit->record('vouchers.generated', $router, metadata: [
            'count' => $vouchers->count(),
            'plan_id' => $plan->getKey(),
            'purchase_id' => $purchase?->getKey(),
            'source' => $source,
        ], actor: $actor);

        return $vouchers;
    }

    /**
     * @param  array<string, bool>  $reserved
     */
    private function createVoucher(
        ?User $actor,
        ?Carbon $expiresAt,
        Carbon $issuedAt,
        RouterPlanProfile $mapping,
        Plan $plan,
        string $prefix,
        ?Purchase $purchase,
        array &$reserved,
        Router $router,
    ): Voucher {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            do {
                $username = $prefix.strtoupper(Str::random(6));
            } while (isset($reserved[$username]) || $this->usernameExists($router, $username));

            try {
                return Voucher::create([
                    'router_id' => $router->getKey(),
                    'plan_id' => $plan->getKey(),
                    'hotspot_profile' => $mapping->hotspot_profile,
                    'customer_id' => $purchase?->customer_id,
                    'purchase_id' => $purchase?->getKey(),
                    'generated_by' => $actor?->getKey(),
                    'username' => $username,
                    'password' => $username,
                    'data_allowance_bytes' => $plan->is_unlimited ? null : $plan->data_allowance_bytes,
                    'time_allowance_seconds' => $plan->time_allowance_seconds,
                    'upload_speed_kbps' => $plan->upload_speed_kbps,
                    'download_speed_kbps' => $plan->download_speed_kbps,
                    'validity_seconds' => $plan->validity_seconds,
                    'validity_starts' => $plan->validity_starts,
                    'activation_policy' => $plan->activation_policy ?: 'auto',
                    'expiry_policy' => $plan->expiry_policy,
                    'lifecycle_status' => VoucherLifecycleStatus::Pending,
                    'provisioning_status' => ProvisioningStatus::Pending,
                    'expires_at' => $expiresAt,
                    'metadata' => [
                        'issued_at' => $issuedAt->toIso8601String(),
                        'source' => $purchase !== null ? 'purchase' : 'manual',
                    ],
                ]);
            } catch (QueryException $exception) {
                if ($attempt === 5 || ! $this->isDuplicateUsername($exception)) {
                    throw $exception;
                }
            }
        }

        throw new \RuntimeException('Unable to allocate a unique voucher username.');
    }

    private function usernameExists(Router $router, string $username): bool
    {
        return Voucher::query()
            ->where('router_id', $router->getKey())
            ->where('username', $username)
            ->exists();
    }

    private function isDuplicateUsername(QueryException $exception): bool
    {
        return (int) $exception->getCode() === 23000
            || str_contains(strtolower($exception->getMessage()), 'duplicate');
    }

    private function resolveRouter(?User $actor, int|string $identifier): Router
    {
        $query = Router::query();

        if ($actor !== null) {
            $query->visibleTo($actor);
        }

        return $query
            ->tap(fn (Builder $query) => $this->resolveIdentifier($query, $identifier))
            ->firstOrFail();
    }

    private function resolvePlan(Router $router, int|string $identifier): Plan
    {
        return Plan::query()
            ->where('router_id', $router->getKey())
            ->where('is_active', true)
            ->tap(fn (Builder $query) => $this->resolveIdentifier($query, $identifier))
            ->firstOrFail();
    }

    /**
     * @param  Builder<Router|Plan>  $query
     */
    private function resolveIdentifier(Builder $query, int|string $identifier): void
    {
        if (is_numeric($identifier)) {
            $query->whereKey((int) $identifier);

            return;
        }

        $query->where('public_id', (string) $identifier);
    }

    private function assertPlanIsUsable(Plan $plan): void
    {
        $messages = [];

        if (! $plan->is_unlimited && ($plan->data_allowance_bytes === null || $plan->data_allowance_bytes <= 0)) {
            $messages['plan_id'] = 'A finite plan data allowance must be greater than zero bytes.';
        }

        if ($plan->time_allowance_seconds !== null && $plan->time_allowance_seconds < 0) {
            $messages['plan_id'] = 'The plan connected-time allowance cannot be negative.';
        }

        if (($plan->upload_speed_kbps === null) !== ($plan->download_speed_kbps === null)) {
            $messages['plan_id'] = 'The plan must set both upload and download limits, or neither.';
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }
}
