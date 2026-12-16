<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class BusinessSubType extends FirestoreModel
{
    protected $table = 'business_sub_types';

    protected $fillable = [
        'id',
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
     * Business types this outlet type belongs to.
     */
    public function businessTypes(): BelongsToMany
    {
        return $this->belongsToMany(
            BusinessType::class,
            'business_type_outlet_type',
            'outlet_type_id',
            'business_type_id'
        )->withTimestamps();
    }
}
