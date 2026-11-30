<?php

use App\Models\Plan;
use App\Models\Router;
use App\Models\Voucher;
use App\Services\Vouchers\VoucherGenerationService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::app')] #[Title('Generate vouchers')] class extends Component
{
    public string $router_id = '';

    public string $plan_id = '';

    public int $quantity = 10;

    public string $prefix = '';

    public function mount(): void
    {
        $this->authorize('generate', Voucher::class);
    }

    public function updatedRouterId(): void
    {
        if (
            $this->plan_id !== ''
            && ! Plan::query()
                ->whereKey($this->plan_id)
                ->where('router_id', $this->router_id)
                ->exists()
        ) {
            $this->plan_id = '';
        }

        $this->resetErrorBag(['router_id', 'plan_id']);
    }

    public function updatedPlanId(): void
    {
        $this->resetErrorBag('plan_id');
    }

    public function generate(VoucherGenerationService $generation): void
    {
        $this->authorize('generate', Voucher::class);

        $user = auth()->user();
        $routerIds = Router::query()->visibleTo($user)->pluck('routers.id')->all();

        $validated = $this->validate([
            'router_id' => ['required', 'integer', Rule::in($routerIds)],
            'plan_id' => ['required', 'exists:plans,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'prefix' => ['nullable', 'string', 'max:10', 'alpha_num'],
        ]);

        try {
            $vouchers = $generation->generate($user, $validated, source: 'web');
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, $messages[0] ?? 'Invalid value.');
            }

            return;
        }

        session()->flash('status', "Generated {$vouchers->count()} voucher(s).");
        $this->redirectRoute('vouchers.index', navigate: true);
    }

    public function render()
    {
        $user = auth()->user();
        $visibleRouterIds = Router::query()->visibleTo($user)->pluck('routers.id');

        $routers = Router::query()->visibleTo($user)->orderBy('name')->get();
        $plans = Plan::query()
            ->with('profileMappings')
            ->where('is_active', true)
            ->whereIn('router_id', $visibleRouterIds);

        if ($this->router_id !== '' && $visibleRouterIds->contains((int) $this->router_id)) {
            $plans->where('router_id', $this->router_id);
        }

        $plans = $plans->orderBy('name')->get();

        return $this->view([
            'routers' => $routers,
            'plans' => $plans,
        ])->title('Generate vouchers');
    }
};
?>

<div class="mx-auto space-y-6">
    <div>
        <a href="{{ route('vouchers.index') }}" class="text-sm font-semibold text-slate-500 hover:text-slate-700">← Back to vouchers</a>
        <h1 class="mt-3 text-2xl font-bold tracking-tight text-slate-900">Generate Vouchers</h1>
        <p class="mt-1 text-sm text-slate-500">Vouchers are created as Pending and become Available after provisioning succeeds.</p>
    </div>

    <form wire:submit="generate" class="mm-card space-y-5 p-6">
        <div>
            <label class="mm-label">Router *</label>
            <select wire:model.live="router_id" class="mm-input">
                <option value="">Select router</option>
                @foreach ($routers as $r)
                    <option value="{{ $r->id }}">{{ $r->name }} ({{ $r->host }})</option>
                @endforeach
            </select>
            @error('router_id') <p class="mm-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="mm-label">Plan *</label>
            <select wire:model.live="plan_id" class="mm-input">
                <option value="">Select plan</option>
                @foreach ($plans as $p)
                    <option value="{{ $p->id }}">
                        {{ $p->name }} - {{ $p->currency }} {{ $p->price }}
                        ({{ $p->profileMappings->first()?->hotspot_profile ?? 'profile not mapped' }})
                    </option>
                @endforeach
            </select>
            @error('plan_id') <p class="mm-error">{{ $message }}</p> @enderror
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="mm-label">Quantity *</label>
                <input type="number" wire:model="quantity" class="mm-input" min="1" max="100">
                @error('quantity') <p class="mm-error">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="mm-label">Username prefix</label>
                <input type="text" wire:model="prefix" class="mm-input" placeholder="e.g., ACC">
                @error('prefix') <p class="mm-error">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="flex justify-end gap-3">
            <a href="{{ route('vouchers.index') }}" class="mm-btn-secondary">Cancel</a>
            <button type="submit" class="mm-btn-primary">Generate vouchers</button>
        </div>
    </form>
</div>
