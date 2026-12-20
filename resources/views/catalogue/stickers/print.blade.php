<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Stickers · {{ $business ?? 'SanCore POS' }}</title>
    @php
        $w = $size['width'];
        $h = $size['height'];
        $small = $w < 45;
    @endphp
    <style>
        @if($size['sheet'])
        @page { size: A4; margin: 10.7mm 4.75mm; }
        @else
        @page { size: {{ $w }}mm {{ $h }}mm; margin: 0; }
        @endif
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #fff; color: #000; font-family: Arial, Helvetica, sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .toolbar { padding: 12px 16px; border-bottom: 1px solid #ccc; font-size: 14px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
        .toolbar button { font-size: 14px; padding: 6px 14px; cursor: pointer; }
        .sheet { @if($size['sheet']) display: grid; grid-template-columns: repeat(5, {{ $w }}mm); column-gap: 2.5mm; row-gap: 0; width: 200.5mm; @else display: block; @endif }
        .sticker {
            width: {{ $w }}mm; height: {{ $h }}mm; overflow: hidden;
            padding: {{ $small ? '1mm 1.5mm' : '1.2mm 2mm' }};
            display: flex; flex-direction: column; justify-content: space-between;
            @if(! $size['sheet']) page-break-after: always; break-after: page; @endif
        }
        .name { font-weight: 700; font-size: {{ $small ? '6.5pt' : '7.5pt' }}; line-height: 1.1; max-height: 2.2em; overflow: hidden; }
        .row { display: flex; justify-content: space-between; align-items: baseline; gap: 1mm; }
        .meta { flex: 1; min-width: 0; font-size: {{ $small ? '5.5pt' : '6pt' }}; line-height: 1.15; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .price { flex-shrink: 0; font-weight: 800; font-size: {{ $small ? '9pt' : '11pt' }}; line-height: 1; white-space: nowrap; }
        .barcode { height: {{ $small ? '7mm' : '8mm' }}; width: 100%; }
        .barcode svg { width: 100%; height: 100%; display: block; }
        .sku { text-align: center; font-family: "Courier New", monospace; font-size: {{ $small ? '6pt' : '6.5pt' }}; line-height: 1; letter-spacing: 0.3pt; white-space: nowrap; }
        .no-barcode { font-size: 6pt; border: 1px dashed #000; display: flex; align-items: center; justify-content: center; height: 100%; }
        @media screen {
            body { background: #f1f5f9; }
            .sheet { margin: 16px; gap: 6px; @if(! $size['sheet']) display: flex; flex-wrap: wrap; @endif }
            .sticker { background: #fff; outline: 1px dashed #94a3b8; }
        }
        @media print { .toolbar { display: none; } }
    </style>
</head>
<body>
    <div class="toolbar">
        <strong>{{ $stickers->count() }} sticker{{ $stickers->count() === 1 ? '' : 's' }}</strong>
        <span>{{ $size['label'] }}</span>
        <button type="button" onclick="window.print()">Print</button>
        <span>Paper: {{ $size['sheet'] ? 'A4' : $w.' × '.$h.' mm' }} · Margins: none · Scale: 100%</span>
    </div>
    <main class="sheet" aria-label="Stickers">
        @foreach($stickers as $sticker)
            <article class="sticker" aria-label="Sticker {{ $sticker->sku }}">
                <div class="name">{{ $sticker->name }}@if($sticker->variant) · {{ $sticker->variant }}@endif</div>
                <div class="row"><span class="meta">{{ collect([$sticker->brand, $sticker->model])->filter()->join(' · ') }}</span><span class="price">{{ $sticker->price }}</span></div>
                <div class="barcode">@if($sticker->barcode_svg){!! $sticker->barcode_svg !!}@else<div class="no-barcode">No barcode: check SKU</div>@endif</div>
                <div class="sku">{{ $sticker->sku }}</div>
            </article>
        @endforeach
    </main>
    <script>window.addEventListener('load', () => window.print());</script>
</body>
</html>
