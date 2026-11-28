@extends('layouts.app')

@section('title', 'Sample sale receipt')

@section('content')
    <article class="mx-auto max-w-xl space-y-4 px-6 py-8">
        <a href="{{ route('setup-sales.show') }}" class="underline print:hidden">Back to sample sales</a>
        <h1 class="text-2xl font-bold">Sample sale {{ $sale->document_number }}</h1>
        <p>{{ $sale->item_name }} ({{ $sale->sku }})</p>
        <dl class="grid grid-cols-2 gap-2 rounded border bg-white p-4">
            <dt>Quantity</dt><dd>{{ $sale->quantity }}</dd>
            <dt>Unit price</dt><dd>{{ $sale->unit_price_minor }} minor units</dd>
            <dt>Total</dt><dd>{{ $sale->total_minor }} {{ $sale->currency }} minor units</dd>
            <dt>Payment</dt><dd>{{ $payment?->amount_minor ?? 'Missing' }} {{ $payment?->tender_name }}</dd>
            @if ($payment)
                @php
                    $received = $payment->tendered_minor ?? $payment->amount_minor;
                @endphp
                <dt>Amount received</dt><dd>{{ $received }} minor units</dd>
                <dt>Change due</dt><dd>{{ $received - $payment->amount_minor }} minor units</dd>
            @endif
            <dt>Stock movement</dt><dd>{{ $movement?->quantity_delta ?? 'Missing' }} units</dd>
            <dt>Reconciliation</dt><dd>{{ $reconciled ? 'Verified' : 'Mismatch' }}</dd>
        </dl>
    </article>
@endsection
