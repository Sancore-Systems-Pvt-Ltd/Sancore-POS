@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Sales orders | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Sales</p><h1 class="app-page-title">Orders & fulfilment</h1><p class="app-page-description">Follow each order from reservation through invoicing, packing, dispatch and payment.</p></div>
        <div class="flex flex-wrap gap-2">
            @can('sales.orders.manage')<a href="{{ route('sales.orders.create') }}" class="app-button-primary">New sales order</a>@endcan
            @can('pos.view')<a href="{{ route('pos.index') }}" class="app-button-secondary">Counter sale</a>@endcan
        </div>
    </header>
    @if(session('status'))<p class="app-notice app-notice-success" role="status">{{ session('status') }}</p>@endif

    <nav class="app-subnav" aria-label="Sales records">
        @foreach(['orders' => 'Orders', 'invoices' => 'Invoices', 'dispatches' => 'Dispatches'] as $key => $label)
            <a href="{{ route('sales.index', array_filter(['tab' => $key, 'q' => $filters['q'] ?? null])) }}" @class(['app-nav-link', 'app-nav-link-active' => $tab === $key]) @if($tab === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    <form method="GET" class="app-panel flex flex-wrap items-end gap-3 p-4" role="search">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <label class="app-label">Search<input name="q" value="{{ $filters['q'] ?? '' }}" class="app-input" placeholder="Number, customer or reference"></label>
        @if($tab === 'orders')
            <label class="app-label">Status
                <select name="status" class="app-input">
                    <option value="">Any status</option>
                    @foreach(['draft', 'confirmed', 'partially_fulfilled', 'fulfilled', 'cancelled'] as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ str($status)->replace('_', ' ')->ucfirst() }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button class="app-button-secondary">Filter</button>
    </form>

    @if($tab === 'orders')
        <section class="app-panel" aria-labelledby="orders-heading">
            <div class="app-panel-header"><h2 id="orders-heading" class="app-section-title">Sales orders</h2><span class="app-badge">{{ $orders->count() }} shown</span></div>
            <div class="app-table-wrap"><table class="app-table">
                <thead><tr><th scope="col">Order</th><th scope="col">Customer</th><th scope="col">Order date</th><th scope="col">Expected</th><th scope="col" class="text-right">Total</th><th scope="col">Fulfilment</th></tr></thead>
                <tbody>
                @forelse($orders as $order)
                    <tr>
                        <td><a class="app-link font-semibold" href="{{ route('sales.orders.show', $order->id) }}">{{ $order->number ?? 'Draft #'.$order->id }}</a>@if($order->customer_reference)<span class="block text-xs text-[var(--app-muted)]">Ref {{ $order->customer_reference }}</span>@endif</td>
                        <td>{{ $order->customer_name }}</td><td>{{ $order->order_date }}</td><td>{{ $order->expected_date ?? '—' }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($order->total_minor, $order->currency) }}</td>
                        <td><x-status-badge :status="$order->status" /></td>
                    </tr>
                @empty<tr><td colspan="6"><div class="app-empty">No sales orders match.</div></td></tr>@endforelse
                </tbody>
            </table></div>
        </section>
    @elseif($tab === 'invoices')
        <section class="app-panel" aria-labelledby="invoices-heading">
            <div class="app-panel-header"><h2 id="invoices-heading" class="app-section-title">Invoices</h2><span class="app-badge">{{ $invoices->count() }} shown</span></div>
            <div class="app-table-wrap"><table class="app-table">
                <thead><tr><th scope="col">Invoice</th><th scope="col">Customer</th><th scope="col">Date</th><th scope="col">Due</th><th scope="col" class="text-right">Total</th><th scope="col" class="text-right">Outstanding</th><th scope="col">Payment</th></tr></thead>
                <tbody>
                @forelse($invoices as $invoice)
                    <tr>
                        <td class="font-semibold">@if($invoice->sales_order_id)<a class="app-link" href="{{ route('sales.orders.show', $invoice->sales_order_id) }}">{{ $invoice->number }}</a>@else<a class="app-link" href="{{ route('pos.receipts.show', $invoice->id) }}">{{ $invoice->number }}</a>@endif</td>
                        <td>{{ $invoice->customer_name ?? 'Walk-in' }}</td><td>{{ $invoice->invoice_date }}</td><td>{{ $invoice->due_date ?? '—' }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($invoice->total_minor, $invoice->currency) }}</td>
                        <td class="text-right tabular-nums">{{ Money::format($invoice->outstanding_minor, $invoice->currency) }}</td>
                        <td><x-status-badge :status="$invoice->payment_status" /></td>
                    </tr>
                @empty<tr><td colspan="7"><div class="app-empty">No invoices match.</div></td></tr>@endforelse
                </tbody>
            </table></div>
        </section>
    @else
        <section class="app-panel" aria-labelledby="dispatch-heading">
            <div class="app-panel-header"><h2 id="dispatch-heading" class="app-section-title">Dispatches</h2><span class="app-badge">{{ $fulfillments->count() }} shown</span></div>
            <div class="app-table-wrap"><table class="app-table">
                <thead><tr><th scope="col">Dispatch</th><th scope="col">Order / invoice</th><th scope="col">Date</th><th scope="col">Recipient</th><th scope="col">Delivery</th></tr></thead>
                <tbody>
                @forelse($fulfillments as $fulfillment)
                    <tr>
                        <td class="font-semibold">{{ $fulfillment->number }}</td>
                        <td>@if($fulfillment->sales_order_id)<a class="app-link" href="{{ route('sales.orders.show', $fulfillment->sales_order_id) }}">{{ $fulfillment->order_number }}</a>@else{{ $fulfillment->invoice_number }}@endif</td>
                        <td>{{ $fulfillment->dispatch_date }}</td><td>{{ $fulfillment->recipient ?? '—' }}</td>
                        <td><x-status-badge :status="$fulfillment->delivery_status" /></td>
                    </tr>
                @empty<tr><td colspan="5"><div class="app-empty">No dispatches yet.</div></td></tr>@endforelse
                </tbody>
            </table></div>
        </section>
    @endif
</div>
@endsection
