<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Contracts\StockAvailability;
use App\Domain\Catalogue\Services\IdentifierNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BarcodeController
{
    public function __invoke(Request $request, IdentifierNormalizer $normalizer, StockAvailability $availability): JsonResponse
    {
        $data = $request->validate(['value' => ['required', 'string', 'max:120']]);
        $normalized = $normalizer($data['value']);
        $record = DB::table('item_identifiers as identifier')
            ->join('item_variants as variant', 'variant.id', '=', 'identifier.item_variant_id')
            ->join('items as item', 'item.id', '=', 'variant.item_id')
            ->where('identifier.active_lookup_key', 'barcode:'.$normalized)
            ->where('identifier.active', true)->where('variant.active', true)->where('item.active', true)
            ->first([
                'item.id as item_id', 'item.name', 'item.type', 'variant.id as variant_id', 'variant.sku',
                'variant.sales_price_minor', 'variant.tracking_mode',
            ]);
        abort_if($record === null, 404);
        $quantities = $availability->forVariants([(int) $record->variant_id]);

        return response()->json(['data' => [
            'item_id' => (int) $record->item_id,
            'variant_id' => (int) $record->variant_id,
            'sku' => $record->sku,
            'name' => $record->name,
            'sales_price_minor' => (int) $record->sales_price_minor,
            'tracking_mode' => $record->tracking_mode,
            'available_quantity' => $record->type === 'service' || $record->tracking_mode === 'untracked'
                ? null : ($quantities[$record->variant_id] ?? '0.000000'),
        ]]);
    }
}
