@extends('layouts.app')
@section('title', 'Sales orders | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Sales</p><h1 class="app-page-title">Orders & fulfilment</h1><p class="app-page-description">Follow each commitment from reservation through invoicing and physical dispatch.</p></div>
        @can('pos.view')<a href="{{ route('pos.index') }}" class="app-button-primary">New counter sale</a>@endcan
    </header>

    <div class="grid gap-4 sm:grid-cols-3">
        <article class="metric-card"><p class="metric-label">Orders</p><p class="metric-value">{{ $orders->count() }}</p><p class="metric-note">Recent customer commitments</p></article>
        <article class="metric-card"><p class="metric-label">Invoices</p><p class="metric-value">{{ $invoices->count() }}</p><p class="metric-note">Posted sales documents</p></article>
        <article class="metric-card"><p class="metric-label">Dispatches</p><p class="metric-value">{{ $fulfillments->count() }}</p><p class="metric-note">Physical stock fulfilments</p></article>
    </div>

    @foreach(['Orders' => $orders, 'Invoices' => $invoices, 'Dispatches' => $fulfillments] as $label => $rows)
        <section class="app-panel">
            <div class="app-panel-header"><div><h2 class="app-section-title">{{ $label }}</h2><p class="app-help">Most recent records first</p></div><span class="app-badge">{{ $rows->count() }} records</span></div>
            <div class="app-table-wrap">
                <table class="app-table"><thead><tr><th>Document</th><th>Status</th><th>Created</th></tr></thead><tbody>
                @forelse($rows as $row)
                    <tr><td class="font-bold text-slate-950">{{ $row->number ?? 'Draft #'.$row->id }}</td><td><span class="app-badge">{{ str($row->status)->replace('_', ' ') }}</span></td><td>{{ $row->created_at }}</td></tr>
                @empty<tr><td colspan="3"><div class="app-empty">No {{ strtolower($label) }} yet.</div></td></tr>@endforelse
                </tbody></table>
            </div>
        </section>
    @endforeach
</div>
@endsection
