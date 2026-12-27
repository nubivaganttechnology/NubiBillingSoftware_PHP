<?php

namespace Tests\Feature;

use App\Jobs\SendFcmNotificationJob;
use App\Mail\NewOwnerApprovalAlertMail;
use App\Models\EmailOtp;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SuperUserRegistrationAlertTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();
        Queue::fake();
        Storage::fake('private');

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
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->uuid('activated_by')->nullable();
            $table->string('accepted_terms_version', 50)->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->string('created_by', 64)->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->rememberToken();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('email_otps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('purpose')->default('REGISTRATION');
            $table->string('code_hash');
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        config([
            'security.notifications.superuser_registration_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => [],
        ]);
    }

    private function createApplicant(array $overrides = []): User
    {
        $user = new User;
        $user->forceFill(array_merge([
            'name' => 'Priya Sharma',
            'email' => 'priya@example.com',
            'phone' => '9876543210',
            'password' => Hash::make('ApplicantPass123!'),
            'role' => 'USER',
            'status' => 'INACTIVE',
            'email_verified_at' => null,
            'is_deleted' => false,
        ], $overrides));
        $user->save();

        return $user;
    }

    private function createOtp(string $email, string $otp = '654321'): EmailOtp
    {
        return EmailOtp::create([
            'email' => $email,
            'purpose' => EmailOtp::PURPOSE_REGISTRATION,
            'code_hash' => Hash::make($otp),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'created_at' => now(),
        ]);
    }

    public function test_verify_otp_for_newly_registered_inactive_user_sends_alert_to_configured_emails(): void
    {
        config([
            'security.notifications.superuser_registration_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => [
                'alerts-one@nubibilling.com',
                'alerts-two@nubibilling.com',
            ],
        ]);

        // Even if an active admin exists in DB, configured emails take precedence
        $admin = new User;
        $admin->forceFill([
            'name' => 'DB Admin',
            'email' => 'db-admin@nubibilling.com',
            'phone' => '9999999991',
            'password' => Hash::make('AdminPass123!'),
            'role' => 'ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
        ]);
        $admin->save();

        $applicant = $this->createApplicant();
        $this->createOtp($applicant->email, '839204');

        $response = $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $applicant->email,
            'otp' => '839204',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $applicant->refresh();
        $this->assertNotNull($applicant->email_verified_at);

        Mail::assertSent(NewOwnerApprovalAlertMail::class, 1);
        Mail::assertSent(NewOwnerApprovalAlertMail::class, function (NewOwnerApprovalAlertMail $mail): bool {
            $mail->assertSeeInHtml('Priya Sharma');
            $mail->assertSeeInHtml('priya@example.com');
            $mail->assertSeeInHtml('9876543210');
            $mail->assertSeeInHtml('NubiSuperUser');
            $mail->assertDontSeeInHtml('839204');
            $mail->assertDontSeeInHtml('ApplicantPass123!');

            return $mail->hasTo('alerts-one@nubibilling.com')
                && $mail->hasTo('alerts-two@nubibilling.com')
                && ! $mail->hasTo('db-admin@nubibilling.com')
                && $mail->applicantName === 'Priya Sharma'
                && $mail->applicantEmail === 'priya@example.com'
                && $mail->applicantPhone === '9876543210';
        });

        Queue::assertPushed(SendFcmNotificationJob::class, function (SendFcmNotificationJob $job) use ($admin, $applicant): bool {
            return in_array((string) $admin->id, $job->userIds ?? [], true)
                && ($job->data['type'] ?? null) === 'new_owner_registration'
                && ($job->data['target_screen'] ?? null) === 'owner_approvals'
                && ($job->data['applicant_email'] ?? null) === $applicant->email;
        });
    }

    public function test_verify_otp_falls_back_to_active_superuser_and_admin_users_when_configured_list_is_empty(): void
    {
        config([
            'security.notifications.superuser_registration_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => [],
        ]);

        $eligibleRoles = [
            ['role' => 'SUPER_ADMIN', 'email' => 'superadmin@nubibilling.com', 'status' => 'ACTIVE'],
            ['role' => 'SUPER_USER', 'email' => 'superuser@nubibilling.com', 'status' => 'ACTIVE'],
            ['role' => 'ADMIN', 'email' => 'admin@nubibilling.com', 'status' => 'ACTIVE'],
            ['role' => 'ADMIN', 'email' => 'inactive-admin@nubibilling.com', 'status' => 'INACTIVE'],
            ['role' => 'USER', 'email' => 'regular-owner@nubibilling.com', 'status' => 'ACTIVE'],
            ['role' => 'STAFF', 'email' => 'staff@nubibilling.com', 'status' => 'ACTIVE'],
            ['role' => 'ADMIN', 'email' => 'invalid-email', 'status' => 'ACTIVE'],
        ];

        foreach ($eligibleRoles as $index => $attrs) {
            $u = new User;
            $u->forceFill([
                'name' => 'User '.$index,
                'email' => $attrs['email'],
                'phone' => '980000000'.$index,
                'password' => Hash::make('SecretPass123!'),
                'role' => $attrs['role'],
                'status' => $attrs['status'],
                'email_verified_at' => now(),
                'is_deleted' => false,
            ]);
            $u->save();
        }

        // Deleted admin must be excluded
        $deletedAdmin = new User;
        $deletedAdmin->forceFill([
            'name' => 'Deleted Admin',
            'email' => 'deleted-admin@nubibilling.com',
            'phone' => '9800000099',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'SUPER_ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'is_deleted' => true,
        ]);
        $deletedAdmin->save();

        $applicant = $this->createApplicant([
            'name' => 'Rohan Verma',
            'email' => 'rohan@example.com',
            'phone' => '9876543219',
        ]);
        $this->createOtp($applicant->email, '112233');

        $response = $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $applicant->email,
            'otp' => '112233',
        ]);

        $response->assertStatus(200);

        Mail::assertSent(NewOwnerApprovalAlertMail::class, 1);
        Mail::assertSent(NewOwnerApprovalAlertMail::class, function (NewOwnerApprovalAlertMail $mail): bool {
            return $mail->hasTo('superadmin@nubibilling.com')
                && $mail->hasTo('superuser@nubibilling.com')
                && $mail->hasTo('admin@nubibilling.com')
                && ! $mail->hasTo('inactive-admin@nubibilling.com')
                && ! $mail->hasTo('regular-owner@nubibilling.com')
                && ! $mail->hasTo('staff@nubibilling.com')
                && ! $mail->hasTo('deleted-admin@nubibilling.com');
        });
    }

    public function test_already_verified_or_duplicate_verification_does_not_send_duplicate_alert(): void
    {
        config([
            'security.notifications.superuser_registration_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => ['alerts@nubibilling.com'],
        ]);

        $applicant = $this->createApplicant();
        $this->createOtp($applicant->email, '123456');

        // First verification triggers alert once
        $first = $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $applicant->email,
            'otp' => '123456',
        ]);
        $first->assertStatus(200);
        Mail::assertSent(NewOwnerApprovalAlertMail::class, 1);

        // Re-submitting the consumed OTP returns 422 and sends no additional alert
        $repeat = $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $applicant->email,
            'otp' => '123456',
        ]);
        $repeat->assertStatus(422);
        Mail::assertSent(NewOwnerApprovalAlertMail::class, 1);

        // Verifying a new OTP when user is already email-verified sends no duplicate alert
        $this->createOtp($applicant->email, '778899');
        $secondValid = $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $applicant->email,
            'otp' => '778899',
        ]);
        $secondValid->assertStatus(200);
        Mail::assertSent(NewOwnerApprovalAlertMail::class, 1);
    }

    public function test_active_user_or_disabled_setting_does_not_send_alert(): void
    {
        config([
            'security.notifications.superuser_registration_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => ['alerts@nubibilling.com'],
        ]);

        $activeUser = $this->createApplicant([
            'email' => 'active@example.com',
            'status' => 'ACTIVE',
            'email_verified_at' => null,
        ]);
        $this->createOtp($activeUser->email, '222333');

        $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $activeUser->email,
            'otp' => '222333',
        ])->assertStatus(200);

        Mail::assertNotSent(NewOwnerApprovalAlertMail::class);

        // Disabled alert setting
        config(['security.notifications.superuser_registration_alert_enabled' => false]);
        $inactiveUser = $this->createApplicant([
            'email' => 'disabled-alert@example.com',
            'status' => 'INACTIVE',
            'email_verified_at' => null,
        ]);
        $this->createOtp($inactiveUser->email, '444555');

        $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $inactiveUser->email,
            'otp' => '444555',
        ])->assertStatus(200);

        Mail::assertNotSent(NewOwnerApprovalAlertMail::class);
    }

    public function test_smtp_failure_on_admin_alert_logs_warning_and_returns_http_200(): void
    {
        config([
            'security.notifications.superuser_registration_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => ['alerts@nubibilling.com'],
        ]);

        $applicant = $this->createApplicant([
            'email' => 'smtpfail@example.com',
        ]);
        $otp = $this->createOtp($applicant->email, '998877');

        Log::spy();

        $pendingMail = Mockery::mock();
        $pendingMail->shouldReceive('send')
            ->once()
            ->with(Mockery::type(NewOwnerApprovalAlertMail::class))
            ->andThrow(new RuntimeException('SMTP connection refused'));

        $infoMailer = Mockery::mock();
        $infoMailer->shouldReceive('to')
            ->once()
            ->with(['alerts@nubibilling.com'])
            ->andReturn($pendingMail);

        Mail::shouldReceive('mailer')
            ->once()
            ->with('info')
            ->andReturn($infoMailer);

        $response = $this->postJson('/api/v1/auth/email-otp/verify', [
            'email' => $applicant->email,
            'otp' => '998877',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $applicant->refresh();
        $otp->refresh();
        $this->assertNotNull($applicant->email_verified_at);
        $this->assertNotNull($otp->consumed_at);

        Log::shouldHaveReceived('warning')->once();
    }
}
