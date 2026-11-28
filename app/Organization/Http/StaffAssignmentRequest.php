<?php

namespace App\Organization\Http;

use Illuminate\Foundation\Http\FormRequest;

class StaffAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-organization') === true;
    }

    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'location_id' => ['required_without:register_id', 'nullable', 'prohibits:register_id', 'integer', 'exists:locations,id'],
            'register_id' => ['required_without:location_id', 'nullable', 'integer', 'exists:registers,id'],
        ];
    }
}
