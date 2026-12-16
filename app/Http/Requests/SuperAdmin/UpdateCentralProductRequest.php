<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCentralProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_name' => ['sometimes', 'required', 'string', 'max:255'],
            'brand_id' => ['sometimes', 'required', 'string', 'max:255'],
            'category_id' => ['sometimes', 'required', 'string', 'max:255'],
            'subcategory_id' => ['nullable', 'string', 'max:255'],
            'business_type_id' => ['nullable', 'string', 'max:255'],
            'business_sub_type_id' => ['nullable', 'string', 'max:255'],
            'series_or_variant' => ['nullable', 'string'],
            'finish' => ['nullable', 'string'],
            'colour' => ['nullable', 'string'],
            'pack_sizes' => ['nullable', 'array'],
            'pack_sizes.*' => ['string'],
            'image_url' => ['nullable', 'string', 'max:2000'],
            'description' => ['nullable', 'string'],
            'coverage' => ['nullable', 'string'],
            'warranty' => ['nullable', 'string'],
            'drying_recoat_time' => ['nullable', 'string'],
            'product_url' => ['nullable', 'string', 'max:2000'],
            'hsn_code' => ['nullable', 'string', 'max:32'],
            'gst_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'base_unit_id' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'in:ACTIVE,INACTIVE,active,inactive'],
            'display_order' => ['nullable', 'integer', 'min:0'],
            'is_deleted' => ['nullable', 'boolean'],
        ];
    }
}
