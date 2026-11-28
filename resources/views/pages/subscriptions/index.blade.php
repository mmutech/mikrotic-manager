<?php

use App\Enums\SubscriptionType;
use App\Models\Router;
use App\Models\Subscription;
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
        $this->routerId = (string) (Router::query()
            ->visibleTo(auth()->user(), false)
            ->value('public_id') ?? '');
    }

    public function request(SubscriptionPricingService $pricing): void
    {
        $user = auth()->user();

        if ($user->isSuperAdmin() || ! $user->requiresSubscription()) {
            $this->dispatch('app-alert', title: 'Subscription not required', message: 'No subscription is required for your account.', type: 'success');

            return;
        }

        $pending = $user->subscriptions()->where('status', 'pending')->exists();

        if ($pending) {
            $this->dispatch('app-alert', title: 'Renewal already pending', message: 'You already have a pending renewal request.', type: 'warning');

            return;
        }

        $validated = $this->validate([
            'type' => ['required', Rule::enum(SubscriptionType::class)],
            'routerId' => ['required', 'string', 'max:64'],
        ]);

        $router = Router::query()
            ->visibleTo($user, false)
            ->where(function ($query) use ($validated): void {
                $query->where('public_id', $validated['routerId'])
                    ->orWhere('id', $validated['routerId']);
            })
            ->firstOrFail();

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

    public function render(SubscriptionPricingService $pricing)
    {
        $user = auth()->user();

        return $this->view([
            'subscription' => $user->activeSubscription(),
            'history' => $user->subscriptions()->latest()->limit(10)->get(),
            'requiresSubscription' => $user->requiresSubscription(),
            'pending' => $user->subscriptions()->where('status', 'pending')->exists(),
            'plans' => $plans = $pricing->options(),
            'currency' => $plans[0]['currency'] ?? 'NGN',
            'selectedPlan' => collect($plans)->firstWhere('value', $this->type) ?? $plans[0] ?? null,
            'routers' => Router::query()->visibleTo($user, false)->orderBy('name')->get(),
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
            @if ($subscription)
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-semibold text-slate-900">Active subscription</p>
                        <p class="mt-1 text-sm text-slate-600">
                            {{ $subscription->typeLabel() }} · Expires {{ $subscription->expires_at->format('Y-m-d') }}
                            ({{ $subscription->daysRemaining() }} days remaining)
                        </p>
                    </div>
                    <span class="mm-badge bg-emerald-50 text-emerald-700 ring-emerald-600/20">Active</span>
                </div>
            @else
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-semibold text-slate-900">No active subscription</p>
                        <p class="mt-1 text-sm text-slate-600">Request a renewal to regain access to the platform.</p>
                    </div>
                    <div class="w-full max-w-xs space-y-2">
                        <label class="mm-label" for="subscription-router">Router</label>
                        <select id="subscription-router" wire:model="routerId" class="mm-input" @disabled($pending || $routers->isEmpty())>
                            @forelse ($routers as $routerOption)
                                <option value="{{ $routerOption->public_id }}">{{ $routerOption->name }}</option>
                            @empty
                                <option value="">No router assigned to your account</option>
                            @endforelse
                        </select>
                        @error('routerId') <p class="mm-error">{{ $message }}</p> @enderror

                        <label class="mm-label" for="subscription-type">Plan</label>
                        <select id="subscription-type" wire:model="type" class="mm-input" @disabled($pending)>
                            @foreach ($plans as $option)
                                <option value="{{ $option['value'] }}">
                                    {{ $option['label'] }} · {{ $option['currency'] }} {{ number_format($option['price'], 2) }} / {{ $option['days'] }} days
                                </option>
                            @endforeach
                        </select>
                        @error('type') <p class="mm-error">{{ $message }}</p> @enderror
                        @if ($selectedPlan)
                            <p class="text-xs text-slate-500">
                                Selected price:
                                <span class="font-semibold text-slate-700">
                                    {{ $selectedPlan['currency'] }} {{ number_format($selectedPlan['price'], 2) }}
                                </span>
                                for {{ $selectedPlan['days'] }} days
                            </p>
                        @endif
                        <button wire:click="request" class="mm-btn-primary" @disabled($pending || $routers->isEmpty())>
                            {{ $pending ? 'Request pending' : 'Request renewal' }}
                        </button>
                    </div>
                </div>
            @endif
        </div>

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
