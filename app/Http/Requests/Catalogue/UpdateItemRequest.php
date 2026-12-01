<?php

namespace App\Http\Requests\Catalogue;

class UpdateItemRequest extends StoreItemRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['type'], $rules['attributes'], $rules['attributes.*.name'], $rules['attributes.*.values'], $rules['attributes.*.values.*'], $rules['variants'], $rules['variants.*.sku'], $rules['variants.*.attributes'], $rules['variants.*.sales_price_minor'], $rules['variants.*.purchase_price_minor'], $rules['variants.*.tax_code'], $rules['variants.*.tracking_mode'], $rules['variants.*.reorder_level'], $rules['variants.*.preferred_supplier_id'], $rules['variants.*.returnable'], $rules['variants.*.warranty_duration_days'], $rules['variants.*.active'], $rules['variants.*.identifiers'], $rules['variants.*.identifiers.*.type'], $rules['variants.*.identifiers.*.value'], $rules['variants.*.identifiers.*.active'], $rules['active']);

        return $rules;
    }
}
