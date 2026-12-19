@extends('layouts.app')

@section('title', 'Reports | SanCore POS')

@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div>
            <p class="app-eyebrow">Business intelligence</p>
            <h1 class="app-page-title">Reports</h1>
            <p class="app-page-description">Baseline operational, sales, stock, valuation, receivables, payables, and audit reports.</p>
        </div>
    </header>
    <form method="get" class="app-panel grid gap-3 p-5 sm:grid-cols-4 sm:items-end">
        <label class="app-label">From<input class="app-input" type="date" name="from" value="{{ $from }}" required></label>
        <label class="app-label">To<input class="app-input" type="date" name="to" value="{{ $to }}" required></label>
        <label class="app-label">As of<input class="app-input" type="date" name="as_of" value="{{ $asOf }}" required></label>
        <button class="app-button-primary" type="submit">Apply dates</button>
    </form>
    <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
        @foreach ($reports as $report)
            @if ($report['permission'] === null || auth()->user()->can($report['permission']))
            <article class="app-panel p-5">
                <h2 class="font-semibold">{{ $report['title'] }}</h2>
                <div class="mt-3 flex flex-wrap gap-3 text-sm">
                    <a class="app-link font-semibold" href="{{ route('reports.show', ['report' => $report['slug']] + $report['query']) }}">Open</a>
                    @can('reports.export')
                        <a class="app-link" href="{{ route('reports.export', ['report' => $report['slug']] + $report['query']) }}">CSV</a>
                    @endcan
                    <a class="app-link" href="{{ route('reports.print', ['report' => $report['slug']] + $report['query']) }}" target="_blank" rel="noopener">Print</a>
                </div>
            </article>
            @endif
        @endforeach
    </div>
</div>
@endsection
