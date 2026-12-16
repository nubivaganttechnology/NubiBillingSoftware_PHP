<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class BusinessType extends FirestoreModel
{
    protected $table = 'business_types';

    protected $fillable = [
        'id',
        'name',
        'slug',
        'description',
        'icon_url',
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
     * Outlet types associated with this business type.
     */
    public function outletTypes(): BelongsToMany
    {
        return $this->belongsToMany(
            BusinessSubType::class,
            'business_type_outlet_type',
            'business_type_id',
            'outlet_type_id'
        )->withTimestamps();
    }

    /**
     * Product categories associated with this business type.
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            ProductCategory::class,
            'business_type_category',
            'business_type_id',
            'category_id'
        )->withTimestamps();
    }

    /**
     * Brands associated with this business type.
     */
    public function brands(): BelongsToMany
    {
        return $this->belongsToMany(
            Brand::class,
            'brand_business_type',
            'business_type_id',
            'brand_id'
        )->withTimestamps();
    }
}
