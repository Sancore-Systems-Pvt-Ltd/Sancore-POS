<?php

namespace App\Organization\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TenderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-organization') === true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper($this->input('code'))]);
        }
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/\A[A-Z0-9]{1,24}\z/', Rule::unique('tenders')->ignore($this->route('tender'))],
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', Rule::in(array_keys(config('organization.tender_types')))],
            'active' => ['required', 'boolean'],
        ];
    }
}
