<?php

namespace App\Models;

class ServiceRecipe extends FirestoreModel
{
    protected $table = 'service_recipes';

    public function items()
    {
        return $this->hasMany(ServiceRecipeItem::class, 'recipe_id', 'id')->where('is_deleted', false);
    }

    public function serviceProduct()
    {
        return $this->belongsTo(Product::class, 'service_product_id', 'id');
    }
}
