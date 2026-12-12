@extends('layouts.app')
@section('title', 'Customers | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Sales</p><h1 class="app-page-title">Customers</h1><p class="app-page-description">Find a customer by name, mobile number or account number to see their past receipts and what they bought.</p></div>
        @can('parties.view')<a class="app-button-secondary" href="{{ route('parties.index') }}">Customer records</a>@endcan
    </header>
    <section class="app-panel p-4">
        <form method="GET" action="{{ route('customers.index') }}" class="flex flex-wrap items-end gap-2" role="search">
            <label class="app-label min-w-0 flex-1" for="customer-search">Name, mobile or account number
                <input id="customer-search" name="q" value="{{ $search }}" class="app-input" placeholder="e.g. Nimal or 077 123 4567" autofocus autocomplete="off">
            </label>
            <button class="app-button-primary">Search</button>
            @if($search !== '')<a class="app-button-secondary" href="{{ route('customers.index') }}">Clear</a>@endif
        </form>
    </section>
    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">{{ $search !== '' ? 'Matching customers' : 'All customers' }}</h2><p class="app-help">Customers who bought most recently are listed first.</p></div><span class="app-badge">{{ $customers->total() }} {{ \Illuminate\Support\Str::plural('customer', $customers->total()) }}</span></div>
        <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Customer</th><th>Mobile</th><th>Account</th><th class="text-right">Purchases</th><th>Last purchase</th><th><span class="sr-only">Actions</span></th></tr></thead><tbody>
            @forelse($customers as $customer)
                <tr>
                    <td><a class="app-link font-bold" href="{{ route('customers.show', $customer->id) }}">{{ $customer->display_name }}</a>@if(! $customer->active)<span class="ml-2 text-xs font-semibold text-slate-500">(inactive)</span>@endif
                        @if($customer->email)<span class="block text-xs text-slate-500 dark:text-slate-400">{{ $customer->email }}</span>@endif</td>
                    <td class="tabular-nums">{{ $customer->phone ?? '—' }}</td>
                    <td class="font-mono text-sm">{{ $customer->account_number }}</td>
                    <td class="text-right tabular-nums">{{ $customer->purchase_count }}</td>
                    <td>{{ $customer->last_purchase_at ? \Illuminate\Support\Carbon::parse($customer->last_purchase_at)->format('Y-m-d H:i') : 'No purchases yet' }}</td>
                    <td class="text-right"><a class="app-button-secondary" href="{{ route('customers.show', $customer->id) }}">History</a></td>
                </tr>
            @empty<tr><td colspan="6"><div class="app-empty"><p class="font-semibold">No customer matches “{{ $search }}”</p><p class="mt-1">Check the spelling, try the last digits of the mobile number, or register the customer at the counter.</p></div></td></tr>@endforelse
        </tbody></table></div>
        @if($customers->hasPages())<div class="border-t border-slate-200 p-4 dark:border-slate-800">{{ $customers->links() }}</div>@endif
    </section>
</div>
@endsection
