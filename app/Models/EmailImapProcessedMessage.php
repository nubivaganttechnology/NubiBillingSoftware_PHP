<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailImapProcessedMessage extends Model
{
    use UsesUtcTimestamps;

    public $timestamps = false;

    public const CLASS_DSN_PERMANENT = 'DSN_PERMANENT';

    public const CLASS_DSN_TEMPORARY = 'DSN_TEMPORARY';

    public const CLASS_DSN_DELAYED = 'DSN_DELAYED';

    public const CLASS_DSN_DELIVERED = 'DSN_DELIVERED';

    public const CLASS_NON_DSN = 'NON_DSN';

    public const CLASS_UNPARSEABLE = 'UNPARSEABLE';

    public const CORR_MATCHED_STRICT = 'MATCHED_STRICT';

    public const CORR_MATCHED_PARTIAL = 'MATCHED_PARTIAL';

    public const CORR_UNVERIFIED = 'UNVERIFIED';

    public const CORR_AMBIGUOUS = 'AMBIGUOUS';

    public const CORR_UNMATCHED = 'UNMATCHED';

    public const CORR_IGNORED = 'IGNORED';

    protected $table = 'email_imap_processed_messages';

    protected $fillable = [
        'mailbox_key',
        'folder',
        'uid_validity',
        'uid',
        'inbound_message_id',
        'content_sha256',
        'classification',
        'correlation_status',
        'matched_email_message_id',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'uid_validity' => 'integer',
            'uid' => 'integer',
            'processed_at' => UtcDateTime::class,
        ];
    }

    public function matchedMessage(): BelongsTo
    {
        return $this->belongsTo(EmailMessage::class, 'matched_email_message_id', 'id');
    }
}
