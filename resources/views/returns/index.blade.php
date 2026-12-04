@extends('layouts.app')
@section('title', 'Returns | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Sales</p><h1 class="app-page-title">Returns & exchanges</h1><p class="app-page-description">Review requests, inspect returned goods and control how each customer credit is used.</p></div></header>
    <div class="grid gap-4 sm:grid-cols-3">
        <article class="metric-card"><p class="metric-label">All returns</p><p class="metric-value">{{ $returns->count() }}</p><p class="metric-note">Latest return records</p></article>
        <article class="metric-card"><p class="metric-label">Awaiting review</p><p class="metric-value">{{ $returns->where('status', 'requested')->count() }}</p><p class="metric-note">Require manager approval</p></article>
        <article class="metric-card"><p class="metric-label">Approved</p><p class="metric-value">{{ $returns->where('status', 'approved')->count() }}</p><p class="metric-note">Ready for receiving</p></article>
    </div>
    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">Return register</h2><p class="app-help">Newest requests first</p></div></div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Return</th><th>Status</th><th>Reason</th><th>Requested</th></tr></thead><tbody>
            @forelse($returns as $return)
                <tr><td class="font-bold text-slate-950">{{ $return->number }}</td><td><span class="app-badge">{{ str($return->status)->replace('_', ' ') }}</span></td><td class="max-w-xl">{{ $return->reason }}</td><td>{{ $return->requested_at }}</td></tr>
            @empty<tr><td colspan="4"><div class="app-empty">No customer returns have been requested.</div></td></tr>@endforelse
        </tbody></table></div>
    </section>
</div>
@endsection
