<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Brand extends FirestoreModel
{
    protected $table = 'brands';

    protected $fillable = [
        'id',
        'name',
        'slug',
        'description',
        'logo_url',
        'display_order',
        'status',
        'is_deleted',
        'payload',
        'document_path',
    ];

    protected $casts = [
        'is_deleted' => 'boolean',
        'display_order' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Categories associated with this brand.
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            ProductCategory::class,
            'brand_category',
            'brand_id',
            'category_id'
        )->withTimestamps();
    }

    /**
     * Business types associated with this brand.
     */
    public function businessTypes(): BelongsToMany
    {
        return $this->belongsToMany(
            BusinessType::class,
            'brand_business_type',
            'brand_id',
            'business_type_id'
        )->withTimestamps();
    }
}
