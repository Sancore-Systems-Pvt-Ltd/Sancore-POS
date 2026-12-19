@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', ($order->number ?? 'Draft #'.$order->id).' | SanCore POS')
@section('content')
@php
    $open = in_array($order->status, ['confirmed', 'partially_fulfilled'], true);
    $q = fn ($value) => Money::quantity($value);
    $scaled = fn (int $value) => Money::quantity(\App\Domain\Pricing\Services\ExactMath::formatQuantity($value));
@endphp
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div>
            <p class="app-eyebrow"><a class="app-link" href="{{ route('sales.index') }}">Sales orders</a></p>
            <h1 class="app-page-title">{{ $order->number ?? 'Draft order #'.$order->id }}</h1>
            <p class="app-page-description">{{ $order->customer->display_name }} · {{ $order->customer->account_number }} · ordered {{ $order->order_date }}@if($order->expected_date) · expected {{ $order->expected_date }}@endif</p>
            <div class="mt-2 flex flex-wrap gap-2" aria-label="Order status">
                <span class="text-xs text-[var(--app-muted)]">Fulfilment</span><x-status-badge :status="$order->status" />
                <span class="text-xs text-[var(--app-muted)]">Invoicing</span><x-status-badge :status="$invoiceStatus === 'invoiced' ? 'complete' : ($invoiceStatus === 'partially_invoiced' ? 'partial' : 'pending')" :label="str($invoiceStatus)->replace('_', ' ')->ucfirst()" />
                <span class="text-xs text-[var(--app-muted)]">Payment</span><x-status-badge :status="$paymentStatus" :label="str($paymentStatus)->replace('_', ' ')->ucfirst()" />
                @if($order->collect_on_delivery)<x-status-badge status="pending" label="Collect payment on delivery" />@endif
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            @if($order->status === 'draft')
                @can('sales.orders.manage')
                    <a class="app-button-secondary" href="{{ route('sales.orders.edit', $order->id) }}">Edit draft</a>
                    <form method="POST" action="{{ route('sales.orders.confirm', $order->id) }}" data-confirm="Confirm this order? Prices are fixed and available stock is reserved.">@csrf<button class="app-button-primary">Confirm and reserve</button></form>
                @endcan
            @endif
            @if($open)
                @can('sales.orders.manage')
                    <form method="POST" action="{{ route('sales.orders.reserve', $order->id) }}">@csrf<button class="app-button-secondary">Reserve shortages</button></form>
                @endcan
            @endif
        </div>
    </header>
    @if(session('status'))<p class="app-notice app-notice-success" role="status">✓ {{ session('status') }}</p>@endif
    <x-form-errors />

    <div class="grid gap-4 lg:grid-cols-3">
        <section class="app-panel p-4">
            <h2 class="app-section-title">Delivery</h2>
            @if($address)
                <address class="mt-2 not-italic text-sm">{{ $address['label'] ?? '' }}<br>{{ $address['line_1'] }}@if(! empty($address['line_2']))<br>{{ $address['line_2'] }}@endif<br>{{ $address['city'] ?? '' }} {{ $address['postal_code'] ?? '' }} {{ $address['country_code'] ?? '' }}</address>
            @else<p class="mt-2 text-sm">Customer collects.</p>@endif
            @if($order->delivery_details)<p class="mt-2 text-sm text-[var(--app-muted)]">{{ $order->delivery_details }}</p>@endif
        </section>
        <section class="app-panel p-4">
            <h2 class="app-section-title">Amounts</h2>
            <dl class="app-dl mt-2 text-sm tabular-nums">
                <dt>Order total</dt><dd>{{ Money::format($order->total_minor, $order->currency) }}</dd>
                <dt>Invoiced</dt><dd>{{ Money::format($invoicedTotal, $order->currency) }}</dd>
                <dt>Outstanding on invoices</dt><dd>{{ Money::format($outstandingTotal, $order->currency) }}</dd>
            </dl>
        </section>
        <section class="app-panel p-4">
            <h2 class="app-section-title">References</h2>
            <dl class="app-dl mt-2 text-sm"><dt>Customer PO</dt><dd>{{ $order->customer_reference ?? '—' }}</dd>
                @if($order->cancelled_at)<dt>Cancelled</dt><dd>{{ $order->cancelled_at }} — {{ $order->cancellation_reason }}</dd>@endif
            </dl>
        </section>
    </div>

    <section class="app-panel" aria-labelledby="lines-heading">
        <div class="app-panel-header"><div><h2 id="lines-heading" class="app-section-title">Lines and quantities</h2><p class="app-help">Outstanding = ordered − cancelled − dispatched. Shortage = outstanding not covered by a reservation.</p></div></div>
        <div class="app-table-wrap"><table class="app-table text-sm">
            <thead><tr>
                <th scope="col">#</th><th scope="col">Item</th><th scope="col" class="text-right">Price</th>
                <th scope="col" class="text-right">Ordered</th><th scope="col" class="text-right">Reserved</th><th scope="col" class="text-right">Shortage</th>
                <th scope="col" class="text-right">Invoiced</th><th scope="col" class="text-right">Packed</th><th scope="col" class="text-right">Dispatched</th>
                <th scope="col" class="text-right">Cancelled</th><th scope="col" class="text-right">Outstanding</th>
            </tr></thead>
            <tbody>
            @foreach($lines as $line)
                <tr>
                    <td>{{ $line->line_number }}</td>
                    <td><span class="font-semibold">{{ $line->description }}</span><span class="block text-xs text-[var(--app-muted)]">{{ $line->sku }} · {{ $scaled($line->available_now) }} available now</span></td>
                    <td class="text-right tabular-nums">{{ Money::format($line->unit_price_minor, null, false) }}</td>
                    <td class="text-right tabular-nums">{{ $q($line->ordered_quantity) }}</td>
                    <td class="text-right tabular-nums">{{ $scaled($line->reserved_open) }}</td>
                    <td class="text-right tabular-nums">@if($line->shortage > 0 && $order->status !== 'draft')<x-status-badge status="shortage" :label="$scaled($line->shortage)" />@else 0 @endif</td>
                    <td class="text-right tabular-nums">{{ $q($line->invoiced_quantity) }}</td>
                    <td class="text-right tabular-nums">{{ $q($line->packed_quantity) }}</td>
                    <td class="text-right tabular-nums">{{ $q($line->dispatched_quantity) }}</td>
                    <td class="text-right tabular-nums">{{ $q($line->cancelled_quantity) }}</td>
                    <td class="text-right font-semibold tabular-nums">{{ $scaled($line->outstanding) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>

    @if($open)
    <div class="grid gap-6 xl:grid-cols-2">
        @can('sales.invoices.post')
        <section class="app-panel" aria-labelledby="invoice-heading">
            <div class="app-panel-header"><div><h2 id="invoice-heading" class="app-section-title">Invoice</h2><p class="app-help">Partial invoices are allowed. The final invoice for a line takes any rounding remainder.</p></div></div>
            <form method="POST" action="{{ route('sales.orders.invoice', $order->id) }}" class="space-y-3 p-4" data-confirm="Post this invoice? Posted invoices cannot be edited; they are corrected by credit notes.">
                @csrf
                <table class="app-table text-sm"><thead><tr><th scope="col">Line</th><th scope="col" class="text-right">Can invoice</th><th scope="col" class="w-32">Invoice now</th></tr></thead><tbody>
                @foreach($lines as $index => $line)
                    <tr><td>{{ $line->line_number }} · {{ $line->sku }}</td><td class="text-right">{{ $scaled($line->invoiceable) }}</td>
                        <td><input type="hidden" name="lines[{{ $index }}][sales_order_line_id]" value="{{ $line->id }}">
                            <label class="sr-only" for="inv-{{ $line->id }}">Invoice quantity for line {{ $line->line_number }}</label>
                            <input id="inv-{{ $line->id }}" name="lines[{{ $index }}][quantity]" inputmode="decimal" class="app-input-sm w-full" value="{{ old("lines.$index.quantity") }}" @disabled($line->invoiceable === 0) placeholder="0"></td></tr>
                @endforeach
                </tbody></table>
                <button class="app-button-primary">Post invoice</button>
            </form>
        </section>
        @endcan

        @can('sales.dispatch.post')
        <section class="app-panel" aria-labelledby="pack-heading">
            <div class="app-panel-header"><div><h2 id="pack-heading" class="app-section-title">Pack</h2><p class="app-help">Packing records reserved stock as packed. It does not move stock.</p></div></div>
            <form method="POST" action="{{ route('sales.orders.pack', $order->id) }}" class="space-y-3 p-4">
                @csrf
                <table class="app-table text-sm"><thead><tr><th scope="col">Line</th><th scope="col" class="text-right">Can pack</th><th scope="col" class="w-32">Pack now</th></tr></thead><tbody>
                @foreach($lines as $index => $line)
                    <tr><td>{{ $line->line_number }} · {{ $line->sku }}</td><td class="text-right">{{ $scaled($line->packable) }}</td>
                        <td><input type="hidden" name="lines[{{ $index }}][sales_order_line_id]" value="{{ $line->id }}">
                            <label class="sr-only" for="pack-{{ $line->id }}">Pack quantity for line {{ $line->line_number }}</label>
                            <input id="pack-{{ $line->id }}" name="lines[{{ $index }}][quantity]" inputmode="decimal" class="app-input-sm w-full" @disabled($line->packable === 0) placeholder="0"></td></tr>
                @endforeach
                </tbody></table>
                <label class="app-label">Package reference<input name="package_reference" maxlength="120" class="app-input" placeholder="Carton 1 of 2"></label>
                <button class="app-button-secondary">Record packing</button>
            </form>
        </section>

        <section class="app-panel xl:col-span-2" aria-labelledby="dispatch-heading">
            <div class="app-panel-header"><div><h2 id="dispatch-heading" class="app-section-title">Dispatch</h2><p class="app-help">Dispatch issues stock at FIFO cost. Serialized items need one serial per unit.</p></div></div>
            <form method="POST" action="{{ route('sales.dispatches.store') }}" class="space-y-3 p-4" data-confirm="Post this dispatch? Stock leaves the location and cannot be edited afterwards.">
                @csrf
                <input type="hidden" name="sales_order_id" value="{{ $order->id }}">
                @php $latestInvoice = $invoices->where('status', 'posted')->last(); @endphp
                <div class="app-form-grid">
                    <label class="app-label">Dispatch date<input type="date" name="dispatch_date" class="app-input" required value="{{ old('dispatch_date', now()->toDateString()) }}"></label>
                    <label class="app-label">Against invoice
                        <select name="sales_invoice_id" class="app-input"><option value="">No invoice yet (delivery note)</option>
                            @foreach($invoices->where('status', 'posted') as $invoice)<option value="{{ $invoice->id }}" @selected($latestInvoice?->id === $invoice->id)>{{ $invoice->number }}</option>@endforeach
                        </select>
                    </label>
                    <label class="app-label">Recipient<input name="recipient" maxlength="160" class="app-input" value="{{ old('recipient') }}"></label>
                    <label class="app-label">Carrier or vehicle reference<input name="carrier_reference" maxlength="160" class="app-input" value="{{ old('carrier_reference') }}"></label>
                </div>
                <table class="app-table text-sm"><thead><tr><th scope="col">Line</th><th scope="col" class="text-right">Outstanding</th><th scope="col" class="w-32">Dispatch now</th><th scope="col">Serials</th></tr></thead><tbody>
                @foreach($lines as $index => $line)
                    <tr class="align-top"><td>{{ $line->line_number }} · {{ $line->sku }}</td><td class="text-right">{{ $scaled($line->outstanding) }}</td>
                        <td><input type="hidden" name="lines[{{ $index }}][sales_order_line_id]" value="{{ $line->id }}">
                            <label class="sr-only" for="dsp-{{ $line->id }}">Dispatch quantity for line {{ $line->line_number }}</label>
                            <input id="dsp-{{ $line->id }}" name="lines[{{ $index }}][quantity]" inputmode="decimal" class="app-input-sm w-full" @disabled($line->outstanding === 0) placeholder="0"></td>
                        <td>@if($line->tracking_mode === 'serialized')
                            <fieldset><legend class="sr-only">Serials for line {{ $line->line_number }}</legend>
                                <div class="flex flex-wrap gap-2">@forelse($line->serials as $serial)<label class="flex items-center gap-1 font-mono text-xs"><input type="checkbox" name="lines[{{ $index }}][serial_holding_ids][]" value="{{ $serial->id }}">{{ $serial->serial }}</label>@empty<span class="text-xs">No sellable serials at this location.</span>@endforelse</div>
                            </fieldset>
                        @else — @endif</td></tr>
                @endforeach
                </tbody></table>
                <label class="app-label">Dispatch notes<textarea name="delivery_evidence" rows="2" maxlength="2000" class="app-input" placeholder="Gate pass number, packing slip"></textarea></label>
                <button class="app-button-primary">Post dispatch</button>
            </form>
        </section>
        @endcan
    </div>
    @endif

    @if(in_array($order->status, ['draft', 'confirmed', 'partially_fulfilled'], true))
        @can('sales.orders.manage')
        <section class="app-panel" aria-labelledby="cancel-heading">
            <div class="app-panel-header"><div><h2 id="cancel-heading" class="app-section-title">Cancel outstanding quantity</h2><p class="app-help">Only quantity that is neither invoiced nor dispatched is cancelled. Invoiced quantity stays open for dispatch; unused reservations are released.</p></div></div>
            <form method="POST" action="{{ route('sales.orders.cancel', $order->id) }}" class="flex flex-wrap items-end gap-3 p-4" data-confirm="Cancel all uninvoiced, undispatched quantity on this order? This cannot be undone.">
                @csrf
                <label class="app-label min-w-64 flex-1">Reason<input name="reason" required maxlength="1000" class="app-input" value="{{ old('reason') }}" placeholder="Customer no longer needs the remaining items"><x-form-errors field="reason" /></label>
                <button class="app-button-danger">Cancel outstanding</button>
            </form>
        </section>
        @endcan
    @endif

    <section class="app-panel" aria-labelledby="docs-heading">
        <div class="app-panel-header"><h2 id="docs-heading" class="app-section-title">Invoices and dispatches</h2></div>
        <div class="grid gap-4 p-4 lg:grid-cols-2">
            <div>
                <h3 class="text-sm font-semibold">Invoices</h3>
                <ul class="mt-2 space-y-2 text-sm">
                @forelse($invoices as $invoice)
                    <li class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--app-border)] p-2">
                        <span><a class="app-link font-semibold" href="{{ route('sales.invoices.show', $invoice->id) }}">{{ $invoice->number }}</a> · {{ $invoice->invoice_date }} · due {{ $invoice->due_date ?? '—' }}</span>
                        <span class="flex items-center gap-2 tabular-nums">{{ Money::format($invoice->total_minor, $invoice->currency) }}@if($invoice->status === 'posted') · open {{ Money::format($invoice->outstanding_minor, null, false) }}@endif <x-status-badge :status="$invoice->payment_status" /></span>
                        @if($invoice->status === 'voided')
                            <p class="w-full text-xs text-[var(--app-muted)]">Voided {{ $invoice->voided_at }}: {{ $invoice->void_reason }}</p>
                        @else
                            @can('sales.invoices.void')
                                @if($invoice->void_blocker === null)
                                    <details class="w-full">
                                        <summary class="cursor-pointer text-xs app-link">Void this invoice</summary>
                                        <form method="POST" action="{{ route('sales.invoices.void', $invoice->id) }}" class="mt-2 flex flex-wrap items-end gap-2"
                                              data-confirm="Void {{ $invoice->number }}? The amount is cleared from the customer account and the quantity returns to the order. This cannot be undone.">
                                            @csrf
                                            <label class="app-label grow">Reason
                                                <input name="reason" required minlength="5" maxlength="1000" class="app-input" placeholder="For example: posted against the wrong customer">
                                            </label>
                                            <button class="app-button-danger">Void invoice</button>
                                        </form>
                                    </details>
                                @else
                                    <p class="w-full text-xs text-[var(--app-muted)]">Cannot be voided: {{ $invoice->void_blocker['message'] }}</p>
                                @endif
                            @endcan
                        @endif
                    </li>
                @empty<li class="app-empty">Not invoiced yet.</li>@endforelse
                </ul>
            </div>
            <div>
                <h3 class="text-sm font-semibold">Dispatches</h3>
                <ul class="mt-2 space-y-2 text-sm">
                @forelse($fulfillments as $fulfillment)
                    <li class="space-y-2 rounded-lg border border-[var(--app-border)] p-2">
                        <div class="flex flex-wrap items-center justify-between gap-2"><span><span class="font-semibold">{{ $fulfillment->number }}</span> · {{ $fulfillment->dispatch_date }}@if($fulfillment->recipient) · to {{ $fulfillment->recipient }}@endif</span><x-status-badge :status="$fulfillment->delivery_status" /></div>
                        @if($fulfillment->delivery_status !== 'dispatched')
                            <p class="text-xs">{{ ucfirst($fulfillment->delivery_status) }} {{ $fulfillment->delivered_at }}@if($fulfillment->received_by_name) · received by {{ $fulfillment->received_by_name }}@endif @if($fulfillment->delivery_note) · {{ $fulfillment->delivery_note }}@endif</p>
                        @endif
                        @foreach($fulfillment->attachments as $file)<a class="app-link text-xs" href="{{ route('sales.fulfillments.attachments.show', $file->id) }}">Evidence: {{ $file->original_name }}</a>@endforeach
                        @if($fulfillment->delivery_status === 'dispatched')
                            @can('sales.dispatch.post')
                            <details><summary class="cursor-pointer text-xs font-semibold">Record delivery outcome</summary>
                                <form method="POST" action="{{ route('sales.fulfillments.delivery', $fulfillment->id) }}" enctype="multipart/form-data" class="mt-2 grid gap-2">
                                    @csrf
                                    <fieldset class="flex gap-4 text-sm"><legend class="sr-only">Outcome</legend>
                                        <label class="flex items-center gap-1"><input type="radio" name="outcome" value="delivered" checked> Delivered</label>
                                        <label class="flex items-center gap-1"><input type="radio" name="outcome" value="failed"> Delivery failed</label>
                                    </fieldset>
                                    <label class="app-label">Received by<input name="received_by_name" maxlength="160" class="app-input"></label>
                                    <label class="app-label">Delivered at<input type="datetime-local" name="delivered_at" class="app-input"></label>
                                    <label class="app-label">Note<input name="delivery_note" maxlength="2000" class="app-input"></label>
                                    <label class="app-label">Signed delivery note or photo (PDF, JPG, PNG, max 10 MB)<input type="file" name="evidence" accept=".pdf,.jpg,.jpeg,.png" class="app-input"><span class="app-help">Stored privately; only staff with sales access can open it.</span></label>
                                    <button class="app-button-secondary">Save delivery outcome</button>
                                </form>
                            </details>
                            @endcan
                        @endif
                    </li>
                @empty<li class="app-empty">Nothing dispatched yet.</li>@endforelse
                </ul>
                @if($packings->isNotEmpty())
                    <h3 class="mt-4 text-sm font-semibold">Packing log</h3>
                    <ul class="mt-1 text-xs">@foreach($packings as $packing)<li>Line {{ $packing->line_number }}: {{ $q($packing->quantity) }} packed by {{ $packing->packer_name }} {{ $packing->created_at }}@if($packing->package_reference) ({{ $packing->package_reference }})@endif</li>@endforeach</ul>
                @endif
            </div>
        </div>
    </section>

    <section class="app-panel" aria-labelledby="history-heading">
        <div class="app-panel-header"><h2 id="history-heading" class="app-section-title">History</h2></div>
        <ol class="space-y-1 p-4 text-sm">@forelse($history as $event)<li><span class="text-[var(--app-muted)]">{{ $event->created_at }}</span> · {{ str($event->action)->replace('_', ' ')->ucfirst() }} · {{ $event->actor_name ?? 'System' }}</li>@empty<li>No recorded actions.</li>@endforelse</ol>
    </section>
    <x-attachments type="sales_order" :id="$order->id" />
</div>
@endsection
