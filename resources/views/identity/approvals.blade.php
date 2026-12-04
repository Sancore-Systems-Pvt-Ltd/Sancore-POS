@extends('layouts.app')

@section('title', 'Exception approvals | SanCore POS')

@section('content')
<div class="app-page max-w-6xl space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Controls</p><h1 class="app-page-title">Exception approvals</h1><p class="app-page-description">Request and review time-limited authority for protected actions.</p></div>
    </header>

    @if ($canRequest)
        <section class="app-panel p-6">
            <p class="app-eyebrow">New request</p><h2 class="app-section-title">Request approval</h2>
            <form method="POST" action="{{ route('approvals.store') }}" class="mt-4 grid gap-4 md:grid-cols-2">
                @csrf
                <label>Protected action
                    <select name="permission" required class="app-input">
                        @foreach ($permissions as $permission)<option value="{{ $permission->code }}">{{ $permission->name }}</option>@endforeach
                    </select>
                </label>
                <label>Register (when applicable)
                    <select name="register_id" class="app-input">
                        <option value="">No register</option>
                        @foreach ($registers as $register)<option value="{{ $register->id }}">{{ $register->name }}</option>@endforeach
                    </select>
                </label>
                <label>Exact amount in minor units
                    <input type="number" name="amount_minor" min="0" class="app-input">
                </label>
                <label>Business reason
                    <textarea name="reason" required maxlength="1000" class="app-input"></textarea>
                </label>
                <button class="app-button-primary md:col-span-2">Request approval</button>
            </form>
        </section>
    @endif

    <section class="app-panel p-6">
        <p class="app-eyebrow">Queue</p><h2 class="app-section-title">Requests</h2>
        <div class="mt-4 space-y-4">
            @forelse ($approvals as $approval)
                <article class="rounded-xl border border-slate-200 p-4">
                    <p><strong>{{ $approval->permission->name }}</strong> — {{ $approval->status }}</p>
                    <p>Requester: {{ $approval->requester->name }} | Amount: {{ $approval->amount_minor ?? 'not specified' }}</p>
                    <p>Reason: {{ $approval->reason }}</p>
                    @if ($canDecide && $approval->status === 'pending')
                        <form method="POST" action="{{ route('approvals.decide', $approval) }}" class="mt-3 flex gap-3">
                            @csrf @method('PATCH')
                            <button name="decision" value="approved" class="underline">Approve for 30 minutes</button>
                            <button name="decision" value="rejected" class="underline">Reject</button>
                        </form>
                    @endif
                </article>
            @empty
                <p>No approval requests.</p>
            @endforelse
        </div>
    </section>
</div>
@endsection
