@extends('layouts.app')
@section('title', 'Rejected posting | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div>
            <p class="app-eyebrow"><a class="app-link" href="{{ route('notifications.index') }}">Notifications</a></p>
            <h1 class="app-page-title">Rejected posting: {{ str_replace('_', ' ', $conflict->rule_code) }}</h1>
            <p class="app-page-description">Nothing was posted for this request. Check whether the sale or stock movement was entered again or still needs to be, then record what was done.</p>
        </div>
    </header>

    <section class="app-panel p-5">
        <dl class="grid gap-4 sm:grid-cols-3">
            <div><dt class="app-label">When</dt><dd>{{ $conflict->occurred_at }}</dd></div>
            <div><dt class="app-label">User</dt><dd>{{ $conflict->actor_name ?? 'Unknown' }}</dd></div>
            <div><dt class="app-label">Category</dt><dd>{{ ucfirst($conflict->category) }}</dd></div>
            <div><dt class="app-label">Request</dt><dd class="font-mono text-xs">{{ $conflict->method }} {{ $conflict->path }}</dd></div>
            <div><dt class="app-label">Request key</dt><dd class="font-mono text-xs">{{ $conflict->request_key ?? '—' }}</dd></div>
            <div><dt class="app-label">Rule</dt><dd class="font-mono text-xs">{{ $conflict->rule_code }}</dd></div>
            <div class="sm:col-span-3"><dt class="app-label">Message shown to the user</dt><dd>{{ $conflict->message }}</dd></div>
        </dl>
    </section>

    <section class="app-panel p-5" aria-labelledby="resolution-heading">
        <h2 id="resolution-heading" class="app-section-title">Resolution</h2>
        @if($conflict->resolved_at)
            <p class="mt-2"><strong>Resolved</strong> by {{ $conflict->resolver_name ?? 'Unknown' }} at {{ $conflict->resolved_at }}.</p>
            <p class="mt-2 whitespace-pre-line">{{ $conflict->resolution_note }}</p>
        @else
            <form method="POST" action="{{ route('notifications.posting-conflicts.resolve', $conflict->id) }}" class="mt-3 space-y-3">
                @csrf
                <label for="resolution_note" class="app-label">What was done</label>
                <textarea id="resolution_note" name="resolution_note" required minlength="5" maxlength="2000" rows="3" class="app-input"
                    aria-describedby="resolution-help @error('resolution_note') resolution-error @enderror">{{ old('resolution_note') }}</textarea>
                <p id="resolution-help" class="app-help">For example: "Sale re-entered as INV-00123 after stock was moved" or "Duplicate tap, original sale posted".</p>
                @error('resolution_note')<p id="resolution-error" class="app-notice app-notice-error" role="alert">{{ $message }}</p>@enderror
                <button type="submit" class="app-button-primary">Record resolution</button>
            </form>
        @endif
    </section>
</div>
@endsection
