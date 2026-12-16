<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CentralProductVariant extends Model
{
    protected $table = 'central_product_variants';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'central_product_id',
        'variant_name',
        'sku',
        'barcode',
        'pack_size',
        'base_unit_id',
        'purchase_unit_id',
        'purchase_conversion_factor',
        'default_sales_unit_id',
        'sales_conversion_factor',
        'attribute_values',
        'mrp_paise',
        'selling_price_paise',
        'purchase_rate_paise',
        'hsn_code',
        'gst_rate',
        'is_default',
        'display_order',
        'status'
    ];

    protected $casts = [
        'purchase_conversion_factor' => 'decimal:6',
        'sales_conversion_factor' => 'decimal:6',
        'attribute_values' => 'array',
        'mrp_paise' => 'integer',
        'selling_price_paise' => 'integer',
        'purchase_rate_paise' => 'integer',
        'gst_rate' => 'decimal:2',
        'is_default' => 'boolean',
        'display_order' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    public function centralProduct(): BelongsTo
    {
        return $this->belongsTo(CentralProductMasterVerified::class, 'central_product_id');
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'purchase_unit_id');
    }

    public function salesUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'default_sales_unit_id');
    }
}
