<?php

namespace Tests\Feature;

use App\Jobs\SendFcmNotificationJob;
use App\Mail\NewComplaintAlertMail;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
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

class SuperUserComplaintAlertTest extends TestCase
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
            $table->string('status')->default('ACTIVE');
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

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('owner_uid')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('user_complaints', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('complaint_code', 50)->unique();
            $table->string('business_id', 255)->nullable();
            $table->string('business_name', 255)->nullable();
            $table->string('outlet_id', 255)->nullable();
            $table->string('outlet_name', 255)->nullable();
            $table->string('user_id', 255)->nullable();
            $table->string('user_name', 255)->nullable();
            $table->string('user_email', 255)->nullable();
            $table->string('user_phone', 50)->nullable();
            $table->string('subject', 255);
            $table->string('category', 100)->default('GENERAL');
            $table->string('priority', 50)->default('MEDIUM');
            $table->text('description');
            $table->string('page_name', 255)->nullable();
            $table->string('device_platform', 100)->nullable();
            $table->string('app_version', 100)->nullable();
            $table->text('error_summary')->nullable();
            $table->text('error_details')->nullable();
            $table->json('system_logs')->nullable();
            $table->string('attachment_url', 1000)->nullable();
            $table->string('attachment_name', 255)->nullable();
            $table->longText('attachment_data')->nullable();
            $table->string('status', 50)->default('SUBMITTED');
            $table->text('admin_notes')->nullable();
            $table->text('resolution_summary')->nullable();
            $table->json('timeline')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        config([
            'security.notifications.superuser_complaint_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => [],
            'security.notifications.support_alert_email' => 'support@nubibillerp.nubivagant.in',
            'mail.mailers.support.from' => [
                'address' => 'support@nubibillerp.nubivagant.in',
                'name' => 'NubiBilling Support',
            ],
        ]);
    }

    private function createReporter(string $businessId = 'biz-zara-1', string $businessName = 'Zara Enterprise'): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Aarav Patel',
            'email' => 'aarav@zaraenterprise.com',
            'phone' => '9876501234',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'USER',
            'status' => 'ACTIVE',
            'business_id' => $businessId,
            'email_verified_at' => now(),
            'activated_at' => now(),
            'is_deleted' => false,
        ]);
        $user->save();

        DB::table('businesses')->insert([
            'id' => $businessId,
            'business_id' => $businessId,
            'owner_uid' => (string) $user->id,
            'name' => $businessName,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'payload' => json_encode(['fields' => ['businessId' => $businessId, 'ownerUid' => (string) $user->id]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    public function test_raising_complaint_sends_email_to_configured_alerts_and_dispatches_fcm(): void
    {
        config([
            'security.notifications.superuser_complaint_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => ['support-alerts@nubibilling.com'],
        ]);

        $superUser = new User;
        $superUser->forceFill([
            'name' => 'Platform SuperUser',
            'email' => 'super@nubibilling.com',
            'phone' => '9999999990',
            'password' => Hash::make('SuperPass123!'),
            'role' => 'SUPER_USER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'is_deleted' => false,
        ]);
        $superUser->save();

        $reporter = $this->createReporter();
        $token = $reporter->createToken('app-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/complaints', [
                'subject' => 'Thermal printer stops mid-invoice',
                'description' => 'Printer disconnects after printing two receipts in POS billing.',
                'category' => 'PRINTER_HARDWARE',
                'priority' => 'HIGH',
                'business_id' => 'biz-zara-1',
                'business_name' => 'Zara Enterprise',
                'device_platform' => 'windows',
                'app_version' => '1.0.3.0',
                'page_name' => 'POS Billing',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseHas('user_complaints', [
            'business_name' => 'Zara Enterprise',
            'subject' => 'Thermal printer stops mid-invoice',
            'priority' => 'HIGH',
        ]);

        Mail::assertSent(NewComplaintAlertMail::class, 1);
        Mail::assertSent(NewComplaintAlertMail::class, function (NewComplaintAlertMail $mail): bool {
            $mail->assertSeeInHtml('CMP-01001');
            $mail->assertSeeInHtml('Zara Enterprise');
            $mail->assertSeeInHtml('Thermal printer stops mid-invoice');
            $mail->assertSeeInHtml('Aarav Patel');
            $mail->assertSeeInHtml('aarav@zaraenterprise.com');
            $mail->assertSeeInHtml('NubiSuperUser');
            $mail->assertDontSeeInHtml('SecretPass123!');

            return $mail->hasTo('support@nubibillerp.nubivagant.in')
                && $mail->hasTo('support-alerts@nubibilling.com')
                && ! $mail->hasTo('super@nubibilling.com')
                && $mail->hasFrom('support@nubibillerp.nubivagant.in', 'NubiBilling Support')
                && $mail->hasReplyTo('aarav@zaraenterprise.com', 'Aarav Patel')
                && $mail->priority === 'HIGH'
                && $mail->businessName === 'Zara Enterprise';
        });

        Queue::assertPushed(SendFcmNotificationJob::class, function (SendFcmNotificationJob $job) use ($superUser): bool {
            return in_array((string) $superUser->id, $job->userIds ?? [], true)
                && ($job->data['type'] ?? null) === 'new_complaint'
                && ($job->data['complaint_code'] ?? null) === 'CMP-01001'
                && ($job->data['business_name'] ?? null) === 'Zara Enterprise';
        });
    }

    public function test_raising_complaint_falls_back_to_active_admin_and_superuser_emails(): void
    {
        config([
            'security.notifications.superuser_complaint_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => [],
            'security.notifications.support_alert_email' => 'support@nubibillerp.nubivagant.in',
            'mail.mailers.support.from' => [
                'address' => 'support@nubibillerp.nubivagant.in',
                'name' => 'NubiBilling Support',
            ],
        ]);

        foreach ([
            ['role' => 'SUPER_ADMIN', 'email' => 'sa@nubibilling.com', 'status' => 'ACTIVE'],
            ['role' => 'ADMIN', 'email' => 'admin@nubibilling.com', 'status' => 'ACTIVE'],
            ['role' => 'ADMIN', 'email' => 'inactive@nubibilling.com', 'status' => 'INACTIVE'],
            ['role' => 'STAFF', 'email' => 'staff@nubibilling.com', 'status' => 'ACTIVE'],
        ] as $idx => $attrs) {
            $u = new User;
            $u->forceFill([
                'name' => 'Admin '.$idx,
                'email' => $attrs['email'],
                'phone' => '980000010'.$idx,
                'password' => Hash::make('AdminPass123!'),
                'role' => $attrs['role'],
                'status' => $attrs['status'],
                'email_verified_at' => now(),
                'is_deleted' => false,
            ]);
            $u->save();
        }

        $reporter = $this->createReporter('biz-main-1', 'NubiBill Software Main');
        $token = $reporter->createToken('app-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/complaints', [
                'subject' => 'GST invoice export mismatch',
                'description' => 'IGST rounding differs on PDF export.',
                'business_id' => 'biz-main-1',
                'business_name' => 'NubiBill Software Main',
            ])
            ->assertStatus(200);

        Mail::assertSent(NewComplaintAlertMail::class, 1);
        Mail::assertSent(NewComplaintAlertMail::class, function (NewComplaintAlertMail $mail): bool {
            return $mail->hasTo('support@nubibillerp.nubivagant.in')
                && $mail->hasTo('sa@nubibilling.com')
                && $mail->hasTo('admin@nubibilling.com')
                && ! $mail->hasTo('inactive@nubibilling.com')
                && ! $mail->hasTo('staff@nubibilling.com')
                && $mail->hasFrom('support@nubibillerp.nubivagant.in')
                && $mail->hasReplyTo('aarav@zaraenterprise.com')
                && $mail->businessName === 'NubiBill Software Main';
        });
    }

    public function test_smtp_failure_on_complaint_alert_logs_warning_and_still_saves_complaint(): void
    {
        config([
            'security.notifications.superuser_complaint_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => ['alerts@nubibilling.com'],
        ]);

        $reporter = $this->createReporter();
        $token = $reporter->createToken('app-token')->plainTextToken;

        Log::spy();

        $pendingMail = Mockery::mock();
        $pendingMail->shouldReceive('send')
            ->once()
            ->with(Mockery::type(NewComplaintAlertMail::class))
            ->andThrow(new RuntimeException('SMTP timeout'));

        $supportPendingMail = Mockery::mock();
        $supportPendingMail->shouldReceive('send')
            ->once()
            ->with(Mockery::type(\App\Mail\ComplaintTicketRaisedMail::class));

        $supportMailer = Mockery::mock();
        $supportMailer->shouldReceive('to')
            ->once()
            ->with(['support@nubibillerp.nubivagant.in', 'alerts@nubibilling.com'])
            ->andReturn($pendingMail);
        $supportMailer->shouldReceive('to')
            ->once()
            ->with($reporter->email)
            ->andReturn($supportPendingMail);

        Mail::shouldReceive('mailer')
            ->twice()
            ->with('support')
            ->andReturn($supportMailer);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/complaints', [
                'subject' => 'Sync stuck at 50%',
                'description' => 'Cloud sync stalls on invoices.',
                'business_id' => 'biz-zara-1',
                'business_name' => 'Zara Enterprise',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseHas('user_complaints', [
            'subject' => 'Sync stuck at 50%',
        ]);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_disabled_complaint_alert_setting_suppresses_email_and_push(): void
    {
        config([
            'security.notifications.superuser_complaint_alert_enabled' => false,
            'security.notifications.superuser_alert_emails' => ['alerts@nubibilling.com'],
        ]);

        $reporter = $this->createReporter();
        $token = $reporter->createToken('app-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/complaints', [
                'subject' => 'Minor UI alignment issue',
                'description' => 'Button clipped on 1366x768 screen.',
                'business_id' => 'biz-zara-1',
                'business_name' => 'Zara Enterprise',
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('user_complaints', [
            'subject' => 'Minor UI alignment issue',
        ]);

        Mail::assertNotSent(NewComplaintAlertMail::class);
        Queue::assertNotPushed(SendFcmNotificationJob::class);
    }

    public function test_raising_complaint_still_emails_support_mailbox_when_no_admin_users_or_alert_emails_configured(): void
    {
        config([
            'security.notifications.superuser_complaint_alert_enabled' => true,
            'security.notifications.superuser_alert_emails' => [],
            'security.notifications.support_alert_email' => 'support@nubibillerp.nubivagant.in',
        ]);

        $reporter = $this->createReporter();
        $token = $reporter->createToken('app-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/complaints', [
                'subject' => 'Cannot generate e-way bill',
                'description' => 'E-way bill button stays disabled.',
                'business_id' => 'biz-zara-1',
                'business_name' => 'Zara Enterprise',
            ])
            ->assertStatus(200);

        Mail::assertSent(NewComplaintAlertMail::class, 1);
        Mail::assertSent(NewComplaintAlertMail::class, function (NewComplaintAlertMail $mail): bool {
            return $mail->hasTo('support@nubibillerp.nubivagant.in')
                && $mail->hasFrom('support@nubibillerp.nubivagant.in')
                && $mail->hasReplyTo('aarav@zaraenterprise.com', 'Aarav Patel');
        });
    }
}
