<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UnitConversion extends Model
{
    protected $table = 'unit_conversions';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'from_unit_id',
        'to_unit_id',
        'operator',
        'conversion_factor',
        'product_id',
        'business_type_id',
        'description',
        'status',
        'payload'
    ];

    protected $casts = [
        'conversion_factor' => 'decimal:6',
        'payload' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    public function fromUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'from_unit_id');
    }

    public function toUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'to_unit_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CentralProductMasterVerified::class, 'product_id');
    }

    public function businessType(): BelongsTo
    {
        return $this->belongsTo(BusinessType::class, 'business_type_id');
    }

    /**
     * Convert an input quantity from from_unit to to_unit.
     */
    public function convert(float $quantity): float
    {
        if ($this->operator === 'DIVIDE') {
            return $this->conversion_factor != 0 ? ($quantity / (float)$this->conversion_factor) : 0.0;
        }
        return $quantity * (float)$this->conversion_factor;
    }
}
