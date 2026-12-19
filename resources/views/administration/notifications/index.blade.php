@extends('layouts.app')
@section('title', 'Notifications | SanCore POS')
@section('content')
@php
    $labels = [
        'approval' => ['Approvals waiting for you', 'Requests you can decide. Open Approvals to approve or reject them.'],
        'low_stock' => ['Low stock', 'Available quantity is at or below the reorder level at your locations.'],
        'overdue_invoice' => ['Overdue customer invoices', 'Past their due date with an amount still outstanding.'],
        'overdue_bill' => ['Overdue supplier bills', 'Past their due date with an amount still unpaid.'],
        'failed_job' => ['Failed background jobs', 'Jobs that stopped with an error and need an administrator.'],
        'posting_conflict' => ['Rejected postings', 'Sales or stock postings rejected by a conflict. Check each one and record how it was resolved.'],
        'export' => ['Your exports', 'Background exports and private downloads.'],
    ];
@endphp
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Workspace</p><h1 class="app-page-title">Notifications</h1><p class="app-page-description">Items that need action, worked out from current records. Each one clears itself once the underlying record is resolved.</p></div>
        <span class="app-badge">{{ $total }} {{ str('item')->plural($total) }}</span>
    </header>
    @if($total === 0)
        <section class="app-panel"><div class="app-empty"><p class="font-semibold">Nothing needs your attention</p><p class="mt-1">No approvals, low stock, overdue balances or failed jobs in your area.</p></div></section>
    @endif
    @foreach($labels as $kind => [$title, $help])
        @if($groups->has($kind))
            <section class="app-panel" aria-labelledby="notifications-{{ $kind }}">
                <div class="app-panel-header"><div><h2 id="notifications-{{ $kind }}" class="app-section-title">{{ $title }}</h2><p class="app-help">{{ $help }}</p></div><span class="app-badge">{{ $groups[$kind]->count() }}</span></div>
                <ul class="divide-y divide-[var(--app-border)]">
                    @foreach($groups[$kind] as $item)
                        <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                            <div class="min-w-0">
                                <p class="font-semibold"><x-status-badge :status="$item['severity'] === 'danger' ? 'overdue' : 'pending'" :label="$item['severity'] === 'danger' ? 'Action needed' : 'Review'" /> <span class="ml-1">{{ $item['title'] }}</span></p>
                                <p class="text-sm text-[var(--app-muted)]">{{ $item['detail'] }}</p>
                            </div>
                            @if($item['url'])<a class="app-button-secondary" href="{{ $item['url'] }}">Open<span class="sr-only"> {{ $item['title'] }}</span></a>@endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endforeach
</div>
@endsection
