<?php

namespace App\Http\Requests\Catalogue;

use App\Domain\Catalogue\Enums\IdentifierType;
use App\Domain\Catalogue\Enums\TrackingMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AddVariantsRequest extends FormRequest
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
            'variants' => ['required', 'array', 'between:1,500'],
            'variants.*.sku' => ['required', 'string', 'max:64', 'regex:/\A[A-Z0-9._-]+\z/', 'distinct', 'unique:item_variants,sku'],
            'variants.*.attributes' => ['required', 'array'],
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
        ];
    }
}
