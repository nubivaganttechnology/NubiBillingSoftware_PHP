<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class StoreBusinessTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'unique:business_types,slug'],
            'description' => ['nullable', 'string'],
            'icon_url' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'string', 'in:ACTIVE,INACTIVE,active,inactive'],
            'display_order' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
