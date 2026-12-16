<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanLimit extends Model
{
    public const PERIOD_TOTAL = 'TOTAL';

    public const PERIOD_MONTHLY = 'MONTHLY';

    protected $table = 'plan_limits';

    protected $fillable = [
        'plan_id',
        'limit_key',
        'limit_value',
        'limit_period',
    ];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'limit_value' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }
}
