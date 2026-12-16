<?php

namespace App\Models;

class InventoryBatch extends FirestoreModel
{
    protected $table = 'inventory_batches';

    protected $casts = [
        'payload' => 'array',
        'is_deleted' => 'boolean',
        'initial_quantity' => 'decimal:3',
        'remaining_quantity' => 'decimal:3',
        'cost_per_base_unit' => 'integer',
        'mfg_date' => 'date',
        'exp_date' => 'date',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id', 'id');
    }
}
