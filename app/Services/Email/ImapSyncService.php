<?php

namespace App\Services\Email;

use App\Models\EmailImapProcessedMessage;
use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use App\Services\Email\Contracts\ImapClientInterface;
use App\Services\Email\Imap\ImapOperationException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Coordinates incremental UID/UIDVALIDITY bounce polling across all mailboxes
 * and pending Sent-folder archive sweeps for INFO and SUPPORT.
 */
class ImapSyncService
{
    public function __construct(
        private readonly EmailPolicyService $policy,
        private readonly ImapClientInterface $imap,
        private readonly MimeDsnParser $dsnParser,
        private readonly BounceCorrelationService $correlator,
        private readonly EmailSentArchiveService $archiver,
        private readonly EmailAlertService $alerts,
    ) {}

    /**
     * @return array{scanned: int, dsns: int, matched: int, unmatched: int, archived: int, archive_failed: int, errors: list<string>}
     */
    public function syncMailbox(string $mailboxKey, string $mode = 'all'): array
    {
        $summary = [
            'scanned' => 0,
            'dsns' => 0,
            'matched' => 0,
            'unmatched' => 0,
            'archived' => 0,
            'archive_failed' => 0,
            'errors' => [],
        ];

        if (! Schema::hasTable('email_mailboxes')) {
            return $summary;
        }

        $policy = $this->policy->policyFor($mailboxKey);
        $lockSeconds = max(60, (int) config('mail.monitoring.imap.sync_lock_seconds', 300));
        // Mutually exclusive per-mailbox lock across ALL modes (all, bounces, sent)
        $lock = Cache::lock("email_imap_sync:{$policy['key']}", $lockSeconds);

        if (! $lock->get()) {
            return $summary;
        }

        try {
            if (in_array($mode, ['all', 'bounces'], true) && (bool) config('mail.monitoring.bounce_monitor_enabled', false) && $policy['bounce_monitor_enabled']) {
                $bounceStats = $this->syncBounces($policy);
                $summary['scanned'] += $bounceStats['scanned'];
                $summary['dsns'] += $bounceStats['dsns'];
                $summary['matched'] += $bounceStats['matched'];
                $summary['unmatched'] += $bounceStats['unmatched'];
                $summary['errors'] = array_merge($summary['errors'], $bounceStats['errors']);
            }

            if (in_array($mode, ['all', 'sent'], true) && $this->policy->shouldArchiveSent($policy['key'], false)) {
                $sentStats = $this->sweepPendingArchives($policy['key']);
                $summary['archived'] += $sentStats['archived'];
                $summary['archive_failed'] += $sentStats['failed'];
            }
        } finally {
            $lock->release();
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $policy
     * @return array{scanned: int, dsns: int, matched: int, unmatched: int, errors: list<string>}
     */
    private function syncBounces(array $policy): array
    {
        $stats = ['scanned' => 0, 'dsns' => 0, 'matched' => 0, 'unmatched' => 0, 'errors' => []];
        $mailboxKey = (string) $policy['key'];
        $folder = (string) $policy['inbox_folder'];

        $mailboxRow = EmailMailbox::query()->firstOrCreate(
            ['key' => $mailboxKey],
            ['address' => $policy['address']]
        );

        if ($policy['address'] === null) {
            $stats['errors'][] = "Missing mailbox address configuration for [{$mailboxKey}].";

            return $stats;
        }

        if (! $this->policy->hasImapCredentials($mailboxKey)) {
            $stats['errors'][] = "Missing IMAP credentials for [{$mailboxKey}].";

            return $stats;
        }

        $nowUtc = CarbonImmutable::now('UTC');
        $mailboxRow->forceFill(['last_sync_started_at' => $nowUtc])->save();

        try {
            $this->imap->connect(
                host: (string) $policy['imap_host'],
                port: (int) $policy['imap_port'],
                encryption: (string) $policy['imap_encryption'],
                username: (string) $policy['imap_username'],
                password: (string) $policy['imap_password'],
            );

            $folderMeta = $this->imap->select($folder);
            $uidValidity = $folderMeta['uid_validity'];

            // Reset cursor if mailbox UIDVALIDITY rotated (RFC 3501 requirement)
            $lastUid = ((int) ($mailboxRow->inbox_uid_validity ?? 0) === $uidValidity)
                ? (int) $mailboxRow->inbox_last_uid
                : 0;

            $batchSize = max(1, (int) config('mail.monitoring.imap.batch_size', 50));
            $maxBytes = max(65536, (int) config('mail.monitoring.imap.max_bounce_bytes', 2 * 1024 * 1024));

            $candidateUids = array_slice($this->imap->searchSinceUid($lastUid + 1), 0, $batchSize);
            $highestProcessedUid = $lastUid;

            foreach ($candidateUids as $uid) {
                $stats['scanned']++;

                // Idempotency check against processed UID ledger
                if (EmailImapProcessedMessage::query()
                    ->where('mailbox_key', $mailboxKey)
                    ->where('folder', $folder)
                    ->where('uid_validity', $uidValidity)
                    ->where('uid', $uid)
                    ->exists()) {
                    $highestProcessedUid = max($highestProcessedUid, $uid);

                    continue;
                }

                try {
                    $raw = $this->imap->fetchRawMessage($uid, $maxBytes);
                } catch (ImapOperationException $fetchErr) {
                    if ($fetchErr->isTemporary) {
                        // Halt loop WITHOUT skipping this UID or advancing cursor past the unresolved temporary failure
                        $stats['errors'][] = EmailSanitizer::sanitizeErrorSummary($fetchErr->getMessage(), true) ?? 'Temporary IMAP fetch failure';
                        break;
                    }
                    throw $fetchErr;
                }

                if ($raw === null) {
                    // Permanently oversized or non-existent message -> record skipped and safely advance cursor
                    EmailImapProcessedMessage::query()->create([
                        'mailbox_key' => $mailboxKey,
                        'folder' => $folder,
                        'uid_validity' => $uidValidity,
                        'uid' => $uid,
                        'content_sha256' => hash('sha256', "skipped|{$uidValidity}|{$uid}"),
                        'classification' => EmailImapProcessedMessage::CLASS_UNPARSEABLE,
                        'correlation_status' => EmailImapProcessedMessage::CORR_IGNORED,
                        'processed_at' => CarbonImmutable::now('UTC'),
                    ]);
                    $highestProcessedUid = max($highestProcessedUid, $uid);
                    $this->advanceInboxCursorMonotonically($mailboxRow->id, $uidValidity, $highestProcessedUid);

                    continue;
                }

                $parsed = $this->dsnParser->parse($raw);
                $classification = $parsed['classification'];
                $correlationStatus = EmailImapProcessedMessage::CORR_IGNORED;
                $matchedMessageId = null;

                if ($parsed['is_dsn']) {
                    $stats['dsns']++;
                    $corr = $this->correlator->correlateAndApply($mailboxKey, $uidValidity, $uid, $parsed, $folder);
                    $correlationStatus = $corr['correlation_status'];
                    $matchedMessageId = $corr['matched_email_message_id'];

                    if (in_array($correlationStatus, [EmailImapProcessedMessage::CORR_MATCHED_STRICT, EmailImapProcessedMessage::CORR_MATCHED_PARTIAL], true)) {
                        $stats['matched']++;
                    } else {
                        $stats['unmatched']++;
                    }
                }

                EmailImapProcessedMessage::query()->create([
                    'mailbox_key' => $mailboxKey,
                    'folder' => $folder,
                    'uid_validity' => $uidValidity,
                    'uid' => $uid,
                    'inbound_message_id' => $parsed['inbound_message_id'],
                    'content_sha256' => hash('sha256', $raw),
                    'classification' => $classification,
                    'correlation_status' => $correlationStatus,
                    'matched_email_message_id' => $matchedMessageId,
                    'processed_at' => CarbonImmutable::now('UTC'),
                ]);

                $highestProcessedUid = max($highestProcessedUid, $uid);
                $this->advanceInboxCursorMonotonically($mailboxRow->id, $uidValidity, $highestProcessedUid);
            }

            $this->advanceInboxCursorMonotonically($mailboxRow->id, $uidValidity, $highestProcessedUid);
            $hasTempError = $stats['errors'] !== [];
            $mailboxRow->forceFill([
                'last_sync_completed_at' => CarbonImmutable::now('UTC'),
                'last_sync_status' => $hasTempError ? 'PARTIAL' : 'OK',
                'last_sync_error' => $hasTempError ? ($stats['errors'][0] ?? null) : null,
                'consecutive_sync_failures' => $hasTempError ? ((int) $mailboxRow->consecutive_sync_failures + 1) : 0,
                'health_status' => $hasTempError ? EmailMailbox::HEALTH_DEGRADED : EmailMailbox::HEALTH_HEALTHY,
            ])->save();

            $this->imap->close();
        } catch (Throwable $e) {
            $this->imap->close();
            $sanitized = EmailSanitizer::sanitizeErrorSummary($e->getMessage(), true) ?? 'IMAP sync error';
            $failures = (int) $mailboxRow->consecutive_sync_failures + 1;

            $mailboxRow->forceFill([
                'last_sync_completed_at' => CarbonImmutable::now('UTC'),
                'last_sync_status' => 'FAILED',
                'last_sync_error' => $sanitized,
                'consecutive_sync_failures' => $failures,
                'health_status' => $failures >= 3 ? EmailMailbox::HEALTH_UNHEALTHY : EmailMailbox::HEALTH_DEGRADED,
            ])->save();

            $this->alerts->alertImapSyncFailure($mailboxKey, $failures, $sanitized);
            $stats['errors'][] = $sanitized;
        }

        return $stats;
    }

    private function advanceInboxCursorMonotonically(string $mailboxId, int $uidValidity, int $newUid): void
    {
        // Only advance forward within the same UIDVALIDITY; reset cleanly when UIDVALIDITY rotates
        $updated = EmailMailbox::query()
            ->where('id', $mailboxId)
            ->where('inbox_uid_validity', $uidValidity)
            ->where('inbox_last_uid', '<', $newUid)
            ->update(['inbox_last_uid' => $newUid]);

        if ($updated === 0) {
            EmailMailbox::query()
                ->where('id', $mailboxId)
                ->where(function ($q) use ($uidValidity): void {
                    $q->whereNull('inbox_uid_validity')
                        ->orWhere('inbox_uid_validity', '!=', $uidValidity);
                })
                ->update([
                    'inbox_uid_validity' => $uidValidity,
                    'inbox_last_uid' => $newUid,
                ]);
        }
    }

    /**
     * @return array{archived: int, failed: int}
     */
    private function sweepPendingArchives(string $mailboxKey): array
    {
        $this->archiver->recoverStaleArchiving(180);

        $archived = 0;
        $failed = 0;
        $nowUtc = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        $batchSize = max(1, (int) config('mail.monitoring.imap.batch_size', 50));

        $dueMessages = EmailMessage::query()
            ->where('mailbox_key', $mailboxKey)
            ->where('contains_sensitive_secret', false)
            ->where('smtp_status', EmailMessage::SMTP_ACCEPTED)
            ->whereIn('archive_status', [EmailMessage::ARCHIVE_PENDING, EmailMessage::ARCHIVE_FAILED])
            ->where(function ($q) use ($nowUtc): void {
                $q->whereNull('archive_next_retry_at')
                    ->orWhere('archive_next_retry_at', '<=', $nowUtc);
            })
            ->orderBy('created_at')
            ->limit($batchSize)
            ->get();

        foreach ($dueMessages as $message) {
            if ($this->archiver->archiveMessage($message)) {
                $archived++;
            } else {
                $failed++;
            }
        }

        return ['archived' => $archived, 'failed' => $failed];
    }
}
