<?php

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::auth')] #[Title('Forgot password')] class extends Component
{
    public string $email = '';

    public bool $sent = false;

    public function sendResetLink(): void
    {
        $this->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        $key = 'password-email:'.Str::lower($this->email).'|'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw ValidationException::withMessages([
                'email' => 'Too many reset requests. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }

        RateLimiter::hit($key, 300);

        Password::sendResetLink(['email' => $this->email]);

        /*
         * Always show the same neutral confirmation. The broker returns a
         * different status for unknown addresses and recently throttled
         * accounts, so surfacing it would let an attacker enumerate users.
         * The component-level limiter above still slows repeated probes.
         */
        $this->sent = true;
    }

    public function render()
    {
        return $this->view()->title('Forgot password');
    }
};
?>

<div>
    <div class="mb-7">
        <p class="text-xs font-bold uppercase tracking-[0.18em] text-brand-600">Account recovery</p>
        <h1 class="mt-2 text-2xl font-bold tracking-tight text-slate-900">Reset your password</h1>
        <p class="mt-2 text-sm leading-6 text-slate-500">Enter the email address attached to your staff account. We will send a time-limited reset link.</p>
    </div>

    @if ($sent)
        @include('partials.alert-modal', [
            'title' => 'Reset link sent',
            'message' => 'If an active account exists for '.$email.', a reset link has been sent. Check your inbox and spam folder.',
            'type' => 'success',
            'open' => true,
            'listen' => false,
        ])

        <a href="{{ route('login') }}" class="mm-btn-secondary mt-6 w-full">Back to sign in</a>
    @else
        <form wire:submit="sendResetLink" class="space-y-5">
            <div>
                <label for="email" class="mm-label">Email address</label>
                <input
                    id="email"
                    type="email"
                    wire:model="email"
                    autocomplete="username"
                    autofocus
                    required
                    class="mm-input"
                    placeholder="you@example.com"
                >
                @error('email') <p class="mm-error">{{ $message }}</p> @enderror
            </div>

            <button type="submit" class="mm-btn-primary w-full" wire:loading.attr="disabled" wire:target="sendResetLink">
                <span wire:loading.remove wire:target="sendResetLink">Send reset link</span>
                <span wire:loading wire:target="sendResetLink">Sending…</span>
            </button>
        </form>

        <div class="mt-6 text-center">
            <a href="{{ route('login') }}" class="text-sm font-semibold text-brand-600 hover:text-brand-700">Return to sign in</a>
        </div>
    @endif
</div>
