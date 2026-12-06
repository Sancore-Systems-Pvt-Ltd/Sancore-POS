@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Request return | SanCore POS')
@section('content')
@php $q = fn (int $value) => Money::quantity(App\Domain\Pricing\Services\ExactMath::formatQuantity($value)); @endphp
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow"><a class="app-link" href="{{ route('returns.index') }}">Returns</a></p><h1 class="app-page-title">Return eligibility - {{ $invoice->number }}</h1><p class="app-page-description">Eligibility is based on dispatched quantity, earlier accepted returns and pending requests. Return window ends {{ $return_window_ends ?? 'only when policy requires' }}.</p></div></header>
    <x-form-errors />
    <form method="POST" action="{{ route('returns.store') }}" class="space-y-6" data-confirm="Submit this return request for approval?">@csrf<input type="hidden" name="sales_invoice_id" value="{{ $invoice->id }}">
        <section class="app-panel"><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Line</th><th class="text-right">Invoiced</th><th class="text-right">Dispatched</th><th class="text-right">Returned / pending</th><th class="text-right">Returnable</th><th>Request</th><th>Original serials</th></tr></thead><tbody>
        @foreach($lines as $index => $line)<tr class="align-top"><td><span class="font-semibold">{{ $line->description }}</span><span class="block text-xs">{{ $line->sku }}</span></td><td class="text-right">{{ Money::quantity($line->quantity) }}</td><td class="text-right">{{ $q($line->dispatched) }}</td><td class="text-right">{{ $q($line->committed) }}</td><td class="text-right"><x-status-badge :status="$line->returnable > 0 ? 'available' : 'unavailable'" :label="$q($line->returnable)" /></td><td><input type="hidden" name="lines[{{ $index }}][sales_invoice_line_id]" value="{{ $line->id }}"><input name="lines[{{ $index }}][quantity]" inputmode="decimal" class="app-input-sm w-28" value="{{ old("lines.$index.quantity") }}" placeholder="0" @disabled($line->returnable === 0)></td><td>@if($line->tracking_mode === 'serialized')<div class="flex flex-wrap gap-2">@forelse($line->serials as $serial)<label class="flex items-center gap-1 text-xs font-mono"><input type="checkbox" name="lines[{{ $index }}][serial_holding_ids][]" value="{{ $serial->id }}">{{ $serial->serial }}</label>@empty<span class="text-xs">No original serial remains eligible.</span>@endforelse</div>@else - @endif</td></tr>@endforeach
        </tbody></table></div></section>
        <label class="app-label">Reason<textarea name="reason" required maxlength="1000" rows="3" class="app-input" placeholder="Customer's reason and reported condition">{{ old('reason') }}</textarea></label>
        <button class="app-button-primary">Request return</button>
    </form>
</div>
@endsection
