@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Provisional costs | SanCore POS')
@section('content')
@php $q = fn ($value) => Money::quantity($value); @endphp
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Stock valuation</p><h1 class="app-page-title">Provisional cost review</h1><p class="app-page-description">Receipt layers still at provisional cost, compared with the posted supplier bill line for the same receipt line.</p></div></header>
    @include('valuation.partials.nav')
    @if(session('status'))<p class="app-notice app-notice-success">{{ session('status') }}</p>@endif<x-form-errors />
    <section class="app-panel"><div class="app-panel-header"><h2 class="app-section-title">Provisional layers</h2><span class="app-badge">{{ $rows->count() }}</span></div><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Layer</th><th>Receipt</th><th>SKU / item</th><th class="text-right">Remaining / received</th><th class="text-right">Provisional unit cost</th><th>Supplier bill</th><th class="text-right">Bill unit cost</th><th class="text-right">Difference</th><th>Finalise</th></tr></thead><tbody>
        @forelse($rows as $row)<tr>
            <td><a class="app-link font-semibold" href="{{ route('valuation.layers.show', ['type' => 'receipt', 'layer' => $row->id]) }}">#{{ $row->id }}</a><span class="block text-xs">{{ $row->effective_date }}</span></td>
            <td>{{ $row->receipt_number ?? '#'.$row->receipt_id }}</td>
            <td>{{ $row->sku }}<span class="block text-xs">{{ $row->item_name }}</span></td>
            <td class="text-right">{{ $q($row->remaining_quantity) }} / {{ $q($row->received_quantity) }}</td>
            <td class="text-right">{{ Money::format($row->unit_cost_minor) }}</td>
            <td>@if($row->bill_line_id){{ $row->bill_number }}@else<x-status-badge status="pending" label="No posted bill" />@endif</td>
            <td class="text-right">{{ $row->bill_unit_cost_minor === null ? '-' : Money::format($row->bill_unit_cost_minor) }}</td>
            <td class="text-right">@if($row->difference_minor === null)-@elseif($row->difference_minor === 0)<x-status-badge status="matched" label="No difference" />@else<span class="font-semibold">{{ Money::format($row->difference_minor) }}</span><span class="block text-xs">Stock effect {{ Money::format($row->remaining_effect_minor) }}</span>@endif</td>
            <td>@can('valuation.adjust')<form method="POST" action="{{ route('valuation.adjust', $row->id) }}" class="space-y-2" data-confirm="Finalise this layer's cost? The change is posted today and audited.">@csrf
                @if($row->bill_line_id)<input type="hidden" name="supplier_bill_line_id" value="{{ $row->bill_line_id }}">@endif
                <label class="app-label">Final unit cost<input name="final_unit_cost" inputmode="decimal" required class="app-input" value="{{ Money::input($row->bill_unit_cost_minor ?? $row->unit_cost_minor) }}"></label>
                <label class="app-label">Reason<input name="reason" required maxlength="1000" class="app-input" value="{{ $row->bill_line_id ? 'Matched to supplier bill '.$row->bill_number : '' }}"></label>
                <button class="app-button-secondary">Finalise cost</button></form>@else<span class="app-help">Needs valuation adjust permission</span>@endcan</td>
        </tr>
        @empty<tr><td colspan="9" class="app-empty">No provisional cost layers at your locations.</td></tr>@endforelse
    </tbody></table></div></section>
</div>
@endsection
