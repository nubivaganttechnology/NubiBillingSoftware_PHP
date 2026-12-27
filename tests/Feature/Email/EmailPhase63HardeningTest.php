<?php

namespace Tests\Feature\Email;

use App\Mail\ComplaintTicketRaisedMail;
use App\Mail\SendOtpMail;
use App\Models\EmailDeliveryEvent;
use App\Models\EmailImapProcessedMessage;
use App\Models\EmailMessage;
use App\Models\EmailOtp;
use App\Models\EmailRecipient;
use App\Models\User;
use App\Services\Email\BounceCorrelationService;
use App\Services\Email\Contracts\ImapClientInterface;
use App\Services\Email\EmailManagerService;
use App\Services\Email\EmailSentArchiveService;
use App\Services\Email\MimeDsnParser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class EmailPhase63HardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Storage::fake('private');
        Mail::fake();
        Queue::fake();
        Schema::dropAllTables();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('role')->default('USER');
            $table->string('status')->default('INACTIVE');
            $table->string('business_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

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

        $migration = require database_path('migrations/2026_12_27_000001_create_email_monitoring_tables.php');
        $migration->up();

        config([
            'mail.monitoring.enabled' => true,
            'mail.monitoring.sent_archive_enabled' => true,
            'mail.monitoring.bounce_monitor_enabled' => true,
            'mail.monitoring.auto_retry_enabled' => false,
            'mail.monitoring.fcm_alerts_enabled' => false,
            'mail.monitoring.message_id_domain' => 'test.example',
            'mail.monitoring.imap.trusted_authserv_ids' => ['mx.trusted.test'],
            'mail.mailers.info.from' => ['address' => 'info@test.example', 'name' => 'Info'],
            'mail.mailers.support.from' => ['address' => 'support@test.example', 'name' => 'Support'],
            'mail.mailers.noreply.from' => ['address' => 'noreply@test.example', 'name' => 'NoReply'],
            'mail.monitoring.mailboxes.info.imap_host' => 'mail.test.example',
            'mail.monitoring.mailboxes.info.imap_username' => 'info@test.example',
            'mail.monitoring.mailboxes.info.imap_password' => 'secret-pw',
        ]);
    }

    public function test_smtp_accept_followed_by_event_db_failure_never_reclassifies_as_failed_or_resends(): void
    {
        Log::spy();

        // Simulate confirmed SentMessage where post-accept event recording fails because DB table vanished
        $sentMessage = Mockery::mock(\Illuminate\Mail\SentMessage::class);
        $sentMessage->shouldReceive('getMessageId')->andReturn('nb-postaccept@test.example');
        $sentMessage->shouldReceive('getOriginalMessage')->andReturn(new \Symfony\Component\Mime\RawMessage('From: support@test.example'));

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->once()->andReturnUsing(function () use ($sentMessage) {
            Schema::drop('email_delivery_events');

            return $sentMessage;
        });
        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->andReturn($pending);
        Mail::shouldReceive('mailer')->once()->with('support')->andReturn($mailer);

        $res = app(EmailManagerService::class)->send(
            'support',
            'cust@test.example',
            new ComplaintTicketRaisedMail('CMP-1', 'S', 'GEN', 'LOW', 'C'),
            ['category' => 'COMPLAINT_ACK']
        );

        // SMTP already accepted -> MUST stay SMTP_ACCEPTED, never fail, never retry, never fabricate 250
        $this->assertTrue($res['accepted']);
        $this->assertSame(EmailMessage::SMTP_ACCEPTED, $res['outcome']);
        $msg = EmailMessage::query()->findOrFail($res['email_message_id']);
        $this->assertSame(EmailMessage::SMTP_ACCEPTED, $msg->smtp_status);
        $this->assertNull($msg->smtp_response_code);
        $this->assertFalse($msg->is_retry_eligible);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_non_fake_null_mail_result_is_treated_as_ambiguous_never_retried_or_fabricated_250(): void
    {
        $pending = Mockery::mock();
        $pending->shouldReceive('send')->once()->andReturn(null);
        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->andReturn($pending);
        Mail::shouldReceive('mailer')->once()->with('support')->andReturn($mailer);

        $res = app(EmailManagerService::class)->send(
            'support',
            'cust@test.example',
            new ComplaintTicketRaisedMail('CMP-2', 'S', 'GEN', 'LOW', 'C'),
            ['category' => 'COMPLAINT_ACK']
        );

        $this->assertFalse($res['accepted']);
        $this->assertSame(EmailMessage::SMTP_AMBIGUOUS, $res['outcome']);
        $msg = EmailMessage::query()->findOrFail($res['email_message_id']);
        $this->assertSame(EmailMessage::SMTP_AMBIGUOUS, $msg->smtp_status);
        $this->assertNull($msg->smtp_response_code);
        $this->assertFalse($msg->is_retry_eligible);
    }

    public function test_smtp_accept_with_oversized_spool_keeps_smtp_accepted_and_does_not_queue_archive(): void
    {
        config(['mail.monitoring.imap.max_archive_bytes' => 65536]);

        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-spoolfail-001',
            'message_id' => 'nb-spoolfail-001@test.example',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_PENDING,
        ]);

        $ref = new \ReflectionMethod(EmailManagerService::class, 'stageSentArchive');
        $ref->invoke(app(EmailManagerService::class), $msg, str_repeat('A', 70000));

        $msg->refresh();
        $this->assertSame(EmailMessage::SMTP_ACCEPTED, $msg->smtp_status);
        $this->assertSame(EmailMessage::ARCHIVE_FAILED, $msg->archive_status);
        $this->assertNull($msg->archive_spool_path);
        Queue::assertNothingPushed();
    }

    public function test_atomic_idempotency_constraint_prevents_duplicate_smtp_submission(): void
    {
        $key = 'sub_bill:biz-1:abc';
        $first = app(EmailManagerService::class)->send(
            'info',
            'owner@test.example',
            new ComplaintTicketRaisedMail('CMP-1', 'S', 'GEN', 'LOW', 'Owner'),
            ['category' => 'SUBSCRIPTION_BILL', 'idempotency_key' => $key]
        );
        $second = app(EmailManagerService::class)->send(
            'info',
            'owner@test.example',
            new ComplaintTicketRaisedMail('CMP-1', 'S', 'GEN', 'LOW', 'Owner'),
            ['category' => 'SUBSCRIPTION_BILL', 'idempotency_key' => $key]
        );

        $this->assertTrue($first['accepted']);
        $this->assertTrue($second['duplicate_skipped']);
        $this->assertSame($first['email_message_id'], $second['email_message_id']);
        $this->assertSame(1, EmailMessage::query()->where('idempotency_key', $key)->count());
        Mail::assertSent(ComplaintTicketRaisedMail::class, 1);
    }

    public function test_recover_stale_submitting_marks_ambiguous_never_retries(): void
    {
        $stale = EmailMessage::query()->create([
            'tracking_id' => 'nb-stale-001',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_SUBMITTING,
            'overall_delivery_status' => EmailMessage::DELIVERY_PENDING,
            'archive_status' => EmailMessage::ARCHIVE_NOT_APPLICABLE,
            'smtp_submitted_at' => CarbonImmutable::now('UTC')->subMinutes(10),
        ]);

        $count = app(EmailManagerService::class)->recoverStaleSubmitting(180);
        $this->assertSame(1, $count);
        $stale->refresh();
        $this->assertSame(EmailMessage::SMTP_AMBIGUOUS, $stale->smtp_status);
        $this->assertFalse($stale->is_retry_eligible);
        $this->assertNull($stale->payload_encrypted);
    }

    public function test_cross_mailbox_and_unstructured_dsn_never_mutate_authoritative_status(): void
    {
        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-crossmb-001',
            'message_id' => 'nb-crossmb-001@test.example',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
        ]);

        $recipient = EmailRecipient::query()->create([
            'email_message_id' => $msg->id,
            'recipient_type' => 'TO',
            'email' => 'owner@test.example',
            'email_sha256' => hash('sha256', 'owner@test.example'),
            'delivery_status' => EmailRecipient::STATUS_SMTP_ACCEPTED,
        ]);

        $correlator = app(BounceCorrelationService::class);

        // 1. Cross-mailbox (arrived in support inbox for info message) -> rejected
        $cross = $correlator->correlateAndApply('support', 1, 1, [
            'is_dsn' => true,
            'is_structured_dsn' => true,
            'classification' => 'DSN_PERMANENT',
            'inbound_message_id' => 'cross@mx',
            'original_message_id' => 'nb-crossmb-001@test.example',
            'tracking_id' => 'nb-crossmb-001',
            'auth_status' => MimeDsnParser::AUTH_TRUSTED_PASS,
            'reports' => [[
                'action' => 'failed',
                'status' => '5.1.1',
                'final_recipient' => 'owner@test.example',
                'original_recipient' => null,
                'remote_mta' => 'mx',
                'diagnostic_code' => '550 unknown',
                'severity' => 'PERMANENT',
            ]],
        ], 'INBOX');
        $this->assertSame(EmailImapProcessedMessage::CORR_AMBIGUOUS, $cross['correlation_status']);
        $this->assertSame(EmailRecipient::STATUS_SMTP_ACCEPTED, $recipient->fresh()->delivery_status);

        // 2. Unstructured plain-text fallback -> UNVERIFIED (no status mutation)
        $unstruct = $correlator->correlateAndApply('info', 1, 2, [
            'is_dsn' => true,
            'is_structured_dsn' => false,
            'classification' => 'DSN_PERMANENT',
            'inbound_message_id' => 'plain@mx',
            'original_message_id' => 'nb-crossmb-001@test.example',
            'tracking_id' => 'nb-crossmb-001',
            'auth_status' => MimeDsnParser::AUTH_TRUSTED_PASS,
            'reports' => [[
                'action' => 'failed',
                'status' => '5.1.1',
                'final_recipient' => 'owner@test.example',
                'original_recipient' => null,
                'remote_mta' => null,
                'diagnostic_code' => 'plain text bounce',
                'severity' => 'PERMANENT',
            ]],
        ], 'INBOX');
        $this->assertSame(EmailImapProcessedMessage::CORR_UNVERIFIED, $unstruct['correlation_status']);
        $this->assertSame(EmailRecipient::STATUS_SMTP_ACCEPTED, $recipient->fresh()->delivery_status);
    }

    public function test_out_of_order_dsn_never_downgrades_delivered_or_updates_timestamp_on_duplicate(): void
    {
        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-order-001',
            'message_id' => 'nb-order-001@test.example',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
        ]);

        $recipient = EmailRecipient::query()->create([
            'email_message_id' => $msg->id,
            'recipient_type' => 'TO',
            'email' => 'order@test.example',
            'email_sha256' => hash('sha256', 'order@test.example'),
            'delivery_status' => EmailRecipient::STATUS_SMTP_ACCEPTED,
        ]);

        $correlator = app(BounceCorrelationService::class);
        $deliveredPayload = [
            'is_dsn' => true,
            'is_structured_dsn' => true,
            'classification' => 'DSN_DELIVERED',
            'inbound_message_id' => 'deliv@mx',
            'original_message_id' => 'nb-order-001@test.example',
            'tracking_id' => 'nb-order-001',
            'auth_status' => MimeDsnParser::AUTH_TRUSTED_PASS,
            'reports' => [[
                'action' => 'delivered',
                'status' => '2.0.0',
                'final_recipient' => 'order@test.example',
                'original_recipient' => null,
                'remote_mta' => 'mx',
                'diagnostic_code' => 'delivered',
                'severity' => 'DELIVERED',
            ]],
        ];

        $correlator->correlateAndApply('info', 10, 1, $deliveredPayload, 'INBOX');
        $firstTimestamp = $recipient->fresh()->last_event_at?->toIso8601String();
        $this->assertSame(EmailRecipient::STATUS_DELIVERED, $recipient->fresh()->delivery_status);

        // Duplicate delivery report does NOT mutate timestamp
        sleep(1);
        $correlator->correlateAndApply('info', 10, 2, $deliveredPayload, 'INBOX');
        $this->assertSame($firstTimestamp, $recipient->fresh()->last_event_at?->toIso8601String());

        // Stale delayed DSN does NOT downgrade DELIVERED
        $delayedPayload = $deliveredPayload;
        $delayedPayload['inbound_message_id'] = 'stale-delay@mx';
        $delayedPayload['classification'] = 'DSN_DELAYED';
        $delayedPayload['reports'][0]['action'] = 'delayed';
        $delayedPayload['reports'][0]['status'] = '4.4.1';
        $delayedPayload['reports'][0]['severity'] = 'DELAYED';
        $correlator->correlateAndApply('info', 10, 3, $delayedPayload, 'INBOX');
        $this->assertSame(EmailRecipient::STATUS_DELIVERED, $recipient->fresh()->delivery_status);
    }

    public function test_manual_retry_cannot_bypass_safety_invariants_and_expired_payload_is_purged(): void
    {
        $manager = app(EmailManagerService::class);
        $payload = Crypt::encryptString(json_encode([
            'v' => 1,
            'mailable' => ComplaintTicketRaisedMail::class,
            'args' => [
                'complaintCode' => 'CMP-1',
                'subjectLine' => 'S',
                'category' => 'GEN',
                'priority' => 'LOW',
                'reporterName' => 'User',
            ],
            'to' => ['u@test.example'],
            'cc' => [],
            'bcc' => [],
        ]));

        // Enable manual retry explicitly for this safety-invariant test
        config(['mail.monitoring.manual_retry_enabled' => true]);
        // DEAD_LETTER cannot be bypassed manually
        $dead = EmailMessage::query()->create([
            'tracking_id' => 'nb-dead-001',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_DEAD_LETTER,
            'overall_delivery_status' => EmailMessage::DELIVERY_FAILED_AT_SUBMIT,
            'archive_status' => EmailMessage::ARCHIVE_NOT_APPLICABLE,
            'attempt_count' => 3,
            'max_attempts' => 3,
            'payload_encrypted' => $payload,
        ]);
        $this->assertSame('BLOCKED_STATUS', $manager->retryMessage($dead, true)['outcome']);

        // Expired retry payload is purged and refused
        $expired = EmailMessage::query()->create([
            'tracking_id' => 'nb-exp-001',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_TEMP_FAILED,
            'overall_delivery_status' => EmailMessage::DELIVERY_FAILED_AT_SUBMIT,
            'archive_status' => EmailMessage::ARCHIVE_NOT_APPLICABLE,
            'attempt_count' => 1,
            'max_attempts' => 3,
            'payload_encrypted' => $payload,
        ]);
        DB::table('email_messages')->where('id', $expired->id)->update([
            'created_at' => CarbonImmutable::now('UTC')->subHours(100)->format('Y-m-d H:i:s'),
        ]);
        $this->assertSame('RETRY_PAYLOAD_EXPIRED', $manager->retryMessage($expired->fresh(), true)['outcome']);
        $this->assertNull($expired->fresh()->payload_encrypted);
    }

    public function test_imap_ambiguous_append_blocks_duplicate_append_and_preserves_smtp_accepted(): void
    {
        $spool = 'email-archive/amb-1.eml.enc';
        Storage::disk('private')->put($spool, Crypt::encryptString("From: info@test.example\r\n\r\nHello"));

        $msg = EmailMessage::query()->create([
            'id' => 'amb-1',
            'tracking_id' => 'nb-archamb-001',
            'message_id' => 'nb-archamb-001@test.example',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_PENDING,
            'archive_spool_path' => $spool,
        ]);

        $imap = Mockery::mock(ImapClientInterface::class);
        $imap->shouldReceive('connect')->once();
        $imap->shouldReceive('appendRawMessage')->once()->andThrow(new \App\Services\Email\Imap\ImapOperationException(
            'APPEND interrupted after transfer',
            \App\Services\Email\Imap\ImapOperationException::STAGE_APPEND_IN_FLIGHT,
            true,
            false
        ));
        $imap->shouldReceive('close')->once();
        $this->app->instance(ImapClientInterface::class, $imap);

        $archiver = app(EmailSentArchiveService::class);
        $this->assertFalse($archiver->archiveMessage($msg));
        $msg->refresh();
        $this->assertSame(EmailMessage::ARCHIVE_AMBIGUOUS, $msg->archive_status);
        $this->assertSame(EmailMessage::SMTP_ACCEPTED, $msg->smtp_status);

        // Second call MUST NOT attempt another APPEND
        $this->assertFalse($archiver->archiveMessage($msg));
    }

    public function test_out_of_order_otp_resend_does_not_invalidate_newer_otp(): void
    {
        $email = 'gen@test.example';
        $oldOtp = EmailOtp::create([
            'email' => $email,
            'purpose' => EmailOtp::PURPOSE_REGISTRATION,
            'code_hash' => Hash::make('111111'),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'created_at' => now()->subSeconds(120),
        ]);

        $sentMessage = Mockery::mock(\Illuminate\Mail\SentMessage::class);
        $sentMessage->shouldReceive('getMessageId')->andReturn('nb-gen@test.example');
        $sentMessage->shouldReceive('getOriginalMessage')->andReturn(new \Symfony\Component\Mime\RawMessage('From: noreply@test.example'));

        $newerOtp = null;
        $pending = Mockery::mock();
        $pending->shouldReceive('send')->once()->andReturnUsing(function () use ($email, &$newerOtp, $sentMessage) {
            // Simulate a newer OTP created concurrently before the first resend finishes
            $newerOtp = EmailOtp::create([
                'email' => $email,
                'purpose' => EmailOtp::PURPOSE_REGISTRATION,
                'code_hash' => Hash::make('999999'),
                'expires_at' => now()->addMinutes(5),
                'attempts' => 0,
                'created_at' => now()->addSecond(),
            ]);

            return $sentMessage;
        });

        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->with([$email])->andReturn($pending);
        Mail::shouldReceive('mailer')->once()->with('noreply')->andReturn($mailer);

        $this->postJson('/api/v1/auth/email-otp/resend', ['email' => $email])->assertStatus(200);

        $this->assertNotNull($oldOtp->fresh()->consumed_at);
        $this->assertNull($newerOtp->fresh()->consumed_at); // Newer OTP generation MUST stay active!
    }

    public function test_raw_smtp_exception_is_not_leaked_in_auth_controller_logs(): void
    {
        Log::spy();
        $email = 'noleak@test.example';

        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->andThrow(new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('535 AUTH secretPasswordXYZ OTP=987654', 535));
        Mail::shouldReceive('mailer')->once()->with('noreply')->andReturn($mailer);

        $this->postJson('/api/v1/auth/email-otp/resend', ['email' => $email])->assertStatus(500);

        Log::shouldNotHaveReceived('error', fn (string $msg, array $ctx = []): bool => str_contains($msg, 'secretPasswordXYZ') || str_contains(json_encode($ctx), 'secretPasswordXYZ') || str_contains($msg, '987654'));
    }

    public function test_all_feature_flags_disabled_bypasses_monitoring_cleanly(): void
    {
        config([
            'mail.monitoring.enabled' => false,
            'mail.monitoring.sent_archive_enabled' => false,
            'mail.monitoring.bounce_monitor_enabled' => false,
            'mail.monitoring.auto_retry_enabled' => false,
            'mail.monitoring.fcm_alerts_enabled' => false,
        ]);

        $res = app(EmailManagerService::class)->send(
            'noreply',
            'u@test.example',
            new SendOtpMail('123456', 'REGISTRATION', 5),
            ['category' => 'OTP_REGISTRATION']
        );

        $this->assertTrue($res['accepted']);
        $this->assertNull($res['email_message_id']);
        $this->assertSame(0, EmailMessage::query()->count());
        Mail::assertSent(SendOtpMail::class, 1);
    }

    public function test_otp_ambiguous_delivery_preserves_both_otps_even_when_monitoring_disabled(): void
    {
        config(['mail.monitoring.enabled' => false]);
        $email = 'ambig-otp@test.example';
        $oldOtp = EmailOtp::create([
            'email' => $email,
            'purpose' => EmailOtp::PURPOSE_REGISTRATION,
            'code_hash' => Hash::make('111222'),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'created_at' => now()->subSeconds(120),
        ]);

        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->andThrow(new RuntimeException('Connection closed unexpectedly while reading from socket after DATA'));
        Mail::shouldReceive('mailer')->once()->with('noreply')->andReturn($mailer);

        $this->postJson('/api/v1/auth/email-otp/resend', ['email' => $email])->assertStatus(200);

        // Both old OTP and newly generated OTP remain valid (neither deleted nor invalidated)
        $this->assertSame(2, EmailOtp::query()->where('email', $email)->count());
        $this->assertNull($oldOtp->fresh()->consumed_at);
        $this->assertSame(0, EmailOtp::query()->where('email', $email)->whereNotNull('consumed_at')->count());
    }

    public function test_stale_archiving_recovery_and_post_append_db_failure_never_repeat_append(): void
    {
        $spool = 'email-archive/stale-arch.eml.enc';
        Storage::disk('private')->put($spool, Crypt::encryptString("From: info@test.example\r\n\r\nHi"));

        $stale = EmailMessage::query()->create([
            'id' => 'stale-arch',
            'tracking_id' => 'nb-stalearch-001',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVING,
            'archive_spool_path' => $spool,
        ]);
        DB::table('email_messages')->where('id', $stale->id)->update([
            'updated_at' => CarbonImmutable::now('UTC')->subMinutes(10)->format('Y-m-d H:i:s'),
        ]);

        $recovered = app(EmailSentArchiveService::class)->recoverStaleArchiving(180);
        $this->assertSame(1, $recovered);
        $this->assertSame(EmailMessage::ARCHIVE_AMBIGUOUS, $stale->fresh()->archive_status);

        // Post-APPEND DB/event failure must return true and NEVER flip status back to FAILED
        $msg2 = EmailMessage::query()->create([
            'id' => 'post-append-1',
            'tracking_id' => 'nb-postappend-001',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_PENDING,
            'archive_spool_path' => $spool,
        ]);

        $imap = Mockery::mock(ImapClientInterface::class);
        $imap->shouldReceive('connect')->once();
        $imap->shouldReceive('appendRawMessage')->once()->andReturnUsing(function (): array {
            Schema::drop('email_delivery_events');

            return ['appended' => true, 'uid_validity' => 1, 'uid' => 7];
        });
        $imap->shouldReceive('close')->once();
        $this->app->instance(ImapClientInterface::class, $imap);

        Log::spy();
        $this->assertTrue(app(EmailSentArchiveService::class)->archiveMessage($msg2));
        $this->assertSame(EmailMessage::ARCHIVE_ARCHIVED, $msg2->fresh()->archive_status);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_imap_sync_uses_exclusive_mailbox_lock_and_halts_cursor_on_temp_fetch_error(): void
    {
        // 1. Holding per-mailbox lock blocks ALL modes including --mode=bounces
        $lock = Cache::lock('email_imap_sync:info', 300);
        $this->assertTrue($lock->get());
        $skipped = app(\App\Services\Email\ImapSyncService::class)->syncMailbox('info', 'bounces');
        $this->assertSame(0, $skipped['scanned']);
        $lock->release();

        // 2. Temporary fetch error halts cursor advance and does NOT mark UID skipped
        $imap = Mockery::mock(ImapClientInterface::class);
        $imap->shouldReceive('connect')->once();
        $imap->shouldReceive('select')->with('INBOX')->once()->andReturn(['uid_validity' => 50, 'uid_next' => 20, 'exists' => 2]);
        $imap->shouldReceive('searchSinceUid')->with(1)->once()->andReturn([10, 11]);
        $imap->shouldReceive('fetchRawMessage')->with(10, Mockery::any())->once()->andThrow(
            new \App\Services\Email\Imap\ImapOperationException('Temporary socket read timeout', \App\Services\Email\Imap\ImapOperationException::STAGE_FETCH, false, true)
        );
        $imap->shouldNotReceive('fetchRawMessage')->with(11, Mockery::any());
        $imap->shouldReceive('close')->once();
        $this->app->instance(ImapClientInterface::class, $imap);

        $res = app(\App\Services\Email\ImapSyncService::class)->syncMailbox('info', 'bounces');
        $this->assertCount(1, $res['errors']);
        $this->assertSame(0, EmailImapProcessedMessage::query()->where('uid', 10)->count());
        $this->assertSame(0, \App\Models\EmailMailbox::query()->where('key', 'info')->value('inbox_last_uid'));
    }

    public function test_default_trusted_authserv_ids_is_empty_and_rejects_generic_pass(): void
    {
        $cfg = require config_path('mail.php');
        // Fresh default config without EMAIL_TRUSTED_AUTHSERV_IDS must remain empty (fail closed)
        if (env('EMAIL_TRUSTED_AUTHSERV_IDS', '') === '') {
            $this->assertSame([], $cfg['monitoring']['imap']['trusted_authserv_ids']);
        }

        config(['mail.monitoring.imap.trusted_authserv_ids' => []]);
        $raw = implode("\r\n", [
            'Authentication-Results: some.external.mx; spf=pass; dkim=pass; dmarc=pass',
            'From: MAILER-DAEMON@some.external.mx',
            'Subject: Delivery Status Notification (Failure)',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="G1"',
            '',
            '--G1',
            'Content-Type: message/delivery-status',
            '',
            'Final-Recipient: rfc822; u@test.example',
            'Action: failed',
            'Status: 5.1.1',
            '',
            '--G1--',
        ]);
        $parsed = (new MimeDsnParser)->parse($raw);
        $this->assertSame(MimeDsnParser::AUTH_UNVERIFIED, $parsed['auth_status']);
    }
}
