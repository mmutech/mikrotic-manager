<?php

use App\Enums\SubscriptionType;
use App\Models\Router;
use App\Models\User;
use App\Services\SubscriptionPricingService;
use App\Services\SubscriptionService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::app')] #[Title('Manage subscription')] class extends Component
{
    public User $user;

    public string $type = SubscriptionType::Monthly->value;

    public string $price = '0';

    public string $currency = 'NGN';

    public string $routerId = '';

    public bool $showDeactivateConfirmation = false;

    public function mount(User $user, SubscriptionPricingService $pricing): void
    {
        $this->authorize('viewAny', User::class);
        $this->user = $user;
        $this->currency = $pricing->currency();
        $this->price = (string) $pricing->priceFor(SubscriptionType::Monthly);
        $this->routerId = (string) ($this->user->routers()->value('public_id') ?? Router::query()->visibleTo(auth()->user(), false)->value('public_id') ?? '');
    }

    public function updatedType(SubscriptionPricingService $pricing): void
    {
        $this->price = (string) $pricing->priceFor(SubscriptionType::from($this->type));
    }

    public function activate(SubscriptionService $service): void
    {
        $this->authorize('viewAny', User::class);
        $validated = $this->validate([
            'type' => ['required', Rule::enum(SubscriptionType::class)],
            'routerId' => ['required', 'string', 'max:64'],
        ]);

        $router = $this->resolveRouter($validated['routerId']);
        $subscription = $service->activate($this->user, SubscriptionType::from($validated['type']), router: $router);

        session()->flash('status', 'Subscription for '.$router->name.' activated until '.$subscription->expires_at->format('Y-m-d').'.');
        $this->redirectRoute('subscriptions.manage', navigate: true);
    }

    public function approvePending(int $subscriptionId, SubscriptionService $service): void
    {
        $this->authorize('viewAny', User::class);

        $pending = $this->user->subscriptions()
            ->whereKey($subscriptionId)
            ->where('status', 'pending')
            ->firstOrFail();

        // Mirror the API approval path: the server-selected plan price is
        // applied when the request is approved, not a client-supplied amount.
        $router = $pending->router ?? $this->resolveRouter($this->routerId);
        $service->activate($this->user, $pending->type, router: $router);

        session()->flash('status', 'Requested '.$pending->typeLabel().' subscription activated for '.$router->name.'.');
        $this->redirectRoute('subscriptions.manage', navigate: true);
    }

    public function rejectPending(int $subscriptionId, SubscriptionService $service): void
    {
        $this->authorize('viewAny', User::class);

        $pending = $this->user->subscriptions()
            ->whereKey($subscriptionId)
            ->where('status', 'pending')
            ->firstOrFail();

        $service->rejectRequest($pending);

        session()->flash('status', 'Subscription request rejected.');
        $this->redirectRoute('subscriptions.manage', navigate: true);
    }

    public function deactivate(SubscriptionService $service): void
    {
        $this->authorize('viewAny', User::class);
        $validated = $this->validate([
            'routerId' => ['required', 'string', 'max:64'],
        ]);

        $router = $this->resolveRouter($validated['routerId']);
        $service->deactivate($this->user, $router);
        session()->flash('status', 'Subscription for '.$router->name.' deactivated.');
        $this->redirectRoute('subscriptions.manage', navigate: true);
    }

    public function openDeactivateConfirmation(): void
    {
        $this->authorize('viewAny', User::class);
        $this->showDeactivateConfirmation = true;
    }

    public function closeDeactivateConfirmation(): void
    {
        $this->showDeactivateConfirmation = false;
    }

    private function resolveRouter(string $identifier): Router
    {
        /** @var User $actor */
        $actor = auth()->user();

        return Router::query()
            ->visibleTo($actor, false)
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
        return $this->view([
            'activeSubscriptions' => $this->user->subscriptions()
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->orderBy('expires_at')
                ->get(),
            'pendingRequests' => $this->user->subscriptions()->where('status', 'pending')->latest()->get(),
            'history' => $this->user->subscriptions()->latest()->limit(20)->get(),
            'plans' => $pricing->options(),
            'currency' => $this->currency,
            'routers' => Router::query()->visibleTo(auth()->user(), false)->orderBy('name')->get(),
        ])->title('Manage subscription');
    }
};
?>

<div class="mx-auto space-y-6">
    <div>
        <a href="{{ route('subscriptions.manage') }}" class="text-sm font-semibold text-slate-500 hover:text-slate-700">← Back to subscriptions</a>
        <h1 class="mt-3 text-2xl font-bold tracking-tight text-slate-900">{{ $user->name }}</h1>
        <p class="text-sm text-slate-500">{{ $user->email }}</p>
    </div>

    <div class="mm-card p-6">
        <p class="text-sm font-semibold text-slate-900">Active subscriptions by router</p>
        @forelse ($activeSubscriptions as $active)
            <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3">
                <div>
                    <p class="text-sm font-semibold text-slate-900">{{ $active->router?->name ?? 'No router' }}</p>
                    <p class="mt-0.5 text-xs text-slate-500">
                        {{ $active->typeLabel() }} · Active until {{ $active->expires_at->format('Y-m-d') }} ·
                        {{ $active->daysRemaining() }} days remaining ·
                        {{ $active->currency }} {{ number_format($active->amount, 2) }}
                    </p>
                </div>
                <span class="mm-badge bg-emerald-50 text-emerald-700 ring-emerald-600/20">Active</span>
            </div>
        @empty
            <p class="mt-3 text-sm text-slate-600">No active subscription.</p>
        @endforelse
        @if ($activeSubscriptions->isNotEmpty())
            <button wire:click="openDeactivateConfirmation" class="mm-btn-danger mt-4">Deactivate selected router</button>
        @endif
    </div>

    @if ($showDeactivateConfirmation)
        <div class="fixed inset-0 z-[60] flex items-end justify-center bg-slate-950/60 p-0 backdrop-blur-sm sm:items-center sm:p-6" role="dialog" aria-modal="true" aria-labelledby="deactivate-subscription-title">
            <button type="button" class="absolute inset-0 h-full w-full cursor-default" wire:click="closeDeactivateConfirmation" aria-label="Cancel deactivation"></button>
            <div class="relative z-10 w-full rounded-t-3xl bg-white p-5 shadow-2xl sm:max-w-lg sm:rounded-3xl sm:p-6">
                <h2 id="deactivate-subscription-title" class="text-lg font-semibold text-slate-900">Deactivate this router's subscription?</h2>
                <p class="mt-3 text-sm leading-6 text-slate-600">Only the active subscription for the router selected below will stop. Other routers stay active.</p>
                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" wire:click="closeDeactivateConfirmation" class="mm-btn-secondary">Cancel</button>
                    <button type="button" wire:click="deactivate" wire:loading.attr="disabled" class="mm-btn-danger">Deactivate</button>
                </div>
            </div>
        </div>
    @endif

    <form wire:submit="activate" class="mm-card space-y-5 p-6">
        <div>
            <h2 class="text-lg font-semibold text-slate-900">Activate / Extend</h2>
            <p class="mt-1 text-sm text-slate-500">Review the plan this user requested, then activate or reject it.</p>
        </div>

        @if ($pendingRequests->isNotEmpty())
            <div class="rounded-xl border border-amber-300 bg-amber-50 p-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold text-amber-950">Requested by {{ $user->name }}</h3>
                        <p class="mt-0.5 text-xs text-amber-800">The price below is the server-selected price for the requested plan.</p>
                    </div>
                    <span class="mm-badge bg-amber-100 text-amber-800 ring-amber-600/20">Pending</span>
                </div>
                <div class="mt-4 space-y-3">
                    @foreach ($pendingRequests as $pending)
                        <div class="flex flex-col gap-3 rounded-lg border border-amber-200 bg-white p-3 sm:flex-row sm:items-center sm:justify-between">
                            <div class="text-sm">
                                <p class="font-semibold text-slate-900">{{ $pending->typeLabel() }} · {{ $pending->durationDays() }} days</p>
                                <p class="mt-0.5 text-xs text-slate-500">
                                    {{ $pending->router?->name ?? 'No router' }} ·
                                    {{ $pending->currency }} {{ number_format((float) $pending->amount, 2) }} ·
                                    requested {{ $pending->created_at->format('Y-m-d') }}
                                </p>
                            </div>
                            <div class="flex shrink-0 gap-2">
                                <button type="button" wire:click="approvePending({{ $pending->getKey() }})" wire:loading.attr="disabled" class="mm-btn-primary">
                                    Activate requested plan
                                </button>
                                <button type="button" wire:click="rejectPending({{ $pending->getKey() }})" wire:loading.attr="disabled" class="mm-btn-secondary">
                                    Reject request
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @else
            <p class="rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-600">No pending request from this user.</p>
        @endif

        <div>
            <h3 class="text-sm font-semibold text-slate-900">Manual activation</h3>
            <p class="mt-0.5 text-xs text-slate-500">Use this when no request is pending or an administrator needs to set a different plan.</p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="mm-label">Router</label>
                <select wire:model="routerId" class="mm-input">
                    @forelse ($routers as $routerOption)
                        <option value="{{ $routerOption->public_id }}">{{ $routerOption->name }}</option>
                    @empty
                        <option value="">No routers available</option>
                    @endforelse
                </select>
                @error('routerId') <p class="mm-error">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="mm-label">Plan</label>
                <select wire:model="type" class="mm-input">
                    @foreach ($plans as $option)
                        <option value="{{ $option['value'] }}">{{ $option['label'] }} · {{ $option['days'] }} days</option>
                    @endforeach
                </select>
                @error('type') <p class="mm-error">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="mm-label">Price ({{ $currency }})</label>
                <input type="text" class="mm-input bg-slate-50" value="{{ number_format((float) $price, 2) }}" readonly>
                <p class="mt-1 text-xs text-slate-500">Update prices from the subscription management page.</p>
            </div>
        </div>
        <div class="flex justify-end gap-3">
            <a href="{{ route('subscriptions.manage') }}" class="mm-btn-secondary">Cancel</a>
            <button type="submit" class="mm-btn-primary">Activate</button>
        </div>
    </form>

    <div class="mm-card overflow-hidden">
        <div class="border-b border-slate-200 px-6 py-4"><h2 class="text-lg font-semibold text-slate-900">History</h2></div>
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
                    @php
                        $statusBadge = match ($row->status) {
                            'active', 'approved' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
                            'pending' => 'bg-amber-50 text-amber-800 ring-amber-600/20',
                            'rejected' => 'bg-red-50 text-red-700 ring-red-600/20',
                            default => 'bg-slate-100 text-slate-600 ring-slate-500/20',
                        };
                    @endphp
                    <tr>
                        <td class="mm-td">{{ $row->typeLabel() }}</td>
                        <td class="mm-td">{{ $row->router?->name ?? '—' }}</td>
                        <td class="mm-td">{{ $row->durationDays() }} days</td>
                        <td class="mm-td">{{ $row->currency }} {{ number_format($row->amount, 2) }}</td>
                        <td class="mm-td"><span class="mm-badge {{ $statusBadge }}">{{ ucfirst($row->status) }}</span></td>
                        <td class="mm-td text-xs">{{ $row->starts_at?->format('Y-m-d') ?? '—' }}</td>
                        <td class="mm-td text-xs">{{ $row->expires_at?->format('Y-m-d') ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="mm-td text-center text-slate-500">No subscriptions yet</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
