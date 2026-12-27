<?php

namespace App\Console\Commands;

use App\Services\Email\Contracts\ImapClientInterface;
use App\Services\Email\EmailPolicyService;
use Illuminate\Console\Command;
use Throwable;

class EmailHealthCheckCommand extends Command
{
    protected $signature = 'emails:health-check {--probe-imap : Attempt live TLS IMAP authentication and SELECT check}';

    protected $description = 'Inspect email monitoring flags, policies, TLS environment, and optional IMAP connectivity';

    public function handle(EmailPolicyService $policy, ImapClientInterface $imap): int
    {
        $this->info('PHP Version: '.PHP_VERSION);
        $this->info('ext-openssl: '.(extension_loaded('openssl') ? 'YES' : 'NO'));
        $this->info('ext-imap: '.(extension_loaded('imap') ? 'YES' : 'NO (using PurePhpImapClient)'));

        $flags = [
            'EMAIL_MONITORING_ENABLED' => (bool) config('mail.monitoring.enabled', false),
            'EMAIL_SENT_ARCHIVE_ENABLED' => (bool) config('mail.monitoring.sent_archive_enabled', false),
            'EMAIL_BOUNCE_MONITOR_ENABLED' => (bool) config('mail.monitoring.bounce_monitor_enabled', false),
            'EMAIL_AUTO_RETRY_ENABLED' => (bool) config('mail.monitoring.auto_retry_enabled', false),
            'EMAIL_FCM_ALERTS_ENABLED' => (bool) config('mail.monitoring.fcm_alerts_enabled', false),
        ];

        $this->table(['Flag', 'Enabled'], collect($flags)->map(fn ($v, $k) => [$k, $v ? 'true' : 'false'])->all());

        $probe = (bool) $this->option('probe-imap');
        $rows = [];
        $allOk = true;

        foreach (EmailPolicyService::VALID_MAILBOXES as $key) {
            $cfg = $policy->policyFor($key);
            $hasCreds = $policy->hasImapCredentials($key);
            $probeResult = 'SKIPPED';

            if ($probe && $hasCreds) {
                try {
                    $imap->connect(
                        (string) $cfg['imap_host'],
                        $cfg['imap_port'],
                        $cfg['imap_encryption'],
                        (string) $cfg['imap_username'],
                        (string) $cfg['imap_password'],
                    );
                    $inbox = $imap->select($cfg['inbox_folder']);
                    $sentInfo = '';
                    if ($cfg['sent_archive_enabled']) {
                        $sent = $imap->select($cfg['sent_folder']);
                        $sentInfo = " | Sent UV={$sent['uid_validity']}";
                    }
                    $imap->close();
                    $probeResult = "OK (INBOX UV={$inbox['uid_validity']}{$sentInfo})";
                } catch (Throwable $e) {
                    $imap->close();
                    $probeResult = 'FAIL: '.$e->getMessage();
                    $allOk = false;
                }
            }

            $rows[] = [
                $key,
                $cfg['address'] ?? 'UNCONFIGURED',
                $cfg['sent_archive_enabled'] ? 'YES' : 'NO',
                $cfg['bounce_monitor_enabled'] ? 'YES' : 'NO',
                $cfg['auto_retry_enabled'] ? 'YES' : 'NO',
                $hasCreds ? 'SET' : 'MISSING',
                $probeResult,
            ];
        }

        $this->table(['Mailbox', 'Address', 'Archive Sent', 'Bounces', 'Auto-Retry', 'IMAP Creds', 'Probe'], $rows);

        return $allOk ? Command::SUCCESS : Command::FAILURE;
    }
}
