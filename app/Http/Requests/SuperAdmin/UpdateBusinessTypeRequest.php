<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBusinessTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', Rule::unique('business_types', 'slug')->ignore($id, 'id')],
            'description' => ['nullable', 'string'],
            'icon_url' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'string', 'in:ACTIVE,INACTIVE,active,inactive'],
            'display_order' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
