@extends('layouts.app')
@section('title', 'Print stickers')
@section('content')
<div class="app-page space-y-5">
    <header>
        <p class="app-eyebrow">Catalogue</p>
        <h1 class="app-page-title">Print stickers</h1>
        <p class="app-help">Each sticker shows the name, brand, model, price and a barcode of the SKU. Scanning it at the counter finds the item and charges today's price, so reprint stickers after a price change.</p>
    </header>

    <form method="GET" action="{{ route('stickers.index') }}" class="space-y-5" id="sticker-form">
        <section class="app-panel" aria-labelledby="pick-heading">
            <div class="app-panel-header"><h2 id="pick-heading" class="app-section-title">Add items</h2></div>
            <div class="space-y-3 p-4">
                <div class="flex flex-wrap items-end gap-3">
                    <label class="app-label grow">Search by name, model, SKU or barcode
                        <input name="q" value="{{ $search }}" class="app-input" autocomplete="off" placeholder="e.g. mouse, MX Master, MSE-WL">
                    </label>
                    <button class="app-button-secondary" type="submit">Search</button>
                </div>
                @if($search !== '')
                    <ul class="divide-y divide-[var(--app-border)] text-sm">
                    @forelse($results as $result)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span><span class="font-semibold">{{ $result->name }}</span>@if($result->variant) · {{ $result->variant }}@endif
                                <span class="block text-xs text-[var(--app-muted)]">{{ $result->sku }}@if($result->brand) · {{ $result->brand }}@endif @if($result->model) · {{ $result->model }}@endif · {{ $result->price }}</span></span>
                            <button class="app-button-secondary" type="submit" name="add" value="{{ $result->variant_id }}">Add</button>
                        </li>
                    @empty
                        <li class="app-empty">No active items match "{{ $search }}".</li>
                    @endforelse
                    </ul>
                @endif
            </div>
        </section>

        <section class="app-panel" aria-labelledby="sheet-heading">
            <div class="app-panel-header"><div><h2 id="sheet-heading" class="app-section-title">Stickers to print</h2>
                <p class="app-help">Up to {{ number_format($max) }} stickers per print. Set a count to 0 to leave an item out.</p></div></div>
            <div class="space-y-4 p-4">
                @if($lines->isEmpty())
                    <p class="app-empty">No items yet. Search above and choose Add, or open this page from an item or a goods receipt.</p>
                @else
                    <div class="app-table-wrap"><table class="app-table text-sm">
                        <thead><tr><th scope="col">Item</th><th scope="col">SKU</th><th scope="col" class="text-right">Price</th><th scope="col" class="w-28">Stickers</th><th scope="col"><span class="sr-only">Remove</span></th></tr></thead>
                        <tbody>
                        @foreach($lines as $index => $line)
                            <tr>
                                <td><span class="font-semibold">{{ $line->name }}</span>@if($line->variant) · {{ $line->variant }}@endif
                                    <span class="block text-xs text-[var(--app-muted)]">{{ collect([$line->brand, $line->model])->filter()->join(' · ') ?: 'No brand or model' }}</span></td>
                                <td class="font-mono">{{ $line->sku }}@if($line->barcode_svg === null)<span class="block text-xs text-red-700">SKU has characters a barcode can't hold</span>@endif</td>
                                <td class="text-right tabular-nums">{{ $line->price }}</td>
                                <td>
                                    <input type="hidden" name="lines[{{ $index }}][variant_id]" value="{{ $line->variant_id }}">
                                    <label class="sr-only" for="qty-{{ $line->variant_id }}">Stickers for {{ $line->sku }}</label>
                                    <input id="qty-{{ $line->variant_id }}" name="lines[{{ $index }}][quantity]" type="number" min="0" max="{{ $max }}" value="{{ $line->quantity }}" class="app-input-sm w-full" inputmode="numeric">
                                </td>
                                <td><button class="app-link text-xs" type="submit" name="remove" value="{{ $line->variant_id }}">Remove</button></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
                <div class="flex flex-wrap items-end gap-3">
                    <label class="app-label">Sticker size
                        <select name="size" class="app-input">
                            @foreach($sizes as $key => $option)<option value="{{ $key }}" @selected($size === $key)>{{ $option['label'] }}</option>@endforeach
                        </select>
                    </label>
                    <button class="app-button-secondary" type="submit">Update list</button>
                    @if($lines->isNotEmpty())
                        <button class="app-button-primary" type="submit" formaction="{{ route('stickers.print') }}" formtarget="_blank">Print {{ $lines->sum('quantity') }} sticker{{ $lines->sum('quantity') === 1 ? '' : 's' }}</button>
                    @endif
                </div>
                <p class="app-help">Printing opens a new tab. In the print dialog choose the label printer, set the paper to the sticker size, margins to none and scale to 100%.</p>
            </div>
        </section>
    </form>
</div>
@endsection
