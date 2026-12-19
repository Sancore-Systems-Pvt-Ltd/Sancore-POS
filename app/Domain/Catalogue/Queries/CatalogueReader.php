<?php

namespace App\Domain\Catalogue\Queries;

use App\Domain\Catalogue\Contracts\StockAvailability;
use App\Domain\Pricing\Services\PriceResolver;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class CatalogueReader
{
    public function __construct(
        private readonly StockAvailability $availability,
        private readonly PriceResolver $prices,
    ) {}

    public function search(array $filters, bool $showPurchasePrices): array
    {
        $term = trim((string) ($filters['query'] ?? ''));
        $status = $filters['status'] ?? 'active';
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 25)));
        $query = DB::table('items');
        if ($status !== 'all') {
            $query->where('items.active', $status === 'active');
        }
        if (! empty($filters['category_id'])) {
            $query->where('items.category_id', (int) $filters['category_id']);
        }
        if ($term !== '') {
            $normalized = mb_strtoupper($term, 'UTF-8');
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(function ($query) use ($like, $normalized) {
                $query->where('items.name', 'like', $like)
                    ->orWhereExists(function ($query) use ($normalized) {
                        $query->selectRaw('1')->from('item_variants')
                            ->whereColumn('item_variants.item_id', 'items.id')
                            ->where('item_variants.sku', 'like', $normalized.'%');
                    })
                    ->orWhereExists(function ($query) use ($normalized) {
                        $query->selectRaw('1')->from('item_identifiers')
                            ->join('item_variants', 'item_variants.id', '=', 'item_identifiers.item_variant_id')
                            ->whereColumn('item_variants.item_id', 'items.id')
                            ->where('item_identifiers.type', 'barcode')
                            ->where('item_identifiers.normalized_value', $normalized);
                    })
                    ->orWhereExists(function ($query) use ($like) {
                        $query->selectRaw('1')->from('categories')
                            ->whereColumn('categories.id', 'items.category_id')
                            ->where('categories.name', 'like', $like);
                    });
            });
        }

        /** @var LengthAwarePaginator $page */
        $page = $query->orderBy('items.name')->orderBy('items.id')->paginate($perPage);
        $data = collect($page->items())
            ->map(fn ($item): array => $this->item((int) $item->id, $showPurchasePrices))
            ->all();

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }

    public function item(int $itemId, bool $showPurchasePrices): array
    {
        $item = DB::table('items')
            ->join('categories', 'categories.id', '=', 'items.category_id')
            ->join('units', 'units.id', '=', 'items.unit_id')
            ->leftJoin('brands', 'brands.id', '=', 'items.brand_id')
            ->where('items.id', $itemId)
            ->first([
                'items.*', 'categories.name as category_name', 'brands.name as brand_name',
                'units.code as unit_code', 'units.name as unit_name',
            ]);
        abort_if($item === null, 404);
        $variants = DB::table('item_variants')->where('item_id', $itemId)->orderBy('sku')->get();
        $variantIds = $variants->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $availability = $this->availability->forVariants($variantIds);
        $identifiers = DB::table('item_identifiers')->whereIn('item_variant_id', $variantIds)
            ->orderBy('id')->get()->groupBy('item_variant_id');
        $images = DB::table('product_images')->whereIn('item_variant_id', $variantIds)
            ->orderBy('sort_order')->orderBy('id')->get()->groupBy('item_variant_id');
        $attributeValues = DB::table('item_variant_values')
            ->join('item_attribute_values', 'item_attribute_values.id', '=', 'item_variant_values.item_attribute_value_id')
            ->join('item_attributes', 'item_attributes.id', '=', 'item_attribute_values.item_attribute_id')
            ->whereIn('item_variant_values.item_variant_id', $variantIds)
            ->orderBy('item_attributes.position')
            ->get([
                'item_variant_values.item_variant_id', 'item_attributes.name as attribute_name',
                'item_attribute_values.value as attribute_value',
            ])->groupBy('item_variant_id');

        $variantData = $variants->map(function ($variant) use ($item, $availability, $identifiers, $images, $attributeValues, $showPurchasePrices): array {
            try {
                $resolvedPrice = $this->prices->resolve((int) $variant->id, now()->toDateString());
                $effectivePrice = (int) $resolvedPrice->unit_price_minor;
                $effectiveTaxCode = $resolvedPrice->entry_tax_profile_code ?? $resolvedPrice->variant_tax_code;
            } catch (BusinessRuleException) {
                $effectivePrice = (int) $variant->sales_price_minor;
                $effectiveTaxCode = $variant->tax_code;
            }
            $data = [
                'id' => (int) $variant->id,
                'sku' => $variant->sku,
                'attributes' => $attributeValues->get($variant->id, collect())
                    ->mapWithKeys(fn ($value): array => [$value->attribute_name => $value->attribute_value])->all(),
                'identifiers' => $identifiers->get($variant->id, collect())->map(fn ($identifier): array => [
                    'id' => (int) $identifier->id,
                    'type' => $identifier->type,
                    'value' => $identifier->value,
                    'active' => (bool) $identifier->active,
                ])->values()->all(),
                'images' => $images->get($variant->id, collect())->map(fn ($image): array => [
                    'id' => (int) $image->id,
                    'url' => route('catalogue.images.show', $image->id),
                    'mime_type' => $image->mime_type,
                    'bytes' => (int) $image->bytes,
                    'alt_text' => $image->alt_text,
                    'sort_order' => (int) $image->sort_order,
                ])->values()->all(),
                'sales_price_minor' => $effectivePrice,
                'tax_code' => $effectiveTaxCode,
                'tracking_mode' => $variant->tracking_mode,
                'reorder_level' => $variant->reorder_level,
                'preferred_supplier_id' => $variant->preferred_supplier_id ? (int) $variant->preferred_supplier_id : null,
                'returnable' => (bool) $variant->returnable,
                'warranty_duration_days' => $variant->warranty_duration_days,
                'available_quantity' => $item->type === 'service' || $variant->tracking_mode === 'untracked'
                    ? null
                    : ($availability[$variant->id] ?? '0.000000'),
                'active' => (bool) $variant->active,
            ];
            if ($showPurchasePrices) {
                $data['purchase_price_minor'] = $variant->purchase_price_minor === null
                    ? null : (int) $variant->purchase_price_minor;
            }

            return $data;
        })->all();

        $defaults = [
            'sales_price_minor' => (int) $item->default_sales_price_minor,
            'tax_code' => $item->default_tax_code,
            'tracking_mode' => $item->default_tracking_mode,
            'reorder_level' => $item->default_reorder_level,
            'preferred_supplier_id' => $item->preferred_supplier_id ? (int) $item->preferred_supplier_id : null,
            'returnable' => (bool) $item->returnable,
            'warranty_duration_days' => $item->warranty_duration_days,
        ];
        if ($showPurchasePrices) {
            $defaults['purchase_price_minor'] = $item->default_purchase_price_minor === null
                ? null : (int) $item->default_purchase_price_minor;
        }

        return [
            'id' => (int) $item->id,
            'type' => $item->type,
            'name' => $item->name,
            'model' => $item->model,
            'description' => $item->description,
            'category' => ['id' => (int) $item->category_id, 'name' => $item->category_name, 'path' => $this->categoryPath((int) $item->category_id)],
            'brand' => $item->brand_id ? ['id' => (int) $item->brand_id, 'name' => $item->brand_name] : null,
            'unit' => ['id' => (int) $item->unit_id, 'code' => $item->unit_code, 'name' => $item->unit_name],
            'defaults' => $defaults,
            'active' => (bool) $item->active,
            'deactivated_at' => $item->deactivated_at,
            'deactivated_by' => $item->deactivated_by ? (int) $item->deactivated_by : null,
            'variants' => $variantData,
            'created_at' => $item->created_at,
            'updated_at' => $item->updated_at,
        ];
    }

    public function categoryPath(int $categoryId): string
    {
        $categories = DB::table('categories')->get(['id', 'parent_id', 'name'])->keyBy('id');
        $path = [];
        $seen = [];
        while ($categoryId && isset($categories[$categoryId]) && ! isset($seen[$categoryId])) {
            $seen[$categoryId] = true;
            $category = $categories[$categoryId];
            array_unshift($path, $category->name);
            $categoryId = (int) ($category->parent_id ?? 0);
        }

        return implode(' / ', $path);
    }
}
