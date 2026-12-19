@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', $item->sku.' valuation | SanCore POS')
@section('content')
@php $q = fn (int $value) => Money::quantity(App\Domain\Pricing\Services\ExactMath::formatQuantity($value)); @endphp
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow"><a class="app-link" href="{{ route('valuation.index', ['location_id' => $location->id, 'as_of' => $asOf]) }}">Stock valuation</a></p><h1 class="app-page-title">{{ $item->sku }} - {{ $item->name }}</h1><p class="app-page-description">FIFO cost layers at {{ $location->name }} as of {{ $asOf }}.</p></div></header>
    @include('valuation.partials.nav')
    <section class="app-panel"><div class="app-panel-header"><h2 class="app-section-title">Cost layers (oldest first)</h2><span class="app-badge">{{ Money::format($layers->sum('value_minor')) }}</span></div><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Layer</th><th>Effective</th><th class="text-right">Received</th><th class="text-right">Issued</th><th class="text-right">Adjusted out</th><th class="text-right">Returned</th><th class="text-right">Remaining</th><th class="text-right">Unit cost</th><th class="text-right">Value</th><th>Status</th></tr></thead><tbody>
        @forelse($layers as $layer)<tr><td><a class="app-link font-semibold" href="{{ route('valuation.layers.show', ['type' => $layer->layer_type, 'layer' => $layer->id]) }}">{{ ucfirst($layer->layer_type) }} #{{ $layer->id }}</a></td><td>{{ $layer->effective_date }}</td><td class="text-right">{{ $q($layer->received) }}</td><td class="text-right">{{ $q($layer->issued) }}</td><td class="text-right">{{ $q($layer->adjusted_out) }}</td><td class="text-right">{{ $q($layer->restored) }}</td><td class="text-right font-semibold">{{ $q($layer->quantity) }}</td><td class="text-right">{{ Money::format($layer->unit_cost_as_of) }}</td><td class="text-right">{{ Money::format($layer->value_minor) }}</td><td>@if($layer->reversed)<x-status-badge status="reversed" />@elseif($layer->quantity === 0)<x-status-badge status="consumed" />@elseif($layer->layer_type === 'receipt' && $layer->provisional)<x-status-badge status="provisional" />@else<x-status-badge status="open" />@endif</td></tr>
        @empty<tr><td colspan="10" class="app-empty">No cost layers for this item on or before this date.</td></tr>@endforelse
    </tbody></table></div></section>
</div>
@endsection
