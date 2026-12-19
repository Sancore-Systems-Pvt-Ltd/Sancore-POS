@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', ucfirst($record->layer_type).' layer #'.$record->id.' | SanCore POS')
@section('content')
@php $q = fn ($value) => Money::quantity(is_int($value) ? App\Domain\Pricing\Services\ExactMath::formatQuantity($value) : $value); @endphp
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow"><a class="app-link" href="{{ route('valuation.items.show', ['variant' => $record->item_variant_id, 'location_id' => $record->location_id]) }}">{{ $record->sku }} valuation</a></p><h1 class="app-page-title">{{ ucfirst($record->layer_type) }} cost layer #{{ $record->id }}</h1><p class="app-page-description">{{ $record->sku }} - {{ $record->item_name }} at {{ $record->location_name }}, effective {{ $record->effective_date }}.</p></div>
        <div>@if(($record->reversed_at ?? null) !== null)<x-status-badge status="reversed" />@elseif($record->layer_type === 'receipt' && $record->provisional)<x-status-badge status="provisional" />@else<x-status-badge status="final" />@endif</div></header>
    @include('valuation.partials.nav')
    @if(session('status'))<p class="app-notice app-notice-success">{{ session('status') }}</p>@endif<x-form-errors />
    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <article class="metric-card"><p class="metric-label">Received</p><p class="metric-value">{{ $q($record->received_quantity) }}</p></article>
        <article class="metric-card"><p class="metric-label">Consumed (net)</p><p class="metric-value">{{ $q($consumed) }}</p></article>
        <article class="metric-card"><p class="metric-label">Remaining</p><p class="metric-value">{{ $q($record->remaining_quantity) }}</p></article>
        <article class="metric-card"><p class="metric-label">Unit cost</p><p class="metric-value">{{ Money::format($record->unit_cost_minor) }}</p><p class="metric-note">Remaining value {{ Money::format(App\Domain\Pricing\Services\ExactMath::multiplyDivideHalfUp(App\Domain\Pricing\Services\ExactMath::parseQuantity((string) $record->remaining_quantity), (int) $record->unit_cost_minor, App\Domain\Pricing\Services\ExactMath::QUANTITY_SCALE)) }}</p></article>
    </section>
    <section class="app-panel p-4"><h2 class="app-section-title">Source document</h2><p class="mt-2">
        @if($record->layer_type === 'receipt' && $source)Goods receipt <span class="font-semibold">{{ $source->number ?? '#'.$source->id }}</span> dated {{ $source->date }}
        @elseif($record->layer_type === 'adjustment' && $source)Stock adjustment <span class="font-semibold">{{ $source->number }}</span> - {{ $source->reason }}
        @elseif($source)Opening stock record #{{ $source->id }} at inventory start {{ $source->date }}
        @else<span class="app-empty">Source unavailable.</span>@endif</p></section>
    <section class="app-panel"><div class="app-panel-header"><h2 class="app-section-title">Allocated to dispatches</h2><span class="app-badge">{{ Money::format($dispatches->sum('cost_minor')) }}</span></div><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Date</th><th>Dispatch</th><th>Invoice</th><th class="text-right">Quantity</th><th class="text-right">Unit cost</th><th class="text-right">Cost</th></tr></thead><tbody>
        @forelse($dispatches as $row)<tr><td>{{ $row->created_at }}</td><td>@if($row->sales_order_id)<a class="app-link" href="{{ route('sales.orders.show', $row->sales_order_id) }}">{{ $row->fulfillment_number }}</a>@else{{ $row->fulfillment_number }}@endif</td><td>{{ $row->invoice_number ?? '-' }}</td><td class="text-right">{{ $q($row->quantity) }}</td><td class="text-right">{{ Money::format($row->unit_cost_minor) }}</td><td class="text-right">{{ Money::format($row->cost_minor) }}</td></tr>
        @empty<tr><td colspan="6" class="app-empty">Nothing from this layer has been dispatched.</td></tr>@endforelse</tbody></table></div></section>
    <section class="app-panel"><div class="app-panel-header"><h2 class="app-section-title">Returned cost</h2><span class="app-badge">{{ Money::format($returns->sum('cost_minor')) }}</span></div><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Date</th><th>Return</th><th>Condition</th><th class="text-right">Quantity</th><th class="text-right">Cost</th></tr></thead><tbody>
        @forelse($returns as $row)<tr><td>{{ $row->created_at }}</td><td><a class="app-link" href="{{ route('returns.show', $row->return_id) }}">{{ $row->return_number }}</a></td><td><x-status-badge :status="$row->condition" /></td><td class="text-right">{{ $q($row->quantity) }}</td><td class="text-right">{{ Money::format($row->cost_minor) }}</td></tr>
        @empty<tr><td colspan="5" class="app-empty">No returned cost against this layer.</td></tr>@endforelse</tbody></table><p class="app-help p-4">Returned units go back into this layer at their original cost in every condition. Damaged units leave the layer when they are written off.</p></div></section>
    <section class="app-panel"><div class="app-panel-header"><h2 class="app-section-title">Adjustment and write-off allocations</h2><span class="app-badge">{{ Money::format($adjustments->sum('cost_minor')) }}</span></div><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Date</th><th>Adjustment</th><th>Reason</th><th class="text-right">Quantity</th><th class="text-right">Cost</th></tr></thead><tbody>
        @forelse($adjustments as $row)<tr><td>{{ $row->created_at }}</td><td>{{ $row->number }}</td><td>{{ $row->reason }}</td><td class="text-right">{{ $q($row->quantity) }}</td><td class="text-right">{{ Money::format($row->cost_minor) }}</td></tr>
        @empty<tr><td colspan="5" class="app-empty">No adjustments have consumed this layer.</td></tr>@endforelse</tbody></table></div></section>
    @if($record->layer_type === 'receipt')
    <section class="app-panel"><div class="app-panel-header"><h2 class="app-section-title">Cost finalisations</h2></div><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Date</th><th>Supplier bill</th><th class="text-right">Unit difference</th><th class="text-right">Stock effect</th><th class="text-right">Cost of sales effect</th><th>Approved by</th><th>Reason</th></tr></thead><tbody>
        @forelse($costChanges as $row)<tr><td>{{ $row->effective_date ?? $row->created_at }}</td><td>{{ $row->bill_number ?? '-' }}</td><td class="text-right">{{ Money::format($row->unit_cost_difference_minor) }}</td><td class="text-right">{{ Money::format($row->remaining_stock_effect_minor) }}</td><td class="text-right">{{ Money::format($row->consumed_cost_effect_minor) }}</td><td>{{ $row->approver_name }}</td><td>{{ $row->reason }}</td></tr>
        @empty<tr><td colspan="7" class="app-empty">This layer's cost has not been finalised.</td></tr>@endforelse</tbody></table></div></section>
    @endif
</div>
@endsection
