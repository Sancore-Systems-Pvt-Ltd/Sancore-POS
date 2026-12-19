@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', $customer->display_name.' | Customers | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow"><a class="app-link" href="{{ route('customers.index') }}">Customers</a></p><h1 class="app-page-title">{{ $customer->display_name }}</h1>
            <p class="app-page-description">Account {{ $customer->account_number }} · customer since {{ \Illuminate\Support\Carbon::parse($customer->created_at)->format('Y-m-d') }}@if(! $customer->active) · <strong>inactive</strong>@endif</p></div>
        @can('parties.statements.view')<a class="app-button-secondary" href="{{ route('parties.customers.statement', $customer->id) }}">Account statement</a>@endcan
    </header>

    <section class="grid gap-4 md:grid-cols-3" aria-label="Summary">
        <div class="app-panel p-5"><p class="text-sm font-semibold text-slate-500 dark:text-slate-400">Purchases</p><p class="mt-1 text-3xl font-black tabular-nums">{{ $customer->purchase_count }}</p></div>
        <div class="app-panel p-5"><p class="text-sm font-semibold text-slate-500 dark:text-slate-400">Total spent</p><p class="mt-1 text-3xl font-black tabular-nums">{{ Money::format($customer->total_spent_minor) }}</p></div>
        <div class="app-panel p-5"><p class="text-sm font-semibold text-slate-500 dark:text-slate-400">Last purchase</p><p class="mt-1 text-xl font-bold">{{ $customer->last_purchase_at ? \Illuminate\Support\Carbon::parse($customer->last_purchase_at)->format('Y-m-d H:i') : 'None yet' }}</p></div>
    </section>

    <section class="app-panel">
        <div class="app-panel-header"><h2 class="app-section-title">Contact details</h2></div>
        <div class="grid gap-4 p-5 sm:grid-cols-2">
            <dl class="space-y-2 text-sm">
                @forelse($customer->contacts as $contact)
                    <div class="flex gap-3"><dt class="w-28 shrink-0 font-semibold text-slate-500 dark:text-slate-400">{{ $contact->label ?: ucfirst($contact->type) }}</dt><dd>{{ $contact->value }}@if($contact->primary) <span class="text-xs text-slate-500">(main)</span>@endif</dd></div>
                @empty<p class="text-slate-500">No phone or email recorded.</p>@endforelse
            </dl>
            <div class="space-y-2 text-sm">
                @foreach($customer->addresses as $address)
                    <p><span class="font-semibold">{{ $address->label ?: ucfirst($address->type) }}:</span> {{ $address->line_1 }}@if($address->line_2), {{ $address->line_2 }}@endif @if($address->city), {{ $address->city }}@endif</p>
                @endforeach
            </div>
        </div>
    </section>

    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">Purchase history</h2><p class="app-help">Every receipt for this customer, newest first. Open a receipt to view or reprint it.</p></div><span class="app-badge">{{ $invoices->total() }} {{ \Illuminate\Support\Str::plural('receipt', $invoices->total()) }}</span></div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Receipt</th><th>Date</th><th>Items bought</th><th>Where</th><th class="text-right">Total</th><th><span class="sr-only">Actions</span></th></tr></thead><tbody>
            @forelse($invoices as $invoice)
                <tr>
                    <td><span class="font-mono font-bold">{{ $invoice->number }}</span>@if($invoice->status !== 'posted')<span class="block"><x-status-badge :status="$invoice->status" /></span>@endif</td>
                    <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($invoice->posted_at)->format('Y-m-d H:i') }}</td>
                    <td><ul class="space-y-0.5 text-sm">
                        @foreach($invoice->lines->take(4) as $line)<li>{{ Money::quantity($line->quantity) }} × {{ $line->description }}</li>@endforeach
                        @if($invoice->lines->count() > 4)<li class="text-xs text-slate-500">and {{ $invoice->lines->count() - 4 }} more</li>@endif
                    </ul></td>
                    <td class="text-sm">{{ $invoice->register_name ?? 'Back office' }}<span class="block text-xs text-slate-500 dark:text-slate-400">Cashier {{ $invoice->cashier_name }}</span></td>
                    <td class="text-right font-semibold tabular-nums">{{ Money::format($invoice->total_minor, $invoice->currency) }}</td>
                    <td class="whitespace-nowrap text-right">
                        @can('receipts.print')<a class="app-button-secondary" href="{{ route('pos.receipts.show', $invoice->id) }}">Receipt</a>@endcan
                        @can('sales.view')<a class="app-button-secondary" href="{{ route('sales.invoices.show', $invoice->id) }}">A4 invoice</a>@endcan
                    </td>
                </tr>
            @empty<tr><td colspan="6"><div class="app-empty"><p class="font-semibold">No purchases yet</p><p class="mt-1">Receipts appear here once this customer is selected on a sale.</p></div></td></tr>@endforelse
        </tbody></table></div>
        @if($invoices->hasPages())<div class="border-t border-slate-200 p-4 dark:border-slate-800">{{ $invoices->links() }}</div>@endif
    </section>
</div>
@endsection
