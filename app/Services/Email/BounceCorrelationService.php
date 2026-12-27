<?php

namespace App\Services\Email;

use App\Models\EmailDeliveryEvent;
use App\Models\EmailImapProcessedMessage;
use App\Models\EmailMessage;
use App\Models\EmailRecipient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Validates inbound DSN bounces strictly before mutating authoritative delivery state.
 *
 * Authoritative mutation requires ALL of:
 * 1. Structured RFC 3464 DSN report (never plain-text fallback).
 * 2. Trusted receiving-server authentication status (AUTH_TRUSTED_PASS).
 * 3. Matching mailbox identity (no cross-mailbox correlation).
 * 4. BOTH X-NubiBill-Tracking-Id AND normalized original Message-ID matching the same message.
 * 5. Non-contradictory Action/Status report matching an exact recipient email hash.
 */
class BounceCorrelationService
{
    private const STATUS_RANK = [
        EmailRecipient::STATUS_PENDING => 0,
        EmailRecipient::STATUS_SMTP_ACCEPTED => 1,
        EmailRecipient::STATUS_DELAYED => 2,
        EmailRecipient::STATUS_RELAYED => 3,
        EmailRecipient::STATUS_EXPANDED => 3,
        EmailRecipient::STATUS_SOFT_BOUNCED => 4,
        EmailRecipient::STATUS_DELIVERED => 5,
        EmailRecipient::STATUS_HARD_BOUNCED => 6,
        EmailRecipient::STATUS_FAILED_AT_SUBMIT => 6,
    ];

    public function __construct(
        private readonly EmailAlertService $alerts,
    ) {}

    /**
     * @param  array{
     *   is_dsn: bool,
     *   is_structured_dsn?: bool,
     *   classification: string,
     *   inbound_message_id: ?string,
     *   original_message_id: ?string,
     *   tracking_id: ?string,
     *   auth_status?: string,
     *   authserv_id?: ?string,
     *   reports: list<array{
     *     action: ?string,
     *     status: ?string,
     *     final_recipient: ?string,
     *     original_recipient: ?string,
     *     remote_mta: ?string,
     *     diagnostic_code: ?string,
     *     severity: string,
     *   }>,
     * }  $parsed
     * @return array{correlation_status: string, matched_email_message_id: ?string}
     */
    public function correlateAndApply(
        string $mailboxKey,
        int $uidValidity,
        int $uid,
        array $parsed,
        string $folder = 'INBOX',
    ): array {
        $trackingId = $parsed['tracking_id'];
        $originalMsgId = $parsed['original_message_id'];
        $isStructured = (bool) ($parsed['is_structured_dsn'] ?? true);

        if (! ($parsed['is_dsn'] ?? false) || ($parsed['reports'] ?? []) === []) {
            $this->recordUnmatchedEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed);

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_UNMATCHED,
                'matched_email_message_id' => null,
            ];
        }

        $byTracking = $trackingId !== null
            ? EmailMessage::query()->where('tracking_id', $trackingId)->get()
            : collect();

        $byMessageId = $originalMsgId !== null
            ? EmailMessage::query()->where('message_id', $originalMsgId)->get()
            : collect();

        $candidateIds = $byTracking->pluck('id')->merge($byMessageId->pluck('id'))->unique()->values();

        if ($candidateIds->isEmpty()) {
            $this->recordUnmatchedEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed);

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_UNMATCHED,
                'matched_email_message_id' => null,
            ];
        }

        if ($candidateIds->count() > 1) {
            $this->recordAmbiguousEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed, $candidateIds->all());

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_AMBIGUOUS,
                'matched_email_message_id' => null,
            ];
        }

        /** @var EmailMessage $message */
        $message = EmailMessage::query()->find($candidateIds->first());

        // Prevent cross-mailbox correlation
        if (strtolower((string) $message->mailbox_key) !== strtolower($mailboxKey)) {
            $this->recordConflictEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed, $message->id, 'Inbound DSN rejected: mailbox mismatch (cross-mailbox correlation prevented).');

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_AMBIGUOUS,
                'matched_email_message_id' => null,
            ];
        }

        $expectedTrackingId = strtolower((string) $message->tracking_id);
        $expectedMessageId = EmailSanitizer::normalizeMessageId($message->message_id);
        $authStatus = (string) ($parsed['auth_status'] ?? MimeDsnParser::AUTH_UNVERIFIED);

        if ($authStatus === MimeDsnParser::AUTH_TRUSTED_FAIL) {
            $this->recordConflictEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed, $message->id, 'Inbound DSN rejected: trusted receiving MX reported SPF/DKIM/DMARC failure.');

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_AMBIGUOUS,
                'matched_email_message_id' => null,
            ];
        }

        $trackingMatches = $trackingId !== null && hash_equals($expectedTrackingId, strtolower($trackingId));
        $messageIdMatches = $originalMsgId !== null && $expectedMessageId !== null && hash_equals($expectedMessageId, $originalMsgId);

        if (($trackingId !== null && ! $trackingMatches) || ($originalMsgId !== null && $expectedMessageId !== null && ! $messageIdMatches)) {
            $this->recordConflictEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed, $message->id);

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_AMBIGUOUS,
                'matched_email_message_id' => null,
            ];
        }

        // Unstructured plain-text fallback reports -> record for manual review ONLY (never mutate status)
        if (! $isStructured) {
            $this->recordUnverifiedEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed, $message->id, 'Unstructured plain-text NDR recorded for manual review; authoritative delivery status unchanged.');

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_UNVERIFIED,
                'matched_email_message_id' => $message->id,
            ];
        }

        // Unverified authentication -> record for manual review ONLY (never mutate status)
        if ($authStatus !== MimeDsnParser::AUTH_TRUSTED_PASS) {
            $this->recordUnverifiedEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed, $message->id);

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_UNVERIFIED,
                'matched_email_message_id' => $message->id,
            ];
        }

        // Partial correlation (only ONE of tracking_id or original_message_id matched) -> manual review ONLY
        if (! ($trackingMatches && $messageIdMatches)) {
            $this->recordPartialReviewEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed, $message->id);

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_MATCHED_PARTIAL,
                'matched_email_message_id' => $message->id,
            ];
        }

        // Strict, authenticated, same-mailbox, structured DSN -> apply transactionally with monotonic state transitions
        $nowUtc = CarbonImmutable::now('UTC');
        $anyRecipientMatched = false;
        $hasNewHardBounce = false;

        DB::transaction(function () use (
            $message,
            $mailboxKey,
            $folder,
            $uidValidity,
            $uid,
            $parsed,
            $nowUtc,
            &$anyRecipientMatched,
            &$hasNewHardBounce,
        ): void {
            /** @var EmailMessage $lockedMessage */
            $lockedMessage = EmailMessage::query()->where('id', $message->id)->lockForUpdate()->firstOrFail();
            $anyUpdated = false;

            foreach ($parsed['reports'] as $report) {
                $severity = (string) ($report['severity'] ?? 'UNKNOWN');
                if ($severity === 'CONTRADICTORY') {
                    $this->recordConflictEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed, $lockedMessage->id, 'Inbound DSN report rejected: contradictory Action and Status combination.');

                    continue;
                }

                $recipientEmail = $report['final_recipient'] ?? $report['original_recipient'];
                if ($recipientEmail === null) {
                    continue;
                }

                $recipient = EmailRecipient::query()
                    ->where('email_message_id', $lockedMessage->id)
                    ->where('email_sha256', EmailSanitizer::hashEmail($recipientEmail))
                    ->lockForUpdate()
                    ->first();

                if ($recipient === null) {
                    continue;
                }

                $anyRecipientMatched = true;
                $eventType = match ($severity) {
                    'PERMANENT' => 'BOUNCE_HARD',
                    'TEMPORARY' => 'BOUNCE_SOFT',
                    'DELAYED' => 'DELAYED_DSN',
                    'RELAYED' => 'RELAYED_DSN',
                    'EXPANDED' => 'EXPANDED_DSN',
                    'DELIVERED' => 'DELIVERED_DSN',
                    default => 'DSN_NOTICE',
                };

                $targetStatus = match ($severity) {
                    'PERMANENT' => EmailRecipient::STATUS_HARD_BOUNCED,
                    'TEMPORARY' => EmailRecipient::STATUS_SOFT_BOUNCED,
                    'DELAYED' => EmailRecipient::STATUS_DELAYED,
                    'RELAYED' => EmailRecipient::STATUS_RELAYED,
                    'EXPANDED' => EmailRecipient::STATUS_EXPANDED,
                    'DELIVERED' => EmailRecipient::STATUS_DELIVERED,
                    default => $recipient->delivery_status,
                };

                // Semantic deduplication BEFORE mutating recipient records or timestamps
                $inboundId = EmailSanitizer::normalizeMessageId($parsed['inbound_message_id'] ?? null);
                $idempotencyHash = hash('sha256', implode('|', [
                    'dsn',
                    $mailboxKey,
                    $folder,
                    $lockedMessage->id,
                    $recipient->id,
                    $eventType,
                    (string) ($report['action'] ?? ''),
                    (string) ($report['status'] ?? ''),
                    $inboundId ?? "{$uidValidity}:{$uid}",
                ]));

                $event = EmailDeliveryEvent::query()->firstOrCreate(
                    ['idempotency_hash' => $idempotencyHash],
                    [
                        'email_message_id' => $lockedMessage->id,
                        'email_recipient_id' => $recipient->id,
                        'mailbox_key' => $mailboxKey,
                        'source' => EmailDeliveryEvent::SOURCE_IMAP_BOUNCE,
                        'event_type' => $eventType,
                        'status_code' => null,
                        'enhanced_code' => $report['status'],
                        'summary' => EmailSanitizer::sanitizeErrorSummary(
                            $report['diagnostic_code'] ?: "DSN {$severity} for recipient",
                            (bool) $lockedMessage->contains_sensitive_secret,
                            500
                        ) ?? $eventType,
                        'metadata' => EmailSanitizer::sanitizeMetadata([
                            'correlation' => EmailImapProcessedMessage::CORR_MATCHED_STRICT,
                            'folder' => $folder,
                            'action' => $report['action'],
                            'remote_mta' => $report['remote_mta'],
                            'inbound_message_id' => $inboundId,
                        ], (bool) $lockedMessage->contains_sensitive_secret),
                        'imap_uid_validity' => $uidValidity,
                        'imap_uid' => $uid,
                        'occurred_at' => $nowUtc,
                        'created_at' => $nowUtc,
                    ]
                );

                // Duplicate DSN -> NEVER touch recipient status or timestamps
                if (! $event->wasRecentlyCreated) {
                    continue;
                }

                // Monotonic transition guard: stale/out-of-order events can NEVER downgrade delivery status
                $currentRank = self::STATUS_RANK[$recipient->delivery_status] ?? 0;
                $targetRank = self::STATUS_RANK[$targetStatus] ?? 0;
                if ($targetRank < $currentRank) {
                    continue;
                }

                $updates = [
                    'delivery_status' => $targetStatus,
                    'dsn_action' => $report['action'],
                    'dsn_status_code' => $report['status'],
                    'remote_mta' => $report['remote_mta'],
                    'diagnostic_code' => EmailSanitizer::sanitizeErrorSummary($report['diagnostic_code'], (bool) $lockedMessage->contains_sensitive_secret, 500),
                    'last_event_at' => $nowUtc,
                ];

                if (in_array($severity, ['PERMANENT', 'TEMPORARY'], true)) {
                    $updates['bounced_at'] = $recipient->bounced_at ?? $nowUtc;
                }
                if ($severity === 'DELIVERED') {
                    $updates['delivered_at'] = $recipient->delivered_at ?? $nowUtc;
                }

                $recipient->forceFill($updates)->save();
                $anyUpdated = true;

                if ($severity === 'PERMANENT') {
                    $hasNewHardBounce = true;
                }
            }

            if ($anyUpdated) {
                $lockedMessage->forceFill([
                    'overall_delivery_status' => $lockedMessage->recalculateOverallDeliveryStatus(),
                    'last_event_at' => $nowUtc,
                ])->save();
            }
        });

        if (! $anyRecipientMatched) {
            $this->recordUnmatchedEvent($mailboxKey, $folder, $uidValidity, $uid, $parsed, $message->id);

            return [
                'correlation_status' => EmailImapProcessedMessage::CORR_UNMATCHED,
                'matched_email_message_id' => $message->id,
            ];
        }

        if ($hasNewHardBounce) {
            $this->alerts->checkAndAlertHardBounceSpike($mailboxKey);
        }

        return [
            'correlation_status' => EmailImapProcessedMessage::CORR_MATCHED_STRICT,
            'matched_email_message_id' => $message->id,
        ];
    }

    /** @param array<string, mixed> $parsed */
    private function recordPartialReviewEvent(string $mailboxKey, string $folder, int $uidValidity, int $uid, array $parsed, string $candidateMessageId): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        EmailDeliveryEvent::query()->firstOrCreate(
            ['idempotency_hash' => hash('sha256', "partial|{$mailboxKey}|{$folder}|{$uidValidity}|{$uid}")],
            [
                'email_message_id' => $candidateMessageId,
                'mailbox_key' => $mailboxKey,
                'source' => EmailDeliveryEvent::SOURCE_IMAP_BOUNCE,
                'event_type' => 'BOUNCE_PARTIAL_REVIEW',
                'summary' => 'Partial DSN correlation (missing Tracking-ID or original Message-ID); recorded for manual review without status mutation.',
                'metadata' => [
                    'folder' => $folder,
                    'has_tracking_id' => ! empty($parsed['tracking_id']),
                    'has_original_message_id' => ! empty($parsed['original_message_id']),
                ],
                'imap_uid_validity' => $uidValidity,
                'imap_uid' => $uid,
                'occurred_at' => $nowUtc,
                'created_at' => $nowUtc,
            ]
        );
    }

    /** @param array<string, mixed> $parsed */
    private function recordUnverifiedEvent(string $mailboxKey, string $folder, int $uidValidity, int $uid, array $parsed, string $candidateMessageId, ?string $reason = null): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        EmailDeliveryEvent::query()->firstOrCreate(
            ['idempotency_hash' => hash('sha256', "unverified|{$mailboxKey}|{$folder}|{$uidValidity}|{$uid}")],
            [
                'email_message_id' => $candidateMessageId,
                'mailbox_key' => $mailboxKey,
                'source' => EmailDeliveryEvent::SOURCE_IMAP_BOUNCE,
                'event_type' => 'BOUNCE_UNVERIFIED',
                'summary' => $reason ?? 'Inbound DSN recorded for manual review: no trusted receiving-server authentication evidence; delivery status unchanged.',
                'metadata' => EmailSanitizer::sanitizeMetadata([
                    'folder' => $folder,
                    'classification' => $parsed['classification'] ?? 'UNKNOWN',
                    'auth_status' => $parsed['auth_status'] ?? MimeDsnParser::AUTH_UNVERIFIED,
                    'authserv_id' => $parsed['authserv_id'] ?? null,
                    'is_structured_dsn' => (bool) ($parsed['is_structured_dsn'] ?? false),
                ], true),
                'imap_uid_validity' => $uidValidity,
                'imap_uid' => $uid,
                'occurred_at' => $nowUtc,
                'created_at' => $nowUtc,
            ]
        );
    }

    /** @param array<string, mixed> $parsed */
    private function recordConflictEvent(string $mailboxKey, string $folder, int $uidValidity, int $uid, array $parsed, string $candidateMessageId, ?string $reason = null): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        EmailDeliveryEvent::query()->firstOrCreate(
            ['idempotency_hash' => hash('sha256', "conflict|{$mailboxKey}|{$folder}|{$uidValidity}|{$uid}")],
            [
                'email_message_id' => $candidateMessageId,
                'mailbox_key' => $mailboxKey,
                'source' => EmailDeliveryEvent::SOURCE_IMAP_BOUNCE,
                'event_type' => 'BOUNCE_CONFLICT',
                'summary' => $reason ?? 'Inbound DSN rejected: Tracking-ID and original Message-ID disagreed (possible spoofed bounce).',
                'metadata' => [
                    'folder' => $folder,
                    'classification' => $parsed['classification'] ?? 'UNKNOWN',
                    'has_tracking_id' => ! empty($parsed['tracking_id']),
                    'has_original_message_id' => ! empty($parsed['original_message_id']),
                ],
                'imap_uid_validity' => $uidValidity,
                'imap_uid' => $uid,
                'occurred_at' => $nowUtc,
                'created_at' => $nowUtc,
            ]
        );
    }

    /** @param array<string, mixed> $parsed */
    private function recordUnmatchedEvent(string $mailboxKey, string $folder, int $uidValidity, int $uid, array $parsed, ?string $candidateMessageId = null): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        EmailDeliveryEvent::query()->firstOrCreate(
            ['idempotency_hash' => hash('sha256', "unmatched|{$mailboxKey}|{$folder}|{$uidValidity}|{$uid}")],
            [
                'email_message_id' => $candidateMessageId,
                'mailbox_key' => $mailboxKey,
                'source' => EmailDeliveryEvent::SOURCE_IMAP_BOUNCE,
                'event_type' => 'BOUNCE_UNMATCHED',
                'summary' => 'Inbound DSN could not be strictly correlated to an outbound email recipient.',
                'metadata' => EmailSanitizer::sanitizeMetadata([
                    'folder' => $folder,
                    'classification' => $parsed['classification'] ?? 'UNKNOWN',
                    'has_tracking_id' => ! empty($parsed['tracking_id']),
                    'has_original_message_id' => ! empty($parsed['original_message_id']),
                ], true),
                'imap_uid_validity' => $uidValidity,
                'imap_uid' => $uid,
                'occurred_at' => $nowUtc,
                'created_at' => $nowUtc,
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  list<string>  $candidateIds
     */
    private function recordAmbiguousEvent(string $mailboxKey, string $folder, int $uidValidity, int $uid, array $parsed, array $candidateIds): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        EmailDeliveryEvent::query()->firstOrCreate(
            ['idempotency_hash' => hash('sha256', "ambiguous|{$mailboxKey}|{$folder}|{$uidValidity}|{$uid}")],
            [
                'mailbox_key' => $mailboxKey,
                'source' => EmailDeliveryEvent::SOURCE_IMAP_BOUNCE,
                'event_type' => 'BOUNCE_AMBIGUOUS',
                'summary' => 'Inbound DSN matched multiple outbound candidates; manual triage required.',
                'metadata' => [
                    'folder' => $folder,
                    'candidate_count' => count($candidateIds),
                    'classification' => $parsed['classification'] ?? 'UNKNOWN',
                ],
                'imap_uid_validity' => $uidValidity,
                'imap_uid' => $uid,
                'occurred_at' => $nowUtc,
                'created_at' => $nowUtc,
            ]
        );
    }
}
