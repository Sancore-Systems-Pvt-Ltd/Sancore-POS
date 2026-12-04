@extends('layouts.app')
@section('title', 'Customer payments | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Sales</p><h1 class="app-page-title">Customer payments</h1><p class="app-page-description">Track receipts, allocations and unapplied customer advances without changing stock.</p></div></header>
    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">Payment register</h2><p class="app-help">Latest 100 recorded payments</p></div><span class="app-badge">{{ $payments->count() }} records</span></div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Payment</th><th>Status</th><th>Effective date</th><th class="text-right">Amount</th></tr></thead><tbody>
            @forelse($payments as $payment)
                <tr><td class="font-bold text-slate-950">{{ $payment->number }}</td><td><span class="app-badge">{{ $payment->status }}</span></td><td>{{ $payment->effective_date }}</td><td class="text-right font-bold text-slate-950">{{ $payment->currency }} {{ number_format($payment->amount_minor / 100, 2) }}</td></tr>
            @empty<tr><td colspan="4"><div class="app-empty"><p class="font-semibold text-slate-700">No customer payments yet</p><p class="mt-1">Payments recorded through POS or the payments API will appear here.</p></div></td></tr>@endforelse
        </tbody></table></div>
    </section>
</div>
@endsection
