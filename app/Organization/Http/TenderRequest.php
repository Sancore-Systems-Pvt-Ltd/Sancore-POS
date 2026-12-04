<?php

namespace App\Organization\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TenderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-organization') === true;
    }

    protected function prepareForValidation(): void
    {
        $type = (string) $this->input('type');
        $accountCode = match ($type) {
            'cash' => 'CASH',
            'card' => 'CARD',
            'bank_transfer' => 'BANK',
            default => null,
        };

        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper($this->input('code'))]);
        }

        $this->merge([
            'payment_account_id' => $this->input('payment_account_id')
                ?? ($accountCode === null ? null : DB::table('payment_accounts')->where('code', $accountCode)->value('id')),
            'reference_required' => $this->input('reference_required', $type !== 'cash'),
            'register_enabled' => $this->input('register_enabled', true),
        ]);
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/\A[A-Z0-9]{1,24}\z/', Rule::unique('tenders')->ignore($this->route('tender'))],
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', Rule::in(array_keys(config('organization.tender_types')))],
            'payment_account_id' => ['required', 'integer', Rule::exists('payment_accounts', 'id')->where('active', true)],
            'reference_required' => ['required', 'boolean'],
            'register_enabled' => ['required', 'boolean'],
            'active' => ['required', 'boolean'],
        ];
    }
}
