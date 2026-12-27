<?php

namespace App\Services\Email;

use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves and enforces mailbox-specific operational, security, archiving, and retry policies.
 */
class EmailPolicyService
{
    public const VALID_MAILBOXES = [
        EmailMailbox::KEY_INFO,
        EmailMailbox::KEY_SUPPORT,
        EmailMailbox::KEY_NOREPLY,
    ];

    /**
     * Resolve effective mailbox policy merging hard safety invariants with config & DB row.
     *
     * @return array{
     *   key: string,
     *   address: ?string,
     *   sent_archive_enabled: bool,
     *   bounce_monitor_enabled: bool,
     *   auto_retry_enabled: bool,
     *   persist_body_enabled: bool,
     *   imap_host: ?string,
     *   imap_port: int,
     *   imap_encryption: string,
     *   imap_username: ?string,
     *   imap_password: ?string,
     *   inbox_folder: string,
     *   sent_folder: string,
     * }
     */
    public function policyFor(string $mailboxKey): array
    {
        $key = strtolower(trim($mailboxKey));
        if (! in_array($key, self::VALID_MAILBOXES, true)) {
            $key = EmailMailbox::KEY_INFO;
        }

        $cfg = (array) config("mail.monitoring.mailboxes.{$key}", []);
        $dbRow = null;

        if (Schema::hasTable('email_mailboxes')) {
            $dbRow = EmailMailbox::query()->where('key', $key)->first();
        }

        // Hard non-negotiable invariant for NOREPLY: never archive Sent, never auto-retry, never persist body/OTP.
        $isNoreply = $key === EmailMailbox::KEY_NOREPLY;

        $sentArchive = $isNoreply
            ? false
            : (bool) ($dbRow?->sent_archive_enabled ?? ($cfg['sent_archive_enabled'] ?? false));

        $bounceMonitor = (bool) ($dbRow?->bounce_monitor_enabled ?? ($cfg['bounce_monitor_enabled'] ?? true));

        $autoRetry = $isNoreply
            ? false
            : (bool) ($dbRow?->auto_retry_enabled ?? ($cfg['auto_retry_enabled'] ?? false));

        $imapHost = $this->nullableString($cfg['imap_host'] ?? null);
        $imapUser = $this->nullableString($cfg['imap_username'] ?? null);
        $imapPass = $this->nullableString($cfg['imap_password'] ?? null);

        $resolvedAddress = $this->nullableString($cfg['address'] ?? null)
            ?? $this->nullableString(config("mail.mailers.{$key}.from.address"))
            ?? $this->nullableString($dbRow?->address);

        if ($resolvedAddress !== null && filter_var($resolvedAddress, FILTER_VALIDATE_EMAIL) === false) {
            $resolvedAddress = null;
        }

        return [
            'key' => $key,
            'address' => $resolvedAddress,
            'sent_archive_enabled' => $sentArchive,
            'bounce_monitor_enabled' => $bounceMonitor,
            'auto_retry_enabled' => $autoRetry,
            'persist_body_enabled' => false,
            'imap_host' => $imapHost,
            'imap_port' => (int) ($cfg['imap_port'] ?? 993),
            'imap_encryption' => strtolower((string) ($cfg['imap_encryption'] ?? 'ssl')),
            'imap_username' => $imapUser,
            'imap_password' => $imapPass,
            'inbox_folder' => (string) ($dbRow?->inbox_folder ?? $cfg['inbox_folder'] ?? 'INBOX'),
            'sent_folder' => (string) ($dbRow?->sent_folder ?? $cfg['sent_folder'] ?? 'Sent'),
        ];
    }

    public function isMonitoringEnabled(): bool
    {
        return (bool) config('mail.monitoring.enabled', false);
    }

    public function shouldArchiveSent(string $mailboxKey, bool $containsSensitiveSecret): bool
    {
        if ($containsSensitiveSecret || $mailboxKey === EmailMailbox::KEY_NOREPLY) {
            return false;
        }

        if (! (bool) config('mail.monitoring.sent_archive_enabled', false)) {
            return false;
        }

        return $this->policyFor($mailboxKey)['sent_archive_enabled'];
    }

    public function shouldAutoRetry(string $mailboxKey, bool $containsSensitiveSecret): bool
    {
        if ($containsSensitiveSecret || $mailboxKey === EmailMailbox::KEY_NOREPLY) {
            return false;
        }

        if (! (bool) config('mail.monitoring.auto_retry_enabled', false)) {
            return false;
        }

        return $this->policyFor($mailboxKey)['auto_retry_enabled'];
    }

    public function isSensitiveCategory(string $category): bool
    {
        return in_array(strtoupper($category), [
            EmailMessage::CATEGORY_OTP_REGISTRATION,
            EmailMessage::CATEGORY_OTP_FORGOT_PASSWORD,
        ], true);
    }

    public function isCriticalCategory(string $category): bool
    {
        $configured = (array) config('mail.monitoring.alerts.critical_categories', [
            EmailMessage::CATEGORY_SUBSCRIPTION_BILL,
            EmailMessage::CATEGORY_SUBSCRIPTION_LIFECYCLE,
            EmailMessage::CATEGORY_ADMIN_ALERT_OWNER,
            EmailMessage::CATEGORY_ADMIN_ALERT_COMPLAINT,
        ]);

        return in_array(strtoupper($category), array_map('strtoupper', $configured), true);
    }

    public function isMailboxConfigured(string $mailboxKey): bool
    {
        return $this->policyFor($mailboxKey)['address'] !== null;
    }

    public function resolveMessageIdDomain(): ?string
    {
        $domain = $this->nullableString(config('mail.monitoring.message_id_domain'));
        if ($domain === null) {
            return null;
        }

        $clean = strtolower(trim($domain));
        if (preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $clean) !== 1) {
            return null;
        }

        return $clean;
    }

    public function hasImapCredentials(string $mailboxKey): bool
    {
        $policy = $this->policyFor($mailboxKey);

        return $policy['imap_host'] !== null
            && $policy['imap_username'] !== null
            && $policy['imap_password'] !== null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
