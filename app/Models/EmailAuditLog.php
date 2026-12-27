<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\PreventsMutation;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class EmailAuditLog extends Model
{
    use PreventsMutation;
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    protected $table = 'email_audit_logs';

    protected $fillable = [
        'event_uuid',
        'actor_user_id',
        'actor_role',
        'action',
        'target_type',
        'target_id',
        'reason',
        'context',
        'ip_address',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'created_at' => UtcDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->event_uuid)) {
                $model->event_uuid = (string) Str::uuid();
            }
            if ($model->created_at === null) {
                $model->created_at = CarbonImmutable::now('UTC');
            }
        });
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id', 'id');
    }
}
