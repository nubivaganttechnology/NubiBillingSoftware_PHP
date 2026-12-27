<?php

namespace Tests\Feature\Email;

use App\Mail\ComplaintTicketRaisedMail;
use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use App\Models\EmailOtp;
use App\Models\TermsAndCondition;
use App\Models\User;
use App\Models\UserDocument;
use App\Services\Email\Contracts\ImapClientInterface;
use App\Services\Email\EmailManagerService;
use App\Services\Email\EmailSentArchiveService;
use App\Services\Email\Imap\ImapOperationException;
use App\Services\Email\ImapSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\TestCase;

class Phase64ReleaseAcceptanceTest extends TestCase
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
            $table->text('address')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('password');
            $table->string('role')->default('USER');
            $table->string('status')->default('INACTIVE');
            $table->string('business_id')->nullable();
            $table->string('accepted_terms_version')->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('user_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('type', 30);
            $table->string('file_path');
            $table->string('status', 30)->default('PENDING');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('tokenable_type');
            $table->string('tokenable_id');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('terms_and_conditions', function (Blueprint $table): void {
            $table->id();
            $table->string('version')->unique();
            $table->string('title');
            $table->longText('content');
            $table->string('status', 30)->default('PUBLISHED');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('app_remote_feature_flags', function (Blueprint $table): void {
            $table->id();
            $table->string('feature_key')->unique();
            $table->boolean('is_enabled')->default(true);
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
            'mail.monitoring.manual_retry_enabled' => false,
            'mail.monitoring.fcm_alerts_enabled' => false,
            'mail.monitoring.message_id_domain' => 'test.example',
            'mail.mailers.info.from' => ['address' => 'info@test.example', 'name' => 'Info'],
            'mail.mailers.noreply.from' => ['address' => 'noreply@test.example', 'name' => 'NoReply'],
            'mail.monitoring.mailboxes.info.imap_host' => 'mail.test.example',
            'mail.monitoring.mailboxes.info.imap_username' => 'info@test.example',
            'mail.monitoring.mailboxes.info.imap_password' => 'secret-pw',
            'security.turnstile.enabled' => false,
            'security.notifications.superuser_registration_alert_enabled' => false,
        ]);
    }

    public function test_previous_unexpired_registration_otp_stays_usable_after_ambiguous_resend_and_invalidates_siblings(): void
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Riya',
            'email' => 'riya@test.example',
            'password' => Hash::make('OldPass123!'),
            'role' => 'USER',
            'status' => 'INACTIVE',
        ])->save();

        $oldOtp = EmailOtp::create([
            'email' => $user->email,
            'purpose' => EmailOtp::PURPOSE_REGISTRATION,
            'code_hash' => Hash::make('222333'),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 2,
            'created_at' => now()->subSeconds(120),
        ]);

        // Ambiguous resend leaves both OTPs unconsumed
        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->andThrow(new TransportException('Connection closed unexpectedly after DATA'));
        Mail::shouldReceive('mailer')->once()->with('noreply')->andReturn($mailer);

        $this->postJson('/api/v1/auth/email-otp/resend', ['email' => $user->email])->assertStatus(200);
        $this->assertSame(2, EmailOtp::where('email', $user->email)->whereNull('consumed_at')->count());

        // Previous delivered unexpired OTP ('222333') MUST succeed and atomically invalidate sibling OTP
        $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $user->email,
            'otp' => '222333',
        ])->assertStatus(200);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame(0, EmailOtp::where('email', $user->email)->whereNull('consumed_at')->count());
        $this->assertNotNull($oldOtp->fresh()->consumed_at);
    }

    public function test_effective_brute_force_limit_locks_across_multiple_unconsumed_otps(): void
    {
        $email = 'bruteforce@test.example';
        EmailOtp::create([
            'email' => $email,
            'purpose' => EmailOtp::PURPOSE_REGISTRATION,
            'code_hash' => Hash::make('111111'),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 3,
            'created_at' => now()->subSeconds(90),
        ]);
        EmailOtp::create([
            'email' => $email,
            'purpose' => EmailOtp::PURPOSE_REGISTRATION,
            'code_hash' => Hash::make('222222'),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 2,
            'created_at' => now()->subSeconds(10),
        ]);

        // Combined attempts = 5 -> locked immediately even though neither row alone has 5
        $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $email,
            'otp' => '111111',
        ])->assertStatus(422)->assertJson(['code' => 'OTP_LOCKED']);
    }

    public function test_previous_unexpired_password_reset_otp_stays_usable_after_ambiguous_resend(): void
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Dev',
            'email' => 'dev@test.example',
            'password' => Hash::make('InitialPass123!'),
            'role' => 'USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
        ])->save();

        EmailOtp::create([
            'email' => $user->email,
            'purpose' => EmailOtp::PURPOSE_FORGOT_PASSWORD,
            'code_hash' => Hash::make('654321'),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'created_at' => now()->subSeconds(120),
        ]);

        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->andThrow(new RuntimeException('Unknown opaque failure'));
        Mail::shouldReceive('mailer')->once()->with('noreply')->andReturn($mailer);

        $this->postJson('/api/v1/auth/forgot-password/send-otp', ['email' => $user->email])->assertStatus(200);
        $this->assertSame(2, EmailOtp::where('email', $user->email)->whereNull('consumed_at')->count());

        $this->postJson('/api/v1/auth/forgot-password/reset', [
            'email' => $user->email,
            'otp' => '654321',
            'password' => 'BrandNewPass987!',
        ])->assertStatus(200);

        $this->assertSame(0, EmailOtp::where('email', $user->email)->whereNull('consumed_at')->count());
        $this->assertTrue(Hash::check('BrandNewPass987!', $user->fresh()->password));
    }

    public function test_registration_compensation_preserves_account_and_kyc_when_sibling_otp_exists(): void
    {
        \Illuminate\Support\Facades\DB::table('app_remote_feature_flags')->insert([
            'feature_key' => 'registration',
            'is_enabled' => true,
        ]);
        TermsAndCondition::create([
            'version' => '1.0',
            'title' => 'Terms',
            'content' => 'Terms body',
            'status' => TermsAndCondition::STATUS_PUBLISHED,
            'published_at' => now()->subDay(),
        ]);

        $email = 'race-reg@test.example';
        $mailer = Mockery::mock();
        $mailer->shouldReceive('to')->once()->andReturnUsing(function () use ($email): never {
            // Simulate a concurrent registration OTP generation progressing before initial SMTP fails definitively
            EmailOtp::create([
                'email' => $email,
                'purpose' => EmailOtp::PURPOSE_REGISTRATION,
                'code_hash' => Hash::make('999888'),
                'expires_at' => now()->addMinutes(5),
                'attempts' => 0,
                'created_at' => now()->addSecond(),
            ]);
            throw new UnexpectedResponseException('550 5.1.1 Mailbox unavailable', 550);
        });
        Mail::shouldReceive('mailer')->once()->with('noreply')->andReturn($mailer);

        $resp = $this->post('/api/v1/auth/register', [
            'name' => 'Race User',
            'email' => $email,
            'phone' => '9876543210',
            'address' => '123 Street',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'terms_accepted' => true,
            'terms_version' => '1.0',
            'pan_file' => UploadedFile::fake()->image('pan.jpg'),
            'voter_file' => UploadedFile::fake()->image('voter.jpg'),
        ], ['Accept' => 'application/json']);

        $resp->assertStatus(500);
        $this->assertDatabaseHas('users', ['email' => $email]);
        $this->assertSame(2, UserDocument::count());
        $this->assertSame(2, EmailOtp::where('email', $email)->count());
        $this->assertNotEmpty(Storage::disk('private')->allFiles('documents'));
    }

    public function test_imap_search_failure_does_not_report_ok_or_advance_cursor(): void
    {
        $imap = Mockery::mock(ImapClientInterface::class);
        $imap->shouldReceive('connect')->once();
        $imap->shouldReceive('select')->with('INBOX')->once()->andReturn(['uid_validity' => 77, 'uid_next' => 5, 'exists' => 1]);
        $imap->shouldReceive('searchSinceUid')->with(1)->once()->andThrow(
            new ImapOperationException('IMAP UID SEARCH failed.', ImapOperationException::STAGE_SEARCH, false, true)
        );
        $imap->shouldReceive('close')->once();
        $this->app->instance(ImapClientInterface::class, $imap);

        $res = app(ImapSyncService::class)->syncMailbox('info', 'bounces');
        $this->assertCount(1, $res['errors']);
        $mb = EmailMailbox::where('key', 'info')->firstOrFail();
        $this->assertSame('FAILED', $mb->last_sync_status);
        $this->assertSame(0, $mb->inbox_last_uid);
    }

    public function test_stale_archive_failure_cannot_overwrite_newer_terminal_state(): void
    {
        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-term-001',
            'mailbox_key' => 'info',
            'category' => 'SUBSCRIPTION_BILL',
            'mailable_class' => ComplaintTicketRaisedMail::class,
            'subject' => 'Bill',
            'from_address' => 'info@test.example',
            'smtp_status' => EmailMessage::SMTP_ACCEPTED,
            'overall_delivery_status' => EmailMessage::DELIVERY_SMTP_ACCEPTED,
            'archive_status' => EmailMessage::ARCHIVE_ARCHIVED,
            'archive_attempt_count' => 1,
        ]);

        $ref = new \ReflectionMethod(EmailSentArchiveService::class, 'recordArchiveFailure');
        $ref->invoke(app(EmailSentArchiveService::class), $msg, 'stale failure');

        $this->assertSame(EmailMessage::ARCHIVE_ARCHIVED, $msg->fresh()->archive_status);
    }

    public function test_all_rollout_flags_default_disabled_and_manual_retry_is_blocked(): void
    {
        $freshCfg = require config_path('mail.php');
        foreach (['enabled', 'sent_archive_enabled', 'bounce_monitor_enabled', 'auto_retry_enabled', 'manual_retry_enabled', 'fcm_alerts_enabled'] as $flag) {
            if (env('EMAIL_'.strtoupper($flag), '') === '') {
                $this->assertFalse($freshCfg['monitoring'][$flag], "Flag {$flag} must default to false");
            }
        }
        if (env('EMAIL_TRUSTED_AUTHSERV_IDS', '') === '') {
            $this->assertSame([], $freshCfg['monitoring']['imap']['trusted_authserv_ids']);
        }

        $msg = EmailMessage::query()->create([
            'tracking_id' => 'nb-manblock-001',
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
        ]);

        $res = app(EmailManagerService::class)->retryMessage($msg, true);
        $this->assertFalse($res['accepted']);
        $this->assertSame('MANUAL_RETRY_DISABLED', $res['outcome']);
    }
}
