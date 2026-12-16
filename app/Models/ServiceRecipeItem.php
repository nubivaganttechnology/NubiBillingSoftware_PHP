<?php

namespace App\Models;

class ServiceRecipeItem extends FirestoreModel
{
    protected $table = 'service_recipe_items';

    protected $casts = [
        'consumed_quantity' => 'decimal:3',
        'conversion_factor' => 'decimal:6',
        'base_quantity' => 'decimal:3',
        'is_deleted' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function recipe()
    {
        return $this->belongsTo(ServiceRecipe::class, 'recipe_id', 'id');
    }

    public function consumedProduct()
    {
        return $this->belongsTo(Product::class, 'consumed_product_id', 'id');
    }
}
