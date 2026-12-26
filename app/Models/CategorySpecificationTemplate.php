<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CategorySpecificationTemplate extends Model
{
    protected $table = 'category_specification_templates';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'category_id',
        'business_type_id',
        'field_key',
        'field_label',
        'field_type',
        'options',
        'unit_dimension',
        'default_value',
        'is_required',
        'is_variant_defining',
        'display_order',
        'status'
    ];

    protected $casts = [
        'options' => 'array',
        'is_required' => 'boolean',
        'is_variant_defining' => 'boolean',
        'display_order' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function businessType(): BelongsTo
    {
        return $this->belongsTo(BusinessType::class, 'business_type_id');
    }
}
