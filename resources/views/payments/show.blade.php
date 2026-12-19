@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', $payment->number.' | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow"><a class="app-link" href="{{ route('payments.index') }}">Customer payments</a></p><h1 class="app-page-title">{{ $payment->number }}</h1><p class="app-page-description">{{ $payment->customer_name }} - {{ $payment->account_number }} - {{ $payment->tender_name }}</p></div><x-status-badge :status="$payment->status" /></header>
    @if(session('status'))<p class="app-notice app-notice-success" role="status">{{ session('status') }}</p>@endif
    <x-form-errors />
    <div class="grid gap-4 lg:grid-cols-3">
        <section class="app-panel p-4"><h2 class="app-section-title">Receipt</h2><dl class="app-dl mt-2"><dt>Received</dt><dd>{{ Money::format($payment->amount_minor, $payment->currency) }}</dd><dt>Effective date</dt><dd>{{ $payment->effective_date }}</dd><dt>Recorded at</dt><dd>{{ $payment->recorded_at }}</dd><dt>External reference</dt><dd>{{ $payment->external_reference ?? 'None' }}</dd></dl></section>
        <section class="app-panel p-4"><h2 class="app-section-title">Available advance</h2><p class="mt-2 text-2xl font-bold tabular-nums">{{ Money::format($availableMinor, $payment->currency) }}</p><p class="app-help mt-2">Original receipt less active invoice allocations.</p></section>
        <section class="app-panel p-4"><h2 class="app-section-title">Register evidence</h2><dl class="app-dl mt-2"><dt>Register</dt><dd>{{ $payment->register_id ? '#'.$payment->register_id : 'None' }}</dd><dt>Cash session</dt><dd>{{ $payment->cash_session_id ? '#'.$payment->cash_session_id : 'None' }}</dd>@if($payment->reversal_reason)<dt>Reversal reason</dt><dd>{{ $payment->reversal_reason }}</dd>@endif</dl></section>
    </div>
    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">Allocations</h2><p class="app-help">Unapplied rows remain in the audit trail and no longer reduce either balance.</p></div></div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Invoice</th><th class="text-right">Amount</th><th>Status</th><th>Action</th></tr></thead><tbody>
        @forelse($allocations as $allocation)
            <tr>
                <td>@can('sales.view')<a class="app-link" href="{{ route('sales.invoices.show', $allocation->sales_invoice_id) }}">{{ $allocation->invoice_number }}</a>@else{{ $allocation->invoice_number }}@endcan</td>
                <td class="text-right tabular-nums">{{ Money::format($allocation->amount_minor, $payment->currency) }}</td>
                <td>
                    @if($allocation->reversed_at)
                        <x-status-badge status="reversed" label="Unapplied" />
                        <span class="block text-xs">{{ $allocation->reversal_reason }} - {{ $allocation->reversed_by_name }}</span>
                    @else
                        <x-status-badge status="active" label="Applied" />
                    @endif
                </td>
                <td>
                    @if(!$allocation->reversed_at && $payment->status === 'recorded')
                        @can('payments.customer.allocate')
                            <form method="POST" action="{{ route('payments.allocations.unapply', $allocation->id) }}" class="flex gap-2" data-confirm="Unapply this allocation and reopen the invoice balance?">
                                @csrf
                                <input name="reason" required maxlength="1000" class="app-input-sm" placeholder="Reason">
                                <button class="app-button-danger">Unapply</button>
                            </form>
                        @endcan
                    @endif
                </td>
            </tr>
        @empty<tr><td colspan="4" class="app-empty">This payment has not been allocated.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    @if($payment->status === 'recorded' && $availableMinor > 0)
    @can('payments.customer.allocate')
    <section class="app-panel p-4"><h2 class="app-section-title">Apply advance</h2><form method="POST" action="{{ route('payments.allocate', $payment->id) }}" class="mt-3 flex flex-wrap items-end gap-3" data-confirm="Apply this advance to the selected invoice?">@csrf<label class="app-label min-w-72">Open invoice<select name="invoice_id" class="app-input" required><option value="">Choose invoice</option>@foreach($openInvoices as $invoice)<option value="{{ $invoice->id }}">{{ $invoice->number }} - due {{ Money::format($invoice->outstanding_minor, $invoice->currency) }}</option>@endforeach</select></label><label class="app-label">Amount<input name="amount" inputmode="decimal" class="app-input" required placeholder="0.00"></label><button class="app-button-primary">Apply advance</button></form></section>
    @endcan
    @endif
    @if($payment->status === 'recorded')
    @can('payments.customer.reverse')
    <section class="app-panel p-4"><h2 class="app-section-title">Reverse payment</h2><p class="app-help mt-1">All active allocations are unapplied. A cash reversal is paid from your current open session, linked back to the original session.</p><form method="POST" action="{{ route('payments.reverse', $payment->id) }}" class="mt-3 flex flex-wrap items-end gap-3" data-confirm="Reverse this entire customer payment? This creates linked financial and cash events.">@csrf<label class="app-label min-w-72 flex-1">Reason<input name="reason" required maxlength="1000" class="app-input" placeholder="Reason for reversal"></label><button class="app-button-danger">Reverse payment</button></form></section>
    @endcan
    @endif
    <x-attachments type="customer_payment" :id="$payment->id" />
</div>
@endsection
