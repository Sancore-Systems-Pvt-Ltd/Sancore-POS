@extends('layouts.app')
@section('title', 'Audit event | SanCore POS')
@section('content')
@php
    $scalar = fn ($value) => is_scalar($value) || $value === null ? (string) ($value ?? '—') : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
@endphp
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Audit log · {{ $event->module_label }}</p><h1 class="app-page-title">{{ str($event->action)->replace('_', ' ')->ucfirst() }}</h1><p class="app-page-description">Recorded evidence. This event cannot be changed.</p></div>
        <a class="app-button-ghost" href="{{ route('audit.index') }}">← Back to audit log</a>
    </header>
    <section class="app-panel p-5">
        <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div><dt class="app-label">Recorded at</dt><dd class="tabular-nums">{{ $event->created_at }}</dd></div>
            <div><dt class="app-label">Business date</dt><dd>{{ $event->effective_date ?? \Illuminate\Support\Carbon::parse($event->created_at)->toDateString() }}</dd></div>
            <div><dt class="app-label">Actor</dt><dd>{{ $event->actor_name ?? 'System' }}</dd></div>
            <div><dt class="app-label">Record</dt><dd>@if($event->subject_url)<a class="app-link" href="{{ $event->subject_url }}">{{ str($event->subject_type)->replace('_', ' ') }} #{{ $event->subject_id }}</a>@else{{ str($event->subject_type)->replace('_', ' ') }} #{{ $event->subject_id }}@endif</dd></div>
            <div><dt class="app-label">Reason</dt><dd>{{ $event->reason ?? '—' }}</dd></div>
            <div><dt class="app-label">Source</dt><dd class="font-mono text-xs">{{ $event->source }} #{{ $event->event_id }}</dd></div>
        </dl>
    </section>
    @if($event->before || $event->after)
        <section class="app-panel">
            <div class="app-panel-header"><h2 class="app-section-title">Before and after</h2></div>
            <div class="app-table-wrap"><table class="app-table">
                <caption class="sr-only">Changed values</caption>
                <thead><tr><th scope="col">Field</th><th scope="col">Before</th><th scope="col">After</th></tr></thead>
                <tbody>
                @foreach(collect(array_keys($event->before ?? []))->merge(array_keys($event->after ?? []))->unique() as $field)
                    <tr><th scope="row" class="font-semibold">{{ $field }}</th><td class="font-mono text-xs">{{ $scalar($event->before[$field] ?? null) }}</td><td class="font-mono text-xs">{{ $scalar($event->after[$field] ?? null) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
    @endif
    <section class="app-panel">
        <div class="app-panel-header"><h2 class="app-section-title">Recorded details</h2><p class="app-help">Credentials are never stored; any secret-like value is shown as [redacted].</p></div>
        <pre class="overflow-x-auto p-4 font-mono text-xs">{{ json_encode($event->details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
    </section>
    <section class="app-panel">
        <div class="app-panel-header"><h2 class="app-section-title">Other events for this record</h2></div>
        <div class="app-table-wrap"><table class="app-table">
            <caption class="sr-only">Related audit events</caption>
            <thead><tr><th scope="col">When</th><th scope="col">Action</th><th scope="col">Actor</th><th scope="col"><span class="sr-only">Open</span></th></tr></thead>
            <tbody>
            @forelse($related as $other)
                <tr><td class="tabular-nums">{{ $other->created_at }}</td><td>{{ str($other->action)->replace('_', ' ')->ucfirst() }}</td><td>{{ $other->actor_name ?? 'System' }}</td><td><a class="app-link" href="{{ route('audit.show', [$other->source, $other->event_id]) }}">Details</a></td></tr>
            @empty
                <tr><td colspan="4"><div class="app-empty"><p>No other events for this record.</p></div></td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</div>
@endsection
