<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::app')] #[Title('Notifications')] class extends Component
{
    use WithPagination;

    #[Url(as: 'filter', except: 'all')]
    public string $filter = 'all';

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    public function markRead(string $id): void
    {
        $notification = auth()->user()->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();
    }

    public function markAllRead(): void
    {
        auth()->user()->unreadNotifications()->update(['read_at' => now()]);

        $this->dispatch('app-alert', title: 'Notifications updated', message: 'All notifications are now marked as read.', type: 'success');
    }

    public function render()
    {
        $user = auth()->user();

        $query = $user->notifications()->latest();

        if ($this->filter === 'unread') {
            $query->whereNull('read_at');
        }

        $notifications = $query->paginate(10);

        $notifications->setCollection($notifications->getCollection()->map(function ($notification): array {
            /** @var array<string, mixed> $data */
            $data = is_array($notification->data) ? $notification->data : [];

            return [
                'id' => $notification->id,
                'title' => $data['title'] ?? 'Notification',
                'body' => $data['body'] ?? '',
                'kind' => $data['kind'] ?? 'general',
                'created_at' => $notification->created_at,
                'is_read' => $notification->read_at !== null,
                'destination' => $this->destinationFor($data),
            ];
        }));

        return $this->view([
            'notifications' => $notifications,
            'unread' => $user->unreadNotifications()->count(),
        ])->title('Notifications');
    }

    /** @param array<string, mixed> $data */
    private function destinationFor(array $data): ?string
    {
        $screen = $data['screen'] ?? null;

        if (! is_string($screen)) {
            return null;
        }

        return match ($screen) {
            'subscription' => route('subscriptions.index'),
            'subscription-requests' => route('subscriptions.manage'),
            'vouchers' => route('vouchers.index'),
            'router-status' => route('routers.index'),
            default => null,
        };
    }
};
?>

<div class="mx-auto max-w-4xl space-y-6">
    <div>
        <p class="text-xs font-bold uppercase tracking-[0.18em] text-brand-600">Account</p>
        <h1 class="mt-2 text-2xl font-bold tracking-tight text-slate-900">Notifications</h1>
        <p class="mt-1 text-sm text-slate-500">Review subscription, voucher, and router alerts from this account.</p>
    </div>

    <section class="mm-card overflow-hidden">
        <div class="flex flex-col gap-3 border-b border-slate-200 p-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
            <div class="inline-flex rounded-xl bg-slate-100 p-1">
                <button
                    type="button"
                    wire:click="$set('filter', 'all')"
                    @class(['rounded-lg px-3 py-1.5 text-sm font-semibold transition', 'bg-white text-slate-900 shadow-sm' => $filter === 'all', 'text-slate-500 hover:text-slate-700' => $filter !== 'all'])
                >
                    All
                </button>
                <button
                    type="button"
                    wire:click="$set('filter', 'unread')"
                    @class(['rounded-lg px-3 py-1.5 text-sm font-semibold transition', 'bg-white text-slate-900 shadow-sm' => $filter === 'unread', 'text-slate-500 hover:text-slate-700' => $filter !== 'unread'])
                >
                    Unread @if ($unread > 0)({{ $unread }})@endif
                </button>
            </div>

            @if ($unread > 0)
                <button type="button" wire:click="markAllRead" class="mm-btn-secondary self-start">Mark all as read</button>
            @endif
        </div>

        @forelse ($notifications as $notification)
            <div @class(['flex gap-3 border-b border-slate-100 px-5 py-4', 'bg-brand-50/40' => ! $notification['is_read']])>
                <span class="mt-2 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-500">
                    @if (! $notification['is_read'])
                        <span class="h-2 w-2 rounded-full bg-brand-600"></span>
                    @else
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7" />
                        </svg>
                    @endif
                </span>

                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="font-semibold text-slate-900">{{ $notification['title'] }}</p>
                        <span class="mm-badge bg-slate-100 text-slate-600 ring-slate-300/40">{{ str_replace('_', ' ', $notification['kind']) }}</span>
                    </div>
                    <p class="mt-1 text-sm leading-6 text-slate-600">{{ $notification['body'] }}</p>
                    <p class="mt-2 text-xs text-slate-400">{{ $notification['created_at']?->diffForHumans() }}</p>
                </div>

                <div class="flex shrink-0 flex-col items-end gap-2">
                    @if ($notification['destination'])
                        <a
                            href="{{ $notification['destination'] }}"
                            wire:click="markRead('{{ $notification['id'] }}')"
                            class="text-sm font-semibold text-brand-600 hover:text-brand-700"
                        >
                            Open
                        </a>
                    @endif
                    @if (! $notification['is_read'])
                        <button type="button" wire:click="markRead('{{ $notification['id'] }}')" class="text-xs font-semibold text-slate-500 hover:text-slate-700">
                            Mark read
                        </button>
                    @endif
                </div>
            </div>
        @empty
            <div class="px-5 py-12 text-center">
                <p class="font-semibold text-slate-900">No notifications yet</p>
                <p class="mt-1 text-sm text-slate-500">Subscription, voucher, and router alerts will appear here.</p>
            </div>
        @endforelse

        @if ($notifications->hasPages())
            <div class="border-t border-slate-200 px-4 py-3">{{ $notifications->links() }}</div>
        @endif
    </section>
</div>
