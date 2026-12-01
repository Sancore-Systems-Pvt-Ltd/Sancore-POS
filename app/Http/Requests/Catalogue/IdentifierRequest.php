<?php

namespace App\Http\Requests\Catalogue;

use App\Domain\Catalogue\Enums\IdentifierType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IdentifierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(IdentifierType::class)],
            'value' => ['required', 'string', 'max:120'],
            'active' => ['required', 'boolean'],
        ];
    }
}
