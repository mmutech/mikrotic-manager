<?php

namespace App\Http\Controllers\Api;

use App\Enums\SubscriptionType;
use App\Enums\UserStatus;
use App\Http\Resources\RouterResource;
use App\Http\Resources\SubscriptionResource;
use App\Http\Resources\UserResource;
use App\Jobs\SendPushNotificationJob;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Payments\SubscriptionPaymentService;
use App\Services\SubscriptionPricingService;
use App\Services\SubscriptionService;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class SubscriptionController extends Controller
{
    public function mine(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $filters = $request->validate([
            'router' => ['nullable', 'string', 'max:64'],
        ]);

        $router = filled($filters['router'] ?? null)
            ? $this->routerQueryFor($user, (string) $filters['router'])->first()
            : null;

        $routerStates = collect($user->subscriptionStatesByRouter());
        $active = $user->activeSubscription();
        $routerActive = $router !== null ? $user->activeSubscription($router) : null;

        return $this->json([
            'requires_subscription' => $user->requiresSubscription(),
            'has_active_subscription' => $user->hasActiveSubscription(),
            'active' => $active !== null ? new SubscriptionResource($active) : null,
            'pending' => $user->hasPendingSubscription(),
            'pending_count' => $routerStates->where('has_pending', true)->count(),
            'needs_renewal' => $routerStates->where('can_request', true)->isNotEmpty(),
            'router_id' => $router?->getKey(),
            'router_name' => $router?->name,
            'router_has_active_subscription' => $router !== null ? $routerActive !== null : null,
            'router_active' => $routerActive !== null ? new SubscriptionResource($routerActive) : null,
            'router_pending' => $router !== null ? $user->hasPendingSubscription($router) : null,
            'routers' => $routerStates->map(function (array $state): array {
                return [
                    'id' => $state['id'],
                    'public_id' => $state['public_id'],
                    'name' => $state['name'],
                    'status' => $state['status'],
                    'has_active' => $state['has_active'],
                    'has_pending' => $state['has_pending'],
                    'expiring_soon' => $state['expiring_soon'],
                    'days_remaining' => $state['days_remaining'],
                    'expires_at' => $state['active']?->expires_at?->toIso8601String(),
                    'can_request' => $state['can_request'],
                    'active' => $state['active'] !== null ? new SubscriptionResource($state['active']) : null,
                    'pending' => $state['pending'] !== null ? new SubscriptionResource($state['pending']) : null,
                ];
            })->all(),
            'history' => SubscriptionResource::collection(
                $user->subscriptions()->latest()->limit(10)->get()
            )->resolve($request),
        ]);
    }

    public function plans(SubscriptionPricingService $pricing): JsonResponse
    {
        return $this->json($pricing->options(), 'Subscription plan types.');
    }

    /**
     * Routers a subscriber may renew for. This intentionally ignores the
     * subscription gate so an expired account can still submit a request.
     */
    public function availableRouters(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        return RouterResource::collection(
            Router::query()->visibleTo($user, false)->orderBy('name')->get()
        );
    }

    public function requestRenewal(Request $request, AuditLogger $audit, SubscriptionPricingService $pricing): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isSuperAdmin() || ! $user->requiresSubscription()) {
            return $this->json([
                'requires_subscription' => false,
                'pending' => false,
            ], 'No subscription is required for your account.');
        }

        $validated = $request->validate([
            'type' => ['sometimes', Rule::enum(SubscriptionType::class)],
            'router_id' => ['required', 'string', 'max:64'],
        ]);

        // A renewal request must be possible while this router's subscription
        // is expired, so only router assignment is required here.
        $router = $this->routerQueryFor($user, $validated['router_id'])->firstOrFail();

        // Pending requests are router-specific: a renewal for router A must
        // not block a renewal for expired router B.
        if ($user->hasPendingSubscription($router)) {
            throw ValidationException::withMessages([
                'router_id' => "A renewal request for {$router->name} is already pending.",
            ]);
        }

        if (! $user->canRequestSubscriptionFor($router)) {
            $expiresAt = $user->activeSubscription($router)?->expires_at?->toDateString();

            throw ValidationException::withMessages([
                'router_id' => $expiresAt !== null
                    ? "{$router->name} is still active until {$expiresAt}. Renewal opens within ".config('mmutech.subscription.renewal_window_days', 7).' days of expiry.'
                    : "{$router->name} cannot be renewed yet.",
            ]);
        }

        $type = isset($validated['type'])
            ? SubscriptionType::from($validated['type'])
            : SubscriptionType::Monthly;

        // Never trust a client-supplied price: resolve it from the requested plan.
        $plan = $pricing->plan($type);

        $subscription = Subscription::create([
            'user_id' => $user->getKey(),
            'router_id' => $router->getKey(),
            'plan' => $type->value,
            'type' => $type,
            'status' => 'pending',
            'amount' => $plan['price'],
            'currency' => $plan['currency'],
            'metadata' => [
                'requested_at' => now()->toIso8601String(),
                'source' => 'mobile-api',
                'requested_plan' => $type->value,
                'requested_price' => $plan['price'],
                'router_public_id' => $router->public_id,
            ],
        ]);

        $audit->record('subscription.requested', $subscription, actor: $user);

        $admins = User::query()
            ->role(Roles::SUPER_ADMIN, 'web')
            ->where('status', UserStatus::Active->value)
            ->get();

        SendPushNotificationJob::dispatch(
            $admins->modelKeys(),
            'New subscription request',
            "{$user->name} requested a {$type->label()} subscription renewal for {$router->name}.",
            ['screen' => 'subscription-requests', 'kind' => 'subscription_request'],
        );

        return $this->json([
            'subscription' => new SubscriptionResource($subscription),
            'pending' => true,
            'plan' => $plan,
            'router' => [
                'id' => $router->getKey(),
                'public_id' => $router->public_id,
                'name' => $router->name,
            ],
        ], 'Renewal request submitted.', SymfonyResponse::HTTP_CREATED);
    }

    /**
     * Start (or resume) the Topify checkout for a pending subscription request
     * so the mobile app can send the subscriber straight to payment.
     */
    public function initializePayment(
        Request $request,
        Subscription $subscription,
        SubscriptionPaymentService $payments,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        abort_unless((int) $subscription->user_id === (int) $user->getKey(), 403);

        if ($subscription->status !== 'pending') {
            throw ValidationException::withMessages([
                'subscription' => 'Only a pending subscription request can be paid.',
            ]);
        }

        if ((string) config('services.topify.public') === '') {
            throw ValidationException::withMessages([
                'payment' => 'Online payment is not configured yet. Contact support.',
            ]);
        }

        try {
            $checkout = $payments->initialize($subscription, $user);
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'payment' => 'The payment page could not be opened. Please try again.',
            ]);
        }

        return $this->json([
            'payment' => [
                'authorization_url' => (string) $checkout['authorization_url'],
                'reference' => (string) $checkout['reference'],
                'transaction_id' => $checkout['transaction_id'],
            ],
        ], 'Payment initialized.');
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::forUser($request->user())->authorize('viewAny', User::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // Roles are created with the `web` guard; API auth switches the default
        // guard to `sanctum`, so resolve the role explicitly under `web`.
        $query = User::query()->role(Roles::SUBSCRIBERS, 'web')->with(['roles', 'permissions']);

        if (filled($filters['search'] ?? null)) {
            $term = '%'.$filters['search'].'%';
            $query->where(fn ($query) => $query
                ->where('name', 'like', $term)
                ->orWhere('email', 'like', $term));
        }

        return UserResource::collection($query->orderBy('name')->paginate((int) ($filters['per_page'] ?? 10)))
            ->additional(['meta' => ['filters' => $filters]]);
    }

    public function requests(Request $request): JsonResponse
    {
        Gate::forUser($request->user())->authorize('viewAny', User::class);

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'type' => ['nullable', Rule::enum(SubscriptionType::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $status = $filters['status'] ?? 'pending';

        $users = User::query()
            ->role(Roles::SUBSCRIBERS, 'web')
            ->whereHas('subscriptions', function ($query) use ($status, $filters): void {
                $query->where('status', $status);

                if (isset($filters['type'])) {
                    $query->where('type', $filters['type']);
                }
            })
            ->with(['roles', 'permissions'])
            ->orderBy('name')
            ->paginate((int) ($filters['per_page'] ?? 10));

        $data = $users->getCollection()->map(function (User $user) use ($request, $status): array {
            $subscriptions = $user->subscriptions()->where('status', $status)->latest()->get();
            $subscription = $subscriptions->first();

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->status?->value,
                'status_label' => $user->status?->label(),
                'roles' => $user->roles->pluck('name')->all(),
                'has_active_subscription' => $user->hasActiveSubscription(),
                'subscription' => $subscription !== null
                    ? (new SubscriptionResource($subscription))->resolve($request)
                    : null,
                'subscriptions' => SubscriptionResource::collection($subscriptions)->resolve($request),
            ];
        })->all();

        return $this->json($data, meta: [
            'status' => $status,
            'current_page' => $users->currentPage(),
            'last_page' => $users->lastPage(),
            'per_page' => $users->perPage(),
            'total' => $users->total(),
        ]);
    }

    public function show(Request $request, User $user): UserResource
    {
        Gate::forUser($request->user())->authorize('viewAny', User::class);

        return (new UserResource($user->loadMissing(['roles', 'permissions'])))->additional([
            'meta' => [
                'history' => SubscriptionResource::collection(
                    $user->subscriptions()->latest()->limit(20)->get()
                )->resolve($request),
                'routers' => RouterResource::collection(
                    Router::query()->visibleTo($request->user(), false)->orderBy('name')->get()
                )->resolve($request),
            ],
        ]);
    }

    public function activate(Request $request, User $user, SubscriptionService $service): JsonResponse
    {
        Gate::forUser($request->user())->authorize('viewAny', User::class);

        $validated = $request->validate([
            'type' => ['required', Rule::enum(SubscriptionType::class)],
            'router_id' => ['required', 'string', 'max:64'],
        ]);

        $router = $this->resolveRouter($request->user(), $validated['router_id']);

        $subscription = $service->activate($user, SubscriptionType::from($validated['type']), router: $router);

        return $this->json([
            'subscription' => new SubscriptionResource($subscription),
        ], 'Subscription activated.', SymfonyResponse::HTTP_CREATED);
    }

    public function approve(Request $request, User $user, SubscriptionService $service): JsonResponse
    {
        Gate::forUser($request->user())->authorize('viewAny', User::class);

        $validated = $request->validate([
            'subscription_id' => ['sometimes', 'integer'],
            'router_id' => ['sometimes', 'string', 'max:64'],
        ]);

        $router = isset($validated['router_id'])
            ? $this->resolveRouter($request->user(), $validated['router_id'])
            : null;

        $query = $user->subscriptions()->where('status', 'pending');

        if (isset($validated['subscription_id'])) {
            $query->whereKey($validated['subscription_id']);
        }

        if ($router !== null) {
            $query->where(function ($query) use ($router): void {
                $query->where('router_id', $router->getKey())
                    ->orWhere(function ($query): void {
                        $query->whereNull('router_id')
                            ->where('metadata->legacy_global', true);
                    });
            });
        }

        $pending = $query->latest()->first();

        if ($pending === null) {
            throw ValidationException::withMessages([
                'subscription' => 'This user has no matching pending subscription request.',
            ]);
        }

        $router ??= $pending->router;

        if ($router === null) {
            throw ValidationException::withMessages([
                'router_id' => 'Select the router this legacy request should activate.',
            ]);
        }

        $subscription = $service->activate($user, $pending->type, router: $router);

        return $this->json([
            'subscription' => new SubscriptionResource($subscription),
        ], 'Subscription request approved.', SymfonyResponse::HTTP_CREATED);
    }

    public function reject(Request $request, User $user, SubscriptionService $service): JsonResponse
    {
        Gate::forUser($request->user())->authorize('viewAny', User::class);

        $validated = $request->validate([
            'subscription_id' => ['sometimes', 'integer'],
            'router_id' => ['sometimes', 'string', 'max:64'],
        ]);

        if (isset($validated['subscription_id'])) {
            $pending = $user->subscriptions()
                ->where('status', 'pending')
                ->whereKey($validated['subscription_id'])
                ->first();

            if ($pending === null) {
                throw ValidationException::withMessages([
                    'subscription' => 'This user has no matching pending subscription request.',
                ]);
            }

            $count = $service->rejectRequest($pending);
        } elseif (isset($validated['router_id'])) {
            $router = $this->resolveRouter($request->user(), $validated['router_id']);
            $count = $service->reject($user, $router);
        } else {
            $count = $service->reject($user);
        }

        if ($count === 0) {
            throw ValidationException::withMessages([
                'subscription' => 'This user has no matching pending subscription request.',
            ]);
        }

        return $this->json([
            'rejected' => $count,
        ], 'Subscription request rejected.');
    }

    private function resolveRouter(User $actor, string $identifier): Router
    {
        return $this->routerQueryFor($actor, $identifier)->firstOrFail();
    }

    /**
     * Resolve a router by public id, with numeric ids accepted for backwards
     * compatibility. Comparing a ULID directly against an integer column lets
     * MySQL coerce its leading digits and select the wrong router.
     */
    private function routerQueryFor(User $actor, string $identifier): Builder
    {
        return Router::query()
            ->visibleTo($actor, false)
            ->where(function (Builder $query) use ($identifier): void {
                $query->where('public_id', $identifier);

                if (is_numeric($identifier)) {
                    $query->orWhere('id', (int) $identifier);
                }
            });
    }

    public function updatePrices(Request $request, SubscriptionPricingService $pricing, AuditLogger $audit): JsonResponse
    {
        Gate::forUser($request->user())->authorize('viewAny', User::class);

        $validated = $request->validate([
            'monthly' => ['required', 'numeric', 'min:0'],
            'yearly' => ['required', 'numeric', 'min:0'],
        ]);

        $prices = [
            SubscriptionType::Monthly->value => (float) $validated['monthly'],
            SubscriptionType::Yearly->value => (float) $validated['yearly'],
        ];

        $pricing->updatePrices($prices, $request->user());
        $audit->record('subscription.prices_updated', actor: $request->user(), metadata: $prices);

        return $this->json($pricing->options(), 'Subscription type prices updated.');
    }

    public function deactivate(Request $request, User $user, SubscriptionService $service): JsonResponse
    {
        Gate::forUser($request->user())->authorize('viewAny', User::class);

        $validated = $request->validate([
            'router_id' => ['required', 'string', 'max:64'],
        ]);

        $router = $this->resolveRouter($request->user(), $validated['router_id']);
        $count = $service->deactivate($user, $router);

        return $this->json([
            'deactivated' => $count,
            'router' => [
                'id' => $router->getKey(),
                'public_id' => $router->public_id,
                'name' => $router->name,
            ],
        ], 'Subscription deactivated for '.$router->name.'.');
    }
}
