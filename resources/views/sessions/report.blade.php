@extends('layouts.app')
@section('title', 'Closing report · session #'.$session->id)
@use('App\Shared\Support\Money')
@section('content')
<article class="mx-auto my-6 max-w-3xl space-y-6 rounded-2xl bg-white p-8 shadow-sm print:shadow-none dark:bg-slate-900">
    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 pb-4 dark:border-slate-700">
        <div>
            <p class="app-eyebrow">{{ $session->status === 'open' ? 'Preview — session still open' : 'Closing report' }}</p>
            <h1 class="text-2xl font-black">Cash session #{{ $session->id }}</h1>
            <p class="text-sm">{{ $session->register_name }} · cashier {{ $session->cashier_name }}</p>
            <p class="text-sm">Opened {{ $session->opened_at }} · closed {{ $session->closed_at ?? 'not yet' }}</p>
        </div>
        <x-status-badge :status="$session->status" />
    </header>
    <table class="w-full text-sm">
        <tbody>
            <tr class="border-b border-slate-200 dark:border-slate-700"><th class="py-2 text-left">Opening cash</th><td class="py-2 text-right">{{ Money::format($summary['opening_cash_minor']) }}</td></tr>
            @foreach($summary['by_category'] as $row)
                <tr class="border-b border-slate-100 dark:border-slate-800"><td class="py-2 pl-4">{{ $row['direction'] === 'in' ? 'Add' : 'Less' }}: {{ $labels[$row['category']] ?? $row['label'] }} ({{ $row['entries'] }})</td><td class="py-2 text-right">{{ $row['direction'] === 'in' ? '' : '−' }}{{ Money::format($row['amount_minor']) }}</td></tr>
            @endforeach
            <tr class="border-b-2 border-slate-400"><th class="py-2 text-left">Expected drawer cash</th><td class="py-2 text-right font-bold">{{ Money::format($summary['expected_cash_minor']) }}</td></tr>
            <tr><th class="py-2 text-left">Cashier count</th><td class="py-2 text-right">{{ Money::format($summary['actual_cash_minor']) }}</td></tr>
            <tr><th class="py-2 text-left">Variance</th><td class="py-2 text-right font-bold">{{ Money::format($summary['variance_minor']) }} {{ ($summary['variance_minor'] ?? 0) < 0 ? '(shortage)' : (($summary['variance_minor'] ?? 0) > 0 ? '(excess)' : '(balanced)') }}</td></tr>
        </tbody>
    </table>
    @if($summary['excluded_non_cash'] || $summary['unpaid_credit_minor'])
        <section>
            <h2 class="font-bold">Not in the drawer</h2>
            <ul class="mt-2 text-sm">
                @foreach($summary['excluded_non_cash'] as $row)<li>{{ $row['tender'] }} ({{ $row['entries'] }}): {{ Money::format($row['amount_minor']) }}</li>@endforeach
                @if($summary['unpaid_credit_minor'])<li>Sold on account: {{ Money::format($summary['unpaid_credit_minor']) }}</li>@endif
            </ul>
        </section>
    @endif
    <section>
        <h2 class="font-bold">Signed counts</h2>
        <ul class="mt-2 space-y-1 text-sm">
            @foreach($counts as $count)<li>{{ ucfirst($count->count_role) }} {{ $count->counter_name }} · {{ $count->created_at }} · counted {{ Money::format($count->actual_minor) }} · variance {{ Money::format($count->variance_minor) }}@if($count->reason) · “{{ $count->reason }}”@endif</li>@endforeach
        </ul>
    </section>
    @if($session->status === 'reconciled')
        <p class="text-sm">Reconciled by {{ $session->reviewer_name }} on {{ $session->reconciled_at }}. Custody: {{ $session->custodian_name ?? $session->reviewer_name }} {{ $session->handover_reference }}. Note: {{ $session->reconciliation_note }}</p>
    @endif
    <p class="text-xs text-slate-500">Report generated {{ $summary['generated_at'] }}. Closed-session figures are frozen at closing and later corrections are posted to the session that pays them.</p>
    <div class="flex gap-3 print:hidden"><button type="button" onclick="window.print()" class="app-button-primary">Print report</button><a href="{{ route('sessions.show', $session->id) }}" class="app-button-secondary">Back to session</a></div>
</article>
@endsection
