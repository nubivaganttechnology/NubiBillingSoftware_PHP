<?php

namespace App\Services\Email;

use App\Models\EmailAuditLog;
use App\Models\EmailDeliveryEvent;
use App\Models\EmailImapProcessedMessage;
use App\Models\EmailMessage;
use App\Models\EmailRecipient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Enforces configured retention limits across spool files, events, UID ledgers, and message PII.
 */
class EmailRetentionService
{
    /**
     * @return array{spool_deleted: int, events_deleted: int, cursors_deleted: int, messages_deleted: int}
     */
    public function prune(bool $dryRun = false): array
    {
        $summary = [
            'spool_deleted' => 0,
            'events_deleted' => 0,
            'cursors_deleted' => 0,
            'messages_deleted' => 0,
        ];

        if (! Schema::hasTable('email_messages')) {
            return $summary;
        }

        $nowUtc = CarbonImmutable::now('UTC');
        $spoolDays = max(1, (int) config('mail.monitoring.retention.spool_failed_days', 7));
        $eventsDays = max(7, (int) config('mail.monitoring.retention.events_days', 180));
        $messagesDays = max(30, (int) config('mail.monitoring.retention.messages_days', 365));
        $cursorDays = max(30, (int) config('mail.monitoring.retention.imap_cursor_days', 180));
        $disk = (string) config('mail.monitoring.spool_disk', 'private');

        // 1. Delete expired temporary encrypted spool files
        $expiredSpools = EmailMessage::query()
            ->whereNotNull('archive_spool_path')
            ->where('created_at', '<', $nowUtc->subDays($spoolDays)->format('Y-m-d H:i:s'))
            ->get();

        foreach ($expiredSpools as $msg) {
            $summary['spool_deleted']++;
            if (! $dryRun) {
                $path = (string) $msg->archive_spool_path;
                if ($path !== '' && Storage::disk($disk)->exists($path)) {
                    Storage::disk($disk)->delete($path);
                }
                $msg->forceFill(['archive_spool_path' => null])->save();
            }
        }

        // 1b. Clean up orphaned spool files with no referencing email_messages row
        $spoolDir = trim((string) config('mail.monitoring.spool_directory', 'email-archive'), '/');
        if (Storage::disk($disk)->exists($spoolDir)) {
            $referencedPaths = EmailMessage::query()
                ->whereNotNull('archive_spool_path')
                ->pluck('archive_spool_path')
                ->all();
            $referencedMap = array_flip($referencedPaths);
            $orphanCutoff = $nowUtc->subDays($spoolDays)->timestamp;

            foreach (Storage::disk($disk)->files($spoolDir) as $file) {
                if (isset($referencedMap[$file])) {
                    continue;
                }
                $mtime = Storage::disk($disk)->lastModified($file);
                if ($mtime < $orphanCutoff) {
                    $summary['spool_deleted']++;
                    if (! $dryRun) {
                        Storage::disk($disk)->delete($file);
                    }
                }
            }
        }

        // 2. Prune aged delivery events (raw query bypasses PreventsMutation strictly for authorized retention)
        $eventsCutoff = $nowUtc->subDays($eventsDays)->format('Y-m-d H:i:s');
        $eventsQuery = EmailDeliveryEvent::query()->where('created_at', '<', $eventsCutoff);
        $summary['events_deleted'] = (clone $eventsQuery)->count();
        if (! $dryRun && $summary['events_deleted'] > 0) {
            $eventsQuery->toBase()->delete();
        }

        // 3. Prune aged IMAP UID ledger rows (keeping rows newer than cutoff for active dedupe)
        $cursorCutoff = $nowUtc->subDays($cursorDays)->format('Y-m-d H:i:s');
        $cursorQuery = EmailImapProcessedMessage::query()->where('processed_at', '<', $cursorCutoff);
        $summary['cursors_deleted'] = (clone $cursorQuery)->count();
        if (! $dryRun && $summary['cursors_deleted'] > 0) {
            $cursorQuery->delete();
        }

        // 4. Prune aged messages (cascades to email_recipients)
        $msgCutoff = $nowUtc->subDays($messagesDays)->format('Y-m-d H:i:s');
        $msgQuery = EmailMessage::query()->where('created_at', '<', $msgCutoff);
        $summary['messages_deleted'] = (clone $msgQuery)->count();
        if (! $dryRun && $summary['messages_deleted'] > 0) {
            $msgIds = (clone $msgQuery)->pluck('id')->all();
            EmailRecipient::query()->whereIn('email_message_id', $msgIds)->delete();
            $msgQuery->delete();
        }

        if (! $dryRun && array_sum($summary) > 0 && Schema::hasTable('email_audit_logs')) {
            EmailAuditLog::query()->create([
                'actor_role' => 'SYSTEM',
                'action' => 'RETENTION_PRUNE',
                'target_type' => 'email_monitoring',
                'reason' => 'Scheduled retention policy execution',
                'context' => $summary,
                'created_at' => $nowUtc,
            ]);
        }

        return $summary;
    }
}
