@extends('layouts.app')
@section('title', 'Cash sessions | SanCore POS')
@use('App\Shared\Support\Money')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Cash control</p><h1 class="app-page-title">Register sessions</h1><p class="app-page-description">Open a drawer with counted cash, record authorised cash movements, count and close, then hand custody to a manager.</p></div>
        @can('pos.view')<a href="{{ route('pos.index') }}" class="app-button-secondary">Open counter POS</a>@endcan
    </header>

    <x-form-errors />

    <div class="grid gap-4 sm:grid-cols-3">
        <article class="metric-card"><p class="metric-label">Open</p><p class="metric-value">{{ $sessions->where('status', 'open')->count() }}</p><p class="metric-note">Drawers currently trading</p></article>
        <article class="metric-card"><p class="metric-label">Closed, awaiting reconciliation</p><p class="metric-value">{{ $sessions->where('status', 'closed')->count() }}</p><p class="metric-note">{{ $sessions->where('status', 'closed')->where('variance_review_required', true)->count() }} need variance review</p></article>
        <article class="metric-card"><p class="metric-label">Reconciled</p><p class="metric-value">{{ $sessions->where('status', 'reconciled')->count() }}</p><p class="metric-note">Custody handed over</p></article>
    </div>

    @if($mine)
        <section class="app-panel border-emerald-200 dark:border-emerald-900">
            <div class="app-panel-header">
                <div><p class="app-eyebrow">Your drawer</p><h2 class="app-section-title">Session #{{ $mine->id }} on {{ $mine->register_name }}</h2><p class="app-help">Opened {{ $mine->opened_at }} with {{ Money::format($mine->opening_cash_minor) }}. You can sell on this session until you count and close it under Manage drawer; a new session can be opened after that.</p></div>
                <a href="{{ route('sessions.show', $mine->id) }}" class="app-button-primary">Manage drawer</a>
            </div>
        </section>
    @elseif($canOpen)
        <section class="app-panel" aria-labelledby="open-session-title">
            <div class="app-panel-header"><div><p class="app-eyebrow">Start of day</p><h2 id="open-session-title" class="app-section-title">Open a register session</h2><p class="app-help">Count the float in the drawer and enter the exact amount. One session can be open per register.</p></div></div>
            @if($openRegisters->isEmpty())
                <div class="app-empty">No assigned register is available. Every assigned register already has an open session, or ask a manager to assign you to a register.</div>
            @else
                <form method="POST" action="{{ route('sessions.open') }}" class="app-panel-body app-form-grid">
                    @csrf
                    <div>
                        <label class="app-label" for="register_id">Register <span aria-hidden="true">*</span></label>
                        <select id="register_id" name="register_id" required class="app-input" aria-describedby="register-help">
                            @foreach($openRegisters as $register)<option value="{{ $register->id }}" @selected(old('register_id') == $register->id)>{{ $register->name }} ({{ $register->code }})</option>@endforeach
                        </select>
                        <p id="register-help" class="app-help">Only registers assigned to you without an open session are listed.</p>
                        <x-form-errors field="register_id" />
                    </div>
                    <div>
                        <label class="app-label" for="opening_cash">Counted opening cash ({{ Money::currency() }}) <span aria-hidden="true">*</span></label>
                        <input id="opening_cash" name="opening_cash" inputmode="decimal" required value="{{ old('opening_cash') }}" placeholder="5000.00" class="app-input" aria-describedby="opening-help">
                        <p id="opening-help" class="app-help">Enter the cash you physically counted, for example 5000.00.</p>
                        <x-form-errors field="opening_cash_minor" />
                    </div>
                    <div class="md:col-span-2"><button class="app-button-primary">Open session</button></div>
                </form>
            @endif
        </section>
    @endif

    <section class="app-panel">
        <div class="app-panel-header">
            <div><h2 class="app-section-title">Session history</h2><p class="app-help">{{ $supervisor ? 'All registers' : 'Your sessions' }} · latest 100</p></div>
            <form method="GET" class="flex items-end gap-2">
                <label class="app-label">Status
                    <select name="status" class="app-input" onchange="this.form.requestSubmit()">
                        <option value="">All</option>
                        @foreach(['open', 'closed', 'reconciled'] as $status)<option value="{{ $status }}" @selected(request('status') === $status)>{{ ucfirst($status) }}</option>@endforeach
                    </select>
                </label>
                <noscript><button class="app-button-secondary">Filter</button></noscript>
            </form>
        </div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Session</th><th>Register</th><th>Cashier</th><th>Status</th><th>Opened</th><th class="text-right">Opening</th><th class="text-right">Variance</th><th><span class="sr-only">Actions</span></th></tr></thead><tbody>
            @forelse($sessions as $session)
                <tr>
                    <td class="font-bold text-slate-950">#{{ $session->id }}</td>
                    <td>{{ $session->register_name }}</td>
                    <td>{{ $session->cashier_name }}</td>
                    <td><x-status-badge :status="$session->status" />@if($session->variance_review_required && $session->status !== 'reconciled') <x-status-badge status="review_required" label="Variance review" />@endif</td>
                    <td>{{ $session->opened_at }}</td>
                    <td class="text-right">{{ Money::format($session->opening_cash_minor) }}</td>
                    <td class="text-right font-semibold">@if($session->variance_minor === null)—@else{{ Money::format($session->variance_minor) }} <span class="text-xs">{{ $session->variance_minor < 0 ? '(shortage)' : ($session->variance_minor > 0 ? '(excess)' : '(balanced)') }}</span>@endif</td>
                    <td class="text-right"><a class="app-link" href="{{ route('sessions.show', $session->id) }}">View<span class="sr-only"> session {{ $session->id }}</span></a></td>
                </tr>
            @empty<tr><td colspan="8"><div class="app-empty">No register sessions match this view.</div></td></tr>@endforelse
        </tbody></table></div>
    </section>
</div>
@endsection
