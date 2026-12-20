<?php

namespace App\Http\Requests\Catalogue;

use App\Domain\Catalogue\Enums\IdentifierType;
use App\Domain\Catalogue\Enums\ItemType;
use App\Domain\Catalogue\Enums\TrackingMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $variants = collect($this->input('variants', []))->map(function (array $variant): array {
            $variant['sku'] = strtoupper(trim((string) ($variant['sku'] ?? '')));

            return $variant;
        })->all();
        $this->merge(['variants' => $variants]);
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(ItemType::class)],
            'name' => ['required', 'string', 'max:160'],
            'model' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'defaults' => ['required', 'array'],
            'defaults.sales_price_minor' => ['required', 'integer', 'between:0,1000000000000'],
            'defaults.purchase_price_minor' => ['nullable', 'integer', 'between:0,1000000000000'],
            'defaults.tax_code' => ['nullable', 'string', 'max:50', 'exists:tax_profiles,code'],
            'defaults.tracking_mode' => ['required', Rule::enum(TrackingMode::class)],
            'defaults.reorder_level' => ['nullable', 'numeric', 'decimal:0,6', 'between:0,999999999999.999999'],
            'defaults.preferred_supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'defaults.returnable' => ['required', 'boolean'],
            'defaults.warranty_duration_days' => ['nullable', 'integer', 'between:1,36500'],
            'attributes' => ['present', 'array', 'max:3'],
            'attributes.*.name' => ['required', 'string', 'max:80', 'distinct:ignore_case'],
            'attributes.*.values' => ['required', 'array', 'between:1,50'],
            'attributes.*.values.*' => ['required', 'string', 'max:120', 'distinct:ignore_case'],
            'variants' => ['required', 'array', 'between:1,500'],
            'variants.*.sku' => ['required', 'string', 'max:64', 'regex:/\A[A-Z0-9._-]+\z/', 'distinct', 'unique:item_variants,sku'],
            'variants.*.attributes' => ['present', 'array'],
            'variants.*.sales_price_minor' => ['sometimes', 'required', 'integer', 'between:0,1000000000000'],
            'variants.*.purchase_price_minor' => ['sometimes', 'nullable', 'integer', 'between:0,1000000000000'],
            'variants.*.tax_code' => ['sometimes', 'nullable', 'string', 'max:50', 'exists:tax_profiles,code'],
            'variants.*.tracking_mode' => ['sometimes', 'required', Rule::enum(TrackingMode::class)],
            'variants.*.reorder_level' => ['sometimes', 'nullable', 'numeric', 'decimal:0,6'],
            'variants.*.preferred_supplier_id' => ['sometimes', 'nullable', 'integer', 'exists:suppliers,id'],
            'variants.*.returnable' => ['sometimes', 'required', 'boolean'],
            'variants.*.warranty_duration_days' => ['sometimes', 'nullable', 'integer', 'between:1,36500'],
            'variants.*.active' => ['sometimes', 'boolean'],
            'variants.*.identifiers' => ['sometimes', 'array', 'max:25'],
            'variants.*.identifiers.*.type' => ['required', Rule::enum(IdentifierType::class)],
            'variants.*.identifiers.*.value' => ['required', 'string', 'max:120'],
            'variants.*.identifiers.*.active' => ['required', 'boolean'],
            'active' => ['required', 'boolean'],
        ];
    }
}
