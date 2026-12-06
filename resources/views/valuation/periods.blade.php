@extends('layouts.app')
@section('title', 'Reporting periods | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Stock valuation</p><h1 class="app-page-title">Reporting periods</h1><p class="app-page-description">Closing a period blocks every stock and cost posting dated inside it, including receipts, dispatches, returns, counts and condition moves.</p></div></header>
    @include('valuation.partials.nav')
    @if(session('status'))<p class="app-notice app-notice-success">{{ session('status') }}</p>@endif<x-form-errors />
    <section class="app-panel p-4"><h2 class="app-section-title">New period</h2><form method="POST" action="{{ route('valuation.periods.store') }}" class="flex flex-wrap items-end gap-3 mt-3">@csrf
        <label class="app-label">Name<input name="name" maxlength="100" class="app-input" placeholder="e.g. January 2026" value="{{ old('name') }}"></label>
        <label class="app-label">Starts on<input type="date" name="starts_on" required class="app-input" value="{{ old('starts_on') }}"></label>
        <label class="app-label">Ends on<input type="date" name="ends_on" required class="app-input" value="{{ old('ends_on') }}"></label>
        <button class="app-button-primary">Create period</button></form></section>
    <section class="app-panel"><div class="app-panel-header"><h2 class="app-section-title">Periods</h2></div><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Period</th><th>Dates</th><th>Status</th><th>Closed</th><th>Action</th></tr></thead><tbody>
        @forelse($periods as $period)<tr>
            <td class="font-semibold">{{ $period->name ?? $period->starts_on.' to '.$period->ends_on }}</td>
            <td>{{ $period->starts_on }} to {{ $period->ends_on }} <a class="app-link block text-xs" href="{{ route('valuation.reconciliation', ['from' => $period->starts_on, 'to' => $period->ends_on]) }}">Reconcile</a></td>
            <td><x-status-badge :status="$period->status" /></td>
            <td>@if($period->status === 'closed'){{ $period->closed_at }} by {{ $period->closed_by_name }}<span class="block text-xs">{{ $period->closing_note }}</span>@else-@endif</td>
            <td>@if($period->status === 'open')<form method="POST" action="{{ route('valuation.periods.close', $period->id) }}" class="flex flex-wrap items-end gap-2" data-confirm="Close this period? Stock and cost postings dated inside it will be blocked.">@csrf<label class="app-label">Closing note<input name="note" required maxlength="2000" class="app-input"></label><button class="app-button-secondary">Close period</button></form>@endif</td>
        </tr>
        @empty<tr><td colspan="5" class="app-empty">No reporting periods yet.</td></tr>@endforelse
    </tbody></table></div></section>
</div>
@endsection
