<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductCategory extends FirestoreModel
{
    protected $table = 'product_categories';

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
     * Subcategories belonging to this category.
     */
    public function subcategories(): HasMany
    {
        return $this->hasMany(ProductSubcategory::class, 'category_id', 'id');
    }

    public function specificationTemplates(): HasMany
    {
        return $this->hasMany(CategorySpecificationTemplate::class, 'category_id', 'id')
            ->orderBy('display_order', 'asc');
    }

    /**
     * Business types associated with this category.
     */
    public function businessTypes(): BelongsToMany
    {
        return $this->belongsToMany(
            BusinessType::class,
            'business_type_category',
            'category_id',
            'business_type_id'
        )->withTimestamps();
    }

    /**
     * Brands associated with this category.
     */
    public function brands(): BelongsToMany
    {
        return $this->belongsToMany(
            Brand::class,
            'brand_category',
            'category_id',
            'brand_id'
        )->withTimestamps();
    }
}
