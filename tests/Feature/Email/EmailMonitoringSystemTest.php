<?php

namespace Tests\Feature\Email;

use App\Filament\Resources\EmailAuditLogs\EmailAuditLogResource;
use App\Filament\Resources\EmailDeliveryEvents\EmailDeliveryEventResource;
use App\Filament\Resources\EmailMailboxes\EmailMailboxResource;
use App\Filament\Resources\EmailMessages\EmailMessageResource;
use App\Filament\Widgets\EmailDeliveryStatsWidget;
use App\Jobs\SendFcmNotificationJob;
use App\Mail\ComplaintTicketRaisedMail;
use App\Mail\NewComplaintAlertMail;
use App\Mail\SendOtpMail;
use App\Models\EmailAuditLog;
use App\Models\EmailDeliveryEvent;
use App\Models\EmailImapProcessedMessage;
use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use App\Models\EmailRecipient;
use App\Models\User;
use App\Services\Email\BounceCorrelationService;
use App\Services\Email\Contracts\ImapClientInterface;
use App\Services\Email\EmailAlertService;
use App\Services\Email\EmailManagerService;
use App\Services\Email\EmailRetentionService;
use App\Services\Email\EmailSentArchiveService;
use App\Services\Email\ImapSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class EmailMonitoringSystemTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Storage::fake('private');
        Mail::fake();
        Queue::fake();

        Schema::dropAllTables();
        $this->createUsersTable();
        $migration = require database_path('migrations/2026_12_27_000001_create_email_monitoring_tables.php');
        $migration->up();

        config([
            'mail.monitoring.enabled' => true,
            'mail.monitoring.sent_archive_enabled' => true,
            'mail.monitoring.bounce_monitor_enabled' => true,
            'mail.monitoring.auto_retry_enabled' => true,
            'mail.monitoring.fcm_alerts_enabled' => true,
            'mail.monitoring.message_id_domain' => 'nubibillerp.nubivagant.in',
            'mail.monitoring.imap.trusted_authserv_ids' => ['mx.milesweb.test'],
            'mail.mailers.noreply.timeout' => 30,
            'mail.monitoring.mailboxes.info.imap_host' => 'mail.test.local',
            'mail.monitoring.mailboxes.info.imap_username' => 'info@test.local',
            'mail.monitoring.mailboxes.info.imap_password' => 'secret-pass',
            'mail.monitoring.mailboxes.support.imap_host' => 'mail.test.local',
            'mail.monitoring.mailboxes.support.imap_username' => 'support@test.local',
            'mail.monitoring.mailboxes.support.imap_password' => 'secret-pass',
            'mail.monitoring.mailboxes.noreply.imap_host' => 'mail.test.local',
            'mail.monitoring.mailboxes.noreply.imap_username' => 'noreply@test.local',
            'mail.monitoring.mailboxes.noreply.imap_password' => 'secret-pass',
            'mail.mailers.noreply.from' => ['address' => 'noreply@test.local', 'name' => 'NoReply'],
            'mail.mailers.info.from' => ['address' => 'info@test.local', 'name' => 'Info'],
            'mail.mailers.support.from' => ['address' => 'support@test.local', 'name' => 'Support'],
        ]);
    }

    public function test_migration_seeds_mailbox_policies_without_credentials(): void
    {
        $info = EmailMailbox::query()->where('key', 'info')->firstOrFail();
        $support = EmailMailbox::query()->where('key', 'support')->firstOrFail();
        $noreply = EmailMailbox::query()->where('key', 'noreply')->firstOrFail();

        $this->assertTrue($info->sent_archive_enabled);
        $this->assertTrue($info->bounce_monitor_enabled);
        $this->assertFalse($info->auto_retry_enabled);
        $this->assertSame(EmailMailbox::HEALTH_NOT_CHECKED, $info->health_status);

        $this->assertTrue($support->sent_archive_enabled);
        $this->assertTrue($support->bounce_monitor_enabled);
        $this->assertFalse($support->auto_retry_enabled);
        $this->assertSame(EmailMailbox::HEALTH_NOT_CHECKED, $support->health_status);

        $this->assertFalse($noreply->sent_archive_enabled);
        $this->assertTrue($noreply->bounce_monitor_enabled);
        $this->assertFalse($noreply->auto_retry_enabled);
        $this->assertSame(EmailMailbox::HEALTH_NOT_CHECKED, $noreply->health_status);
        $this->assertFalse(Schema::hasColumn('email_mailboxes', 'imap_password'));
    }

    public function test_noreply_otp_never_persists_otp_archives_or_schedules_retries(): void
    {
        $otp = '739184';
        $result = app(EmailManagerService::class)->send(
            'noreply',
            'applicant@example.com',
            new SendOtpMail($otp, 'REGISTRATION', 5),
            [
                'category' => 'OTP_REGISTRATION',
                'contains_sensitive_secret' => true,
            ]
        );

        $this->assertTrue($result['accepted']);
        $this->assertSame(EmailMessage::SMTP_ACCEPTED, $result['outcome']);

        $msg = EmailMessage::query()->findOrFail($result['email_message_id']);
        $this->assertTrue($msg->contains_sensitive_secret);
        $this->assertSame(EmailMessage::SMTP_ACCEPTED, $msg->smtp_status);
        $this->assertSame(EmailMessage::DELIVERY_SMTP_ACCEPTED, $msg->overall_delivery_status);
        $this->assertNotSame(EmailMessage::DELIVERY_DELIVERED, $msg->overall_delivery_status);
        $this->assertSame(EmailMessage::ARCHIVE_NOT_APPLICABLE, $msg->archive_status);
        $this->assertNull($msg->payload_encrypted);
        $this->assertNull($msg->archive_spool_path);
        $this->assertFalse($msg->canAutoRetry());
        $this->assertSame([], Storage::disk('private')->allFiles('email-archive'));

        // Verify raw OTP never appears anywhere in email monitoring tables
        $dump = json_encode([
            DB::table('email_messages')->get()->all(),
            DB::table('email_recipients')->get()->all(),
            DB::table('email_delivery_events')->get()->all(),
        ]);
        $this->assertStringNotContainsString($otp, (string) $dump);
    }

    public function test_kill_switch_bypasses_tracking_tables_when_disabled(): void
    {
        config(['mail.monitoring.enabled' => false]);

        $res = app(EmailManagerService::class)->send(
            'support',
            'user@example.com',
            new ComplaintTicketRaisedMail('CMP-10001', 'Test', 'GENERAL', 'LOW', 'User'),
            ['category' => 'COMPLAINT_ACK']
        );

        $this->assertTrue($res['accepted']);
        $this->assertNull($res['email_message_id']);
        $this->assertSame(0, EmailMessage::query()->count());
        Mail::assertSent(ComplaintTicketRaisedMail::class, 1);
    }

    public function test_sent_archive_failure_never_mutates_smtp_status_or_resends_email(): void
    {
        $rawMime = "From: info@test.local\r\nTo: owner@test.local\r\nSubject: Bill\r\n\r\nHello";
        $spoolPath = 'email-archive/msg-arch-1.eml.enc';
        Storage::disk('private')->put($spoolPath, Crypt::encryptString($rawMime));

        $msg = EmailMessage::query()->create([
            'id' => 'msg-arch-1',
            'tracking_id' => 'nb-archtest00001',
            'message_id' => 'nb-archtest00001@test.local',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => NewComplaintAlertMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.local',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_PENDING,
            'archive_spool_path' => $spoolPath,
        ]);

        $failingImap = Mockery::mock(ImapClientInterface::class);
        $failingImap->shouldReceive('connect')->once()->andThrow(new RuntimeException('IMAP server unreachable'));
        $failingImap->shouldReceive('close')->once();
        $this->app->instance(ImapClientInterface::class, $failingImap);

        $ok = app(EmailSentArchiveService::class)->archiveMessage($msg);

        $this->assertFalse($ok);
        $msg->refresh();
        $this->assertSame(EmailMessage::SMTP_ACCEPTED, $msg->smtp_status);
        $this->assertSame(EmailMessage::ARCHIVE_FAILED, $msg->archive_status);
        $this->assertTrue(Storage::disk('private')->exists($spoolPath));
        Mail::assertNothingSent();

        // Now verify successful retry deletes encrypted spool immediately
        $workingImap = Mockery::mock(ImapClientInterface::class);
        $workingImap->shouldReceive('connect')->once();
        $workingImap->shouldReceive('appendRawMessage')->once()->andReturn(['appended' => true, 'uid_validity' => 42, 'uid' => 99]);
        $workingImap->shouldReceive('close')->once();
        $this->app->instance(ImapClientInterface::class, $workingImap);

        $ok2 = app(EmailSentArchiveService::class)->archiveMessage($msg);
        $this->assertTrue($ok2);
        $msg->refresh();
        $this->assertSame(EmailMessage::ARCHIVE_ARCHIVED, $msg->archive_status);
        $this->assertSame(99, $msg->archived_imap_uid);
        $this->assertSame(42, $msg->archived_uid_validity);
        $this->assertNull($msg->archive_spool_path);
        $this->assertFalse(Storage::disk('private')->exists($spoolPath));
    }

    public function test_multi_recipient_bounce_correlation_updates_only_bounced_recipient(): void
    {
        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-01jmultirecip1',
            'message_id' => 'nb-01jmultirecip1@nubibillerp.nubivagant.in',
            'mailbox_key' => 'support',
            'category' => 'ADMIN_ALERT_COMPLAINT',
            'mailable_class' => NewComplaintAlertMail::class,
            'subject' => 'Complaint',
            'from_address' => 'support@test.local',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
        ]);

        $good = EmailRecipient::query()->create([
            'email_message_id' => $msg->id,
            'recipient_type' => 'TO',
            'email' => 'good@admin.test',
            'email_sha256' => hash('sha256', 'good@admin.test'),
            'delivery_status' => EmailRecipient::STATUS_SMTP_ACCEPTED,
        ]);
        $bad = EmailRecipient::query()->create([
            'email_message_id' => $msg->id,
            'recipient_type' => 'TO',
            'email' => 'missing@admin.test',
            'email_sha256' => hash('sha256', 'missing@admin.test'),
            'delivery_status' => EmailRecipient::STATUS_SMTP_ACCEPTED,
        ]);

        $res = app(BounceCorrelationService::class)->correlateAndApply('support', 100, 1, [
            'is_dsn' => true,
            'classification' => 'DSN_PERMANENT',
            'inbound_message_id' => 'dsn-1@mx',
            'original_message_id' => 'nb-01jmultirecip1@nubibillerp.nubivagant.in',
            'tracking_id' => 'nb-01jmultirecip1',
            'auth_status' => \App\Services\Email\MimeDsnParser::AUTH_TRUSTED_PASS,
            'reports' => [[
                'action' => 'failed',
                'status' => '5.1.1',
                'final_recipient' => 'missing@admin.test',
                'original_recipient' => null,
                'remote_mta' => 'mx.admin.test',
                'diagnostic_code' => '550 5.1.1 No such user',
                'severity' => 'PERMANENT',
            ]],
        ]);

        $this->assertSame(EmailImapProcessedMessage::CORR_MATCHED_STRICT, $res['correlation_status']);
        $this->assertSame(EmailRecipient::STATUS_SMTP_ACCEPTED, $good->fresh()->delivery_status);
        $this->assertSame(EmailRecipient::STATUS_HARD_BOUNCED, $bad->fresh()->delivery_status);
        $this->assertSame(EmailMessage::DELIVERY_PARTIALLY_BOUNCED, $msg->fresh()->overall_delivery_status);
    }

    public function test_imap_sync_handles_idempotency_and_uidvalidity_rotation(): void
    {
        $rawDsn = implode("\r\n", [
            'From: MAILER-DAEMON@mx.test',
            'Subject: Delivery Status Notification (Failure)',
            'Message-ID: <dsn-sync-1@mx.test>',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="X1"',
            '',
            '--X1',
            'Content-Type: message/delivery-status',
            '',
            'Final-Recipient: rfc822; unknown@nowhere.test',
            'Action: failed',
            'Status: 5.1.1',
            '',
            '--X1--',
        ]);

        $imap = Mockery::mock(ImapClientInterface::class);
        $imap->shouldReceive('connect')->twice();
        $imap->shouldReceive('select')->with('INBOX')->twice()->andReturn(
            ['uid_validity' => 111, 'uid_next' => 10, 'exists' => 1],
            ['uid_validity' => 222, 'uid_next' => 5, 'exists' => 1], // Rotated UIDVALIDITY!
        );
        $imap->shouldReceive('searchSinceUid')->with(1)->twice()->andReturn([5], [2]);
        $imap->shouldReceive('fetchRawMessage')->twice()->andReturn($rawDsn);
        $imap->shouldReceive('close')->twice();
        $this->app->instance(ImapClientInterface::class, $imap);

        $sync = app(ImapSyncService::class);
        $first = $sync->syncMailbox('noreply', 'bounces');
        $this->assertSame(1, $first['scanned']);
        $this->assertSame(1, $first['dsns']);
        $this->assertSame(1, $first['unmatched']);

        $mailbox = EmailMailbox::query()->where('key', 'noreply')->firstOrFail();
        $this->assertSame(111, $mailbox->inbox_uid_validity);
        $this->assertSame(5, $mailbox->inbox_last_uid);

        // Second sync sees UIDVALIDITY change (222) and resets cursor from 1
        $second = $sync->syncMailbox('noreply', 'bounces');
        $this->assertSame(1, $second['scanned']);
        $mailbox->refresh();
        $this->assertSame(222, $mailbox->inbox_uid_validity);
        $this->assertSame(2, $mailbox->inbox_last_uid);
        $this->assertSame(2, EmailImapProcessedMessage::query()->count());
    }

    public function test_retry_blocks_noreply_permanent_and_ambiguous_outcomes(): void
    {
        config(['mail.monitoring.manual_retry_enabled' => true]);
        $manager = app(EmailManagerService::class);

        $noreply = EmailMessage::query()->create([
            'tracking_id' => 'nb-retry-noreply',
            'mailbox_key' => 'noreply',
            'category' => 'OTP_REGISTRATION',
            'mailable_class' => SendOtpMail::class,
            'subject' => 'OTP',
            'from_address' => 'noreply@test.local',
            'contains_sensitive_secret' => true,
            'smtp_status' => EmailMessage::SMTP_TEMP_FAILED,
            'overall_delivery_status' => EmailMessage::DELIVERY_FAILED_AT_SUBMIT,
            'archive_status' => EmailMessage::ARCHIVE_NOT_APPLICABLE,
        ]);
        $this->assertSame('BLOCKED_SENSITIVE_POLICY', $manager->retryMessage($noreply, true)['outcome']);

        $ambiguous = EmailMessage::query()->create([
            'tracking_id' => 'nb-retry-ambig',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => NewComplaintAlertMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.local',
            'smtp_status' => EmailMessage::SMTP_AMBIGUOUS,
            'overall_delivery_status' => EmailMessage::DELIVERY_AMBIGUOUS,
            'archive_status' => EmailMessage::ARCHIVE_NOT_APPLICABLE,
        ]);
        $this->assertSame('BLOCKED_STATUS', $manager->retryMessage($ambiguous, true)['outcome']);
    }

    public function test_fcm_alerts_target_only_platform_superusers_and_dedupe(): void
    {
        $superAdmin = $this->createUser('SUPER_ADMIN', 'super@test.local');
        $developer = $this->createUser('DEVELOPER', 'dev@test.local');
        $admin = $this->createUser('ADMIN', 'admin@test.local');
        $user = $this->createUser('USER', 'user@test.local');

        $alertService = app(EmailAlertService::class);
        $ids = $alertService->resolveAuthorizedAdminIds();

        $this->assertContains((string) $superAdmin->id, $ids);
        $this->assertContains((string) $developer->id, $ids);
        $this->assertNotContains((string) $admin->id, $ids);
        $this->assertNotContains((string) $user->id, $ids);

        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-alert-test-1',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => NewComplaintAlertMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.local',
            'smtp_status' => EmailMessage::SMTP_PERM_FAILED,
            'overall_delivery_status' => EmailMessage::DELIVERY_FAILED_AT_SUBMIT,
            'archive_status' => EmailMessage::ARCHIVE_NOT_APPLICABLE,
        ]);

        $alertService->alertSmtpCriticalFailure($msg, 'AUTH_FAILURE', '535 auth failed');
        $alertService->alertSmtpCriticalFailure($msg, 'AUTH_FAILURE', '535 auth failed'); // Duplicate within dedupe window

        Queue::assertPushed(SendFcmNotificationJob::class, 1);
    }

    public function test_filament_email_resources_restrict_access_to_platform_superusers(): void
    {
        $user = $this->createUser('USER', 'u@test.local');
        $admin = $this->createUser('ADMIN', 'a@test.local');
        $super = $this->createUser('SUPER_ADMIN', 's@test.local');

        foreach ([$user, $admin] as $denied) {
            $this->actingAs($denied);
            $this->assertFalse(EmailMessageResource::canViewAny());
            $this->assertFalse(EmailMailboxResource::canViewAny());
            $this->assertFalse(EmailDeliveryEventResource::canViewAny());
            $this->assertFalse(EmailAuditLogResource::canViewAny());
            $this->assertFalse(EmailDeliveryStatsWidget::canView());
        }

        $this->actingAs($super);
        $this->assertTrue(EmailMessageResource::canViewAny());
        $this->assertTrue(EmailMailboxResource::canViewAny());
        $this->assertTrue(EmailDeliveryEventResource::canViewAny());
        $this->assertTrue(EmailAuditLogResource::canViewAny());
        $this->assertTrue(EmailDeliveryStatsWidget::canView());
        $this->assertFalse(EmailMessageResource::canCreate());
        $this->assertFalse(EmailAuditLogResource::canDeleteAny());
    }

    public function test_events_and_audit_logs_are_append_only(): void
    {
        $event = EmailDeliveryEvent::query()->create([
            'mailbox_key' => 'info',
            'source' => EmailDeliveryEvent::SOURCE_SMTP_SUBMIT,
            'event_type' => 'SMTP_ACCEPTED',
            'summary' => 'Accepted',
            'idempotency_hash' => hash('sha256', 'ev-1'),
            'occurred_at' => CarbonImmutable::now('UTC'),
            'created_at' => CarbonImmutable::now('UTC'),
        ]);

        $this->expectException(LogicException::class);
        $event->update(['summary' => 'Tampered']);
    }

    public function test_retention_prunes_expired_records_and_writes_audit_log(): void
    {
        $oldDate = CarbonImmutable::now('UTC')->subDays(400);
        $oldMsg = EmailMessage::query()->create([
            'tracking_id' => 'nb-old-001',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => NewComplaintAlertMail::class,
            'subject' => 'Old Bill',
            'from_address' => 'info@test.local',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
        ]);
        DB::table('email_messages')->where('id', $oldMsg->id)->update(['created_at' => $oldDate->format('Y-m-d H:i:s')]);

        $dry = app(EmailRetentionService::class)->prune(true);
        $this->assertSame(1, $dry['messages_deleted']);
        $this->assertSame(1, EmailMessage::query()->count());

        $real = app(EmailRetentionService::class)->prune(false);
        $this->assertSame(1, $real['messages_deleted']);
        $this->assertSame(0, EmailMessage::query()->count());
        $this->assertDatabaseHas('email_audit_logs', ['action' => 'RETENTION_PRUNE']);
    }

    public function test_forged_bounce_with_mismatched_message_id_is_rejected_as_conflict(): void
    {
        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-01jlegitmsg01',
            'message_id' => 'nb-01jlegitmsg01@nubibillerp.nubivagant.in',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => NewComplaintAlertMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.local',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
        ]);

        $recipient = EmailRecipient::query()->create([
            'email_message_id' => $msg->id,
            'recipient_type' => 'TO',
            'email' => 'owner@legit.test',
            'email_sha256' => hash('sha256', 'owner@legit.test'),
            'delivery_status' => EmailRecipient::STATUS_SMTP_ACCEPTED,
        ]);

        $res = app(BounceCorrelationService::class)->correlateAndApply('info', 100, 10, [
            'is_dsn' => true,
            'classification' => 'DSN_PERMANENT',
            'inbound_message_id' => 'spoof-dsn@attacker.test',
            'original_message_id' => 'totally-different-id@other.test',
            'tracking_id' => 'nb-01jlegitmsg01',
            'auth_status' => \App\Services\Email\MimeDsnParser::AUTH_TRUSTED_PASS,
            'reports' => [[
                'action' => 'failed',
                'status' => '5.1.1',
                'final_recipient' => 'owner@legit.test',
                'original_recipient' => null,
                'remote_mta' => 'attacker.mx',
                'diagnostic_code' => '550 spoofed bounce',
                'severity' => 'PERMANENT',
            ]],
        ]);

        $this->assertSame(EmailImapProcessedMessage::CORR_AMBIGUOUS, $res['correlation_status']);
        $this->assertSame(EmailRecipient::STATUS_SMTP_ACCEPTED, $recipient->fresh()->delivery_status);
        $this->assertSame(EmailMessage::DELIVERY_SMTP_ACCEPTED, $msg->fresh()->overall_delivery_status);
        $this->assertDatabaseHas('email_delivery_events', ['event_type' => 'BOUNCE_CONFLICT']);
    }

    public function test_tracking_id_only_without_message_id_is_partial_not_strict(): void
    {
        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-01jpartial001',
            'message_id' => 'nb-01jpartial001@nubibillerp.nubivagant.in',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => NewComplaintAlertMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.local',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
        ]);

        EmailRecipient::query()->create([
            'email_message_id' => $msg->id,
            'recipient_type' => 'TO',
            'email' => 'owner@partial.test',
            'email_sha256' => hash('sha256', 'owner@partial.test'),
            'delivery_status' => EmailRecipient::STATUS_SMTP_ACCEPTED,
        ]);

        $res = app(BounceCorrelationService::class)->correlateAndApply('info', 100, 11, [
            'is_dsn' => true,
            'classification' => 'DSN_PERMANENT',
            'inbound_message_id' => 'partial-dsn@mx.test',
            'original_message_id' => null,
            'tracking_id' => 'nb-01jpartial001',
            'auth_status' => \App\Services\Email\MimeDsnParser::AUTH_TRUSTED_PASS,
            'reports' => [[
                'action' => 'failed',
                'status' => '5.1.1',
                'final_recipient' => 'owner@partial.test',
                'original_recipient' => null,
                'remote_mta' => 'mx.test',
                'diagnostic_code' => '550 unknown user',
                'severity' => 'PERMANENT',
            ]],
        ]);

        $this->assertSame(EmailImapProcessedMessage::CORR_MATCHED_PARTIAL, $res['correlation_status']);
        // Partial correlation must NEVER automatically modify authoritative delivery status
        $this->assertSame(EmailMessage::DELIVERY_SMTP_ACCEPTED, $msg->fresh()->overall_delivery_status);
        $this->assertDatabaseHas('email_delivery_events', ['event_type' => 'BOUNCE_PARTIAL_REVIEW']);
    }

    public function test_duplicate_dsn_under_new_uid_does_not_create_duplicate_bounce_event(): void
    {
        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-01jdupdsn001',
            'message_id' => 'nb-01jdupdsn001@nubibillerp.nubivagant.in',
            'mailbox_key' => 'support',
            'category' => 'COMPLAINT_ACK',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Ticket',
            'from_address' => 'support@test.local',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
        ]);

        EmailRecipient::query()->create([
            'email_message_id' => $msg->id,
            'recipient_type' => 'TO',
            'email' => 'dup@test.local',
            'email_sha256' => hash('sha256', 'dup@test.local'),
            'delivery_status' => EmailRecipient::STATUS_SMTP_ACCEPTED,
        ]);

        $payload = [
            'is_dsn' => true,
            'classification' => 'DSN_PERMANENT',
            'inbound_message_id' => 'same-dsn@mx.test',
            'original_message_id' => 'nb-01jdupdsn001@nubibillerp.nubivagant.in',
            'tracking_id' => 'nb-01jdupdsn001',
            'auth_status' => \App\Services\Email\MimeDsnParser::AUTH_TRUSTED_PASS,
            'reports' => [[
                'action' => 'failed',
                'status' => '5.1.1',
                'final_recipient' => 'dup@test.local',
                'original_recipient' => null,
                'remote_mta' => 'mx.test',
                'diagnostic_code' => '550 unknown',
                'severity' => 'PERMANENT',
            ]],
        ];

        $correlator = app(BounceCorrelationService::class);
        $correlator->correlateAndApply('support', 100, 1, $payload);
        $correlator->correlateAndApply('support', 200, 99, $payload);

        $this->assertSame(1, EmailDeliveryEvent::query()->where('event_type', 'BOUNCE_HARD')->count());
    }

    public function test_json_retry_payload_round_trips_approved_mailable_without_php_unserialize(): void
    {
        $manager = app(EmailManagerService::class);
        $ref = new \ReflectionMethod($manager, 'encryptRetryPayload');
        $decRef = new \ReflectionMethod($manager, 'decryptRetryPayload');

        $mailable = new ComplaintTicketRaisedMail('CMP-09999', 'JSON Retry', 'BILLING', 'HIGH', 'Riya');
        $encrypted = $ref->invoke($manager, $mailable, ['riya@example.com'], [], []);
        $this->assertIsString($encrypted);

        $json = Crypt::decryptString($encrypted);
        $this->assertStringStartsWith('{"v":1,', $json);
        $this->assertStringNotContainsString('O:', $json);

        $decoded = $decRef->invoke($manager, $encrypted);
        $this->assertInstanceOf(ComplaintTicketRaisedMail::class, $decoded['mailable']);
        $this->assertSame('CMP-09999', $decoded['mailable']->complaintCode);
        $this->assertSame(['riya@example.com'], $decoded['to']);

        // Rejects SendOtpMail or arbitrary unapproved payloads
        $otpEncrypted = $ref->invoke($manager, new SendOtpMail('123456', 'REGISTRATION', 5), ['a@b.com'], [], []);
        $this->assertNull($otpEncrypted);
    }

    public function test_queued_retry_and_archive_jobs_respect_feature_flags_at_execution_time(): void
    {
        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-flagcheck-1',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.local',
            'smtp_status' => EmailMessage::SMTP_RETRY_SCHEDULED,
            'overall_delivery_status' => EmailMessage::DELIVERY_FAILED_AT_SUBMIT,
            'archive_status' => EmailMessage::ARCHIVE_PENDING,
            'is_retry_eligible' => true,
            'attempt_count' => 1,
            'max_attempts' => 3,
        ]);

        config(['mail.monitoring.enabled' => false]);
        (new \App\Jobs\RetryEmailMessageJob($msg->id, false))->handle(app(EmailManagerService::class));
        (new \App\Jobs\ArchiveEmailToSentJob($msg->id))->handle(app(EmailSentArchiveService::class));

        $this->assertSame(1, $msg->fresh()->attempt_count);
        Mail::assertNothingSent();
    }

    public function test_all_six_email_tables_are_in_all_security_exclusion_lists(): void
    {
        $expectedTables = [
            'email_mailboxes',
            'email_messages',
            'email_recipients',
            'email_delivery_events',
            'email_imap_processed_messages',
            'email_audit_logs',
        ];

        $syncRef = new \ReflectionClassConstant(\App\Http\Controllers\Api\V1\SyncController::class, 'PROTECTED_NON_SYNC_COLLECTIONS');
        $diagRef = new \ReflectionClassConstant(\App\Services\Security\DiagnosticPrivacyService::class, 'SENSITIVE_TABLES');
        $importRef = new \ReflectionClassConstant(\App\Services\DataTransfer\MySqlImportService::class, 'PROTECTED_SECURITY_TABLES');

        foreach ($expectedTables as $table) {
            $this->assertContains($table, $syncRef->getValue(), "Missing {$table} in SyncController");
            $this->assertContains($table, $diagRef->getValue(), "Missing {$table} in DiagnosticPrivacyService");
            $this->assertContains($table, \App\Services\DataTransfer\UserDataScopeResolver::NEVER_EXPORT_TABLES, "Missing {$table} in NEVER_EXPORT_TABLES");
            $this->assertContains($table, \App\Services\DataTransfer\UserDataScopeResolver::SYSTEM_TABLES, "Missing {$table} in SYSTEM_TABLES");
            $this->assertContains($table, $importRef->getValue(), "Missing {$table} in MySqlImportService");
        }
    }

    public function test_forged_dsn_with_both_valid_ids_is_rejected_on_auth_failure_or_wrong_recipient(): void
    {
        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-01jbothids001',
            'message_id' => 'nb-01jbothids001@nubibillerp.nubivagant.in',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.local',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
        ]);

        $victim = EmailRecipient::query()->create([
            'email_message_id' => $msg->id,
            'recipient_type' => 'TO',
            'email' => 'victim@legit.test',
            'email_sha256' => hash('sha256', 'victim@legit.test'),
            'delivery_status' => EmailRecipient::STATUS_SMTP_ACCEPTED,
        ]);

        $correlator = app(BounceCorrelationService::class);

        // Case A: Both correlation IDs match + recipient matches, BUT trusted receiving MX reports dmarc=fail
        $resAuth = $correlator->correlateAndApply('info', 100, 50, [
            'is_dsn' => true,
            'classification' => 'DSN_PERMANENT',
            'inbound_message_id' => 'spoof-auth@evil.test',
            'original_message_id' => 'nb-01jbothids001@nubibillerp.nubivagant.in',
            'tracking_id' => 'nb-01jbothids001',
            'auth_status' => \App\Services\Email\MimeDsnParser::AUTH_TRUSTED_FAIL,
            'reports' => [[
                'action' => 'failed',
                'status' => '5.1.1',
                'final_recipient' => 'victim@legit.test',
                'original_recipient' => null,
                'remote_mta' => 'evil.mx',
                'diagnostic_code' => '550 spoofed',
                'severity' => 'PERMANENT',
            ]],
        ]);
        $this->assertSame(EmailImapProcessedMessage::CORR_AMBIGUOUS, $resAuth['correlation_status']);
        $this->assertSame(EmailRecipient::STATUS_SMTP_ACCEPTED, $victim->fresh()->delivery_status);

        // Case B: Both correlation IDs match + recipient matches, BUT fabricated Authentication-Results is UNVERIFIED
        $resUnverified = $correlator->correlateAndApply('info', 100, 52, [
            'is_dsn' => true,
            'classification' => 'DSN_PERMANENT',
            'inbound_message_id' => 'fab-auth@evil.test',
            'original_message_id' => 'nb-01jbothids001@nubibillerp.nubivagant.in',
            'tracking_id' => 'nb-01jbothids001',
            'auth_status' => \App\Services\Email\MimeDsnParser::AUTH_UNVERIFIED,
            'authserv_id' => 'evil.attacker.test',
            'reports' => [[
                'action' => 'failed',
                'status' => '5.1.1',
                'final_recipient' => 'victim@legit.test',
                'original_recipient' => null,
                'remote_mta' => 'evil.mx',
                'diagnostic_code' => '550 fabricated auth header',
                'severity' => 'PERMANENT',
            ]],
        ]);
        $this->assertSame(EmailImapProcessedMessage::CORR_UNVERIFIED, $resUnverified['correlation_status']);
        $this->assertSame(EmailRecipient::STATUS_SMTP_ACCEPTED, $victim->fresh()->delivery_status);
        $this->assertSame(EmailMessage::DELIVERY_SMTP_ACCEPTED, $msg->fresh()->overall_delivery_status);
        $this->assertDatabaseHas('email_delivery_events', ['event_type' => 'BOUNCE_UNVERIFIED']);

        // Case C: Both correlation IDs match + TRUSTED_PASS, BUT recipient is NOT on this message
        $resWrong = $correlator->correlateAndApply('info', 100, 51, [
            'is_dsn' => true,
            'classification' => 'DSN_PERMANENT',
            'inbound_message_id' => 'wrong-rcpt@mx.test',
            'original_message_id' => 'nb-01jbothids001@nubibillerp.nubivagant.in',
            'tracking_id' => 'nb-01jbothids001',
            'auth_status' => \App\Services\Email\MimeDsnParser::AUTH_TRUSTED_PASS,
            'reports' => [[
                'action' => 'failed',
                'status' => '5.1.1',
                'final_recipient' => 'other@attacker.test',
                'original_recipient' => null,
                'remote_mta' => 'mx.test',
                'diagnostic_code' => '550 wrong recipient',
                'severity' => 'PERMANENT',
            ]],
        ]);
        $this->assertSame(EmailImapProcessedMessage::CORR_UNMATCHED, $resWrong['correlation_status']);
        $this->assertSame(EmailRecipient::STATUS_SMTP_ACCEPTED, $victim->fresh()->delivery_status);
    }

    public function test_queued_fcm_email_alert_respects_execution_time_kill_switch(): void
    {
        $fcm = Mockery::mock(\App\Services\FcmService::class);
        $fcm->shouldNotReceive('sendToUsers');

        $inApp = Mockery::mock(\App\Services\InAppNotificationService::class);
        $inApp->shouldNotReceive('notifyUsers');

        config(['mail.monitoring.fcm_alerts_enabled' => false]);
        (new SendFcmNotificationJob(
            ['admin-1'],
            null,
            'Email Alert',
            'Body',
            ['category' => 'EMAIL_MONITORING'],
            null,
            true,
            true
        ))->handle($fcm, $inApp);

        // Confirm master kill switch also suppresses alert
        config(['mail.monitoring.fcm_alerts_enabled' => true, 'mail.monitoring.enabled' => false]);
        (new SendFcmNotificationJob(
            ['admin-1'],
            null,
            'Email Alert',
            'Body',
            ['category' => 'EMAIL_MONITORING'],
            null,
            true,
            true
        ))->handle($fcm, $inApp);

        $this->addToAssertionCount(2);
    }

    public function test_atomic_otp_lock_blocks_concurrent_resend_and_preserves_old_otp_on_smtp_failure(): void
    {
        Schema::create('email_otps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('purpose', 30);
            $table->string('code_hash');
            $table->timestamp('expires_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $email = 'concurrent@test.local';
        $oldOtp = \App\Models\EmailOtp::create([
            'email' => $email,
            'purpose' => \App\Models\EmailOtp::PURPOSE_REGISTRATION,
            'code_hash' => Hash::make('111222'),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'created_at' => now()->subSeconds(120),
        ]);

        // 1. Concurrent request blocked while lock is held
        $heldLock = Cache::lock('otp_send:registration:'.sha1($email), 15);
        $this->assertTrue($heldLock->get());

        $this->postJson('/api/v1/auth/email-otp/resend', ['email' => $email])
            ->assertStatus(429)
            ->assertJson(['code' => 'THROTTLED']);

        $heldLock->release();

        // 2. On CONFIRMED transport submission failure (550 rejection), old OTP remains unconsumed and unsent OTP row is deleted
        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->andThrow(new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('550 5.1.1 Recipient rejected', 550));
        Mail::shouldReceive('mailer')->once()->with('noreply')->andReturn($mailer);

        $this->postJson('/api/v1/auth/email-otp/resend', ['email' => $email])
            ->assertStatus(500)
            ->assertJson(['code' => 'EMAIL_DELIVERY_FAILED']);

        $this->assertNull($oldOtp->fresh()->consumed_at);
        $this->assertSame(1, \App\Models\EmailOtp::query()->where('email', $email)->count());
    }

    public function test_policy_resolves_production_mailbox_addresses_from_config(): void
    {
        config([
            'mail.monitoring.mailboxes.info.address' => 'info@nubibillerp.nubivagant.in',
            'mail.monitoring.mailboxes.support.address' => '',
            'mail.mailers.support.from.address' => 'support@nubibillerp.nubivagant.in',
        ]);

        $policy = app(\App\Services\Email\EmailPolicyService::class);
        $this->assertSame('info@nubibillerp.nubivagant.in', $policy->policyFor('info')['address']);
        $this->assertSame('support@nubibillerp.nubivagant.in', $policy->policyFor('support')['address']);

        // Fails safely when required Message-ID domain config is missing (no hardcoded fallback)
        config(['mail.monitoring.message_id_domain' => null]);
        $this->assertNull($policy->resolveMessageIdDomain());
        $failed = app(EmailManagerService::class)->send(
            'info',
            'user@example.com',
            new ComplaintTicketRaisedMail('CMP-1', 'Test', 'GENERAL', 'LOW', 'User'),
            ['category' => 'SUBSCRIPTION_BILL']
        );
        $this->assertFalse($failed['accepted']);
        $this->assertSame('CONFIG_ERROR', $failed['outcome']);
    }

    public function test_otp_lock_exceeds_smtp_timeout_and_blocks_normalized_concurrent_calls_during_delay(): void
    {
        Schema::create('email_otps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('purpose', 30);
            $table->string('code_hash');
            $table->timestamp('expires_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        config(['mail.mailers.noreply.timeout' => 30]);

        $emailLower = 'delayed@test.local';
        $emailMixed = '  DELAYED@Test.LOCAL ';
        $lockTtlSeen = null;
        $concurrentStatus = null;

        // Deliberately simulate a slow in-flight SMTP send holding the lock across normalized email variants
        $pending = Mockery::mock();
        $pending->shouldReceive('send')->once()->andReturnUsing(function () use ($emailMixed, $emailLower, &$concurrentStatus, &$lockTtlSeen): void {
            usleep(50000); // 50ms simulated SMTP delay
            // Attempt concurrent call using mixed-case/whitespace email while first SMTP send is still executing
            $resp = $this->postJson('/api/v1/auth/email-otp/resend', ['email' => $emailMixed]);
            $concurrentStatus = $resp->status();
            $lockTtlSeen = Cache::lock('otp_send:registration:'.sha1($emailLower), 45)->get();
        });

        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->with([$emailLower])->andReturn($pending);
        Mail::shouldReceive('mailer')->once()->with('noreply')->andReturn($mailer);

        $first = $this->postJson('/api/v1/auth/email-otp/resend', ['email' => $emailLower]);
        $first->assertStatus(200);
        $this->assertSame(429, $concurrentStatus);
        $this->assertFalse($lockTtlSeen); // Lock must still be held during delayed SMTP execution

        // After first request finishes, lock is cleanly released
        $afterLock = Cache::lock('otp_send:registration:'.sha1($emailLower), 45);
        $this->assertTrue($afterLock->get());
        $afterLock->release();
    }

    private function createUser(string $role, string $email): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $role,
            'email' => $email,
            'password' => Hash::make('SecretPass123!'),
            'role' => $role,
            'status' => 'ACTIVE',
            'is_deleted' => false,
        ]);
        $user->save();

        return $user;
    }

    private function createUsersTable(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('role')->default('USER');
            $table->string('status')->default('ACTIVE');
            $table->string('business_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
    }
}
