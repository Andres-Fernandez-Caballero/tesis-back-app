<?php

use App\Events\RegisterTherapistProcessed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Container\Attributes\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log as FacadesLog;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Volt\Component;

new #[Layout('components.layouts.auth')] class extends Component {
    #[Validate('required|string|email')]
    public string $email = '';

    #[Validate('required|string')]
    public string $password = '';

    public bool $remember = false;

    /**
     * Handle an incoming authentication request.
     */
    public function login(): void
    {
        $this->validate();

        $this->ensureIsNotRateLimited();

        if (! Auth::attempt(['email' => $this->email, 'password' => $this->password], $this->remember)) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        // CU002: los paneles son para admin, locales y masajistas. Un cliente (usa la app) o un
        // usuario bloqueado no entra: se lo frena acá con un mensaje en vez de un 403 sin explicación.
        $user = Auth::user();
        $puedeEntrar = $user->canAccessPanel(\Filament\Facades\Filament::getPanel('admin'))
            || $user->canAccessPanel(\Filament\Facades\Filament::getPanel('app'));

        if (! $puedeEntrar) {
            Auth::guard('web')->logout();
            Session::invalidate();
            Session::regenerateToken();

            throw ValidationException::withMessages([
                'email' => $user->state instanceof \App\Models\Users\States\BannedUserState
                    ? 'Tu cuenta está bloqueada. Escribinos si creés que es un error.'
                    : 'Esta cuenta es de cliente: ingresá desde la app BodyFix en tu celular.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        Session::regenerate();

        if (Auth::user())
            event(new RegisterTherapistProcessed(Auth::user()));
        else FacadesLog::info("no usuario");

        if (Auth::user()->canAccessAdminPanel())
            redirect()->route('filament.admin.pages.dashboard');
        else
            redirect()->route('filament.app.pages.dashboard');
    }

    /**
     * Ensure the authentication request is not rate limited.
     */
    protected function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout(request()));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the authentication rate limiting throttle key.
     */
    protected function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->email) . '|' . request()->ip());
    }
}; ?>

<div class="flex flex-col gap-6">

    <!-- Cabecera con toggle a la derecha -->
    <div class="flex justify-between items-center">
        <x-auth-header
            :title="__('Log in to your account')"
            :description="__('Enter your email and password below to log in')" />
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="text-center" :status="session('status')" />

    <form wire:submit="login" class="flex flex-col gap-6">
        <!-- Email Address -->
        <flux:input
            wire:model="email"
            :label="__('Email address')"
            type="email"
            required
            autofocus
            autocomplete="email"
            placeholder="email@example.com" />

        <!-- Password -->
        <div class="relative">
            <flux:input
                wire:model="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="current-password"
                :placeholder="__('Password')" />

            @if (Route::has('password.request'))
            <flux:link class="absolute right-0 top-0 text-sm" :href="route('password.request')" wire:navigate>
                {{ __('Forgot your password?') }}
            </flux:link>
            @endif
        </div>

        <!-- Remember Me -->
        <flux:checkbox wire:model="remember" :label="__('Remember me')" />

        <div class="flex items-center justify-end">
            <flux:button variant="primary" type="submit" class="w-full">{{ __('Log in') }}</flux:button>
        </div>
    </form>
</div>