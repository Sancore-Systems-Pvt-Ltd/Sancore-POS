@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Invoice '.$invoice->number.' | SanCore POS')
@push('head')
<style>
    @media print {
        @page { size: A4; margin: 14mm; }
        .invoice-document, .invoice-document * { background: #fff !important; color: #000 !important; }
    }
</style>
@endpush
@section('content')
@php
    $currency = $invoice->currency;
    $status = $invoice->status === 'voided' ? 'voided' : ($outstanding_minor <= 0 ? 'paid' : ($invoice->due_date && $invoice->due_date < now()->toDateString() ? 'overdue' : ($paid_minor > 0 ? 'partially_paid' : 'unpaid')));
@endphp
<div class="app-page space-y-5">
    <div class="app-shell-chrome flex flex-wrap items-center justify-between gap-3 print:hidden">
        <div class="flex flex-wrap gap-3">
            @if($order)<a href="{{ route('sales.orders.show', $order->id) }}" class="app-link">← Sales order {{ $order->number }}</a>@endif
            @if($invoice->register_id)<a href="{{ route('pos.receipts.show', $invoice->id) }}" class="app-link">80 mm receipt</a>@endif
        </div>
        <button type="button" class="app-button-primary" onclick="window.print()">Print A4 invoice</button>
    </div>

    <article class="invoice-document mx-auto max-w-[210mm] rounded-2xl border border-[var(--app-border)] bg-white p-10 text-slate-900 shadow-sm print:max-w-none print:rounded-none print:border-0 print:p-0 print:shadow-none" aria-label="Invoice {{ $invoice->number }}">
        <header class="flex flex-wrap items-start justify-between gap-6 border-b-2 border-slate-900 pb-5">
            <div class="max-w-sm">
                @if($business?->logo_path)<img src="{{ asset('storage/'.$business->logo_path) }}" alt="" class="mb-2 h-12 w-auto">@endif
                <p class="text-xl font-black">{{ $business->business_name ?? 'SanCore POS' }}</p>
                @if($business?->address)<p class="whitespace-pre-line text-sm">{{ $business->address }}</p>@endif
                <p class="text-sm">@if($business?->phone){{ $business->phone }}@endif @if($business?->email) · {{ $business->email }}@endif</p>
                @if($business?->tax_reference)<p class="text-sm">Tax registration: <span class="font-mono">{{ $business->tax_reference }}</span></p>@endif
            </div>
            <div class="text-right">
                <h1 class="text-3xl font-black uppercase tracking-wide">Invoice</h1>
                @if($invoice->status === 'voided')<p class="text-2xl font-black uppercase tracking-widest text-red-700">Void</p>@endif
                <p class="font-mono text-lg font-semibold">{{ $invoice->number }}</p>
                <span class="print:hidden"><x-status-badge :status="$status" /></span>
            </div>
        </header>
        @if($invoice->status === 'voided')
            <p class="border-b border-slate-200 py-3 text-sm text-red-800">This invoice was voided on {{ $invoice->voided_at }}. Reason: {{ $invoice->void_reason }}. It is not payable.</p>
        @endif

        <section class="grid gap-6 border-b border-slate-200 py-5 text-sm sm:grid-cols-2" aria-label="Invoice details">
            <div>
                <h2 class="text-xs font-bold uppercase tracking-wide text-slate-500">Bill to</h2>
                @if($customer)
                    <p class="font-semibold">{{ $customer->legal_name ?: $customer->display_name }}</p>
                    <p>Account {{ $customer->account_number }}</p>
                    @if($invoice->customer_phone ?? null)<p>Tel {{ $invoice->customer_phone }}</p>@endif
                    @if($billing)<p>{{ $billing->line_1 }}@if($billing->line_2), {{ $billing->line_2 }}@endif</p><p>{{ $billing->city }}@if($billing->postal_code) {{ $billing->postal_code }}@endif @if($billing->country_code) · {{ $billing->country_code }}@endif</p>@endif
                @else
                    <p class="font-semibold">Walk-in customer</p>
                @endif
            </div>
            <dl class="grid grid-cols-2 gap-x-3 gap-y-1 sm:justify-self-end">
                <dt class="text-slate-500">Invoice date</dt><dd class="text-right">{{ $invoice->invoice_date }}</dd>
                <dt class="text-slate-500">Due date</dt><dd class="text-right">{{ $invoice->due_date ?? $invoice->invoice_date }}</dd>
                @if($order)<dt class="text-slate-500">Sales order</dt><dd class="text-right font-mono">{{ $order->number }}</dd>@endif
                @if($order?->customer_reference)<dt class="text-slate-500">Your reference</dt><dd class="text-right">{{ $order->customer_reference }}</dd>@endif
                <dt class="text-slate-500">Location</dt><dd class="text-right">{{ $location->name ?? '' }}@if($invoice->register_name) · {{ $invoice->register_name }}@endif</dd>
                <dt class="text-slate-500">Issued by</dt><dd class="text-right">{{ $invoice->cashier_name }}</dd>
            </dl>
        </section>

        <table class="my-5 w-full text-sm">
            <caption class="sr-only">Invoice lines</caption>
            <thead>
                <tr class="border-b-2 border-slate-900 text-left text-xs uppercase tracking-wide text-slate-600">
                    <th scope="col" class="py-2">#</th><th scope="col" class="py-2">Item</th><th scope="col" class="py-2 text-right">Qty</th>
                    <th scope="col" class="py-2 text-right">Unit price</th><th scope="col" class="py-2 text-right">Discount</th>
                    <th scope="col" class="py-2 text-right">Tax</th><th scope="col" class="py-2 text-right">Amount</th>
                </tr>
            </thead>
            <tbody>
            @foreach($lines as $line)
                <tr class="border-b border-slate-200 align-top">
                    <td class="py-2 tabular-nums">{{ $line->line_number }}</td>
                    <td class="py-2"><span class="font-medium">{{ $line->description }}</span><span class="block font-mono text-xs text-slate-500">{{ $line->sku }}</span>
                        @if(! empty($serials[$line->id]))<span class="block font-mono text-xs">S/N {{ implode(', ', $serials[$line->id]) }}</span>@endif</td>
                    <td class="py-2 text-right tabular-nums">{{ Money::quantity($line->quantity) }}</td>
                    <td class="py-2 text-right tabular-nums">{{ Money::format($line->unit_price_minor, null, false) }}</td>
                    <td class="py-2 text-right tabular-nums">{{ (int) $line->discount_minor ? Money::format($line->discount_minor, null, false) : '—' }}</td>
                    <td class="py-2 text-right tabular-nums">{{ Money::format($line->tax_minor, null, false) }}</td>
                    <td class="py-2 text-right font-semibold tabular-nums">{{ Money::format($line->total_minor, null, false) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>

        <div class="flex flex-wrap justify-between gap-8">
            <section class="min-w-[16rem] flex-1 text-sm" aria-labelledby="payments-heading">
                <h2 id="payments-heading" class="mb-1 text-xs font-bold uppercase tracking-wide text-slate-500">Payments and credits applied</h2>
                @forelse($tenders as $tender)
                    <p class="flex justify-between gap-4"><span>{{ $tender->name }}@if($tender->external_reference) <span class="font-mono text-xs">({{ $tender->external_reference }})</span>@endif · {{ \Illuminate\Support\Carbon::parse($tender->recorded_at)->toDateString() }}</span><span class="tabular-nums">{{ Money::format($tender->received_minor, null, false) }}</span></p>
                @empty
                    @if(empty($settlements))<p class="text-slate-500">None recorded.</p>@endif
                @endforelse
                @foreach($settlements as $settlement)
                    <p class="flex justify-between gap-4"><span>{{ $settlement['type'] === 'credit_note' ? 'Credit note' : 'Payment' }} {{ $settlement['reference'] }}</span><span class="tabular-nums">{{ Money::format($settlement['amount_minor'], null, false) }}</span></p>
                @endforeach
            </section>
            <dl class="grid w-72 grid-cols-2 gap-y-1 text-sm tabular-nums">
                <dt>Subtotal</dt><dd class="text-right">{{ Money::format($invoice->subtotal_minor, $currency) }}</dd>
                <dt>Discounts</dt><dd class="text-right">{{ (int) $invoice->discount_minor ? '− '.Money::format($invoice->discount_minor, $currency) : Money::format(0, $currency) }}</dd>
                <dt>Tax</dt><dd class="text-right">{{ Money::format($invoice->tax_minor, $currency) }}</dd>
                @if((int) $invoice->rounding_minor)<dt>Rounding</dt><dd class="text-right">{{ Money::format($invoice->rounding_minor, $currency) }}</dd>@endif
                <dt class="border-t-2 border-slate-900 pt-1 font-bold">Total</dt><dd class="border-t-2 border-slate-900 pt-1 text-right font-bold">{{ Money::format($invoice->total_minor, $currency) }}</dd>
                <dt>Paid and credited</dt><dd class="text-right">{{ Money::format(min($paid_minor, (int) $invoice->total_minor), $currency) }}</dd>
                <dt class="border-t border-slate-300 pt-1 text-base font-black">Amount due</dt><dd class="border-t border-slate-300 pt-1 text-right text-base font-black">{{ Money::format($outstanding_minor, $currency) }}</dd>
            </dl>
        </div>

        @if($business?->document_footer)<footer class="mt-10 border-t border-slate-200 pt-3 text-center text-xs whitespace-pre-line">{{ $business->document_footer }}</footer>@endif
    </article>

    <x-attachments type="sales_invoice" :id="$invoice->id" class="mx-auto max-w-[210mm]" />
</div>
@endsection
