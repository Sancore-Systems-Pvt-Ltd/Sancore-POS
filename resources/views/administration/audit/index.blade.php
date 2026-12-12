@extends('layouts.app')
@section('title', 'Audit log | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Administration</p><h1 class="app-page-title">Audit log</h1><p class="app-page-description">Every recorded sign-in, posting, reversal, approval, role change, reprint and configuration change across all modules. Audit events are append-only and cannot be edited or deleted.</p></div>
    </header>
    <section class="app-panel p-4" aria-label="Filters">
        <form method="GET" action="{{ route('audit.index') }}" class="app-form-grid items-end">
            <label class="app-label">From<input type="date" name="from" class="app-input" value="{{ $filters['from'] ?? '' }}"></label>
            <label class="app-label">To<input type="date" name="to" class="app-input" value="{{ $filters['to'] ?? '' }}"></label>
            <label class="app-label">Module<select name="module" class="app-input"><option value="">All modules</option>@foreach($modules as $code => $label)<option value="{{ $code }}" @selected(($filters['module'] ?? '') === $code)>{{ $label }}</option>@endforeach</select></label>
            <label class="app-label">Action<select name="action" class="app-input"><option value="">All actions</option>@foreach($actions as $action)<option value="{{ $action }}" @selected(($filters['action'] ?? '') === $action)>{{ str($action)->replace('_', ' ')->ucfirst() }}</option>@endforeach</select></label>
            <label class="app-label">Actor<select name="actor_id" class="app-input"><option value="">Anyone</option>@foreach($actors as $actor)<option value="{{ $actor->id }}" @selected((string) ($filters['actor_id'] ?? '') === (string) $actor->id)>{{ $actor->name }}</option>@endforeach</select></label>
            <label class="app-label">Record type<input name="subject_type" class="app-input" value="{{ $filters['subject_type'] ?? '' }}" placeholder="e.g. sales_invoice"></label>
            <label class="app-label">Record ID<input name="subject_id" inputmode="numeric" class="app-input" value="{{ $filters['subject_id'] ?? '' }}"></label>
            <label class="app-label">Details contain<input name="search" class="app-input" value="{{ $filters['search'] ?? '' }}" placeholder="Number, reason, reference"></label>
            <div class="flex gap-2"><button class="app-button-secondary">Filter</button><a class="app-button-ghost" href="{{ route('audit.index') }}">Clear</a></div>
        </form>
    </section>
    <section class="app-panel">
        <div class="app-panel-header"><div><h2 class="app-section-title">Events</h2><p class="app-help">Newest first. Open an event to see its full details and other events for the same record.</p></div><span class="app-badge">{{ number_format($events->total()) }} events</span></div>
        <div class="app-table-wrap"><table class="app-table">
            <caption class="sr-only">Audit events</caption>
            <thead><tr><th scope="col">When</th><th scope="col">Module</th><th scope="col">Action</th><th scope="col">Actor</th><th scope="col">Record</th><th scope="col">Reason</th><th scope="col"><span class="sr-only">Open</span></th></tr></thead>
            <tbody>
            @forelse($events as $event)
                <tr>
                    <td class="whitespace-nowrap tabular-nums">{{ $event->created_at }}@if($event->effective_date)<span class="block text-xs text-[var(--app-muted)]">Business date {{ $event->effective_date }}</span>@endif</td>
                    <td><span class="app-badge">{{ $event->module }}</span><span class="block text-xs text-[var(--app-muted)]">{{ $event->module_label }}</span></td>
                    <td class="font-semibold">{{ str($event->action)->replace('_', ' ')->ucfirst() }}</td>
                    <td>{{ $event->actor_name ?? 'System' }}</td>
                    <td>@if($event->subject_url)<a class="app-link" href="{{ $event->subject_url }}">{{ str($event->subject_type)->replace('_', ' ') }} #{{ $event->subject_id }}</a>@else{{ str($event->subject_type)->replace('_', ' ') }} #{{ $event->subject_id }}@endif</td>
                    <td class="max-w-xs truncate" title="{{ $event->reason }}">{{ $event->reason ?? '—' }}</td>
                    <td><a class="app-link" href="{{ route('audit.show', [$event->source, $event->event_id]) }}">Details<span class="sr-only"> for event {{ $event->event_id }}</span></a></td>
                </tr>
            @empty
                <tr><td colspan="7"><div class="app-empty"><p class="font-semibold">No audit events match these filters</p><p class="mt-1">Broaden the date range or clear the filters.</p></div></td></tr>
            @endforelse
            </tbody>
        </table></div>
        <div class="p-4">{{ $events->links() }}</div>
    </section>
</div>
@endsection
