<?php

use App\Enums\SubscriptionType;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SubscriptionPricingService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::app')] #[Title('Subscription')] class extends Component
{
    public string $type = SubscriptionType::Monthly->value;

    public string $routerId = '';

    public function mount(): void
    {
        $user = auth()->user();
        $states = $user !== null && $user->requiresSubscription()
            ? $user->subscriptionStatesByRouter()
            : [];

        $requestable = collect($states)->firstWhere('can_request', true);
        $fallback = $states[0] ?? null;

        $this->routerId = (string) ($requestable['public_id'] ?? $fallback['public_id'] ?? '');
    }

    public function request(SubscriptionPricingService $pricing): void
    {
        $user = auth()->user();

        if ($user->isSuperAdmin() || ! $user->requiresSubscription()) {
            $this->dispatch('app-alert', title: 'Subscription not required', message: 'No subscription is required for your account.', type: 'success');

            return;
        }

        $validated = $this->validate([
            'type' => ['required', Rule::enum(SubscriptionType::class)],
            'routerId' => ['required', 'string', 'max:64'],
        ]);

        $router = $this->resolveRouter($user, $validated['routerId']);

        if ($user->hasPendingSubscription($router)) {
            $this->dispatch('app-alert', title: 'Renewal already pending', message: "A renewal request for {$router->name} is already pending.", type: 'warning');

            return;
        }

        if (! $user->canRequestSubscriptionFor($router)) {
            $expiresAt = $user->activeSubscription($router)?->expires_at?->format('Y-m-d');
            $windowDays = config('mmutech.subscription.renewal_window_days', 7);

            $this->dispatch(
                'app-alert',
                title: 'Renewal not open yet',
                message: $expiresAt !== null
                    ? "{$router->name} is active until {$expiresAt}. Renewal opens within {$windowDays} days of expiry."
                    : "{$router->name} cannot be renewed yet.",
                type: 'warning',
            );

            return;
        }

        $type = SubscriptionType::from($validated['type']);
        $plan = $pricing->plan($type);

        $pending = Subscription::create([
            'user_id' => $user->id,
            'router_id' => $router->getKey(),
            'plan' => $type->value,
            'type' => $type,
            'status' => 'pending',
            'amount' => $plan['price'],
            'currency' => $plan['currency'],
            'metadata' => [
                'requested_at' => now()->toIso8601String(),
                'requested_plan' => $type->value,
                'requested_price' => $plan['price'],
                'router_public_id' => $router->public_id,
            ],
        ]);

        app(AuditLogger::class)->record('subscription.requested', $user, actor: $user);

        session()->flash('status', 'Renewal request submitted. Complete payment to activate your subscription.');
        $this->redirectRoute('subscription.payment', ['subscription' => $pending], navigate: true);
    }

    private function resolveRouter(User $user, string $identifier): Router
    {
        return Router::query()
            ->visibleTo($user, false)
            ->where(function ($query) use ($identifier): void {
                $query->where('public_id', $identifier);

                if (is_numeric($identifier)) {
                    $query->orWhere('id', (int) $identifier);
                }
            })
            ->firstOrFail();
    }

    public function render(SubscriptionPricingService $pricing)
    {
        $user = auth()->user();
        $routerStates = $user->requiresSubscription() ? $user->subscriptionStatesByRouter() : [];
        $routerStates = collect($routerStates);
        $selectedRouterState = $routerStates->first(function (array $state): bool {
            return (string) ($state['public_id'] ?? $state['id']) === $this->routerId;
        });

        return $this->view([
            'history' => $user->subscriptions()->latest()->limit(10)->get(),
            'requiresSubscription' => $user->requiresSubscription(),
            'routerStates' => $routerStates->all(),
            'requestableCount' => $routerStates->where('can_request', true)->count(),
            'selectedRouterState' => $selectedRouterState,
            'plans' => $plans = $pricing->options(),
            'selectedPlan' => collect($plans)->firstWhere('value', $this->type) ?? $plans[0] ?? null,
        ])->title('Subscription');
    }
};
?>

<div class="mx-auto space-y-6">
    <div>
        <p class="text-xs font-bold uppercase tracking-[0.18em] text-brand-600">Account</p>
        <h1 class="mt-2 text-2xl font-bold tracking-tight text-slate-900">Subscription</h1>
        <p class="mt-1 text-sm text-slate-500">Network administrators need an active subscription to operate the platform.</p>
    </div>

    @if (! $requiresSubscription)
        <div class="mm-card p-6">
            <p class="text-sm text-slate-600">Your role does not require a subscription.</p>
        </div>
    @else
        <div class="mm-card p-6">
            <p class="text-sm font-semibold text-slate-900">Subscription by router</p>
            <p class="mt-1 text-sm text-slate-500">Each router has its own subscription. Renewal opens within {{ config('mmutech.subscription.renewal_window_days', 7) }} days of expiry.</p>

            @if (count($routerStates))
                <div class="mt-4 space-y-3">
                    @foreach ($routerStates as $state)
                        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3">
                            <div>
                                <p class="text-sm font-semibold text-slate-900">{{ $state['name'] }}</p>
                                <p class="mt-0.5 text-xs text-slate-500">
                                    @if ($state['has_pending'])
                                        Renewal pending · {{ $state['pending']?->typeLabel() }}
                                    @elseif ($state['expiring_soon'])
                                        Expires {{ $state['active']?->expires_at?->format('Y-m-d') }} · {{ $state['days_remaining'] }} days left · renewal open
                                    @elseif ($state['has_active'])
                                        Active until {{ $state['active']?->expires_at?->format('Y-m-d') }}
                                    @else
                                        Needs renewal
                                    @endif
                                </p>
                            </div>
                            @if ($state['has_pending'])
                                <span class="mm-badge bg-amber-50 text-amber-700 ring-amber-600/20">Pending</span>
                            @elseif ($state['expiring_soon'])
                                <span class="mm-badge bg-amber-50 text-amber-700 ring-amber-600/20">Expiring soon</span>
                            @elseif ($state['has_active'])
                                <span class="mm-badge bg-emerald-50 text-emerald-700 ring-emerald-600/20">Active</span>
                            @else
                                <span class="mm-badge bg-red-50 text-red-700 ring-red-600/20">Needs renewal</span>
                            @endif
                        </div>
                    @endforeach
                </div>
            @else
                <p class="mt-4 text-sm text-slate-500">No routers are assigned to your account.</p>
            @endif
        </div>

        @if ($requestableCount > 0)
            <div class="mm-card p-6">
                <p class="text-sm font-semibold text-slate-900">Request subscription</p>
                <p class="mt-1 text-sm text-slate-500">Choose an expired router or one inside its renewal window. Payment activates only that router.</p>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div class="space-y-2">
                        <label class="mm-label" for="subscription-router">Router</label>
                        <select id="subscription-router" wire:model="routerId" class="mm-input">
                            @foreach ($routerStates as $routerOption)
                                <option value="{{ $routerOption['public_id'] ?? $routerOption['id'] }}" @disabled(! $routerOption['can_request'])>
                                    {{ $routerOption['name'] }} ·
                                    @if ($routerOption['has_pending']) pending
                                    @elseif ($routerOption['expiring_soon']) expiring soon
                                    @elseif ($routerOption['has_active']) active
                                    @else needs renewal
                                    @endif
                                </option>
                            @endforeach
                        </select>
                        @error('routerId') <p class="mm-error">{{ $message }}</p> @enderror
                    </div>

                    <div class="space-y-2">
                        <label class="mm-label" for="subscription-type">Plan</label>
                        <select id="subscription-type" wire:model="type" class="mm-input">
                            @foreach ($plans as $option)
                                <option value="{{ $option['value'] }}">
                                    {{ $option['label'] }} · {{ $option['currency'] }} {{ number_format($option['price'], 2) }} / {{ $option['days'] }} days
                                </option>
                            @endforeach
                        </select>
                        @error('type') <p class="mm-error">{{ $message }}</p> @enderror
                    </div>
                </div>

                @if ($selectedPlan)
                    <p class="mt-3 text-xs text-slate-500">
                        Selected price:
                        <span class="font-semibold text-slate-700">
                            {{ $selectedPlan['currency'] }} {{ number_format($selectedPlan['price'], 2) }}
                        </span>
                        for {{ $selectedPlan['days'] }} days
                    </p>
                @endif

                <button
                    wire:click="request"
                    class="mm-btn-primary mt-5"
                    @disabled(! $selectedRouterState || ! $selectedRouterState['can_request'])
                >
                    @if ($selectedRouterState && $selectedRouterState['has_pending'])
                        Request already pending
                    @elseif ($selectedRouterState && $selectedRouterState['expiring_soon'])
                        Renew early
                    @elseif ($selectedRouterState && $selectedRouterState['has_active'])
                        Router already active
                    @else
                        Request renewal
                    @endif
                </button>
            </div>
        @else
            <div class="mm-card p-6">
                <p class="text-sm text-slate-600">Every assigned router is active outside the renewal window or already has a pending request.</p>
            </div>
        @endif

        <div class="mm-card overflow-hidden">
            <div class="border-b border-slate-200 px-6 py-4">
                <h2 class="text-lg font-semibold text-slate-900">History</h2>
            </div>
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="mm-th">Plan</th>
                        <th class="mm-th">Router</th>
                        <th class="mm-th">Duration</th>
                        <th class="mm-th">Price</th>
                        <th class="mm-th">Status</th>
                        <th class="mm-th">Starts</th>
                        <th class="mm-th">Expires</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    @forelse ($history as $row)
                        <tr>
                            <td class="mm-td">{{ $row->typeLabel() }}</td>
                            <td class="mm-td">{{ $row->router?->name ?? '—' }}</td>
                            <td class="mm-td">{{ $row->durationDays() }} days</td>
                            <td class="mm-td">{{ $row->currency }} {{ number_format($row->amount, 2) }}</td>
                            <td class="mm-td text-xs">{{ $row->status }}</td>
                            <td class="mm-td text-xs">{{ $row->starts_at?->format('Y-m-d') ?? '—' }}</td>
                            <td class="mm-td text-xs">{{ $row->expires_at?->format('Y-m-d') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="mm-td text-center text-slate-500">No subscriptions yet</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif
</div>
