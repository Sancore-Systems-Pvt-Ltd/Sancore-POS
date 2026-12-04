@extends('layouts.app')
@section('title', 'Stock valuation | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Stock & supply</p><h1 class="app-page-title">Stock valuation</h1><p class="app-page-description">FIFO layers preserve the exact cost of opening stock, receipts, adjustments and customer returns.</p></div>@can('inventory.view')<a href="{{ route('inventory.index') }}" class="app-button-secondary">View quantities</a>@endcan</header>
    <section>
        <div class="mb-4"><h2 class="app-section-title">Value by location</h2><p class="app-help">Remaining cost layers in minor currency units</p></div>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @forelse($locations as $location)
                <article class="metric-card"><div class="metric-icon">VA</div><p class="metric-label">{{ $location->code }}</p><h3 class="mt-2 text-lg font-bold text-slate-950">{{ $location->name }}</h3><p class="metric-value">{{ number_format($location->inventory_value_minor) }}</p><p class="metric-note">Current FIFO inventory value</p></article>
            @empty<div class="app-panel sm:col-span-2 xl:col-span-3"><p class="app-empty">Add an active location to begin inventory valuation.</p></div>@endforelse
        </div>
    </section>
</div>
@endsection
