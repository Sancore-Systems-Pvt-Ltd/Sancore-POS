@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', 'Record customer payment | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow"><a class="app-link" href="{{ route('payments.index') }}">Customer payments</a></p><h1 class="app-page-title">Record payment</h1><p class="app-page-description">Allocate a receipt across open invoices; any unused amount remains as a customer advance.</p></div></header>
    <x-form-errors />
    <section class="app-panel p-4">
        <form method="GET" action="{{ route('payments.create') }}" class="flex flex-wrap items-end gap-3">
            <label class="app-label min-w-72 flex-1">Customer<select name="customer_id" class="app-input" required><option value="">Choose customer</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" @selected((string)$customerId === (string)$customer->id)>{{ $customer->display_name }} - {{ $customer->account_number }}</option>@endforeach</select></label>
            <button class="app-button-secondary">Load open invoices</button>
        </form>
    </section>
    @if($customerId)
    <form method="POST" action="{{ route('payments.store') }}" class="space-y-6" data-confirm="Record this customer receipt and the entered allocations?">
        @csrf
        <input type="hidden" name="posting_key" value="{{ old('posting_key', (string) Illuminate\Support\Str::uuid()) }}"><input type="hidden" name="customer_id" value="{{ $customerId }}">
        <section class="app-panel p-4">
            <div class="app-form-grid">
                <label class="app-label">Location<select name="location_id" class="app-input" required>@foreach($locations as $location)<option value="{{ $location->id }}" @selected((string)old('location_id') === (string)$location->id)>{{ $location->name }}</option>@endforeach</select></label>
                <label class="app-label">Tender<select name="tender_id" class="app-input" required><option value="">Choose tender</option>@foreach($tenders as $tender)<option value="{{ $tender->id }}" data-type="{{ $tender->type }}" @selected((string)old('tender_id') === (string)$tender->id)>{{ $tender->name }}{{ $tender->reference_required ? ' - reference required' : '' }}</option>@endforeach</select></label>
                <label class="app-label">Amount<input name="amount" inputmode="decimal" class="app-input" required value="{{ old('amount') }}" placeholder="0.00"></label>
                <label class="app-label">Effective date<input type="date" name="effective_date" class="app-input" required value="{{ old('effective_date', now()->toDateString()) }}"></label>
                <label class="app-label">External reference / evidence<input name="external_reference" maxlength="160" class="app-input" value="{{ old('external_reference') }}" placeholder="Terminal slip or bank reference"></label>
                <label class="app-label">Cash session<select name="cash_session_id" class="app-input"><option value="">Not a cash payment</option>@foreach($sessions as $session)<option value="{{ $session->id }}" @selected((string)old('cash_session_id') === (string)$session->id)>#{{ $session->id }} - {{ $session->register_name }}</option>@endforeach</select></label>
                <label class="app-label">Register<select name="register_id" class="app-input"><option value="">No register (non-cash)</option>@foreach($sessions as $session)<option value="{{ $session->register_id }}" @selected((string)old('register_id') === (string)$session->register_id)>{{ $session->register_name }}</option>@endforeach</select></label>
            </div>
            <p class="app-help mt-3">Cash requires your open session and its register. Manual card and bank tenders require an external evidence reference.</p>
        </section>
        @can('payments.customer.allocate')
        <section class="app-panel">
            <div class="app-panel-header"><div><h2 class="app-section-title">Invoice allocations</h2><p class="app-help">Invoices are ordered oldest due first. Leave a row blank to keep that part as an advance.</p></div></div>
            <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Invoice</th><th>Invoice date</th><th>Due date</th><th class="text-right">Outstanding</th><th>Allocate now</th></tr></thead><tbody>
            @forelse($invoices as $index => $invoice)<tr><td class="font-semibold">{{ $invoice->number }}</td><td>{{ $invoice->invoice_date }}</td><td>{{ $invoice->due_date ?? 'No due date' }}</td><td class="text-right tabular-nums">{{ Money::format($invoice->outstanding_minor, $invoice->currency) }}</td><td><input type="hidden" name="allocations[{{ $index }}][invoice_id]" value="{{ $invoice->id }}"><label class="sr-only" for="allocation-{{ $invoice->id }}">Amount for {{ $invoice->number }}</label><input id="allocation-{{ $invoice->id }}" name="allocations[{{ $index }}][amount]" inputmode="decimal" class="app-input-sm w-36" value="{{ old("allocations.$index.amount") }}" placeholder="0.00"></td></tr>
            @empty<tr><td colspan="5" class="app-empty">This customer has no open posted invoices. The full payment will be retained as an advance.</td></tr>@endforelse
            </tbody></table></div>
        </section>
        @else
        <p class="app-notice">You can record this receipt as an advance. A user with payment allocation permission can apply it later.</p>
        @endcan
        <button class="app-button-primary">Record customer payment</button>
    </form>
    @endif
</div>
@endsection
