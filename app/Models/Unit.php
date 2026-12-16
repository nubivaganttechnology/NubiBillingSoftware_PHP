<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends FirestoreModel
{
    protected $table = 'units';

    protected $fillable = [
        'id',
        'code',
        'name',
        'display_name',
        'symbol',
        'allow_fractional',
        'decimal_precision',
        'measurement_dimension',
        'status',
        'is_deleted',
        'payload'
    ];

    protected $casts = [
        'allow_fractional' => 'boolean',
        'decimal_precision' => 'integer',
        'is_deleted' => 'boolean',
        'payload' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function conversionsFrom(): HasMany
    {
        return $this->hasMany(UnitConversion::class, 'from_unit_id');
    }

    public function conversionsTo(): HasMany
    {
        return $this->hasMany(UnitConversion::class, 'to_unit_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(CentralProductMasterVerified::class, 'base_unit_id');
    }
}
