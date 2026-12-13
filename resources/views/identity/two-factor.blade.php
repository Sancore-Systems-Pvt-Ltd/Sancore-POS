@extends('layouts.app')

@section('title', 'Two-factor authentication | SanCore POS')

@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div>
            <p class="app-eyebrow">Security</p>
            <h1 class="app-page-title">Two-factor authentication</h1>
            <p class="app-page-description">Protect administrator and staff accounts with a 6-digit authenticator code (TOTP) and single-use recovery codes.</p>
        </div>
    </header>

    @if (session('status'))
        <div class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-sm text-emerald-950">{{ session('status') }}</div>
    @endif

    @if ($recoveryCodes !== [])
        <section class="app-panel p-5 space-y-2">
            <h2 class="app-section-title">Save your recovery codes</h2>
            <p class="app-help">Each code can be used once if you lose access to your authenticator app.</p>
            <ul class="grid gap-2 font-mono text-sm sm:grid-cols-4">
                @foreach ($recoveryCodes as $code)
                    <li class="rounded-lg border border-slate-200 px-3 py-2">{{ $code }}</li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($enabled)
        <section class="app-panel p-5 space-y-4">
            <div class="flex items-center gap-3">
                <x-status-badge status="active" label="Enabled" />
                <p class="text-sm">Two-factor authentication is active on your account.</p>
            </div>
            <form method="POST" action="{{ route('identity.two-factor.destroy') }}" class="flex flex-wrap items-end gap-3" data-confirm="Disable two-factor authentication on this account?">
                @csrf
                @method('DELETE')
                <label class="app-label">Confirm password<input class="app-input" type="password" name="password" required></label>
                <button class="app-button-secondary" type="submit">Disable 2FA</button>
            </form>
        </section>
    @else
        <section class="app-panel p-5 space-y-4">
            <h2 class="app-section-title">Set up authenticator app</h2>
            <p class="app-help">Add this secret key to your authenticator app, then enter the 6-digit code to confirm.</p>
            <div class="rounded-xl border border-slate-200 p-4 font-mono text-sm">
                <p>Secret: <strong>{{ $secret }}</strong></p>
                <p class="mt-1 break-all text-xs text-slate-500">{{ $uri }}</p>
            </div>
            <form method="POST" action="{{ route('identity.two-factor.enable') }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <label class="app-label">6-digit code<input class="app-input" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required></label>
                <button class="app-button-primary" type="submit">Enable 2FA</button>
            </form>
        </section>
    @endif
</div>
@endsection
