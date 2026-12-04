@extends('layouts.app')
@section('title', 'Inventory | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Stock & supply</p><h1 class="app-page-title">Inventory control</h1><p class="app-page-description">On-hand, committed and available stock are kept separate for {{ $location?->name ?? 'your active location' }}.</p></div>@can('catalogue.view')<a href="{{ route('catalogue.index') }}" class="app-button-secondary">Open catalogue</a>@endcan</header>
    <div class="grid gap-4 sm:grid-cols-3">
        <article class="metric-card"><p class="metric-label">Active SKUs</p><p class="metric-value">{{ $balances->count() }}</p><p class="metric-note">Visible at this location</p></article>
        <article class="metric-card"><p class="metric-label">Units on hand</p><p class="metric-value">{{ number_format($balances->sum(fn ($row) => (float) $row->on_hand), 2) }}</p><p class="metric-note">Physical sellable stock</p></article>
        <article class="metric-card"><p class="metric-label">Units reserved</p><p class="metric-value">{{ number_format($balances->sum(fn ($row) => (float) $row->reserved), 2) }}</p><p class="metric-note">Committed to sales orders</p></article>
    </div>
    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">Stock position</h2><p class="app-help">{{ $location?->name ?? 'No active location configured' }}</p></div><span class="app-badge">{{ $balances->count() }} SKUs</span></div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>SKU</th><th>Item</th><th class="text-right">On hand</th><th class="text-right">Reserved</th><th class="text-right">Available</th></tr></thead><tbody>
            @forelse($balances as $row)
                <tr><td class="font-bold text-slate-950">{{ $row->sku }}</td><td>{{ $row->name }}</td><td class="text-right">{{ $row->on_hand }}</td><td class="text-right">{{ $row->reserved }}</td><td class="text-right font-bold text-slate-950">{{ $row->available }}</td></tr>
            @empty<tr><td colspan="5"><div class="app-empty">No active stock items are available for this location.</div></td></tr>@endforelse
        </tbody></table></div>
    </section>
</div>
@endsection
