@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Customer payments | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Sales</p><h1 class="app-page-title">Customer payments</h1><p class="app-page-description">Track receipts, invoice allocations and customer advances separately from sales and stock.</p></div>
        @can('payments.customer.create')<a class="app-button-primary" href="{{ route('payments.create') }}">Record payment</a>@endcan
    </header>
    @if(session('status'))<p class="app-notice app-notice-success" role="status">{{ session('status') }}</p>@endif
    <section class="app-panel p-4">
        <form method="GET" action="{{ route('payments.index') }}" class="app-form-grid items-end">
            <label class="app-label">Customer<select name="customer_id" class="app-input"><option value="">All customers</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" @selected((string)request('customer_id') === (string)$customer->id)>{{ $customer->display_name }} - {{ $customer->account_number }}</option>@endforeach</select></label>
            <label class="app-label">Tender<select name="tender_id" class="app-input"><option value="">All tenders</option>@foreach($tenders as $tender)<option value="{{ $tender->id }}" @selected((string)request('tender_id') === (string)$tender->id)>{{ $tender->name }}</option>@endforeach</select></label>
            <label class="app-label">Reference<input name="reference" class="app-input" value="{{ request('reference') }}" placeholder="Payment or external reference"></label>
            <label class="app-label">Status<select name="status" class="app-input"><option value="">All statuses</option><option value="recorded" @selected(request('status') === 'recorded')>Recorded</option><option value="reversed" @selected(request('status') === 'reversed')>Reversed</option><option value="reversal" @selected(request('status') === 'reversal')>Reversal</option></select></label>
            <div class="flex gap-2"><button class="app-button-secondary">Filter</button><a class="app-button-ghost" href="{{ route('payments.index') }}">Clear</a></div>
        </form>
    </section>
    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">Payment register</h2><p class="app-help">Received, allocated and still available amounts are shown independently.</p></div><span class="app-badge">{{ $payments->count() }} records</span></div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Payment</th><th>Customer</th><th>Tender / reference</th><th>Status</th><th>Date</th><th class="text-right">Received</th><th class="text-right">Allocated</th><th class="text-right">Advance</th></tr></thead><tbody>
            @forelse($payments as $payment)
                <tr>
                    <td><a class="app-link font-bold" href="{{ route('payments.show', $payment->id) }}">{{ $payment->number }}</a></td>
                    <td><span class="font-semibold">{{ $payment->customer_name }}</span><span class="block text-xs text-[var(--app-muted)]">{{ $payment->account_number }}</span></td>
                    <td>{{ $payment->tender_name }}<span class="block text-xs text-[var(--app-muted)]">{{ $payment->external_reference ?? 'No external reference' }}</span></td>
                    <td><x-status-badge :status="$payment->status" /></td><td>{{ $payment->effective_date }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($payment->amount_minor, $payment->currency) }}</td>
                    <td class="text-right tabular-nums">{{ Money::format($payment->allocated_minor, $payment->currency) }}</td>
                    <td class="text-right font-semibold tabular-nums">{{ Money::format($payment->available_minor, $payment->currency) }}</td>
                </tr>
            @empty<tr><td colspan="8"><div class="app-empty"><p class="font-semibold">No payments match these filters</p><p class="mt-1">Record a payment or broaden the filters.</p></div></td></tr>@endforelse
        </tbody></table></div>
    </section>
</div>
@endsection
