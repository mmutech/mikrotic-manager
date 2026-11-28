<?php

use App\Services\Payments\SubscriptionPaymentService;
use App\Models\Subscription;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::app')] #[Title('Subscription payment')] class extends Component
{
    public Subscription $subscription;

    public function mount(Subscription $subscription): void
    {
        abort_unless($subscription->user_id === auth()->id(), 403);

        $this->subscription = $subscription->load(['router', 'user']);
    }

    public function pay(SubscriptionPaymentService $payments): void
    {
        abort_unless($this->subscription->user_id === auth()->id(), 403);

        if ($this->subscription->status !== 'pending') {
            return;
        }

        try {
            $result = $payments->initialize($this->subscription);
        } catch (\Throwable $exception) {
            $this->dispatch('app-alert', title: 'Payment unavailable', message: $exception->getMessage(), type: 'error');

            return;
        }

        $this->redirect($result['authorization_url']);
    }

    public function render()
    {
        return $this->view([
            'router' => $this->subscription->router,
            'payment' => $this->subscription->transactions()->latest()->first(),
        ])->title('Subscription payment');
    }
};
?>

<div class="mx-auto max-w-3xl space-y-6">
    <div>
        <a href="{{ route('subscriptions.index') }}" class="text-sm font-semibold text-slate-500 hover:text-slate-700">← Back to subscription</a>
        <h1 class="mt-3 text-2xl font-bold tracking-tight text-slate-900">Complete your subscription payment</h1>
        <p class="mt-1 text-sm text-slate-500">Pay securely with Paystack to activate this subscription automatically.</p>
    </div>

    <div class="mm-card p-6">
        @if ($subscription->status === 'active')
            <div class="rounded-xl bg-emerald-50 p-4 text-sm text-emerald-800 ring-1 ring-emerald-600/20">
                <p class="font-semibold">Payment complete</p>
                <p class="mt-1">This subscription is active until {{ $subscription->expires_at?->format('Y-m-d') }}.</p>
            </div>
        @elseif ($subscription->status === 'rejected')
            <div class="rounded-xl bg-red-50 p-4 text-sm text-red-700 ring-1 ring-red-600/20">
                <p class="font-semibold">This request was rejected</p>
                <p class="mt-1">Return to the subscription page and submit a new request.</p>
            </div>
        @elseif ($subscription->status !== 'pending')
            <div class="rounded-xl bg-slate-50 p-4 text-sm text-slate-700 ring-1 ring-slate-500/20">
                <p class="font-semibold">Payment is no longer required</p>
                <p class="mt-1">This request is now {{ strtolower(str_replace('_', ' ', (string) $subscription->status)) }}. Return to the subscription page to review it.</p>
            </div>
        @else
            <dl class="divide-y divide-slate-100">
                <div class="flex items-center justify-between gap-4 py-3">
                    <dt class="text-sm text-slate-500">Plan</dt>
                    <dd class="text-sm font-semibold text-slate-900">{{ $subscription->typeLabel() }}</dd>
                </div>
                <div class="flex items-center justify-between gap-4 py-3">
                    <dt class="text-sm text-slate-500">Duration</dt>
                    <dd class="text-sm font-semibold text-slate-900">{{ $subscription->durationDays() }} days</dd>
                </div>
                <div class="flex items-center justify-between gap-4 py-3">
                    <dt class="text-sm text-slate-500">Router</dt>
                    <dd class="text-sm font-semibold text-slate-900">{{ $router?->name ?? 'No router' }}</dd>
                </div>
                <div class="flex items-center justify-between gap-4 py-3">
                    <dt class="text-sm text-slate-500">Amount</dt>
                    <dd class="text-lg font-bold text-slate-900">{{ $subscription->currency }} {{ number_format((float) $subscription->amount, 2) }}</dd>
                </div>
                <div class="flex items-center justify-between gap-4 py-3">
                    <dt class="text-sm text-slate-500">Status</dt>
                    <dd><span class="mm-badge bg-amber-50 text-amber-800 ring-amber-600/20">Awaiting payment</span></dd>
                </div>
            </dl>

            @if ($payment && ($payment->metadata['authorization_url'] ?? null))
                <p class="mt-4 text-xs text-slate-500">Checkout reference: <span class="font-mono">{{ $payment->reference }}</span></p>
            @endif

            <button type="button" wire:click="pay" wire:loading.attr="disabled" class="mm-btn-primary mt-6 w-full justify-center">
                <span wire:loading.remove wire:target="pay">Pay {{ $subscription->currency }} {{ number_format((float) $subscription->amount, 2) }} with Paystack</span>
                <span wire:loading wire:target="pay">Opening secure checkout…</span>
            </button>
        @endif
    </div>
</div>
