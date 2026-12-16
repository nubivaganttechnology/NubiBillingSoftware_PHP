<?php

namespace App\Models;

class AuditLog extends FirestoreModel
{
    protected $table = 'audit_logs';

    protected $fillable = [
        'id',
        'super_admin_id',
        'module',
        'record_id',
        'action',
        'previous_values',
        'updated_values',
        'status',
        'is_deleted',
        'payload',
        'document_path',
        'business_id',
        'outlet_id',
        'tenant_id',
        'product_id',
    ];

    protected $casts = [
        'is_deleted' => 'boolean',
        'previous_values' => 'array',
        'updated_values' => 'array',
        'payload' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
