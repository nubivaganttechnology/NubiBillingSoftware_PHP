<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmailMailbox extends Model
{
    use HasUuids;
    use UsesUtcTimestamps;

    public const KEY_INFO = 'info';

    public const KEY_SUPPORT = 'support';

    public const KEY_NOREPLY = 'noreply';

    public const HEALTH_NOT_CHECKED = 'NOT_CHECKED';

    public const HEALTH_HEALTHY = 'HEALTHY';

    public const HEALTH_DEGRADED = 'DEGRADED';

    public const HEALTH_UNHEALTHY = 'UNHEALTHY';

    protected $table = 'email_mailboxes';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'key',
        'address',
        'sent_archive_enabled',
        'bounce_monitor_enabled',
        'auto_retry_enabled',
        'persist_body_enabled',
        'inbox_folder',
        'inbox_uid_validity',
        'inbox_last_uid',
        'sent_folder',
        'sent_uid_validity',
        'sent_last_uid',
        'last_sync_started_at',
        'last_sync_completed_at',
        'last_sync_status',
        'last_sync_error',
        'consecutive_sync_failures',
        'health_status',
    ];

    protected function casts(): array
    {
        return [
            'sent_archive_enabled' => 'boolean',
            'bounce_monitor_enabled' => 'boolean',
            'auto_retry_enabled' => 'boolean',
            'persist_body_enabled' => 'boolean',
            'inbox_uid_validity' => 'integer',
            'inbox_last_uid' => 'integer',
            'sent_uid_validity' => 'integer',
            'sent_last_uid' => 'integer',
            'consecutive_sync_failures' => 'integer',
            'last_sync_started_at' => UtcDateTime::class,
            'last_sync_completed_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(EmailMessage::class, 'mailbox_key', 'key');
    }
}
