<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmailMessage extends Model
{
    use HasUuids;
    use UsesUtcTimestamps;

    // Categories
    public const CATEGORY_OTP_REGISTRATION = 'OTP_REGISTRATION';

    public const CATEGORY_OTP_FORGOT_PASSWORD = 'OTP_FORGOT_PASSWORD';

    public const CATEGORY_SUBSCRIPTION_BILL = 'SUBSCRIPTION_BILL';

    public const CATEGORY_SUBSCRIPTION_LIFECYCLE = 'SUBSCRIPTION_LIFECYCLE';

    public const CATEGORY_COMPLAINT_ACK = 'COMPLAINT_ACK';

    public const CATEGORY_ADMIN_ALERT_OWNER = 'ADMIN_ALERT_OWNER';

    public const CATEGORY_ADMIN_ALERT_COMPLAINT = 'ADMIN_ALERT_COMPLAINT';

    public const CATEGORY_SYSTEM_TEST = 'SYSTEM_TEST';

    // SMTP submission lifecycle
    public const SMTP_PENDING = 'PENDING';

    public const SMTP_SUBMITTING = 'SUBMITTING';

    public const SMTP_ACCEPTED = 'SMTP_ACCEPTED';

    public const SMTP_TEMP_FAILED = 'TEMP_FAILED';

    public const SMTP_PERM_FAILED = 'PERM_FAILED';

    public const SMTP_AMBIGUOUS = 'AMBIGUOUS';

    public const SMTP_RETRY_SCHEDULED = 'RETRY_SCHEDULED';

    public const SMTP_DEAD_LETTER = 'DEAD_LETTER';

    // Aggregated recipient delivery lifecycle
    public const DELIVERY_PENDING = 'PENDING';

    public const DELIVERY_SMTP_ACCEPTED = 'SMTP_ACCEPTED';

    public const DELIVERY_DELAYED = 'DELAYED';

    public const DELIVERY_RELAYED = 'RELAYED';

    public const DELIVERY_EXPANDED = 'EXPANDED';

    public const DELIVERY_DELIVERED = 'DELIVERED';

    public const DELIVERY_SOFT_BOUNCED = 'SOFT_BOUNCED';

    public const DELIVERY_HARD_BOUNCED = 'HARD_BOUNCED';

    public const DELIVERY_PARTIALLY_BOUNCED = 'PARTIALLY_BOUNCED';

    public const DELIVERY_FAILED_AT_SUBMIT = 'FAILED_AT_SUBMIT';

    public const DELIVERY_AMBIGUOUS = 'AMBIGUOUS';

    // Independent IMAP Sent archiving lifecycle
    public const ARCHIVE_NOT_APPLICABLE = 'NOT_APPLICABLE';

    public const ARCHIVE_PENDING = 'PENDING_ARCHIVE';

    public const ARCHIVE_ARCHIVING = 'ARCHIVING';

    public const ARCHIVE_ARCHIVED = 'ARCHIVED';

    public const ARCHIVE_FAILED = 'ARCHIVE_FAILED';

    public const ARCHIVE_AMBIGUOUS = 'ARCHIVE_AMBIGUOUS';

    public const ARCHIVE_EXHAUSTED = 'ARCHIVE_EXHAUSTED';

    protected $table = 'email_messages';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'tracking_id',
        'message_id',
        'mailbox_key',
        'category',
        'mailable_class',
        'subject',
        'from_address',
        'from_name',
        'idempotency_key',
        'business_id',
        'user_id',
        'related_type',
        'related_id',
        'contains_sensitive_secret',
        'smtp_status',
        'overall_delivery_status',
        'archive_status',
        'attempt_count',
        'max_attempts',
        'is_retry_eligible',
        'next_retry_at',
        'smtp_response_code',
        'smtp_enhanced_code',
        'last_error_summary',
        'payload_encrypted',
        'archive_spool_path',
        'archive_attempt_count',
        'archive_next_retry_at',
        'archived_at',
        'archived_imap_uid',
        'archived_uid_validity',
        'archive_last_error',
        'smtp_submitted_at',
        'smtp_accepted_at',
        'last_event_at',
    ];

    protected $hidden = [
        'payload_encrypted',
        'archive_spool_path',
    ];

    protected function casts(): array
    {
        return [
            'contains_sensitive_secret' => 'boolean',
            'is_retry_eligible' => 'boolean',
            'attempt_count' => 'integer',
            'max_attempts' => 'integer',
            'archive_attempt_count' => 'integer',
            'archived_imap_uid' => 'integer',
            'archived_uid_validity' => 'integer',
            'next_retry_at' => UtcDateTime::class,
            'archive_next_retry_at' => UtcDateTime::class,
            'archived_at' => UtcDateTime::class,
            'smtp_submitted_at' => UtcDateTime::class,
            'smtp_accepted_at' => UtcDateTime::class,
            'last_event_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(EmailRecipient::class, 'email_message_id', 'id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(EmailDeliveryEvent::class, 'email_message_id', 'id');
    }

    public function canAutoRetry(): bool
    {
        if ($this->contains_sensitive_secret || $this->mailbox_key === EmailMailbox::KEY_NOREPLY) {
            return false;
        }

        return $this->is_retry_eligible
            && in_array($this->smtp_status, [self::SMTP_TEMP_FAILED, self::SMTP_RETRY_SCHEDULED], true)
            && $this->attempt_count < $this->max_attempts;
    }

    public function recalculateOverallDeliveryStatus(): string
    {
        if ($this->smtp_status === self::SMTP_AMBIGUOUS) {
            return self::DELIVERY_AMBIGUOUS;
        }

        if (in_array($this->smtp_status, [self::SMTP_PERM_FAILED, self::SMTP_DEAD_LETTER], true)) {
            return self::DELIVERY_FAILED_AT_SUBMIT;
        }

        $statuses = $this->recipients()->pluck('delivery_status')->all();
        if ($statuses === []) {
            return match ($this->smtp_status) {
                self::SMTP_ACCEPTED => self::DELIVERY_SMTP_ACCEPTED,
                default => self::DELIVERY_PENDING,
            };
        }

        $total = count($statuses);
        $hardCount = count(array_filter($statuses, static fn (string $s): bool => $s === EmailRecipient::STATUS_HARD_BOUNCED));
        $softCount = count(array_filter($statuses, static fn (string $s): bool => $s === EmailRecipient::STATUS_SOFT_BOUNCED));
        $deliveredCount = count(array_filter($statuses, static fn (string $s): bool => $s === EmailRecipient::STATUS_DELIVERED));
        $relayedCount = count(array_filter($statuses, static fn (string $s): bool => in_array($s, [EmailRecipient::STATUS_RELAYED, EmailRecipient::STATUS_EXPANDED], true)));
        $delayedCount = count(array_filter($statuses, static fn (string $s): bool => $s === EmailRecipient::STATUS_DELAYED));
        $acceptedCount = count(array_filter($statuses, static fn (string $s): bool => $s === EmailRecipient::STATUS_SMTP_ACCEPTED));

        if ($hardCount === $total) {
            return self::DELIVERY_HARD_BOUNCED;
        }

        if ($hardCount > 0 || ($softCount > 0 && ($deliveredCount > 0 || $acceptedCount > 0))) {
            return self::DELIVERY_PARTIALLY_BOUNCED;
        }

        if ($softCount > 0) {
            return self::DELIVERY_SOFT_BOUNCED;
        }

        if ($deliveredCount === $total) {
            return self::DELIVERY_DELIVERED;
        }

        if ($relayedCount > 0 && ($relayedCount + $deliveredCount) === $total) {
            return self::DELIVERY_RELAYED;
        }

        if ($delayedCount > 0) {
            return self::DELIVERY_DELAYED;
        }

        if ($acceptedCount > 0 || $this->smtp_status === self::SMTP_ACCEPTED) {
            return self::DELIVERY_SMTP_ACCEPTED;
        }

        return self::DELIVERY_PENDING;
    }
}
