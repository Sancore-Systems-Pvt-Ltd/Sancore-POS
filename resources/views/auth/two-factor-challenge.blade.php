@extends('layouts.app')

@section('title', 'Two-factor challenge | SanCore POS')

@section('content')
<div class="mx-auto max-w-md py-12">
    <section class="app-panel p-6 space-y-4">
        <div>
            <p class="app-eyebrow">Security verification</p>
            <h1 class="app-page-title">Two-factor challenge</h1>
            <p class="app-page-description">Enter the 6-digit code from your authenticator app or a single-use recovery code.</p>
        </div>
        <x-form-errors />
        <form method="POST" action="{{ route('two-factor.verify') }}" class="space-y-4">
            @csrf
            <label class="app-label">
                Authentication or recovery code
                <input class="app-input" type="text" name="code" autofocus required>
            </label>
            <button class="app-button-primary w-full" type="submit">Verify and sign in</button>
        </form>
    </section>
</div>
@endsection
