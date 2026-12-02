@extends('layouts.app')

@section('title', 'Sample sale receipt')

@section('content')
    <article class="mx-auto max-w-xl space-y-4 px-6 py-8">
        <a href="{{ route('setup-sales.show') }}" class="underline print:hidden">Back to sample sales</a>
        <h1 class="text-2xl font-bold">Sample sale {{ $sale->document_number }}</h1>
        @forelse ($pricingLines as $line)
            <p>{{ $line->item_name }} ({{ $line->sku }}) — {{ rtrim(rtrim($line->quantity, '0'), '.') }} × {{ $line->unit_price_minor }}</p>
        @empty
            <p>{{ $sale->item_name }} ({{ $sale->sku }})</p>
        @endforelse
        <dl class="grid grid-cols-2 gap-2 rounded border bg-white p-4">
            @if ($pricing)
                <dt>Subtotal</dt><dd>{{ $pricing->subtotal_minor }} {{ $pricing->currency }} minor units</dd>
                <dt>Line discounts</dt><dd>−{{ $pricing->line_discount_minor }} minor units</dd>
                <dt>Document discount</dt><dd>−{{ $pricing->document_discount_minor }} minor units</dd>
                <dt>Charges</dt><dd>{{ $pricing->charge_minor }} minor units</dd>
                <dt>Tax</dt><dd>{{ $pricing->tax_minor }} minor units</dd>
                <dt>Rounding</dt><dd>{{ $pricing->rounding_adjustment_minor }} minor units</dd>
                <dt class="font-bold">Payable</dt><dd class="font-bold">{{ $pricing->payable_minor }} {{ $pricing->currency }} minor units</dd>
                @foreach ($pricingLines as $line)
                    <dt class="text-sm">{{ $line->tax_profile_code ?? 'No tax' }}</dt>
                    <dd class="text-sm">{{ number_format($line->tax_rate_ppm / 10000, 4) }}% · {{ $line->tax_basis }}@if($line->tax_exemption_code) · exempt {{ $line->tax_exemption_code }}@endif</dd>
                @endforeach
            @else
                <dt>Quantity</dt><dd>{{ $sale->quantity }}</dd>
                <dt>Unit price</dt><dd>{{ $sale->unit_price_minor }} minor units</dd>
                <dt>Total</dt><dd>{{ $sale->total_minor }} {{ $sale->currency }} minor units</dd>
            @endif
            <dt>Settlement</dt><dd>{{ $sale->settlement_type === 'credit' ? 'Customer credit' : (($payment?->amount_minor ?? 'Missing').' '.($payment?->tender_name ?? '')) }}</dd>
            @if($sale->settlement_type === 'credit')<dt>Due date</dt><dd>{{ $sale->due_date }}</dd>@endif
            @if ($payment)
                @php
                    $received = $payment->tendered_minor ?? $payment->amount_minor;
                @endphp
                <dt>Amount received</dt><dd>{{ $received }} minor units</dd>
                <dt>Change due</dt><dd>{{ $received - $payment->amount_minor }} minor units</dd>
            @endif
            <dt>Stock movement</dt><dd>{{ $movement?->quantity_delta ?? 'Missing' }} units</dd>
            <dt>Reconciliation</dt><dd>{{ $sale->settlement_type === 'credit' ? 'Posted to receivables' : ($reconciled ? 'Verified' : 'Mismatch') }}</dd>
        </dl>
    </article>
@endsection
