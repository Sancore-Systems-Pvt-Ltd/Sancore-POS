@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Returns | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Sales</p><h1 class="app-page-title">Returns & exchanges</h1><p class="app-page-description">Find the original dispatch, approve expected goods, record actual condition and control the resulting credit.</p></div></header>
    @if(session('status'))<p class="app-notice app-notice-success">{{ session('status') }}</p>@endif
    <x-form-errors />
    @can('returns.manage')
    <section class="app-panel p-4">
        <h2 class="app-section-title">Find an invoice</h2>
        <form method="GET" action="{{ route('returns.index') }}" class="mt-3 flex flex-wrap items-end gap-3"><label class="app-label min-w-72 flex-1">Invoice number, customer or account<input name="find" class="app-input" value="{{ request('find') }}" placeholder="INV-CMB-000001 or Lanka Traders"></label><button class="app-button-secondary">Find sale</button></form>
        <div class="mt-4 app-table-wrap"><table class="app-table"><thead><tr><th>Invoice</th><th>Customer</th><th>Date</th><th class="text-right">Total</th><th></th></tr></thead><tbody>@forelse($invoices as $invoice)<tr><td class="font-semibold">{{ $invoice->number }}</td><td>{{ $invoice->customer_name ?? 'Walk-in customer' }}</td><td>{{ $invoice->invoice_date }}</td><td class="text-right">{{ Money::format($invoice->total_minor, $invoice->currency) }}</td><td><a class="app-button-secondary" href="{{ route('returns.create', ['invoice_id' => $invoice->id]) }}">Check eligibility</a></td></tr>@empty<tr><td colspan="5" class="app-empty">No posted invoice matches that search.</td></tr>@endforelse</tbody></table></div>
    </section>
    @endcan
    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">Return register</h2><p class="app-help">Newest requests first</p></div></div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Return</th><th>Invoice</th><th>Customer</th><th>Status</th><th>Reason</th><th>Requested</th></tr></thead><tbody>
            @forelse($returns as $return)<tr><td><a class="app-link font-bold" href="{{ route('returns.show', $return->id) }}">{{ $return->number }}</a></td><td>{{ $return->invoice_number }}</td><td>{{ $return->customer_name ?? 'Walk-in customer' }}</td><td><x-status-badge :status="$return->status" /></td><td class="max-w-xl">{{ $return->reason }}</td><td>{{ $return->created_at }}</td></tr>
            @empty<tr><td colspan="6" class="app-empty">No customer returns have been requested.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    @can('returns.credits.post')
    <section class="app-panel p-4"><h2 class="app-section-title">Financial-only credit</h2><p class="app-help mt-1">No stock moves. An exact approved exception for returns.credits.post is mandatory.</p><form method="POST" action="{{ route('returns.credits.financial') }}" class="app-form-grid mt-3" data-confirm="Post this financial-only credit without receiving goods?">@csrf<input type="hidden" name="posting_key" value="{{ Illuminate\Support\Str::uuid() }}"><label class="app-label">Invoice ID<input name="sales_invoice_id" type="number" min="1" required class="app-input"></label><label class="app-label">Amount<input name="amount" inputmode="decimal" required class="app-input" placeholder="0.00"></label><label class="app-label">Approval ID<input name="approval_id" type="number" min="1" required class="app-input"></label><label class="app-label">Reason<input name="reason" maxlength="1000" required class="app-input" placeholder="Pricing or service correction"></label><div><button class="app-button-danger">Post financial credit</button></div></form></section>
    @endcan
</div>
@endsection
