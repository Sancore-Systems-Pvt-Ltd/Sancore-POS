@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Valuation reconciliation | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Stock valuation</p><h1 class="app-page-title">Period reconciliation</h1><p class="app-page-description">Ties the opening value through the period's postings to the closing value recomputed from cost layers.</p></div></header>
    @include('valuation.partials.nav')
    <section class="app-panel p-4"><form method="GET" action="{{ route('valuation.reconciliation') }}" class="flex flex-wrap items-end gap-3">
        <label class="app-label min-w-64">Location<select name="location_id" class="app-input"><option value="">All my locations</option>@foreach($locations as $choice)<option value="{{ $choice->id }}" @selected($location?->id === $choice->id)>{{ $choice->name }}</option>@endforeach</select></label>
        <label class="app-label">From<input type="date" name="from" value="{{ $from }}" class="app-input"></label>
        <label class="app-label">To<input type="date" name="to" value="{{ $to }}" class="app-input"></label>
        <button class="app-button-secondary">Reconcile</button></form></section>
    @if($result === null)
        <p class="app-notice app-notice-error" role="alert">The start date must be on or before the end date.</p>
    @else
    <section class="app-panel"><div class="app-panel-header"><div><h2 class="app-section-title">{{ $from }} to {{ $to }}</h2><p class="app-help">{{ $location?->name ?? 'All my locations' }}</p></div>@if($result['difference'] === 0)<x-status-badge status="reconciled" label="Reconciled" />@else<x-status-badge status="review_required" label="Difference to review" />@endif</div>
        <div class="app-table-wrap"><table class="app-table"><tbody>
            <tr><th scope="row">Opening value (end of {{ date('Y-m-d', strtotime($from.' -1 day')) }})</th><td class="text-right font-semibold">{{ Money::format($result['opening']) }}</td></tr>
            <tr><th scope="row">+ Opening stock layers in period</th><td class="text-right">{{ Money::format($result['opening_layers']) }}</td></tr>
            <tr><th scope="row">+ Receipts</th><td class="text-right">{{ Money::format($result['receipts']) }}</td></tr>
            <tr><th scope="row">- Receipt reversals</th><td class="text-right">{{ Money::format(-$result['receipt_reversals']) }}</td></tr>
            <tr><th scope="row">- Issues (dispatch cost)</th><td class="text-right">{{ Money::format(-$result['issues']) }}</td></tr>
            <tr><th scope="row">+ Positive adjustments</th><td class="text-right">{{ Money::format($result['adjustments_in']) }}</td></tr>
            <tr><th scope="row">- Negative adjustments and write-offs</th><td class="text-right">{{ Money::format(-$result['adjustments_out']) }}</td></tr>
            <tr><th scope="row">+ Customer returns (at original cost)</th><td class="text-right">{{ Money::format($result['returns']) }}</td></tr>
            <tr><th scope="row">± Provisional cost finalisations (stock on hand)</th><td class="text-right">{{ Money::format($result['cost_adjustments']) }}</td></tr>
            <tr><th scope="row">= Expected closing value</th><td class="text-right font-semibold">{{ Money::format($result['expected_closing']) }}</td></tr>
            <tr><th scope="row">Closing value from cost layers (end of {{ $to }})</th><td class="text-right font-semibold">{{ Money::format($result['closing']) }}</td></tr>
            <tr><th scope="row">Difference</th><td class="text-right font-bold">{{ Money::format($result['difference']) }}</td></tr>
        </tbody></table></div></section>
    @endif
</div>
@endsection
