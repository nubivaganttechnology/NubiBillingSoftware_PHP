<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailRecipient extends Model
{
    use HasUuids;
    use UsesUtcTimestamps;

    public const TYPE_TO = 'TO';

    public const TYPE_CC = 'CC';

    public const TYPE_BCC = 'BCC';

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_SMTP_ACCEPTED = 'SMTP_ACCEPTED';

    public const STATUS_DELAYED = 'DELAYED';

    public const STATUS_RELAYED = 'RELAYED';

    public const STATUS_EXPANDED = 'EXPANDED';

    public const STATUS_DELIVERED = 'DELIVERED';

    public const STATUS_SOFT_BOUNCED = 'SOFT_BOUNCED';

    public const STATUS_HARD_BOUNCED = 'HARD_BOUNCED';

    public const STATUS_FAILED_AT_SUBMIT = 'FAILED_AT_SUBMIT';

    protected $table = 'email_recipients';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'email_message_id',
        'recipient_type',
        'email',
        'email_sha256',
        'display_name',
        'delivery_status',
        'dsn_action',
        'dsn_status_code',
        'remote_mta',
        'diagnostic_code',
        'bounced_at',
        'delivered_at',
        'last_event_at',
    ];

    protected function casts(): array
    {
        return [
            'bounced_at' => UtcDateTime::class,
            'delivered_at' => UtcDateTime::class,
            'last_event_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(EmailMessage::class, 'email_message_id', 'id');
    }
}
