@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Receipt '.$invoice->number)
@section('content')
@php
    $business = DB::table('business_settings')->where('id', 1)->first();
    $isReprint = $prints->isNotEmpty();
@endphp
<div class="app-page space-y-5">
    <div class="app-shell-chrome flex flex-wrap items-center justify-between gap-3 print:hidden">
        <a href="{{ route('pos.index') }}" class="app-link">← Back to counter</a>@can('sales.view')<a href="{{ route('sales.invoices.show', $invoice->id) }}" class="app-link">A4 invoice</a>@endcan
        <x-form-errors />
    </div>
    <article class="mx-auto max-w-md rounded-2xl border border-[var(--app-border)] bg-white p-6 text-slate-900 shadow-sm print:max-w-none print:border-0 print:p-0 print:shadow-none" aria-label="Receipt {{ $invoice->number }}">
        <header class="border-b border-dashed border-slate-300 pb-3 text-center">
            <h1 class="text-xl font-black">{{ $business->business_name ?? 'SanCore POS' }}</h1>
            @if($invoice->receipt_header)<p class="whitespace-pre-line text-xs">{{ $invoice->receipt_header }}</p>@endif
            <p class="mt-2 font-mono text-sm font-semibold">{{ $invoice->number }}</p>
            <p class="text-xs">{{ \Illuminate\Support\Carbon::parse($invoice->posted_at)->format('Y-m-d H:i') }} · {{ $invoice->register_name ?? 'Back office' }} · Cashier {{ $invoice->cashier_name }}</p>
            @if($invoice->customer_name)<p class="text-xs">Customer: <span class="font-semibold">{{ $invoice->customer_name }}</span> @if($invoice->account_number)({{ $invoice->account_number }})@endif</p>@if($invoice->customer_phone)<p class="text-xs">Tel: {{ $invoice->customer_phone }}</p>@endif @endif
            @if(request()->boolean('print') && $prints->count() > 1)
                <p class="mt-2 rounded border border-slate-900 px-2 py-1 text-xs font-bold uppercase tracking-wide">Reprint — copy {{ $prints->last()->copy_number }}</p>
            @endif
        </header>
        <table class="my-3 w-full text-sm">
            <caption class="sr-only">Items sold</caption>
            <thead><tr class="text-left text-xs uppercase text-slate-500"><th scope="col" class="py-1">Item</th><th scope="col" class="py-1 text-right">Amount</th></tr></thead>
            <tbody>
            @foreach($lines as $line)
                <tr class="border-b border-dotted border-slate-200 align-top">
                    <td class="py-1.5">
                        <span class="font-medium">{{ $line->description }}</span>
                        <span class="block text-xs text-slate-600">{{ $line->sku }} · {{ Money::quantity($line->quantity) }} × {{ Money::format($line->unit_price_minor, null, false) }}@if((int) $line->discount_minor > 0) · discount {{ Money::format($line->discount_minor, null, false) }}@endif</span>
                        @if(! empty($serials[$line->id]))<span class="block font-mono text-xs">S/N {{ implode(', ', $serials[$line->id]) }}</span>@endif
                    </td>
                    <td class="py-1.5 text-right tabular-nums">{{ Money::format($line->total_minor, null, false) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <dl class="grid grid-cols-2 gap-x-2 gap-y-1 text-sm tabular-nums">
            <dt>Subtotal</dt><dd class="text-right">{{ Money::format($invoice->subtotal_minor, $invoice->currency) }}</dd>
            @if((int) $invoice->discount_minor)<dt>Discount</dt><dd class="text-right">− {{ Money::format($invoice->discount_minor, $invoice->currency) }}</dd>@endif
            <dt>Tax</dt><dd class="text-right">{{ Money::format($invoice->tax_minor, $invoice->currency) }}</dd>
            @if((int) $invoice->rounding_minor)<dt>Rounding</dt><dd class="text-right">{{ Money::format($invoice->rounding_minor, $invoice->currency) }}</dd>@endif
            <dt class="border-t border-slate-900 pt-1 font-bold">Total</dt><dd class="border-t border-slate-900 pt-1 text-right font-bold">{{ Money::format($invoice->total_minor, $invoice->currency) }}</dd>
        </dl>
        <div class="mt-3 space-y-1 border-t border-dashed border-slate-300 pt-3 text-sm tabular-nums">
            @foreach($tenders as $tender)
                <p class="flex justify-between"><span>{{ $tender->name }}@if($tender->external_reference) <span class="font-mono text-xs">({{ $tender->external_reference }})</span>@endif</span><span>{{ Money::format($tender->tendered_minor, null, false) }}</span></p>
                @if((int) $tender->change_minor > 0)<p class="flex justify-between font-semibold"><span>Change</span><span>{{ Money::format($tender->change_minor, null, false) }}</span></p>@endif
            @endforeach
            @foreach($settlements as $settlement)
                @if($settlement['type'] === 'credit_note')
                    <p class="flex justify-between"><span>Credit note {{ $settlement['reference'] }}</span><span>{{ Money::format($settlement['amount_minor'], null, false) }}</span></p>
                @endif
            @endforeach
            @if($outstanding_minor > 0)
                <p class="flex justify-between font-semibold"><span>On account (due {{ $invoice->due_date }})</span><span>{{ Money::format($outstanding_minor, null, false) }}</span></p>
            @endif
        </div>
        @if($invoice->receipt_footer)<p class="mt-4 whitespace-pre-line text-center text-xs">{{ $invoice->receipt_footer }}</p>@endif
    </article>

    <section class="app-panel mx-auto max-w-md space-y-3 print:hidden" aria-labelledby="print-heading">
        <h2 id="print-heading" class="text-sm font-semibold">Printing</h2>
        @if(! $isReprint)
            <form method="POST" action="{{ route('pos.receipts.print', $invoice->id) }}">@csrf
                <button class="app-button-primary w-full" autofocus>Print receipt</button>
            </form>
        @elseif($canReprint)
            <form method="POST" action="{{ route('pos.receipts.print', $invoice->id) }}" class="space-y-2">@csrf
                <label for="reprint-reason" class="app-label">Reprint reason</label>
                <input id="reprint-reason" name="reason" class="app-input" required maxlength="240" value="{{ old('reason') }}" placeholder="Printer jam, customer copy">
                <p class="text-xs text-[var(--app-muted)]">The copy is marked as a reprint and keeps the original receipt number.</p>
                <x-form-errors field="reason" />
                <button class="app-button-secondary w-full">Reprint receipt</button>
            </form>
        @else
            <p class="text-sm text-[var(--app-muted)]">Already printed. Ask a supervisor with reprint permission for another copy.</p>
        @endif
        @if($prints->isNotEmpty())
            <table class="w-full text-xs">
                <caption class="sr-only">Print history</caption>
                <thead><tr class="text-left"><th scope="col">Copy</th><th scope="col">Type</th><th scope="col">By</th><th scope="col">When</th></tr></thead>
                <tbody>@foreach($prints as $print)<tr><td>{{ $print->copy_number }}</td><td><x-status-badge :status="$print->print_kind === 'original' ? 'posted' : 'pending'" :label="ucfirst($print->print_kind)" /></td><td>{{ $print->printer_name }}</td><td>{{ $print->created_at }}</td></tr>@endforeach</tbody>
            </table>
        @endif
    </section>
</div>
@if($autoPrint)
    <script>window.addEventListener('load', () => window.print());</script>
@endif
@endsection
