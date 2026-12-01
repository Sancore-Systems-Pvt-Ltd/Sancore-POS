<?php

namespace App\Http\Requests\Catalogue;

use App\Domain\Catalogue\Enums\IdentifierType;
use App\Domain\Catalogue\Enums\TrackingMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VariantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('sku')) {
            $this->merge(['sku' => strtoupper(trim((string) $this->input('sku')))]);
        }
    }

    public function rules(): array
    {
        $variantId = $this->route('variant');

        return [
            'sku' => ['sometimes', 'required', 'string', 'max:64', 'regex:/\A[A-Z0-9._-]+\z/', Rule::unique('item_variants', 'sku')->ignore($variantId)],
            'attributes' => ['sometimes', 'array'],
            'sales_price_minor' => ['sometimes', 'required', 'integer', 'between:0,1000000000000'],
            'purchase_price_minor' => ['sometimes', 'nullable', 'integer', 'between:0,1000000000000'],
            'tax_code' => ['sometimes', 'nullable', 'string', 'max:50', 'exists:tax_profiles,code'],
            'tracking_mode' => ['sometimes', 'required', Rule::enum(TrackingMode::class)],
            'reorder_level' => ['sometimes', 'nullable', 'numeric', 'decimal:0,6'],
            'preferred_supplier_id' => ['sometimes', 'nullable', 'integer', 'exists:suppliers,id'],
            'returnable' => ['sometimes', 'required', 'boolean'],
            'warranty_duration_days' => ['sometimes', 'nullable', 'integer', 'between:1,36500'],
            'active' => ['sometimes', 'boolean'],
            'identifiers' => ['sometimes', 'array', 'max:25'],
            'identifiers.*.type' => ['required', Rule::enum(IdentifierType::class)],
            'identifiers.*.value' => ['required', 'string', 'max:120'],
            'identifiers.*.active' => ['required', 'boolean'],
        ];
    }
}
