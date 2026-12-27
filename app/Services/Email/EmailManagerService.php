<?php

namespace App\Services\Email;

use App\Jobs\ArchiveEmailToSentJob;
use App\Models\EmailDeliveryEvent;
use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use App\Models\EmailRecipient;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Centralized outbound email manager wrapping existing Laravel role mailers.
 *
 * Guarantees:
 * - Instant kill-switch pass-through when EMAIL_MONITORING_ENABLED=false or tables missing.
 * - Synchronous OTP sending with zero OTP persistence, zero Sent archiving, zero auto-retry.
 * - Unique X-NubiBill-Tracking-Id and normalized Message-ID correlation.
 * - Independent SMTP submission, recipient delivery, and IMAP Sent archive states.
 * - Never resends SMTP solely because Sent archiving failed.
 */
class EmailManagerService
{
    public function __construct(
        private readonly EmailPolicyService $policy,
        private readonly EmailFailureClassifier $classifier,
        private readonly EmailAlertService $alerts,
    ) {}

    /**
     * Send a Mailable synchronously through the specified role mailer with full tracking.
     *
     * @param  string|list<string>  $to
     * @param  array{
     *   category: string,
     *   idempotency_key?: ?string,
     *   business_id?: ?string,
     *   user_id?: ?string,
     *   related_type?: ?string,
     *   related_id?: ?string,
     *   contains_sensitive_secret?: bool,
     *   cc?: list<string>,
     *   bcc?: list<string>,
     *   subject_hint?: ?string,
     *   throw_on_failure?: bool,
     *   attempt_number?: int,
     * }  $context
     * @return array{
     *   accepted: bool,
     *   tracking_id: ?string,
     *   message_id: ?string,
     *   email_message_id: ?string,
     *   outcome: string,
     *   error_summary: ?string,
     *   duplicate_skipped: bool,
     * }
     *
     * @throws Throwable
     */
    public function send(string $mailboxKey, string|array $to, Mailable $mailable, array $context): array
    {
        $mailbox = strtolower(trim($mailboxKey));
        $recipients = $this->normalizeRecipientList($to);
        $ccRecipients = $this->normalizeRecipientList($context['cc'] ?? []);
        $bccRecipients = $this->normalizeRecipientList($context['bcc'] ?? []);
        $category = strtoupper(trim((string) ($context['category'] ?? 'GENERAL')));
        $throwOnFailure = (bool) ($context['throw_on_failure'] ?? false);
        $isSensitive = (bool) ($context['contains_sensitive_secret'] ?? false)
            || $mailbox === EmailMailbox::KEY_NOREPLY
            || $this->policy->isSensitiveCategory($category);

        if ($recipients === []) {
            return [
                'accepted' => false,
                'tracking_id' => null,
                'message_id' => null,
                'email_message_id' => null,
                'outcome' => 'NO_RECIPIENTS',
                'error_summary' => 'No valid recipient email addresses supplied.',
                'duplicate_skipped' => false,
            ];
        }

        // Instant zero-downtime kill-switch or unmigrated test fixture pass-through
        if (! $this->policy->isMonitoringEnabled() || ! Schema::hasTable('email_messages')) {
            return $this->sendPassThrough($mailbox, $to, $mailable, $ccRecipients, $bccRecipients, $throwOnFailure, $isSensitive);
        }

        // Optional idempotency guard (prevents duplicate business emails like bills)
        $idempotencyKey = isset($context['idempotency_key']) && trim((string) $context['idempotency_key']) !== ''
            ? trim((string) $context['idempotency_key'])
            : null;

        if ($idempotencyKey !== null) {
            $existing = EmailMessage::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing && in_array($existing->smtp_status, [
                EmailMessage::SMTP_ACCEPTED,
                EmailMessage::SMTP_AMBIGUOUS,
                EmailMessage::SMTP_SUBMITTING,
                EmailMessage::SMTP_RETRY_SCHEDULED,
            ], true)) {
                return [
                    'accepted' => $existing->smtp_status === EmailMessage::SMTP_ACCEPTED,
                    'tracking_id' => $existing->tracking_id,
                    'message_id' => $existing->message_id,
                    'email_message_id' => $existing->id,
                    'outcome' => 'DUPLICATE_SKIPPED',
                    'error_summary' => null,
                    'duplicate_skipped' => true,
                ];
            }
        }

        $domain = $this->policy->resolveMessageIdDomain();
        $policy = $this->policy->policyFor($mailbox);
        $rawFromAddress = (string) (config("mail.mailers.{$mailbox}.from.address") ?: ($policy['address'] ?? ''));
        $normalizedFrom = EmailSanitizer::normalizeEmail($rawFromAddress);

        // Fail safely when required mailbox address or Message-ID domain configuration is missing/invalid.
        if ($domain === null || $normalizedFrom === '' || filter_var($normalizedFrom, FILTER_VALIDATE_EMAIL) === false) {
            $err = "Missing or invalid email monitoring configuration for mailbox [{$mailbox}] (address or EMAIL_MESSAGE_ID_DOMAIN).";
            Log::warning($err);
            if ($throwOnFailure) {
                throw new \RuntimeException($err);
            }

            return [
                'accepted' => false,
                'tracking_id' => null,
                'message_id' => null,
                'email_message_id' => null,
                'outcome' => 'CONFIG_ERROR',
                'error_summary' => $err,
                'duplicate_skipped' => false,
            ];
        }

        $trackingId = 'nb-'.strtolower((string) Str::ulid());
        $messageIdRaw = "{$trackingId}@{$domain}";
        $trackingHeader = (string) config('mail.monitoring.tracking_header', 'X-NubiBill-Tracking-Id');

        $shouldArchive = $this->policy->shouldArchiveSent($mailbox, $isSensitive);
        $shouldAutoRetry = $this->policy->shouldAutoRetry($mailbox, $isSensitive);
        $maxAttempts = $shouldAutoRetry ? max(1, (int) config('mail.monitoring.retry.max_attempts', 3)) : 1;

        $fromAddress = $normalizedFrom;
        $fromName = config("mail.mailers.{$mailbox}.from.name");
        $subject = $this->resolveSubject($mailable, $context['subject_hint'] ?? null, $isSensitive);

        // Create tracking record with atomic DB-backed idempotency claim (never rely solely on cache locks)
        $nowUtc = CarbonImmutable::now('UTC');
        try {
            $message = EmailMessage::query()->create([
                'tracking_id' => $trackingId,
                'message_id' => EmailSanitizer::normalizeMessageId($messageIdRaw),
                'mailbox_key' => $mailbox,
                'category' => $category,
                'mailable_class' => $mailable::class,
                'subject' => $subject,
                'from_address' => EmailSanitizer::normalizeEmail($fromAddress),
                'from_name' => is_string($fromName) ? EmailSanitizer::sanitizeHeaderValue($fromName, 255) : null,
                'idempotency_key' => $idempotencyKey,
                'business_id' => isset($context['business_id']) ? (string) $context['business_id'] : null,
                'user_id' => isset($context['user_id']) ? (string) $context['user_id'] : null,
                'related_type' => isset($context['related_type']) ? (string) $context['related_type'] : null,
                'related_id' => isset($context['related_id']) ? (string) $context['related_id'] : null,
                'contains_sensitive_secret' => $isSensitive,
                'smtp_status' => EmailMessage::SMTP_SUBMITTING,
                'overall_delivery_status' => EmailMessage::DELIVERY_PENDING,
                'archive_status' => $shouldArchive ? EmailMessage::ARCHIVE_PENDING : EmailMessage::ARCHIVE_NOT_APPLICABLE,
                'attempt_count' => 1,
                'max_attempts' => $maxAttempts,
                'is_retry_eligible' => false,
                'payload_encrypted' => $shouldAutoRetry ? $this->encryptRetryPayload($mailable, $recipients, $ccRecipients, $bccRecipients) : null,
                'smtp_submitted_at' => $nowUtc,
                'last_event_at' => $nowUtc,
            ]);
        } catch (UniqueConstraintViolationException|QueryException $e) {
            if ($idempotencyKey !== null && $this->isUniqueConstraintViolation($e)) {
                $existing = EmailMessage::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    return [
                        'accepted' => $existing->smtp_status === EmailMessage::SMTP_ACCEPTED,
                        'tracking_id' => $existing->tracking_id,
                        'message_id' => $existing->message_id,
                        'email_message_id' => $existing->id,
                        'outcome' => 'DUPLICATE_SKIPPED',
                        'error_summary' => null,
                        'duplicate_skipped' => true,
                    ];
                }
            }

            throw $e;
        }

        $this->persistRecipients($message, $recipients, EmailRecipient::TYPE_TO);
        $this->persistRecipients($message, $ccRecipients, EmailRecipient::TYPE_CC);
        $this->persistRecipients($message, $bccRecipients, EmailRecipient::TYPE_BCC);

        $this->recordEvent($message, EmailDeliveryEvent::SOURCE_SMTP_SUBMIT, 'SUBMITTING', 'Submitting message to SMTP relay.', null, null, [
            'mailbox' => $mailbox,
            'recipient_count' => count($recipients) + count($ccRecipients) + count($bccRecipients),
            'sensitive' => $isSensitive,
        ]);

        return $this->transmitTrackedMessage($message, $mailable, $recipients, $ccRecipients, $bccRecipients, $trackingHeader, $messageIdRaw, $shouldArchive, $shouldAutoRetry, $isSensitive, $throwOnFailure);
    }

    /**
     * Re-attempt an already-tracked, retry-eligible non-OTP EmailMessage with atomic DB claim
     * and full execution-time policy + payload-expiry enforcement (manual retries cannot bypass invariants).
     *
     * @return array{accepted: bool, outcome: string, error_summary: ?string}
     */
    public function retryMessage(EmailMessage $message, bool $isManual = false): array
    {
        if (! $this->policy->isMonitoringEnabled()) {
            return ['accepted' => false, 'outcome' => 'MONITORING_DISABLED', 'error_summary' => 'Email monitoring is disabled.'];
        }

        if ($isManual && ! (bool) config('mail.monitoring.manual_retry_enabled', false)) {
            return ['accepted' => false, 'outcome' => 'MANUAL_RETRY_DISABLED', 'error_summary' => 'Manual retry is disabled during initial canary rollout.'];
        }

        if (! $isManual && ! $this->policy->shouldAutoRetry($message->mailbox_key, (bool) $message->contains_sensitive_secret)) {
            return ['accepted' => false, 'outcome' => 'AUTO_RETRY_DISABLED', 'error_summary' => 'Automatic retry is disabled for this mailbox or globally.'];
        }

        if ($message->contains_sensitive_secret || $message->mailbox_key === EmailMailbox::KEY_NOREPLY) {
            return ['accepted' => false, 'outcome' => 'BLOCKED_SENSITIVE_POLICY', 'error_summary' => 'NOREPLY/OTP messages cannot be retried.'];
        }

        $eligibleStatuses = [EmailMessage::SMTP_TEMP_FAILED, EmailMessage::SMTP_RETRY_SCHEDULED];
        if (! in_array($message->smtp_status, $eligibleStatuses, true)) {
            return ['accepted' => false, 'outcome' => 'BLOCKED_STATUS', 'error_summary' => "Status [{$message->smtp_status}] is not eligible for retry."];
        }

        if (! $isManual && ! $message->canAutoRetry()) {
            return ['accepted' => false, 'outcome' => 'NOT_ELIGIBLE', 'error_summary' => 'Message is not eligible for automatic retry.'];
        }

        if ($message->attempt_count >= $message->max_attempts) {
            return ['accepted' => false, 'outcome' => 'MAX_ATTEMPTS_REACHED', 'error_summary' => 'Maximum retry attempts reached.'];
        }

        $payloadTtlHours = max(1, (int) config('mail.monitoring.retry.payload_ttl_hours', 72));
        if ($message->created_at !== null && $message->created_at->lt(CarbonImmutable::now('UTC')->subHours($payloadTtlHours))) {
            $message->forceFill([
                'payload_encrypted' => null,
                'is_retry_eligible' => false,
                'next_retry_at' => null,
            ])->save();

            return ['accepted' => false, 'outcome' => 'RETRY_PAYLOAD_EXPIRED', 'error_summary' => 'Retry payload expired and was purged.'];
        }

        if (empty($message->payload_encrypted)) {
            return ['accepted' => false, 'outcome' => 'NO_RETRY_PAYLOAD', 'error_summary' => 'Retry payload is unavailable or expired.'];
        }

        $decoded = $this->decryptRetryPayload($message->payload_encrypted);
        if ($decoded === null) {
            return ['accepted' => false, 'outcome' => 'INVALID_RETRY_PAYLOAD', 'error_summary' => 'Unable to validate decrypted retry payload.'];
        }

        $trackingHeader = (string) config('mail.monitoring.tracking_header', 'X-NubiBill-Tracking-Id');
        $domain = $this->policy->resolveMessageIdDomain();
        $messageIdRaw = $message->message_id ?: ($domain !== null ? "{$message->tracking_id}@{$domain}" : null);
        if ($messageIdRaw === null) {
            return ['accepted' => false, 'outcome' => 'CONFIG_ERROR', 'error_summary' => 'EMAIL_MESSAGE_ID_DOMAIN is not configured.'];
        }

        $nowUtc = CarbonImmutable::now('UTC');

        // Atomic database claim: prevents concurrent duplicate retry execution without relying on cache locks
        $claimed = EmailMessage::query()
            ->where('id', $message->id)
            ->where('contains_sensitive_secret', false)
            ->where('mailbox_key', '!=', EmailMailbox::KEY_NOREPLY)
            ->whereIn('smtp_status', $eligibleStatuses)
            ->whereColumn('attempt_count', '<', 'max_attempts')
            ->whereNotNull('payload_encrypted')
            ->update([
                'smtp_status' => EmailMessage::SMTP_SUBMITTING,
                'attempt_count' => DB::raw('attempt_count + 1'),
                'next_retry_at' => null,
                'is_retry_eligible' => false,
                'smtp_submitted_at' => $nowUtc->format('Y-m-d H:i:s'),
                'last_event_at' => $nowUtc->format('Y-m-d H:i:s'),
                'updated_at' => $nowUtc->format('Y-m-d H:i:s'),
            ]);

        if ($claimed !== 1) {
            return ['accepted' => false, 'outcome' => 'RETRY_ALREADY_CLAIMED', 'error_summary' => 'Retry already claimed or message is no longer eligible.'];
        }

        $message->refresh();
        $shouldArchive = $this->policy->shouldArchiveSent($message->mailbox_key, false);
        $shouldAutoRetry = $this->policy->shouldAutoRetry($message->mailbox_key, false);

        $result = $this->transmitTrackedMessage(
            $message,
            $decoded['mailable'],
            $decoded['to'],
            $decoded['cc'],
            $decoded['bcc'],
            $trackingHeader,
            $messageIdRaw,
            $shouldArchive,
            $shouldAutoRetry,
            false,
            false
        );

        return [
            'accepted' => $result['accepted'],
            'outcome' => $result['outcome'],
            'error_summary' => $result['error_summary'],
        ];
    }

    /**
     * Safely recover interrupted SMTP_SUBMITTING records by marking them AMBIGUOUS (never auto-resending).
     */
    public function recoverStaleSubmitting(int $olderThanSeconds = 180): int
    {
        $cutoff = CarbonImmutable::now('UTC')->subSeconds(max(60, $olderThanSeconds))->format('Y-m-d H:i:s');
        $nowUtc = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        $stale = EmailMessage::query()
            ->where('smtp_status', EmailMessage::SMTP_SUBMITTING)
            ->whereNotNull('smtp_submitted_at')
            ->where('smtp_submitted_at', '<=', $cutoff)
            ->get();

        $recovered = 0;
        foreach ($stale as $msg) {
            $updated = EmailMessage::query()
                ->where('id', $msg->id)
                ->where('smtp_status', EmailMessage::SMTP_SUBMITTING)
                ->update([
                    'smtp_status' => EmailMessage::SMTP_AMBIGUOUS,
                    'overall_delivery_status' => EmailMessage::DELIVERY_AMBIGUOUS,
                    'is_retry_eligible' => false,
                    'next_retry_at' => null,
                    'payload_encrypted' => null,
                    'last_error_summary' => 'Submission interrupted before outcome confirmation; marked AMBIGUOUS (never auto-retried).',
                    'last_event_at' => $nowUtc,
                    'updated_at' => $nowUtc,
                ]);

            if ($updated === 1) {
                $recovered++;
                $this->recordEvent($msg, EmailDeliveryEvent::SOURCE_SMTP_SUBMIT, 'SMTP_INTERRUPTED_AMBIGUOUS', 'Recovered stale SMTP_SUBMITTING record as AMBIGUOUS.');
            }
        }

        return $recovered;
    }

    /**
     * @param  list<string>  $recipients
     * @param  list<string>  $ccRecipients
     * @param  list<string>  $bccRecipients
     * @return array{
     *   accepted: bool,
     *   tracking_id: string,
     *   message_id: ?string,
     *   email_message_id: string,
     *   outcome: string,
     *   error_summary: ?string,
     *   duplicate_skipped: bool,
     * }
     *
     * @throws Throwable
     */
    private function transmitTrackedMessage(
        EmailMessage $message,
        Mailable $mailable,
        array $recipients,
        array $ccRecipients,
        array $bccRecipients,
        string $trackingHeader,
        string $messageIdRaw,
        bool $shouldArchive,
        bool $shouldAutoRetry,
        bool $isSensitive,
        bool $throwOnFailure,
    ): array {
        $capturedRawMime = null;
        $capturedMessageId = EmailSanitizer::normalizeMessageId($messageIdRaw);

        $mailable->withSymfonyMessage(function (Email $email) use (
            $trackingHeader,
            $message,
            $messageIdRaw,
            $shouldArchive,
            $isSensitive,
            &$capturedRawMime,
            &$capturedMessageId,
        ): void {
            $headers = $email->getHeaders();
            $headers->remove($trackingHeader);
            $headers->addTextHeader($trackingHeader, EmailSanitizer::sanitizeHeaderValue($message->tracking_id, 64));

            $headers->remove('Message-ID');
            $headers->addIdHeader('Message-ID', EmailSanitizer::sanitizeHeaderValue($messageIdRaw, 255));

            $headerMsgId = $headers->get('Message-ID');
            if ($headerMsgId !== null) {
                $capturedMessageId = EmailSanitizer::normalizeMessageId($headerMsgId->getBodyAsString()) ?? $capturedMessageId;
            }

            if ($shouldArchive && ! $isSensitive) {
                try {
                    $capturedRawMime = $email->toString();
                } catch (Throwable) {
                    $capturedRawMime = null;
                }
            }
        });

        // Phase 1: SMTP transport execution ONLY (isolated from post-accept DB, event, alert, and archive writes!)
        $sent = null;
        $smtpException = null;
        try {
            $pending = Mail::mailer($message->mailbox_key)->to($recipients);
            if ($ccRecipients !== []) {
                $pending = $pending->cc($ccRecipients);
            }
            if ($bccRecipients !== []) {
                $pending = $pending->bcc($bccRecipients);
            }

            $sent = $pending->send($mailable);
        } catch (Throwable $e) {
            $smtpException = $e;
        }

        $nowUtc = CarbonImmutable::now('UTC');

        // Failure path: SMTP transport threw before confirming acceptance
        if ($smtpException !== null) {
            $classification = $this->classifier->classify($smtpException, $isSensitive);

            $canScheduleRetry = ! $isSensitive
                && $shouldAutoRetry
                && $classification['retry_eligible']
                && $message->attempt_count < $message->max_attempts;

            $smtpStatus = match ($classification['outcome']) {
                EmailFailureClassifier::OUTCOME_AMBIGUOUS => EmailMessage::SMTP_AMBIGUOUS,
                EmailFailureClassifier::OUTCOME_TEMP_FAILURE => $canScheduleRetry
                    ? EmailMessage::SMTP_RETRY_SCHEDULED
                    : ($message->attempt_count >= $message->max_attempts && ! $isSensitive ? EmailMessage::SMTP_DEAD_LETTER : EmailMessage::SMTP_TEMP_FAILED),
                default => EmailMessage::SMTP_PERM_FAILED,
            };

            $nextRetryAt = null;
            if ($canScheduleRetry) {
                $backoffList = (array) config('mail.monitoring.retry.backoff_minutes', [5, 15, 60]);
                $idx = max(0, min(count($backoffList) - 1, $message->attempt_count - 1));
                $nextRetryAt = $nowUtc->addMinutes((int) $backoffList[$idx]);
            }

            $deliveryStatus = $smtpStatus === EmailMessage::SMTP_AMBIGUOUS
                ? EmailMessage::DELIVERY_AMBIGUOUS
                : EmailMessage::DELIVERY_FAILED_AT_SUBMIT;

            try {
                $message->forceFill([
                    'smtp_status' => $smtpStatus,
                    'overall_delivery_status' => $deliveryStatus,
                    'archive_status' => EmailMessage::ARCHIVE_NOT_APPLICABLE,
                    'is_retry_eligible' => $canScheduleRetry,
                    'next_retry_at' => $nextRetryAt,
                    'smtp_response_code' => $classification['smtp_code'],
                    'smtp_enhanced_code' => $classification['enhanced_code'],
                    'last_error_summary' => $classification['summary'],
                    'payload_encrypted' => $canScheduleRetry ? $message->payload_encrypted : null,
                    'last_event_at' => $nowUtc,
                ])->save();

                if (in_array($smtpStatus, [EmailMessage::SMTP_PERM_FAILED, EmailMessage::SMTP_DEAD_LETTER], true)) {
                    EmailRecipient::query()
                        ->where('email_message_id', $message->id)
                        ->update([
                            'delivery_status' => EmailRecipient::STATUS_FAILED_AT_SUBMIT,
                            'last_event_at' => $nowUtc->format('Y-m-d H:i:s'),
                            'updated_at' => $nowUtc->format('Y-m-d H:i:s'),
                        ]);
                }

                $this->recordEvent(
                    $message,
                    EmailDeliveryEvent::SOURCE_SMTP_SUBMIT,
                    "SMTP_{$classification['outcome']}",
                    $classification['summary'],
                    $classification['smtp_code'],
                    $classification['enhanced_code'],
                    [
                        'attempt' => $message->attempt_count,
                        'retry_scheduled' => $canScheduleRetry,
                        'next_retry_at' => $nextRetryAt?->toIso8601String(),
                    ]
                );

                if ($classification['is_critical'] || ($this->policy->isCriticalCategory($message->category) && in_array($smtpStatus, [EmailMessage::SMTP_PERM_FAILED, EmailMessage::SMTP_DEAD_LETTER, EmailMessage::SMTP_AMBIGUOUS], true))) {
                    $this->alerts->alertSmtpCriticalFailure($message, $classification['outcome'], $classification['summary']);
                }
            } catch (Throwable $postFailErr) {
                Log::error('Email failure-state persistence failed', [
                    'tracking_id' => $message->tracking_id,
                    'mailbox' => $message->mailbox_key,
                    'exception_class' => $postFailErr::class,
                ]);
            }

            if ($throwOnFailure) {
                throw $smtpException;
            }

            return [
                'accepted' => false,
                'tracking_id' => $message->tracking_id,
                'message_id' => $capturedMessageId,
                'email_message_id' => $message->id,
                'outcome' => $smtpStatus,
                'error_summary' => $classification['summary'],
                'duplicate_skipped' => false,
            ];
        }

        // Phase 2: Distinguish confirmed SentMessage vs null/cancelled send (never fabricate SMTP 250!)
        $mailRoot = Mail::getFacadeRoot();
        $isFakeMailer = $mailRoot instanceof \Illuminate\Support\Testing\Fakes\MailFake && ! ($mailRoot instanceof \Mockery\MockInterface);
        $actualResponseCode = null;
        if ($sent instanceof SentMessage) {
            // Preserve the generated/captured outgoing RFC Message-ID header.
            // Symfony's SentMessage::getMessageId() can return a bare SMTP relay queue ID (e.g. 7a40157e0085)
            // instead of the RFC Message-ID required for DSN bounce correlation.

            if (method_exists($sent, 'getSymfonySentMessage')) {
                try {
                    $debug = (string) $sent->getSymfonySentMessage()->getDebug();
                    if (preg_match('/<\s*(2\d{2})\b/', $debug, $m)) {
                        $actualResponseCode = $m[1];
                    }
                } catch (Throwable) {
                    $actualResponseCode = null;
                }
            }

            if ($shouldArchive && ! $isSensitive && $capturedRawMime === null) {
                try {
                    $capturedRawMime = $sent->getOriginalMessage()->toString();
                } catch (Throwable) {
                    $capturedRawMime = null;
                }
            }
        } elseif (! $isFakeMailer) {
            try {
                $message->forceFill([
                    'smtp_status' => EmailMessage::SMTP_AMBIGUOUS,
                    'overall_delivery_status' => EmailMessage::DELIVERY_AMBIGUOUS,
                    'archive_status' => EmailMessage::ARCHIVE_NOT_APPLICABLE,
                    'is_retry_eligible' => false,
                    'next_retry_at' => null,
                    'payload_encrypted' => null,
                    'smtp_response_code' => null,
                    'last_error_summary' => 'Mail send returned null without SentMessage confirmation; outcome treated as AMBIGUOUS.',
                    'last_event_at' => $nowUtc,
                ])->save();

                $this->recordEvent($message, EmailDeliveryEvent::SOURCE_SMTP_SUBMIT, 'SMTP_NULL_RESULT', 'Mail send returned null; not auto-retried.');
            } catch (Throwable $postNullErr) {
                Log::error('Email null-result persistence failed', [
                    'tracking_id' => $message->tracking_id,
                    'mailbox' => $message->mailbox_key,
                    'exception_class' => $postNullErr::class,
                ]);
            }

            return [
                'accepted' => false,
                'tracking_id' => $message->tracking_id,
                'message_id' => $capturedMessageId,
                'email_message_id' => $message->id,
                'outcome' => EmailMessage::SMTP_AMBIGUOUS,
                'error_summary' => 'Mail send returned null without SentMessage confirmation.',
                'duplicate_skipped' => false,
            ];
        }

        // Phase 3: Post-acceptance persistence — NEVER reclassifies an already-accepted SMTP send as failed!
        try {
            $message->forceFill([
                'message_id' => $capturedMessageId,
                'smtp_status' => EmailMessage::SMTP_ACCEPTED,
                'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
                'is_retry_eligible' => false,
                'next_retry_at' => null,
                'smtp_response_code' => $actualResponseCode,
                'last_error_summary' => null,
                'payload_encrypted' => null,
                'smtp_accepted_at' => $nowUtc,
                'last_event_at' => $nowUtc,
            ])->save();

            EmailRecipient::query()
                ->where('email_message_id', $message->id)
                ->where('delivery_status', EmailRecipient::STATUS_PENDING)
                ->update([
                    'delivery_status' => EmailRecipient::STATUS_SMTP_ACCEPTED,
                    'last_event_at' => $nowUtc->format('Y-m-d H:i:s'),
                    'updated_at' => $nowUtc->format('Y-m-d H:i:s'),
                ]);

            $this->recordEvent($message, EmailDeliveryEvent::SOURCE_SMTP_SUBMIT, 'SMTP_ACCEPTED', 'Message accepted by mail transport.', $actualResponseCode, null, [
                'attempt' => $message->attempt_count,
                'message_id' => $capturedMessageId,
            ]);

            if ($shouldArchive && ! $isSensitive) {
                $this->stageSentArchive($message, $capturedRawMime);
            }
        } catch (Throwable $postAcceptErr) {
            Log::error('Post-accept email tracking persistence failed (SMTP already accepted; NOT resending)', [
                'tracking_id' => $message->tracking_id,
                'mailbox' => $message->mailbox_key,
                'exception_class' => $postAcceptErr::class,
            ]);
        }

        return [
            'accepted' => true,
            'tracking_id' => $message->tracking_id,
            'message_id' => $capturedMessageId,
            'email_message_id' => $message->id,
            'outcome' => EmailMessage::SMTP_ACCEPTED,
            'error_summary' => null,
            'duplicate_skipped' => false,
        ];
    }

    private function stageSentArchive(EmailMessage $message, ?string $rawMime): void
    {
        if ($rawMime === null || $rawMime === '') {
            $message->forceFill([
                'archive_status' => EmailMessage::ARCHIVE_FAILED,
                'archive_last_error' => 'Raw MIME copy was unavailable after SMTP send (SMTP was accepted; email will NOT be resent).',
            ])->save();

            return;
        }

        $maxArchiveBytes = max(65536, (int) config('mail.monitoring.imap.max_archive_bytes', 10 * 1024 * 1024));
        if (strlen($rawMime) > $maxArchiveBytes) {
            $message->forceFill([
                'archive_status' => EmailMessage::ARCHIVE_FAILED,
                'archive_last_error' => 'Raw MIME copy exceeded archive spool size limit (SMTP was accepted; email will NOT be resent).',
            ])->save();

            return;
        }

        $disk = (string) config('mail.monitoring.spool_disk', 'private');
        $dir = trim((string) config('mail.monitoring.spool_directory', 'email-archive'), '/');
        $path = "{$dir}/{$message->id}.eml.enc";

        try {
            $encrypted = Crypt::encryptString($rawMime);
            $written = Storage::disk($disk)->put($path, $encrypted);

            if ($written !== true || ! Storage::disk($disk)->exists($path) || (int) Storage::disk($disk)->size($path) <= 0) {
                throw new \RuntimeException('Archive spool write verification failed.');
            }

            $message->forceFill([
                'archive_spool_path' => $path,
                'archive_status' => EmailMessage::ARCHIVE_PENDING,
                'archive_next_retry_at' => CarbonImmutable::now('UTC'),
            ])->save();

            $this->recordEvent($message, EmailDeliveryEvent::SOURCE_IMAP_ARCHIVE, 'ARCHIVE_QUEUED', 'Encrypted copy staged for IMAP Sent archiving.');

            ArchiveEmailToSentJob::dispatch($message->id)->afterCommit();
        } catch (Throwable $e) {
            try {
                Storage::disk($disk)->delete($path);
            } catch (Throwable) {
            }

            $err = EmailSanitizer::sanitizeErrorSummary($e->getMessage(), true) ?? 'Spool write failed.';
            $message->forceFill([
                'archive_spool_path' => null,
                'archive_status' => EmailMessage::ARCHIVE_FAILED,
                'archive_last_error' => $err,
            ])->save();
            Log::warning('Failed staging IMAP Sent archive', [
                'tracking_id' => $message->tracking_id,
                'mailbox' => $message->mailbox_key,
                'exception_class' => $e::class,
            ]);
        }
    }

    private function isUniqueConstraintViolation(Throwable $e): bool
    {
        if ($e instanceof UniqueConstraintViolationException) {
            return true;
        }

        $code = (string) $e->getCode();
        $msg = strtolower($e->getMessage());

        return $code === '23000'
            || $code === '19'
            || str_contains($msg, 'unique constraint')
            || str_contains($msg, 'duplicate entry');
    }

    /**
     * @param  string|list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @return array{accepted: bool, tracking_id: null, message_id: null, email_message_id: null, outcome: string, error_summary: ?string, duplicate_skipped: bool}
     *
     * @throws Throwable
     */
    private function sendPassThrough(
        string $mailbox,
        string|array $to,
        Mailable $mailable,
        array $cc,
        array $bcc,
        bool $throwOnFailure,
        bool $isSensitive,
    ): array {
        try {
            $pending = Mail::mailer($mailbox)->to($to);
            if ($cc !== []) {
                $pending = $pending->cc($cc);
            }
            if ($bcc !== []) {
                $pending = $pending->bcc($bcc);
            }
            $sent = $pending->send($mailable);
            $mailRoot = Mail::getFacadeRoot();
            $isFakeMailer = $mailRoot instanceof \Illuminate\Support\Testing\Fakes\MailFake && ! ($mailRoot instanceof \Mockery\MockInterface);

            if (! $sent instanceof SentMessage && ! $isFakeMailer) {
                return [
                    'accepted' => false,
                    'tracking_id' => null,
                    'message_id' => null,
                    'email_message_id' => null,
                    'outcome' => EmailMessage::SMTP_AMBIGUOUS,
                    'error_summary' => 'Mail send returned null without SentMessage confirmation.',
                    'duplicate_skipped' => false,
                ];
            }

            return [
                'accepted' => true,
                'tracking_id' => null,
                'message_id' => null,
                'email_message_id' => null,
                'outcome' => EmailMessage::SMTP_ACCEPTED,
                'error_summary' => null,
                'duplicate_skipped' => false,
            ];
        } catch (Throwable $e) {
            if ($throwOnFailure) {
                throw $e;
            }

            $classification = $this->classifier->classify($e, $isSensitive);
            $outcome = match ($classification['outcome']) {
                EmailFailureClassifier::OUTCOME_AMBIGUOUS => EmailMessage::SMTP_AMBIGUOUS,
                EmailFailureClassifier::OUTCOME_TEMP_FAILURE => EmailMessage::SMTP_TEMP_FAILED,
                default => EmailMessage::SMTP_PERM_FAILED,
            };

            return [
                'accepted' => false,
                'tracking_id' => null,
                'message_id' => null,
                'email_message_id' => null,
                'outcome' => $outcome,
                'error_summary' => $classification['summary'],
                'duplicate_skipped' => false,
            ];
        }
    }

    /**
     * @param  string|list<string>  $addresses
     * @return list<string>
     */
    private function normalizeRecipientList(string|array $addresses): array
    {
        $list = is_array($addresses) ? $addresses : [$addresses];
        $clean = [];

        foreach ($list as $addr) {
            if (! is_string($addr)) {
                continue;
            }
            $normalized = EmailSanitizer::normalizeEmail($addr);
            if ($normalized !== '' && filter_var($normalized, FILTER_VALIDATE_EMAIL) !== false) {
                $clean[] = $normalized;
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * @param  list<string>  $emails
     */
    private function persistRecipients(EmailMessage $message, array $emails, string $type): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        foreach ($emails as $email) {
            EmailRecipient::query()->firstOrCreate(
                [
                    'email_message_id' => $message->id,
                    'recipient_type' => $type,
                    'email_sha256' => EmailSanitizer::hashEmail($email),
                ],
                [
                    'email' => $email,
                    'delivery_status' => EmailRecipient::STATUS_PENDING,
                    'last_event_at' => $nowUtc,
                ]
            );
        }
    }

    private function resolveSubject(Mailable $mailable, ?string $subjectHint, bool $isSensitive): string
    {
        $subject = $subjectHint;
        if (($subject === null || trim($subject) === '') && method_exists($mailable, 'envelope')) {
            try {
                $subject = $mailable->envelope()->subject;
            } catch (Throwable) {
                $subject = null;
            }
        }

        $subject = is_string($subject) && trim($subject) !== '' ? $subject : class_basename($mailable);

        return EmailSanitizer::safeSubjectForStorage($subject, $isSensitive);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function recordEvent(
        EmailMessage $message,
        string $source,
        string $eventType,
        string $summary,
        ?string $statusCode = null,
        ?string $enhancedCode = null,
        ?array $metadata = null,
        ?string $recipientId = null,
        ?int $imapUidValidity = null,
        ?int $imapUid = null,
        ?string $uniqueKey = null,
    ): void {
        $nowUtc = CarbonImmutable::now('UTC');
        $hashSource = $uniqueKey ?? implode('|', [
            $message->id,
            $recipientId ?? '',
            $source,
            $eventType,
            $statusCode ?? '',
            $enhancedCode ?? '',
            $message->attempt_count,
            $imapUidValidity ?? '',
            $imapUid ?? '',
            $nowUtc->format('YmdHisu'),
        ]);

        EmailDeliveryEvent::query()->firstOrCreate(
            ['idempotency_hash' => hash('sha256', $hashSource)],
            [
                'email_message_id' => $message->id,
                'email_recipient_id' => $recipientId,
                'mailbox_key' => $message->mailbox_key,
                'source' => $source,
                'event_type' => $eventType,
                'status_code' => $statusCode,
                'enhanced_code' => $enhancedCode,
                'summary' => EmailSanitizer::sanitizeErrorSummary($summary, (bool) $message->contains_sensitive_secret) ?? $eventType,
                'metadata' => EmailSanitizer::sanitizeMetadata($metadata, (bool) $message->contains_sensitive_secret),
                'imap_uid_validity' => $imapUidValidity,
                'imap_uid' => $imapUid,
                'occurred_at' => $nowUtc,
                'created_at' => $nowUtc,
            ]
        );
    }

    /**
     * Store validated JSON descriptor (zero PHP serialize/unserialize) for approved non-OTP mailables.
     *
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     */
    private function encryptRetryPayload(Mailable $mailable, array $to, array $cc, array $bcc): ?string
    {
        $args = match ($mailable::class) {
            \App\Mail\SubscriptionBillMail::class => [
                'recipientName' => $mailable->recipientName,
                'businessName' => $mailable->businessName,
                'planName' => $mailable->planName,
                'billNumber' => $mailable->billNumber,
                'amountFormatted' => $mailable->amountFormatted,
                'purchasedAtFormatted' => $mailable->purchasedAtFormatted,
                'validFromFormatted' => $mailable->validFromFormatted,
                'validUntilFormatted' => $mailable->validUntilFormatted,
                'statusLabel' => $mailable->statusLabel,
                'paymentReference' => $mailable->paymentReference,
                'gatewayLabel' => $mailable->gatewayLabel,
                'sourceLabel' => $mailable->sourceLabel,
                'subscriptionId' => $mailable->subscriptionId,
                'businessLogoDataUri' => $mailable->businessLogoDataUri,
            ],
            \App\Mail\SubscriptionEndingMail::class => [
                'recipientName' => $mailable->recipientName,
                'businessName' => $mailable->businessName,
                'planName' => $mailable->planName,
                'statusType' => $mailable->statusType,
                'expiresAtFormatted' => $mailable->expiresAtFormatted,
                'daysRemaining' => $mailable->daysRemaining,
                'queuedPlanName' => $mailable->queuedPlanName,
            ],
            \App\Mail\ComplaintTicketRaisedMail::class => [
                'complaintCode' => $mailable->complaintCode,
                'subjectLine' => $mailable->subjectLine,
                'category' => $mailable->category,
                'priority' => $mailable->priority,
                'reporterName' => $mailable->reporterName,
                'statusLabel' => $mailable->statusLabel,
                'businessName' => $mailable->businessName,
                'outletName' => $mailable->outletName,
                'submittedAtFormatted' => $mailable->submittedAtFormatted,
            ],
            \App\Mail\NewComplaintAlertMail::class => [
                'complaintCode' => $mailable->complaintCode,
                'subjectLine' => $mailable->subjectLine,
                'category' => $mailable->category,
                'priority' => $mailable->priority,
                'description' => $mailable->description,
                'reporterName' => $mailable->reporterName,
                'reporterEmail' => $mailable->reporterEmail,
                'reporterPhone' => $mailable->reporterPhone,
                'businessName' => $mailable->businessName,
                'outletName' => $mailable->outletName,
                'devicePlatform' => $mailable->devicePlatform,
                'appVersion' => $mailable->appVersion,
                'pageName' => $mailable->pageName,
                'submittedAt' => $mailable->submittedAt,
                'hasAttachment' => $mailable->hasAttachment,
            ],
            \App\Mail\NewOwnerApprovalAlertMail::class => [
                'applicantName' => $mailable->applicantName,
                'applicantEmail' => $mailable->applicantEmail,
                'applicantPhone' => $mailable->applicantPhone,
                'registeredAt' => $mailable->registeredAt,
                'verifiedAt' => $mailable->verifiedAt,
            ],
            default => null,
        };

        if ($args === null) {
            return null;
        }

        try {
            $json = json_encode([
                'v' => 1,
                'mailable' => $mailable::class,
                'args' => $args,
                'to' => $to,
                'cc' => $cc,
                'bcc' => $bcc,
            ], JSON_THROW_ON_ERROR);

            return Crypt::encryptString($json);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Reconstruct an approved non-OTP Mailable strictly from validated JSON descriptor.
     *
     * @return array{mailable: Mailable, to: list<string>, cc: list<string>, bcc: list<string>}|null
     */
    private function decryptRetryPayload(string $encrypted): ?array
    {
        try {
            $raw = Crypt::decryptString($encrypted);
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($decoded) || ($decoded['v'] ?? null) !== 1 || ! is_array($decoded['args'] ?? null)) {
                return null;
            }

            $class = (string) ($decoded['mailable'] ?? '');
            $args = $decoded['args'];

            $mailable = match ($class) {
                \App\Mail\SubscriptionBillMail::class => new \App\Mail\SubscriptionBillMail(
                    recipientName: (string) ($args['recipientName'] ?? ''),
                    businessName: (string) ($args['businessName'] ?? ''),
                    planName: (string) ($args['planName'] ?? ''),
                    billNumber: (string) ($args['billNumber'] ?? ''),
                    amountFormatted: (string) ($args['amountFormatted'] ?? ''),
                    purchasedAtFormatted: (string) ($args['purchasedAtFormatted'] ?? ''),
                    validFromFormatted: (string) ($args['validFromFormatted'] ?? ''),
                    validUntilFormatted: (string) ($args['validUntilFormatted'] ?? ''),
                    statusLabel: (string) ($args['statusLabel'] ?? ''),
                    paymentReference: (string) ($args['paymentReference'] ?? ''),
                    gatewayLabel: (string) ($args['gatewayLabel'] ?? ''),
                    sourceLabel: (string) ($args['sourceLabel'] ?? ''),
                    subscriptionId: (string) ($args['subscriptionId'] ?? ''),
                    businessLogoDataUri: isset($args['businessLogoDataUri']) ? (string) $args['businessLogoDataUri'] : null,
                ),
                \App\Mail\SubscriptionEndingMail::class => new \App\Mail\SubscriptionEndingMail(
                    recipientName: (string) ($args['recipientName'] ?? ''),
                    businessName: (string) ($args['businessName'] ?? ''),
                    planName: (string) ($args['planName'] ?? ''),
                    statusType: (string) ($args['statusType'] ?? 'expiring_soon'),
                    expiresAtFormatted: isset($args['expiresAtFormatted']) ? (string) $args['expiresAtFormatted'] : null,
                    daysRemaining: isset($args['daysRemaining']) ? (int) $args['daysRemaining'] : null,
                    queuedPlanName: isset($args['queuedPlanName']) ? (string) $args['queuedPlanName'] : null,
                ),
                \App\Mail\ComplaintTicketRaisedMail::class => new \App\Mail\ComplaintTicketRaisedMail(
                    complaintCode: (string) ($args['complaintCode'] ?? ''),
                    subjectLine: (string) ($args['subjectLine'] ?? ''),
                    category: (string) ($args['category'] ?? 'GENERAL'),
                    priority: (string) ($args['priority'] ?? 'MEDIUM'),
                    reporterName: (string) ($args['reporterName'] ?? 'Customer'),
                    statusLabel: (string) ($args['statusLabel'] ?? 'SUBMITTED'),
                    businessName: isset($args['businessName']) ? (string) $args['businessName'] : null,
                    outletName: isset($args['outletName']) ? (string) $args['outletName'] : null,
                    submittedAtFormatted: isset($args['submittedAtFormatted']) ? (string) $args['submittedAtFormatted'] : null,
                ),
                \App\Mail\NewComplaintAlertMail::class => new \App\Mail\NewComplaintAlertMail(
                    complaintCode: (string) ($args['complaintCode'] ?? ''),
                    subjectLine: (string) ($args['subjectLine'] ?? ''),
                    category: (string) ($args['category'] ?? 'GENERAL'),
                    priority: (string) ($args['priority'] ?? 'MEDIUM'),
                    description: (string) ($args['description'] ?? ''),
                    reporterName: (string) ($args['reporterName'] ?? 'User'),
                    reporterEmail: (string) ($args['reporterEmail'] ?? ''),
                    reporterPhone: isset($args['reporterPhone']) ? (string) $args['reporterPhone'] : null,
                    businessName: isset($args['businessName']) ? (string) $args['businessName'] : null,
                    outletName: isset($args['outletName']) ? (string) $args['outletName'] : null,
                    devicePlatform: isset($args['devicePlatform']) ? (string) $args['devicePlatform'] : null,
                    appVersion: isset($args['appVersion']) ? (string) $args['appVersion'] : null,
                    pageName: isset($args['pageName']) ? (string) $args['pageName'] : null,
                    submittedAt: isset($args['submittedAt']) ? (string) $args['submittedAt'] : null,
                    hasAttachment: (bool) ($args['hasAttachment'] ?? false),
                ),
                \App\Mail\NewOwnerApprovalAlertMail::class => new \App\Mail\NewOwnerApprovalAlertMail(
                    applicantName: (string) ($args['applicantName'] ?? ''),
                    applicantEmail: (string) ($args['applicantEmail'] ?? ''),
                    applicantPhone: isset($args['applicantPhone']) ? (string) $args['applicantPhone'] : null,
                    registeredAt: isset($args['registeredAt']) ? (string) $args['registeredAt'] : null,
                    verifiedAt: isset($args['verifiedAt']) ? (string) $args['verifiedAt'] : null,
                ),
                default => null,
            };

            if ($mailable === null) {
                return null;
            }

            $validTo = $this->normalizeRecipientList($decoded['to'] ?? []);
            $validCc = $this->normalizeRecipientList($decoded['cc'] ?? []);
            $validBcc = $this->normalizeRecipientList($decoded['bcc'] ?? []);

            if ($validTo === []) {
                return null;
            }

            return [
                'mailable' => $mailable,
                'to' => $validTo,
                'cc' => $validCc,
                'bcc' => $validBcc,
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
