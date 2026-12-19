<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Queries\StickerSheet;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Shelf stickers with a Code 128 barcode of the SKU (FR-CAT): a page to pick items and quantities,
 * and a bare print page laid out for a label roll or an A4 sticker sheet.
 */
final class StickerController extends Controller
{
    public function index(Request $request, StickerSheet $sheet): View
    {
        [$quantities, $size] = $this->selection($request, $sheet);
        if ($request->filled('add')) {
            $variant = (int) $request->input('add');
            $quantities[$variant] = ($quantities[$variant] ?? 0) + 1;
        }
        if ($request->filled('remove')) {
            unset($quantities[(int) $request->input('remove')]);
        }

        return view('catalogue.stickers.index', [
            'lines' => $sheet->lines($quantities),
            'results' => $sheet->search((string) $request->input('q', '')),
            'search' => (string) $request->input('q', ''),
            'size' => $size,
            'sizes' => StickerSheet::SIZES,
            'max' => StickerSheet::MAX_STICKERS,
        ]);
    }

    public function print(Request $request, StickerSheet $sheet): View
    {
        [$quantities, $size] = $this->selection($request, $sheet);
        $lines = $sheet->lines($quantities);
        abort_if($lines->isEmpty(), 422, 'Choose at least one item to print.');

        return view('catalogue.stickers.print', [
            'stickers' => $lines->flatMap(fn (object $line) => array_fill(0, $line->quantity, $line)),
            'size' => StickerSheet::SIZES[$size] + ['key' => $size],
            'business' => DB::table('business_settings')->where('id', 1)->value('business_name'),
        ]);
    }

    /** @return array{0: array<int, int>, 1: string} variant id => sticker count, and the sticker size */
    private function selection(Request $request, StickerSheet $sheet): array
    {
        $data = $request->validate([
            'lines' => ['sometimes', 'array', 'max:200'],
            'lines.*.variant_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:0', 'max:'.StickerSheet::MAX_STICKERS],
            'receipt' => ['sometimes', 'integer', 'exists:goods_receipts,id'],
            'variant' => ['sometimes', 'integer', 'min:1'],
            'size' => ['sometimes', 'string', 'in:'.implode(',', array_keys(StickerSheet::SIZES))],
            'add' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'remove' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);
        $quantities = isset($data['receipt']) ? $sheet->fromReceipt((int) $data['receipt']) : [];
        if (isset($data['variant'])) {
            $quantities[(int) $data['variant']] = 1;
        }
        foreach ($data['lines'] ?? [] as $line) {
            if ((int) $line['quantity'] > 0) {
                $quantities[(int) $line['variant_id']] = (int) $line['quantity'];
            }
        }
        $total = 0;
        foreach ($quantities as $variant => $count) {
            $quantities[$variant] = min($count, StickerSheet::MAX_STICKERS - $total);
            $total += $quantities[$variant];
        }

        return [array_filter($quantities), $data['size'] ?? '50x25'];
    }
}
