<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductSubcategory extends FirestoreModel
{
    protected $table = 'product_subcategories';

    protected $fillable = [
        'id',
        'category_id',
        'name',
        'slug',
        'description',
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
     * Parent category this subcategory belongs to.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id', 'id');
    }
}
