@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', $count->number.' | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow"><a class="app-link" href="{{ route('inventory.index', ['location_id' => $count->location_id]) }}">Stock counts</a></p><h1 class="app-page-title">{{ $count->number }}</h1><p class="app-page-description">Snapshot {{ $count->snapshot_at }}. Later movements are shown independently from the frozen book quantity.</p></div>
        <x-status-badge :status="$count->status" />
    </header>
    @if(session('status'))
        <p class="app-notice app-notice-success">{{ session('status') }}</p>
    @endif
    <x-form-errors />

    @if($count->status === 'draft')
        @can('inventory.counts.manage')
        <form method="POST" action="{{ route('inventory.counts.update', $count->id) }}" data-confirm="Save all counted quantities and serial resolutions?">
            @csrf
            @method('PUT')
            <section class="app-panel"><div class="app-table-wrap"><table class="app-table">
                <thead><tr><th>Item / condition</th><th class="text-right">Snapshot</th><th class="text-right">Later movement</th><th>Counted now</th><th>Difference reason</th><th>Serial resolution</th></tr></thead>
                <tbody>
                @foreach($lines as $index => $line)
                    <tr>
                        <td><span class="font-semibold">{{ $line->sku }} - {{ $line->name }}</span><span class="block text-xs">{{ $line->condition }}{{ $line->tracking_mode === 'serialized' ? ' - serialized' : '' }}</span><input type="hidden" name="lines[{{ $index }}][stock_count_line_id]" value="{{ $line->id }}"></td>
                        <td class="text-right">{{ Money::quantity($line->book_quantity) }}</td>
                        <td class="text-right">{{ Money::quantity($line->movement_after_snapshot) }}</td>
                        <td><input name="lines[{{ $index }}][counted_quantity]" required inputmode="decimal" class="app-input-sm w-28" value="{{ old("lines.$index.counted_quantity", $line->counted_quantity) }}"></td>
                        <td><input name="lines[{{ $index }}][reason]" maxlength="1000" class="app-input-sm" value="{{ old("lines.$index.reason", $line->reason) }}"></td>
                        <td>
                            @if($line->tracking_mode === 'serialized')
                                <input name="lines[{{ $index }}][serial_resolution_text]" class="app-input-sm" value="{{ old("lines.$index.serial_resolution_text", implode(', ', json_decode($line->serial_resolution ?? '[]', true))) }}" placeholder="Missing holding IDs or new serials, comma-separated">
                                <span class="block text-xs">Negative: holding IDs. Positive: new serial values.</span>
                            @else
                                -
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div></section>
            <button class="app-button-primary mt-4">Save count</button>
        </form>
        @endcan
    @endif

    @if($count->status === 'draft')
        @can('inventory.adjustments.post')
        <form method="POST" action="{{ route('inventory.counts.approve', $count->id) }}" data-confirm="Approve these quantities and calculated differences?">
            @csrf
            <button class="app-button-secondary">Approve count</button>
        </form>
        @endcan
    @endif

    @if($count->status === 'approved')
        @can('inventory.adjustments.post')
        <form method="POST" action="{{ route('inventory.counts.post', $count->id) }}" data-confirm="Post one adjustment for each approved difference? This action is retry-safe.">
            @csrf<input type="hidden" name="posting_key" value="{{ Illuminate\Support\Str::uuid() }}">
            <button class="app-button-primary">Post adjustments</button>
        </form>
        @endcan
    @endif

    @if(in_array($count->status, ['approved', 'posted'], true))
    <section class="app-panel"><div class="app-panel-header"><h2 class="app-section-title">Approved differences</h2></div><div class="app-table-wrap"><table class="app-table">
        <thead><tr><th>Item</th><th>Condition</th><th class="text-right">Snapshot</th><th class="text-right">Later movement</th><th class="text-right">Counted</th><th class="text-right">Adjustment</th><th>Reason</th></tr></thead>
        <tbody>@foreach($lines as $line)<tr><td>{{ $line->sku }}</td><td>{{ $line->condition }}</td><td class="text-right">{{ Money::quantity($line->book_quantity) }}</td><td class="text-right">{{ Money::quantity($line->movement_after_snapshot) }}</td><td class="text-right">{{ Money::quantity($line->counted_quantity) }}</td><td class="text-right">{{ Money::quantity($line->difference_quantity) }}</td><td>{{ $line->reason ?? '-' }}</td></tr>@endforeach</tbody>
    </table></div></section>
    @endif
    <x-attachments type="stock_count" :id="$count->id" />
</div>
@endsection
