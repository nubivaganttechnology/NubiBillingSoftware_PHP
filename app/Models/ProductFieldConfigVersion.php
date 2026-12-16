<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductFieldConfigVersion extends Model
{
    protected $table = 'product_field_config_versions';

    protected $fillable = [
        'scope_key',
        'entity_type',
        'category_id',
        'config_version',
    ];

    protected $casts = [
        'config_version' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
