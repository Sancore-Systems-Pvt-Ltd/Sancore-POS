<?php

namespace App\Organization\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SetupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-organization') === true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['code', 'currency', 'number_prefix'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $this->merge([$field => strtoupper($value)]);
            }
        }
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'organization.settings' => [
                'business_name' => ['required', 'string', 'max:150'],
                'email' => ['nullable', 'email', 'max:255'],
                'phone' => ['nullable', 'string', 'max:40'],
                'address' => ['nullable', 'string', 'max:1000'],
                'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
                'tax_reference' => ['nullable', 'string', 'max:100'],
                'reporting_year_start' => ['required', 'date_format:Y-m-d'],
                'document_footer' => ['nullable', 'string', 'max:1000'],
                'currency' => ['required', 'string', Rule::in([
                    ...array_keys(config('organization.currencies')),
                    DB::table('business_settings')->where('id', 1)->value('currency'),
                ])],
                'timezone' => ['required', 'timezone:all'],
                'date_format' => ['required', Rule::in(['Y-m-d', 'd/m/Y', 'm/d/Y'])],
                'quantity_precision' => ['required', 'integer', 'between:0,6'],
                'inventory_start_date' => ['required', 'date_format:Y-m-d'],
                'payment_terms_days' => ['required', 'integer', 'between:0,3650'],
                'tax_basis' => ['required', Rule::in(['inclusive', 'exclusive'])],
                'max_discount_percent' => ['required', 'numeric', 'decimal:0,2', 'between:0,100'],
                'rounding_increment_minor' => ['required', 'integer', 'between:1,10000'],
                'return_window_days' => ['required', 'integer', 'between:0,3650'],
                'approval_threshold_minor' => ['required', 'integer', 'between:0,1000000000000'],
                'cash_variance_threshold_minor' => ['nullable', 'integer', 'between:0,1000000000000'],
            ],
            'organization.locations.store', 'organization.locations.update' => [
                'code' => [
                    'required',
                    'regex:/\A[A-Z0-9]{1,24}\z/',
                    Rule::unique('locations', 'code')->ignore($this->route('location')),
                ],
                'name' => ['required', 'string', 'max:120'],
                'active' => ['required', 'boolean'],
            ],
            'organization.registers.store', 'organization.registers.update' => [
                'location_id' => ['required', 'integer', 'exists:locations,id'],
                'code' => [
                    'required',
                    'regex:/\A[A-Z0-9]{1,24}\z/',
                    Rule::unique('registers', 'code')
                        ->where('location_id', (int) $this->input('location_id'))
                        ->ignore($this->route('register')),
                ],
                'name' => ['required', 'string', 'max:120'],
                'active' => ['required', 'boolean'],
                'receipt_header' => ['nullable', 'string', 'max:500'],
                'receipt_footer' => ['nullable', 'string', 'max:500'],
                'number_prefix' => ['sometimes', 'nullable', 'string', 'regex:/\A[A-Z0-9]{1,12}\z/'],
                'first_document_number' => ['sometimes', 'required', 'integer', 'between:1,999999999'],
            ],
        };
    }
}
