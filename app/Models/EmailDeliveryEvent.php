<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\PreventsMutation;
use App\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class EmailDeliveryEvent extends Model
{
    use PreventsMutation;
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    public const SOURCE_SMTP_SUBMIT = 'SMTP_SUBMIT';

    public const SOURCE_IMAP_ARCHIVE = 'IMAP_ARCHIVE';

    public const SOURCE_IMAP_BOUNCE = 'IMAP_BOUNCE';

    public const SOURCE_RETRY_ENGINE = 'RETRY_ENGINE';

    public const SOURCE_ADMIN_ACTION = 'ADMIN_ACTION';

    public const SOURCE_RETENTION = 'RETENTION';

    protected $table = 'email_delivery_events';

    protected $fillable = [
        'event_uuid',
        'email_message_id',
        'email_recipient_id',
        'mailbox_key',
        'source',
        'event_type',
        'status_code',
        'enhanced_code',
        'summary',
        'metadata',
        'imap_uid_validity',
        'imap_uid',
        'idempotency_hash',
        'occurred_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'imap_uid_validity' => 'integer',
            'imap_uid' => 'integer',
            'occurred_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->event_uuid)) {
                $model->event_uuid = (string) Str::uuid();
            }
            if ($model->occurred_at === null) {
                $model->occurred_at = CarbonImmutable::now('UTC');
            }
            if ($model->created_at === null) {
                $model->created_at = CarbonImmutable::now('UTC');
            }
        });
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(EmailMessage::class, 'email_message_id', 'id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(EmailRecipient::class, 'email_recipient_id', 'id');
    }
}
