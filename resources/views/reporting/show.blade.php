@extends('layouts.app')
@use('App\Domain\Pricing\Services\ExactMath')
@use('App\Shared\Support\Money')

@section('title', $definition['title'].' | Reports | SanCore POS')

@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div>
            <p class="app-eyebrow"><a class="app-link" href="{{ route('reports.index') }}">Reports</a> / {{ $definition['title'] }}</p>
            <h1 class="app-page-title">{{ $definition['title'] }}</h1>
            <p class="app-page-description">Basis: {{ $payload['basis'] ?? $definition['title'] }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @can('reports.export')
                <a class="app-button-secondary" href="{{ route('reports.export', ['report' => $report] + $activeFilters) }}">Export CSV</a>
                <a class="app-button-secondary" href="{{ route('reports.export', ['report' => $report] + $activeFilters + ['async' => 1]) }}">Export in background</a>
            @endcan
            <a class="app-button-primary" href="{{ route('reports.print', ['report' => $report] + $activeFilters) }}" target="_blank" rel="noopener">Print / PDF</a>
        </div>
    </header>

    <section class="app-panel p-4" aria-label="Report metadata">
        <dl class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Cut-off date</dt><dd class="mt-0.5 font-semibold">{{ $cutoff }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Currency</dt><dd class="mt-0.5 font-semibold">{{ $currency }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Generated at</dt><dd class="mt-0.5 font-semibold">{{ $generatedAt }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Active filters</dt><dd class="mt-0.5 font-mono text-xs">{{ $activeFilters === [] ? 'None' : json_encode($activeFilters) }}</dd></div>
        </dl>
    </section>

    @if ($hasProvisional || $revaluationRequired || $unfulfilledCount > 0)
        <section class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-700/60 dark:bg-amber-950/40 dark:text-amber-200" role="alert">
            <p class="font-bold">Provisional valuation notice</p>
            <ul class="mt-1 list-disc pl-5">
                @if ($hasProvisional)<li>This report includes provisional receipt costs whose supplier bills are not yet finalised; margins and inventory values remain provisional until finalised.</li>@endif
                @if ($unfulfilledCount > 0)<li>{{ $unfulfilledCount }} unfulfilled invoice {{ str('line')->plural($unfulfilledCount) }} included; cost and gross profit remain provisional until dispatch.</li>@endif
                @if ($revaluationRequired)<li>A closed reporting period has been reopened and requires re-closing after review.</li>@endif
            </ul>
        </section>
    @endif

    <section class="app-panel p-4">
        <form method="GET" action="{{ route('reports.show', ['report' => $report]) }}" class="flex flex-wrap items-end gap-3">
            @if ($definition['mode'] === 'range')
                <label class="app-label">From<input class="app-input" type="date" name="from" value="{{ $from }}" required></label>
                <label class="app-label">To<input class="app-input" type="date" name="to" value="{{ $to }}" required></label>
            @elseif ($definition['mode'] === 'as_of')
                <label class="app-label">As of<input class="app-input" type="date" name="as_of" value="{{ $asOf }}" required></label>
                @if (in_array('from', $definition['filters'], true))
                    <label class="app-label">From (optional)<input class="app-input" type="date" name="from" value="{{ $activeFilters['from'] ?? '' }}"></label>
                @endif
            @endif
            @if (in_array('location_id', $definition['filters'], true))
                <label class="app-label">Location<select class="app-input" name="location_id"><option value="">All my locations</option>@foreach ($locations as $loc)<option value="{{ $loc->id }}" @selected(($activeFilters['location_id'] ?? '') == $loc->id)>{{ $loc->name }}</option>@endforeach</select></label>
            @endif
            @if (in_array('item_variant_id', $definition['filters'], true))
                <label class="app-label">Item / SKU<select class="app-input" name="item_variant_id"><option value="">All items</option>@foreach ($variants as $v)<option value="{{ $v->id }}" @selected(($activeFilters['item_variant_id'] ?? '') == $v->id)>{{ $v->sku }} — {{ $v->name }}</option>@endforeach</select></label>
            @endif
            @if (in_array('party_id', $definition['filters'], true))
                <label class="app-label">Party<select class="app-input" name="party_id"><option value="">All parties</option>@foreach ($parties as $party)<option value="{{ $party->id }}" @selected(($activeFilters['party_id'] ?? '') == $party->id)>{{ $party->display_name }}</option>@endforeach</select></label>
            @endif
            @if (in_array('register_id', $definition['filters'], true))
                <label class="app-label">Register<select class="app-input" name="register_id"><option value="">All registers</option>@foreach ($registers as $reg)<option value="{{ $reg->id }}" @selected(($activeFilters['register_id'] ?? '') == $reg->id)>{{ $reg->name }}</option>@endforeach</select></label>
            @endif
            @if (in_array('operator_id', $definition['filters'], true))
                <label class="app-label">Operator<select class="app-input" name="operator_id"><option value="">All operators</option>@foreach ($operators as $op)<option value="{{ $op->id }}" @selected(($activeFilters['operator_id'] ?? '') == $op->id)>{{ $op->name }}</option>@endforeach</select></label>
            @endif
            <button class="app-button-primary" type="submit">Apply filters</button>
            <a class="app-button-secondary" href="{{ route('reports.show', ['report' => $report]) }}">Reset</a>
        </form>
    </section>

    @if ($summary !== [])
        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($summary as $key => $value)
                <article class="metric-card">
                    <p class="metric-label">{{ str($key)->replace(['_minor', '_scaled', '_'], ['', '', ' '])->headline() }}</p>
                    <p class="metric-value">
                        @if (str_ends_with($key, '_minor'))
                            {{ Money::format($value, $currency) }}
                        @elseif (str_ends_with($key, '_scaled'))
                            {{ Money::quantity(ExactMath::formatQuantity((int) $value)) }}
                        @else
                            {{ is_numeric($value) ? number_format((float) $value) : $value }}
                        @endif
                    </p>
                </article>
            @endforeach
        </section>
    @endif

    <section class="app-panel">
        <div class="app-panel-header">
            <div><h2 class="app-section-title">Report rows</h2></div>
            <span class="app-badge">{{ count($rows) }} {{ str('row')->plural(count($rows)) }}</span>
        </div>
        <div class="app-table-wrap">
            <table class="app-table">
                @if ($columns !== [])
                    <thead>
                        <tr>
                            @foreach ($columns as $column)
                                <th>{{ $column === 'document_url' ? 'Document' : str($column)->replace(['_minor', '_scaled', '_'], [' ('.$currency.')', ' (qty)', ' '])->headline() }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                @foreach ($columns as $column)
                                    @php($cell = $row[$column] ?? null)
                                    <td>
                                        @if ($column === 'document_url')
                                            @if (is_string($cell) && $cell !== '')
                                                <a class="app-link font-semibold" href="{{ $cell }}">Open document</a>
                                            @else
                                                —
                                            @endif
                                        @elseif ($column === 'status' && is_string($cell))
                                            <x-status-badge :status="$cell" />
                                        @elseif (str_ends_with($column, '_minor') && is_numeric($cell))
                                            <span class="font-semibold">{{ Money::format((int) $cell, $currency) }}</span>
                                        @elseif (str_ends_with($column, '_scaled') && is_numeric($cell))
                                            {{ Money::quantity(ExactMath::formatQuantity((int) $cell)) }}
                                        @elseif (is_bool($cell))
                                            {{ $cell ? 'Yes' : 'No' }}
                                        @elseif (is_array($cell))
                                            <span class="font-mono text-xs">{{ json_encode($cell) }}</span>
                                        @else
                                            {{ $cell ?? '—' }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                @else
                    <tbody><tr><td class="app-empty">No records match the selected filters.</td></tr></tbody>
                @endif
            </table>
        </div>
    </section>
</div>
@endsection
