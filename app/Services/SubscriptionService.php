<?php

namespace App\Services;

use App\Enums\SubscriptionType;
use App\Jobs\SendPushNotificationJob;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SubscriptionPricingService $pricing,
    ) {}

    public function activate(
        User $user,
        SubscriptionType $type = SubscriptionType::Monthly,
        ?float $amount = null,
        ?string $currency = null,
        ?Router $router = null,
    ): Subscription {
        $actor = auth()->user();

        if (! $actor?->isSuperAdmin()) {
            throw new \RuntimeException('Only super administrators can activate subscriptions.');
        }

        if ($router === null) {
            throw new \RuntimeException('A router is required to activate a subscription.');
        }

        $days = $type->days();
        $amount ??= $this->pricing->priceFor($type);
        $currency = strtoupper($currency ?? $this->pricing->currency());

        return DB::transaction(function () use ($actor, $amount, $currency, $days, $router, $type, $user): Subscription {
            $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $current = $user->activeSubscription($router);
            $startsAt = $current?->expires_at?->isFuture() ? $current->expires_at->copy() : Carbon::now();

            // Only replace subscriptions for the same router. Legacy global
            // rows and other routers are deliberately left untouched.
            $user->subscriptions()
                ->where('status', 'active')
                ->where('router_id', $router->getKey())
                ->get()
                ->each(fn (Subscription $currentSubscription): bool => $currentSubscription->update(['status' => 'expired']));

            $subscription = Subscription::create([
                'user_id' => $user->id,
                'router_id' => $router->getKey(),
                'plan' => $type->value,
                'type' => $type,
                'status' => 'active',
                'starts_at' => $startsAt,
                'expires_at' => $startsAt->copy()->addDays($days),
                'amount' => $amount,
                'currency' => $currency,
                'metadata' => [
                    'activated_by' => $actor->id,
                    'router_public_id' => $router->public_id,
                ],
            ]);

            // Approve only requests for the same router. A separate router's
            // pending request must stay pending until approved on its own.
            $user->subscriptions()
                ->where('status', 'pending')
                ->where('router_id', $router->getKey())
                ->get()
                ->each(fn (Subscription $pending): bool => $pending->update(['status' => 'approved']));

            $this->audit->record('subscription.activated', $subscription, after: $subscription->toArray(), actor: $actor);

            SendPushNotificationJob::dispatch(
                [$user->getKey()],
                'Subscription active',
                "Your {$type->label()} subscription for {$router->name} is active until {$subscription->expires_at->toDateString()}.",
                ['screen' => 'subscription', 'kind' => 'subscription_activated'],
            );

            return $subscription;
        });
    }

    /**
     * Activate a subscription request that was paid for through Paystack.
     * This is idempotent so callbacks and webhooks can both settle safely.
     */
    public function activatePaid(Subscription $subscription, ?Transaction $transaction = null): Subscription
    {
        if ($subscription->status !== 'pending') {
            return $subscription;
        }

        return DB::transaction(function () use ($subscription, $transaction): Subscription {
            $pending = Subscription::query()
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($pending->status !== 'pending') {
                return $pending;
            }

            $user = $pending->user;
            $router = $pending->router;

            if ($router === null) {
                throw new \RuntimeException('A paid subscription request must be tied to a router.');
            }

            $current = $user->activeSubscription($router);
            $startsAt = $current?->expires_at?->isFuture() ? $current->expires_at->copy() : Carbon::now();

            $user->subscriptions()
                ->where('status', 'active')
                ->where('router_id', $router->getKey())
                ->get()
                ->each(fn (Subscription $currentSubscription): bool => $currentSubscription->update(['status' => 'expired']));

            $metadata = $pending->metadata ?? [];
            $metadata['activated_by_payment'] = true;
            $metadata['paid_at'] = Carbon::now()->toIso8601String();

            if ($transaction !== null) {
                $metadata['payment_reference'] = $transaction->reference;
                $metadata['payment_provider'] = $transaction->provider;
            }

            $pending->update([
                'status' => 'active',
                'starts_at' => $startsAt,
                'expires_at' => $startsAt->copy()->addDays($pending->type->days()),
                'metadata' => $metadata,
            ]);

            $this->audit->record('subscription.activated', $pending, after: $pending->toArray(), actor: $user, metadata: [
                'payment_reference' => $transaction?->reference,
            ]);

            SendPushNotificationJob::dispatch(
                [$user->getKey()],
                'Subscription active',
                "Your {$pending->type->label()} subscription for {$router->name} is active until {$pending->expires_at->toDateString()}.",
                ['screen' => 'subscription', 'kind' => 'subscription_activated'],
            );

            return $pending;
        });
    }

    public function deactivate(User $user, ?Router $router = null): int
    {
        $actor = auth()->user();

        if (! $actor?->isSuperAdmin()) {
            throw new \RuntimeException('Only super administrators can deactivate subscriptions.');
        }

        $query = $user->subscriptions()->where('status', 'active');

        if ($router !== null) {
            $query->where('router_id', $router->getKey());
        }

        $subscriptions = $query->get();
        $count = $subscriptions->count();

        foreach ($subscriptions as $subscription) {
            $subscription->update(['status' => 'expired']);
        }

        if ($count > 0) {
            $this->audit->record('subscription.deactivated', $user, metadata: [
                'count' => $count,
                'router_id' => $router?->getKey(),
                'router_public_id' => $router?->public_id,
            ], actor: $actor);

            SendPushNotificationJob::dispatch(
                [$user->getKey()],
                'Subscription ended',
                'Your subscription'.($router ? " for {$router->name}" : '').' is no longer active. Request a renewal to continue.',
                ['screen' => 'subscription', 'kind' => 'subscription_deactivated'],
            );
        }

        return $count;
    }

    /**
     * Reject one specific pending request. Routers can now have independent
     * pending renewals, so callers must be able to target a single request.
     */
    public function rejectRequest(Subscription $subscription): int
    {
        $actor = auth()->user();

        if (! $actor?->isSuperAdmin()) {
            throw new \RuntimeException('Only super administrators can reject subscriptions.');
        }

        if ($subscription->status !== 'pending') {
            return 0;
        }

        $user = $subscription->user;
        $router = $subscription->router;
        $subscription->update(['status' => 'rejected']);

        $this->audit->record('subscription.rejected', $subscription, after: $subscription->toArray(), actor: $actor, metadata: [
            'count' => 1,
            'router_id' => $router?->getKey(),
        ]);

        $routerLabel = $router?->name;

        SendPushNotificationJob::dispatch(
            [$user->getKey()],
            'Subscription request update',
            'Your subscription renewal request'.($routerLabel ? " for {$routerLabel}" : '').' was not approved. You can submit a new request.',
            ['screen' => 'subscription', 'kind' => 'subscription_rejected'],
        );

        return 1;
    }

    public function reject(User $user, ?Router $router = null): int
    {
        $actor = auth()->user();

        if (! $actor?->isSuperAdmin()) {
            throw new \RuntimeException('Only super administrators can reject subscriptions.');
        }

        // Rejecting a request for one router must not reject a different
        // router's pending request. A null router keeps the legacy behaviour
        // of rejecting every pending request for the user.
        $query = $user->subscriptions()->where('status', 'pending');

        if ($router !== null) {
            $query->where(function ($query) use ($router): void {
                $query->whereNull('router_id')
                    ->orWhere('router_id', $router->getKey());
            });
        }

        $count = $query->update(['status' => 'rejected']);

        if ($count > 0) {
            $routerLabel = $router?->name;

            $this->audit->record('subscription.rejected', $user, metadata: [
                'count' => $count,
                'router_id' => $router?->getKey(),
            ], actor: $actor);

            SendPushNotificationJob::dispatch(
                [$user->getKey()],
                'Subscription request update',
                'Your subscription renewal request'.($routerLabel ? " for {$routerLabel}" : '').' was not approved. You can submit a new request.',
                ['screen' => 'subscription', 'kind' => 'subscription_rejected'],
            );
        }

        return $count;
    }
}
