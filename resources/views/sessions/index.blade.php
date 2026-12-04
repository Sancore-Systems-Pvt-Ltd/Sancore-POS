@extends('layouts.app')
@section('title', 'Cash sessions | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Cash control</p><h1 class="app-page-title">Register sessions</h1><p class="app-page-description">Opening custody, drawer movements, signed counts and manager reconciliation in one timeline.</p></div>@can('pos.view')<a href="{{ route('pos.index') }}" class="app-button-primary">Open counter POS</a>@endcan</header>
    <div class="grid gap-4 sm:grid-cols-3">
        <article class="metric-card"><p class="metric-label">Open</p><p class="metric-value">{{ $sessions->where('status', 'open')->count() }}</p><p class="metric-note">Active register drawers</p></article>
        <article class="metric-card"><p class="metric-label">Awaiting reconciliation</p><p class="metric-value">{{ $sessions->whereIn('status', ['counted', 'closed'])->count() }}</p><p class="metric-note">Counted or closed sessions</p></article>
        <article class="metric-card"><p class="metric-label">Reconciled</p><p class="metric-value">{{ $sessions->where('status', 'reconciled')->count() }}</p><p class="metric-note">Completed handovers</p></article>
    </div>
    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">Session history</h2><p class="app-help">Latest 100 sessions</p></div></div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Session</th><th>Status</th><th>Opened</th><th class="text-right">Opening cash</th><th class="text-right">Variance</th></tr></thead><tbody>
            @forelse($sessions as $session)
                <tr><td class="font-bold text-slate-950">Session #{{ $session->id }}</td><td><span class="app-badge">{{ $session->status }}</span></td><td>{{ $session->opened_at }}</td><td class="text-right">{{ number_format($session->opening_cash_minor / 100, 2) }}</td><td class="text-right font-semibold {{ ($session->variance_minor ?? 0) !== 0 ? 'text-red-700' : 'text-slate-700' }}">{{ $session->variance_minor === null ? '—' : number_format($session->variance_minor / 100, 2) }}</td></tr>
            @empty<tr><td colspan="5"><div class="app-empty">No register sessions have been opened.</div></td></tr>@endforelse
        </tbody></table></div>
    </section>
</div>
@endsection
