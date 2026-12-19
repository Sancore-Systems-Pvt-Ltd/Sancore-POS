@extends('layouts.app')

@section('title', 'Overview | SanCore POS')

@section('content')
@php
    $firstName = str(auth()->user()->name)->before(' ');
    $money = fn (int $minor) => $currency . ' ' . number_format($minor / 100, 2);
@endphp

<div class="app-page space-y-7">
    <header class="overflow-hidden rounded-3xl bg-slate-950 px-6 py-7 text-white shadow-xl shadow-slate-200/60 sm:px-8 lg:flex lg:items-end lg:justify-between lg:gap-8">
        <div>
            <div class="mb-5 flex items-center gap-2 text-sm font-semibold text-blue-300">
                <span class="size-2 rounded-full bg-emerald-400"></span>
                {{ now()->format('l, j F Y') }}
            </div>
            <p class="text-sm font-medium text-slate-400">{{ $settings?->business_name ?: 'SanCore POS' }}</p>
            <h1 class="mt-1 text-3xl font-black tracking-tight sm:text-4xl">Good {{ now()->hour < 12 ? 'morning' : (now()->hour < 18 ? 'afternoon' : 'evening') }}, {{ $firstName }}.</h1>
            <p class="mt-3 max-w-2xl text-base leading-7 text-slate-300">Here is the operational picture across sales, stock and cash today.</p>
        </div>
        @can('pos.view')
            <a href="{{ route('pos.index') }}" class="mt-6 inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-500 px-5 text-sm font-bold text-white shadow-lg shadow-blue-950/30 transition hover:bg-blue-400 lg:mt-0">
                Open counter POS
            </a>
        @endcan
    </header>

    <section aria-labelledby="today-heading">
        <div class="mb-4 flex items-end justify-between gap-4">
            <div><p class="app-eyebrow">Today</p><h2 id="today-heading" class="app-section-title">At a glance</h2></div>
            <p class="hidden text-sm text-slate-500 sm:block">Updated {{ now()->format('H:i') }}</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article class="metric-card metric-card-primary">
                <div class="metric-icon">S</div>
                <p class="metric-label">Net sales</p>
                <p class="metric-value">{{ $money($metrics['sales_minor']) }}</p>
                <p class="metric-note">{{ $metrics['sales_count'] }} {{ str('invoice')->plural($metrics['sales_count']) }} posted today</p>
            </article>
            <article class="metric-card">
                <div class="metric-icon">O</div>
                <p class="metric-label">Open orders</p>
                <p class="metric-value">{{ number_format($metrics['open_orders']) }}</p>
                <p class="metric-note">Draft, confirmed or partly fulfilled</p>
            </article>
            <article class="metric-card">
                <div class="metric-icon">C</div>
                <p class="metric-label">Cash sessions</p>
                <p class="metric-value">{{ number_format($metrics['active_sessions']) }}</p>
                <p class="metric-note">Awaiting count or reconciliation</p>
            </article>
            <article class="metric-card">
                <div class="metric-icon">A</div>
                <p class="metric-label">Needs attention</p>
                <p class="metric-value">{{ number_format($metrics['pending_returns'] + $metrics['pending_approvals']) }}</p>
                <p class="metric-note">{{ $metrics['pending_returns'] }} returns · {{ $metrics['pending_approvals'] }} approvals</p>
            </article>
        </div>
    </section>

    @can('reports.view')
    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <a class="metric-card transition hover:border-blue-300 dark:hover:border-blue-700" href="{{ route('reports.show', ['report' => 'stock']) }}">
            <p class="metric-label">Stock exceptions</p><p class="metric-value">{{ number_format($metrics['stock_exceptions']) }}</p>
        </a>
        @can('parties.statements.view')
        <a class="metric-card transition hover:border-blue-300 dark:hover:border-blue-700" href="{{ route('reports.show', ['report' => 'customer-aging', 'as_of' => now()->toDateString()]) }}">
            <p class="metric-label">Customer dues</p><p class="metric-value">{{ $money($metrics['customer_due_minor']) }}</p>
        </a>
        <a class="metric-card transition hover:border-blue-300 dark:hover:border-blue-700" href="{{ route('reports.show', ['report' => 'supplier-aging', 'as_of' => now()->toDateString()]) }}">
            <p class="metric-label">Supplier dues</p><p class="metric-value">{{ $money($metrics['supplier_due_minor']) }}</p>
        </a>
        @endcan
        @can('sessions.view')
        <a class="metric-card transition hover:border-blue-300 dark:hover:border-blue-700" href="{{ route('reports.show', ['report' => 'cash-sessions', 'from' => now()->toDateString(), 'to' => now()->toDateString()]) }}">
            <p class="metric-label">Cash variance today</p><p class="metric-value">{{ $money($metrics['cash_variance_minor']) }}</p>
        </a>
        @endcan
    </section>
    @endcan

    <div class="grid gap-6 xl:grid-cols-[1.15fr_0.85fr]">
        <section class="app-panel" aria-labelledby="actions-heading">
            <div class="app-panel-header">
                <div><p class="app-eyebrow">Shortcuts</p><h2 id="actions-heading" class="app-section-title">What would you like to do?</h2></div>
            </div>
            <div class="grid gap-3 p-5 sm:grid-cols-2">
                @forelse($quickActions as $action)
                    <a href="{{ route($action['route']) }}" class="group flex items-center gap-4 rounded-2xl border border-slate-200 p-4 transition hover:-translate-y-0.5 hover:border-blue-300 hover:bg-blue-50/50 hover:shadow-md dark:border-slate-700 dark:hover:border-blue-700 dark:hover:bg-blue-950/20">
                        <span class="grid size-11 shrink-0 place-items-center rounded-xl {{ $action['tone'] === 'primary' ? 'bg-blue-500 text-white' : 'bg-slate-100 text-slate-700 group-hover:bg-white dark:bg-slate-800 dark:text-slate-200 dark:group-hover:bg-slate-700' }} font-black">{{ str($action['label'])->substr(0, 1) }}</span>
                        <span class="min-w-0"><span class="block font-bold text-slate-900">{{ $action['label'] }}</span><span class="mt-0.5 block text-sm text-slate-500">{{ $action['description'] }}</span></span>
                    </a>
                @empty
                    <p class="app-empty sm:col-span-2">No operational actions are assigned to this account.</p>
                @endforelse
            </div>
        </section>

        <section class="app-panel" aria-labelledby="health-heading">
            <div class="app-panel-header"><div><p class="app-eyebrow">Business</p><h2 id="health-heading" class="app-section-title">Workspace health</h2></div></div>
            <dl class="divide-y divide-slate-100 px-5">
                @foreach([
                    ['Active locations', $metrics['locations']],
                    ['Active registers', $metrics['registers']],
                    ['Catalogue variants', $metrics['active_items']],
                    ['Active staff', $metrics['active_staff']],
                ] as [$label, $value])
                    <div class="flex items-center justify-between py-4"><dt class="text-sm font-medium text-slate-600">{{ $label }}</dt><dd class="rounded-lg bg-slate-100 px-2.5 py-1 text-sm font-bold text-slate-900">{{ number_format($value) }}</dd></div>
                @endforeach
            </dl>
            @can('manage-organization')
                <div class="border-t border-slate-100 p-5"><a href="{{ route('organization.show') }}#setup-readiness" class="text-sm font-bold text-blue-700 hover:text-blue-800 dark:text-blue-300 dark:hover:text-blue-200">Review setup readiness</a></div>
            @endcan
        </section>
    </div>

    <section class="app-panel" aria-labelledby="activity-heading">
        <div class="app-panel-header"><div><p class="app-eyebrow">Audit trail</p><h2 id="activity-heading" class="app-section-title">Recent activity</h2></div></div>
        <div class="divide-y divide-slate-100">
            @forelse($activity as $event)
                <div class="flex items-start gap-4 px-5 py-4">
                    <span class="mt-0.5 grid size-9 shrink-0 place-items-center rounded-xl bg-slate-100 text-xs font-black text-slate-600">{{ $event->module }}</span>
                    <div class="min-w-0 flex-1"><p class="font-semibold text-slate-900">{{ str($event->action)->replace('_', ' ')->headline() }}</p><p class="mt-0.5 text-sm text-slate-500">{{ $event->actor_name ?: 'System' }} · {{ str($event->subject_type)->replace('_', ' ') }} #{{ $event->subject_id }}</p></div>
                    <time class="shrink-0 text-xs text-slate-400" datetime="{{ $event->created_at }}">{{ \Carbon\Carbon::parse($event->created_at)->diffForHumans() }}</time>
                </div>
            @empty
                <p class="app-empty">Activity will appear here as the team uses the system.</p>
            @endforelse
        </div>
    </section>
</div>
@endsection
