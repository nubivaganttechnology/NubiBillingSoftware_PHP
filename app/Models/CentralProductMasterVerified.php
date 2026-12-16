<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CentralProductMasterVerified extends FirestoreModel
{
    protected $table = 'central_product_master_verified';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'pack_sizes' => 'array',
        'is_deleted' => 'boolean',
        'gst_rate' => 'float',
        'display_order' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_id', 'id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id', 'id');
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(ProductSubcategory::class, 'subcategory_id', 'id');
    }

    public function businessType(): BelongsTo
    {
        return $this->belongsTo(BusinessType::class, 'business_type_id', 'id');
    }

    public function businessSubType(): BelongsTo
    {
        return $this->belongsTo(BusinessSubType::class, 'business_sub_type_id', 'id');
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id', 'id');
    }

    public function variants(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CentralProductVariant::class, 'central_product_id', 'id')
            ->orderBy('display_order', 'asc');
    }

    public function scopeActive($query)
    {
        return $query->where('is_deleted', false)
            ->where(function ($q) {
                $q->where('status', 'active')->orWhere('status', 'ACTIVE');
            });
    }

    public function scopeFilter($query, array $filters)
    {
        if (!empty($filters['search'])) {
            $term = strtolower(trim($filters['search']));
            $query->where(function ($q) use ($term) {
                $q->where('normalized_product_name', 'like', "%{$term}%")
                    ->orWhere('product_name', 'like', "%{$term}%")
                    ->orWhere('id', 'like', "%{$term}%")
                    ->orWhere('series_or_variant', 'like', "%{$term}%")
                    ->orWhere('brand_name', 'like', "%{$term}%");
            });
        }

        if (!empty($filters['brand_id'])) {
            $query->where('brand_id', $filters['brand_id']);
        }

        if (!empty($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        if (!empty($filters['subcategory_id'])) {
            $query->where('subcategory_id', $filters['subcategory_id']);
        }

        if (!empty($filters['status'])) {
            $status = strtoupper($filters['status']);
            if ($status === 'ACTIVE') {
                $query->where('is_deleted', false)
                    ->where(fn($q) => $q->where('status', 'active')->orWhere('status', 'ACTIVE'));
            } elseif ($status === 'INACTIVE') {
                $query->where('is_deleted', false)
                    ->where(fn($q) => $q->where('status', 'inactive')->orWhere('status', 'INACTIVE'));
            } elseif ($status === 'ARCHIVED' || $status === 'DELETED') {
                $query->where('is_deleted', true);
            }
        } else {
            // Default to non-deleted unless specified
            $query->where('is_deleted', false);
        }

        return $query;
    }
}

