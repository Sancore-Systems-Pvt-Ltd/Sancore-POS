<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Catalogue\Contracts\StockAvailability;
use App\Domain\Catalogue\Enums\ItemType;
use App\Domain\Catalogue\Enums\TrackingMode;
use App\Domain\Catalogue\Services\CatalogueAudit;
use App\Domain\Catalogue\Services\CombinationKey;
use App\Domain\Catalogue\Services\IdentifierNormalizer;
use App\Domain\Pricing\Actions\MaintainDefaultPrice;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

final class CatalogueWriter
{
    public function __construct(
        private readonly CatalogueAudit $audit,
        private readonly IdentifierNormalizer $normalizeIdentifier,
        private readonly CombinationKey $combinationKey,
        private readonly StockAvailability $availability,
        private readonly MaintainDefaultPrice $defaultPrice,
    ) {}

    public function createItem(User $actor, array $data): int
    {
        try {
            return DB::transaction(function () use ($actor, $data): int {
                $this->assertActiveReferences($data, $data['defaults']);
                $this->assertItemTracking($data['type'], $data['defaults']['tracking_mode']);
                $now = now();
                $defaults = $data['defaults'];
                $itemId = DB::table('items')->insertGetId([
                    'type' => $data['type'],
                    'name' => trim($data['name']),
                    'model' => $this->optionalText($data['model'] ?? null),
                    'description' => $data['description'] ?? null,
                    'category_id' => $data['category_id'],
                    'brand_id' => $data['brand_id'] ?? null,
                    'unit_id' => $data['unit_id'],
                    'default_sales_price_minor' => $defaults['sales_price_minor'],
                    'default_purchase_price_minor' => $defaults['purchase_price_minor'] ?? null,
                    'default_tax_code' => $defaults['tax_code'] ?? null,
                    'default_tracking_mode' => $defaults['tracking_mode'],
                    'default_reorder_level' => $defaults['reorder_level'] ?? null,
                    'preferred_supplier_id' => $defaults['preferred_supplier_id'] ?? null,
                    'returnable' => $defaults['returnable'],
                    'warranty_duration_days' => $defaults['warranty_duration_days'] ?? null,
                    'active' => $data['active'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                [$attributeNames, $valueIds] = $this->createAttributes($itemId, $data['attributes'] ?? [], $now);
                $variants = $data['variants'];
                if ($attributeNames === [] && count($variants) !== 1) {
                    throw new BusinessRuleException('A simple item must have exactly one sellable SKU.', 'invalid_variant_combination');
                }

                foreach ($variants as $variant) {
                    $this->createVariant($actor, $itemId, $data['type'], $data['active'], $defaults, $attributeNames, $valueIds, $variant, $now);
                }

                $this->audit->record($actor->id, 'item_created', 'item', $itemId, [
                    'variant_count' => count($variants),
                    'type' => $data['type'],
                ]);

                return $itemId;
            }, 3);
        } catch (QueryException $exception) {
            $this->throwFriendlyIntegrityConflict($exception);
        }
    }

    public function updateItem(User $actor, int $itemId, array $data): void
    {
        DB::transaction(function () use ($actor, $itemId, $data): void {
            $item = DB::table('items')->where('id', $itemId)->lockForUpdate()->first();
            abort_if($item === null, 404);
            $defaults = $data['defaults'];
            $this->assertActiveReferences($data, $defaults);
            $this->assertItemTracking($item->type, $defaults['tracking_mode']);

            DB::table('items')->where('id', $itemId)->update([
                'name' => trim($data['name']),
                'model' => array_key_exists('model', $data) ? $this->optionalText($data['model']) : $item->model,
                'description' => $data['description'] ?? null,
                'category_id' => $data['category_id'],
                'brand_id' => $data['brand_id'] ?? null,
                'unit_id' => $data['unit_id'],
                'default_sales_price_minor' => $defaults['sales_price_minor'],
                'default_purchase_price_minor' => $defaults['purchase_price_minor'] ?? null,
                'default_tax_code' => $defaults['tax_code'] ?? null,
                'default_tracking_mode' => $defaults['tracking_mode'],
                'default_reorder_level' => $defaults['reorder_level'] ?? null,
                'preferred_supplier_id' => $defaults['preferred_supplier_id'] ?? null,
                'returnable' => $defaults['returnable'],
                'warranty_duration_days' => $defaults['warranty_duration_days'] ?? null,
                'updated_at' => now(),
            ]);

            $this->audit->record($actor->id, 'item_updated', 'item', $itemId, [
                'fields' => ['name', 'model', 'description', 'category_id', 'brand_id', 'unit_id', 'defaults'],
            ]);
        }, 3);
    }

    /** @return list<int> */
    public function addVariants(User $actor, int $itemId, array $variants): array
    {
        try {
            return DB::transaction(function () use ($actor, $itemId, $variants): array {
                $item = DB::table('items')->where('id', $itemId)->lockForUpdate()->first();
                abort_if($item === null, 404);
                $attributes = DB::table('item_attributes')->where('item_id', $itemId)->orderBy('position')->get();
                $attributeNames = $attributes->pluck('normalized_name')->all();
                if ($attributeNames === []) {
                    throw new BusinessRuleException('A simple item cannot receive another sellable SKU.', 'invalid_variant_combination');
                }
                $valueIds = DB::table('item_attribute_values')
                    ->join('item_attributes', 'item_attributes.id', '=', 'item_attribute_values.item_attribute_id')
                    ->where('item_attributes.item_id', $itemId)
                    ->get(['item_attribute_values.id', 'item_attributes.normalized_name as attribute_name', 'item_attribute_values.normalized_value'])
                    ->mapWithKeys(fn ($value): array => [$value->attribute_name.'='.$value->normalized_value => $value->id])
                    ->all();
                $defaults = [
                    'sales_price_minor' => $item->default_sales_price_minor,
                    'purchase_price_minor' => $item->default_purchase_price_minor,
                    'tax_code' => $item->default_tax_code,
                    'tracking_mode' => $item->default_tracking_mode,
                    'reorder_level' => $item->default_reorder_level,
                    'preferred_supplier_id' => $item->preferred_supplier_id,
                    'returnable' => (bool) $item->returnable,
                    'warranty_duration_days' => $item->warranty_duration_days,
                ];
                $ids = [];
                foreach ($variants as $variant) {
                    $ids[] = $this->createVariant(
                        $actor,
                        $itemId,
                        $item->type,
                        (bool) $item->active,
                        $defaults,
                        $attributeNames,
                        $valueIds,
                        $variant,
                        now(),
                    );
                }

                return $ids;
            }, 3);
        } catch (QueryException $exception) {
            $this->throwFriendlyIntegrityConflict($exception);
        }
    }

    public function updateVariant(User $actor, int $variantId, array $data): void
    {
        try {
            DB::transaction(function () use ($actor, $variantId, $data): void {
                $variant = DB::table('item_variants')->where('id', $variantId)->lockForUpdate()->first();
                abort_if($variant === null, 404);
                $item = DB::table('items')->where('id', $variant->item_id)->sharedLock()->first();
                $next = array_merge((array) $variant, Arr::only($data, [
                    'sku', 'sales_price_minor', 'purchase_price_minor', 'tax_code', 'tracking_mode',
                    'reorder_level', 'preferred_supplier_id', 'returnable', 'warranty_duration_days', 'active',
                ]));
                $this->assertItemTracking($item->type, $next['tracking_mode']);
                $this->assertTaxAndSupplier($next['tax_code'] ?? null, $next['preferred_supplier_id'] ?? null);
                if ($variant->tracking_mode !== $next['tracking_mode'] && $this->availability->hasPostings($variantId)) {
                    throw new BusinessRuleException(
                        'Tracking mode cannot change after stock has been posted. Use a controlled inventory migration.',
                        'tracking_mode_locked',
                    );
                }

                DB::table('item_variants')->where('id', $variantId)->update(Arr::only($next, [
                    'sku', 'sales_price_minor', 'purchase_price_minor', 'tax_code', 'tracking_mode',
                    'reorder_level', 'preferred_supplier_id', 'returnable', 'warranty_duration_days', 'active',
                ]) + ['updated_at' => now()]);
                if (array_key_exists('sales_price_minor', $data) || array_key_exists('tax_code', $data)) {
                    $this->defaultPrice->syncCurrent(
                        $actor,
                        $variantId,
                        (int) $next['sales_price_minor'],
                        $next['tax_code'] ?? null,
                    );
                }
                $this->audit->record($actor->id, 'variant_updated', 'item_variant', $variantId, [
                    'fields' => array_keys($data),
                ]);
            }, 3);
        } catch (QueryException $exception) {
            $this->throwFriendlyIntegrityConflict($exception);
        }
    }

    public function setItemStatus(User $actor, int $itemId, bool $active, string $reason): void
    {
        DB::transaction(function () use ($actor, $itemId, $active, $reason): void {
            $item = DB::table('items')->where('id', $itemId)->lockForUpdate()->first();
            abort_if($item === null, 404);
            if ($active) {
                $this->assertActiveReferences((array) $item, [
                    'tax_code' => $item->default_tax_code,
                    'preferred_supplier_id' => $item->preferred_supplier_id,
                ]);
                $this->assertActiveBarcodesAvailable($itemId);
            }
            DB::table('items')->where('id', $itemId)->update([
                'active' => $active,
                'deactivated_at' => $active ? null : now(),
                'deactivated_by' => $active ? null : $actor->id,
                'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, $active ? 'item_activated' : 'item_deactivated', 'item', $itemId, [
                'reason' => $reason,
            ]);
        }, 3);
    }

    public function saveIdentifier(User $actor, int $variantId, array $data, ?int $identifierId = null): int
    {
        $created = $identifierId === null;
        try {
            return DB::transaction(function () use ($actor, $variantId, $data, $identifierId, $created): int {
                $variant = DB::table('item_variants')->where('id', $variantId)->lockForUpdate()->first();
                abort_if($variant === null, 404);
                if ($identifierId !== null) {
                    $existing = DB::table('item_identifiers')->where('id', $identifierId)->lockForUpdate()->first();
                    abort_if($existing === null || (int) $existing->item_variant_id !== $variantId, 404);
                }
                $normalized = ($this->normalizeIdentifier)($data['value']);
                $lookupKey = $data['type'] === 'barcode' && $data['active'] ? 'barcode:'.$normalized : null;
                if ($lookupKey !== null) {
                    $owner = DB::table('item_identifiers')->where('active_lookup_key', $lookupKey)
                        ->when($identifierId !== null, fn ($query) => $query->where('id', '<>', $identifierId))
                        ->first();
                    if ($owner !== null) {
                        $sku = DB::table('item_variants')->where('id', $owner->item_variant_id)->value('sku');
                        throw new BusinessRuleException(
                            "Barcode {$data['value']} is already assigned to SKU {$sku}.",
                            'barcode_already_assigned',
                        );
                    }
                }
                $values = [
                    'item_variant_id' => $variantId,
                    'type' => $data['type'],
                    'value' => trim($data['value']),
                    'normalized_value' => $normalized,
                    'active_lookup_key' => $lookupKey,
                    'active' => $data['active'],
                    'updated_at' => now(),
                ];
                if ($identifierId === null) {
                    $identifierId = DB::table('item_identifiers')->insertGetId($values + ['created_at' => now()]);
                } else {
                    DB::table('item_identifiers')->where('id', $identifierId)->update($values);
                }
                $this->audit->record($actor->id, $created ? 'identifier_added' : 'identifier_updated', 'item_identifier', $identifierId);

                return $identifierId;
            }, 3);
        } catch (QueryException $exception) {
            $this->throwFriendlyIntegrityConflict($exception, 'barcode_already_assigned');
        }
    }

    /** @return array{0:list<string>,1:array<string,int>} */
    private function createAttributes(int $itemId, array $attributes, mixed $now): array
    {
        $names = [];
        $valueIds = [];
        foreach ($attributes as $attributePosition => $attribute) {
            $normalizedName = $this->normalizeText($attribute['name']);
            $attributeId = DB::table('item_attributes')->insertGetId([
                'item_id' => $itemId,
                'name' => trim($attribute['name']),
                'normalized_name' => $normalizedName,
                'position' => $attributePosition,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $names[] = $normalizedName;
            foreach ($attribute['values'] as $valuePosition => $value) {
                $normalizedValue = $this->normalizeText($value);
                $valueIds[$normalizedName.'='.$normalizedValue] = DB::table('item_attribute_values')->insertGetId([
                    'item_attribute_id' => $attributeId,
                    'value' => trim($value),
                    'normalized_value' => $normalizedValue,
                    'position' => $valuePosition,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
        sort($names, SORT_STRING);

        return [$names, $valueIds];
    }

    private function createVariant(
        User $actor,
        int $itemId,
        string $itemType,
        bool $itemActive,
        array $defaults,
        array $attributeNames,
        array $valueIds,
        array $variant,
        mixed $now,
    ): int {
        $attributes = $variant['attributes'] ?? [];
        $normalizedAttributes = [];
        foreach ($attributes as $name => $value) {
            $normalizedAttributes[$this->normalizeText($name)] = $this->normalizeText($value);
        }
        $submittedNames = array_keys($normalizedAttributes);
        sort($submittedNames, SORT_STRING);
        if ($submittedNames !== $attributeNames) {
            throw new BusinessRuleException('Each variant must select one value from every item attribute.', 'invalid_variant_combination');
        }
        $selectedValueIds = [];
        foreach ($normalizedAttributes as $name => $value) {
            $key = $name.'='.$value;
            if (! isset($valueIds[$key])) {
                throw new BusinessRuleException('A variant contains an attribute value that does not belong to this item.', 'invalid_variant_combination');
            }
            $selectedValueIds[] = $valueIds[$key];
        }
        $resolved = array_merge($defaults, Arr::except($variant, ['attributes', 'identifiers']));
        $this->assertItemTracking($itemType, $resolved['tracking_mode']);
        $this->assertTaxAndSupplier($resolved['tax_code'] ?? null, $resolved['preferred_supplier_id'] ?? null);
        $variantId = DB::table('item_variants')->insertGetId([
            'item_id' => $itemId,
            'sku' => strtoupper(trim($resolved['sku'])),
            'combination_key' => ($this->combinationKey)($normalizedAttributes),
            'sales_price_minor' => $resolved['sales_price_minor'],
            'purchase_price_minor' => $resolved['purchase_price_minor'] ?? null,
            'tax_code' => $resolved['tax_code'] ?? null,
            'tracking_mode' => $resolved['tracking_mode'],
            'reorder_level' => $resolved['reorder_level'] ?? null,
            'preferred_supplier_id' => $resolved['preferred_supplier_id'] ?? null,
            'returnable' => $resolved['returnable'],
            'warranty_duration_days' => $resolved['warranty_duration_days'] ?? null,
            'is_default' => $attributeNames === [],
            'active' => $itemActive && ($resolved['active'] ?? true),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->defaultPrice->createForVariant(
            $actor,
            $variantId,
            (int) $resolved['sales_price_minor'],
            $resolved['tax_code'] ?? null,
        );
        foreach ($selectedValueIds as $valueId) {
            DB::table('item_variant_values')->insert([
                'item_variant_id' => $variantId,
                'item_attribute_value_id' => $valueId,
            ]);
        }
        foreach ($variant['identifiers'] ?? [] as $identifier) {
            $this->saveIdentifier($actor, $variantId, $identifier);
        }
        $this->audit->record($actor->id, 'variant_created', 'item_variant', $variantId, ['item_id' => $itemId]);

        return $variantId;
    }

    private function assertItemTracking(string $itemType, string $trackingMode): void
    {
        if ($itemType === ItemType::Service->value && $trackingMode !== TrackingMode::Untracked->value) {
            throw new BusinessRuleException('Service items must use untracked inventory.', 'invalid_service_tracking');
        }
    }

    private function assertActiveReferences(array $item, array $defaults): void
    {
        foreach ([['categories', 'category_id'], ['units', 'unit_id'], ['brands', 'brand_id']] as [$table, $field]) {
            $id = $item[$field] ?? null;
            if ($id !== null && ! DB::table($table)->where('id', $id)->where('active', true)->exists()) {
                throw new BusinessRuleException("Choose an active {$table} record.", 'inactive_reference');
            }
        }
        $this->assertTaxAndSupplier($defaults['tax_code'] ?? null, $defaults['preferred_supplier_id'] ?? null);
    }

    private function assertTaxAndSupplier(?string $taxCode, ?int $supplierId): void
    {
        if ($taxCode !== null && ! DB::table('tax_profiles')->where('code', $taxCode)->where('active', true)->exists()) {
            throw new BusinessRuleException('Choose an active tax profile.', 'inactive_reference');
        }
        if ($supplierId !== null && ! DB::table('suppliers')->where('id', $supplierId)->where('active', true)->exists()) {
            throw new BusinessRuleException('Choose an active preferred supplier.', 'inactive_reference');
        }
    }

    private function assertActiveBarcodesAvailable(int $itemId): void
    {
        $duplicate = DB::table('item_identifiers as identifier')
            ->join('item_variants as variant', 'variant.id', '=', 'identifier.item_variant_id')
            ->where('variant.item_id', $itemId)->where('identifier.active', true)
            ->whereNotNull('identifier.active_lookup_key')
            ->groupBy('identifier.active_lookup_key')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicate) {
            throw new BusinessRuleException('Resolve duplicate active barcodes before reactivating this item.', 'barcode_already_assigned');
        }
    }

    private function normalizeText(string $value): string
    {
        return mb_strtolower(trim($value), 'UTF-8');
    }

    private function throwFriendlyIntegrityConflict(QueryException $exception, string $code = 'catalogue_identity_conflict'): never
    {
        if (($exception->errorInfo[0] ?? null) === '23000') {
            throw new BusinessRuleException('An SKU, barcode, name, or variant combination is already in use.', $code);
        }

        throw $exception;
    }

    private function optionalText(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
