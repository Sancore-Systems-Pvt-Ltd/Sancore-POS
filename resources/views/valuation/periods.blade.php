@extends('layouts.app')
@section('title', 'Reporting periods | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header"><div><p class="app-eyebrow">Stock valuation</p><h1 class="app-page-title">Reporting periods</h1><p class="app-page-description">Closing a period blocks postings dated inside it: receipts, dispatches, returns, counts, condition moves, supplier bills and payments, and customer payments. Only an administrator can reopen a closed period, with a recorded reason.</p></div></header>
    @include('valuation.partials.nav')
    @if(session('status'))<p class="app-notice app-notice-success">{{ session('status') }}</p>@endif<x-form-errors />
    @foreach($periods->where('revaluation_required', true) as $flagged)
        <p class="app-notice app-notice-error" role="status"><strong>Figures provisional.</strong> {{ $flagged->name ?? $flagged->starts_on.' to '.$flagged->ends_on }} was reopened on {{ $flagged->reopened_at }} by {{ $flagged->reopened_by_name }} ({{ $flagged->reopen_reason }}). Valuation, margin and balance reports for it may change until it is closed again.</p>
    @endforeach
    <section class="app-panel p-4"><h2 class="app-section-title">New period</h2><form method="POST" action="{{ route('valuation.periods.store') }}" class="flex flex-wrap items-end gap-3 mt-3">@csrf
        <label class="app-label">Name<input name="name" maxlength="100" class="app-input" placeholder="e.g. January 2026" value="{{ old('name') }}"></label>
        <label class="app-label">Starts on<input type="date" name="starts_on" required class="app-input" value="{{ old('starts_on') }}"></label>
        <label class="app-label">Ends on<input type="date" name="ends_on" required class="app-input" value="{{ old('ends_on') }}"></label>
        <button class="app-button-primary">Create period</button></form></section>
    <section class="app-panel"><div class="app-panel-header"><h2 class="app-section-title">Periods</h2></div><div class="app-table-wrap"><table class="app-table"><thead><tr><th>Period</th><th>Dates</th><th>Status</th><th>Closed</th><th>Reopened</th><th>Action</th></tr></thead><tbody>
        @forelse($periods as $period)<tr>
            <td class="font-semibold">{{ $period->name ?? $period->starts_on.' to '.$period->ends_on }}</td>
            <td>{{ $period->starts_on }} to {{ $period->ends_on }} <a class="app-link block text-xs" href="{{ route('valuation.reconciliation', ['from' => $period->starts_on, 'to' => $period->ends_on]) }}">Reconcile</a></td>
            <td><x-status-badge :status="$period->status" />@if($period->revaluation_required)<span class="block mt-1"><x-status-badge status="provisional" label="Reopened, figures provisional" /></span>@endif</td>
            <td>@if($period->status === 'closed'){{ $period->closed_at }} by {{ $period->closed_by_name }}<span class="block text-xs">{{ $period->closing_note }}</span>@else-@endif</td>
            <td>@if($period->reopen_count > 0){{ $period->reopened_at }} by {{ $period->reopened_by_name }}<span class="block text-xs">{{ $period->reopen_reason }}</span><span class="block text-xs text-[var(--app-muted)]">Reopened {{ $period->reopen_count }} {{ str('time')->plural($period->reopen_count) }}</span>@else-@endif</td>
            <td>@if($period->status === 'open')<form method="POST" action="{{ route('valuation.periods.close', $period->id) }}" class="flex flex-wrap items-end gap-2" data-confirm="Close this period? Stock and cost postings dated inside it will be blocked.">@csrf<label class="app-label">Closing note<input name="note" required maxlength="2000" class="app-input"></label><button class="app-button-secondary">Close period</button></form>@elseif(auth()->user()->can('administration.periods.reopen'))<form method="POST" action="{{ route('valuation.periods.reopen', $period->id) }}" class="flex flex-wrap items-end gap-2" data-confirm="Reopen this closed period? Backdated postings into it will be allowed again and its reports become provisional until it is closed again.">@csrf<label class="app-label">Reopen reason<input name="reason" required maxlength="500" class="app-input"></label><button class="app-button-secondary">Reopen period</button></form>@endif</td>
        </tr>
        @empty<tr><td colspan="6" class="app-empty">No reporting periods yet.</td></tr>@endforelse
    </tbody></table></div></section>
</div>
@endsection
