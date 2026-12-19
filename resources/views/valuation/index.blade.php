@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Stock valuation | SanCore POS')
@section('content')
@php $q = fn (int $value) => Money::quantity(App\Domain\Pricing\Services\ExactMath::formatQuantity($value)); @endphp
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Stock & supply</p><h1 class="app-page-title">Stock valuation</h1><p class="app-page-description">FIFO value as of any date, rebuilt from receipts, dispatches, adjustments, returns and cost finalisations.</p></div>@can('inventory.view')<a href="{{ route('inventory.index') }}" class="app-button-secondary">View quantities</a>@endcan</header>
    @include('valuation.partials.nav')
    <section class="app-panel p-4"><form method="GET" action="{{ route('valuation.index') }}" class="flex flex-wrap items-end gap-3">
        <label class="app-label min-w-64">Location<select name="location_id" class="app-input"><option value="">All my locations</option>@foreach($locations as $choice)<option value="{{ $choice->id }}" @selected($location?->id === $choice->id)>{{ $choice->name }}</option>@endforeach</select></label>
        <label class="app-label">As of<input type="date" name="as_of" value="{{ $asOf }}" class="app-input"></label>
        <button class="app-button-secondary">Show valuation</button></form></section>
    <section>
        <div class="mb-4"><h2 class="app-section-title">Value by location</h2><p class="app-help">As of {{ $asOf }}</p></div>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @forelse($totals as $total)
                <article class="metric-card"><div class="metric-icon">VA</div><p class="metric-label">{{ $total->location_name }}</p><p class="metric-value">{{ Money::format($total->value_minor) }}</p><p class="metric-note">FIFO inventory value</p></article>
            @empty<div class="app-panel sm:col-span-2 xl:col-span-3"><p class="app-empty">No valued stock at your locations on this date.</p></div>@endforelse
        </div>
    </section>
    <section class="app-panel"><div class="app-panel-header"><div><h2 class="app-section-title">Value by item</h2><p class="app-help">Open an item to see its cost layers.</p></div><span class="app-badge">{{ $rows->count() }} rows</span></div><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Location</th><th>SKU / item</th><th class="text-right">Quantity</th><th class="text-right">Open layers</th><th class="text-right">Value</th><th>Cost status</th></tr></thead><tbody>
        @forelse($rows as $row)<tr><td>{{ $row->location_name }}</td><td><a class="app-link font-bold" href="{{ route('valuation.items.show', ['variant' => $row->item_variant_id, 'location_id' => $row->location_id, 'as_of' => $asOf]) }}">{{ $row->sku }}</a><span class="block text-xs">{{ $row->item_name }}</span></td><td class="text-right">{{ $q($row->quantity) }}</td><td class="text-right">{{ $row->open_layers }}</td><td class="text-right font-semibold">{{ Money::format($row->value_minor) }}</td><td>@if($row->provisional)<x-status-badge status="provisional" label="Includes provisional cost" />@else<x-status-badge status="final" />@endif</td></tr>
        @empty<tr><td colspan="6" class="app-empty">No cost layers on or before this date.</td></tr>@endforelse
    </tbody>@if($rows->isNotEmpty())<tfoot><tr><th colspan="4">Total</th><th class="text-right">{{ Money::format($rows->sum('value_minor')) }}</th><th></th></tr></tfoot>@endif</table></div></section>
</div>
@endsection
