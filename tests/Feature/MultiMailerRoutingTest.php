<?php

namespace Tests\Feature;

use App\Mail\ComplaintTicketRaisedMail;
use App\Mail\SendOtpMail;
use App\Mail\SubscriptionBillMail;
use App\Mail\SubscriptionEndingMail;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class MultiMailerRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();
        Queue::fake();

        config([
            'mail.mailers.noreply.from' => ['address' => 'noreply@testdomain.in', 'name' => 'NubiBilling NoReply'],
            'mail.mailers.info.from' => ['address' => 'info@testdomain.in', 'name' => 'NubiBilling Billing'],
            'mail.mailers.support.from' => ['address' => 'support@testdomain.in', 'name' => 'NubiBilling Support'],
        ]);
    }

    public function test_role_mailers_exist_in_mail_config(): void
    {
        $mailers = config('mail.mailers', []);

        $this->assertArrayHasKey('noreply', $mailers);
        $this->assertArrayHasKey('info', $mailers);
        $this->assertArrayHasKey('support', $mailers);
    }

    public function test_mailables_use_their_role_specific_from_and_reply_to_addresses(): void
    {
        $otpMail = new SendOtpMail('123456', 'REGISTRATION', 5);
        $this->assertTrue($otpMail->hasFrom('noreply@testdomain.in', 'NubiBilling NoReply'));

        $billMail = new SubscriptionBillMail(
            recipientName: 'Owner',
            businessName: 'Acme Traders',
            planName: 'Pro Monthly',
            billNumber: 'SUB-1234567890',
            amountFormatted: 'INR 999.00',
            purchasedAtFormatted: '26 Dec 2026, 09:30 AM IST',
            validFromFormatted: '26 Dec 2026, 09:30 AM IST',
            validUntilFormatted: '25 Jan 2027, 09:30 AM IST',
            statusLabel: 'Active',
            paymentReference: 'PAY-123',
            gatewayLabel: 'Razorpay',
            sourceLabel: 'Self-Service',
            subscriptionId: 'sub-1',
        );
        $this->assertTrue($billMail->hasFrom('info@testdomain.in', 'NubiBilling Billing'));

        $endingMail = new SubscriptionEndingMail(
            recipientName: 'Owner',
            businessName: 'Acme Traders',
            planName: 'Pro Monthly',
            statusType: 'expiring_soon',
            expiresAtFormatted: '28 Dec 2026, 09:30 AM IST',
            daysRemaining: 2,
        );
        $this->assertTrue($endingMail->hasFrom('info@testdomain.in', 'NubiBilling Billing'));

        $ticketMail = new ComplaintTicketRaisedMail(
            complaintCode: 'CMP-01001',
            subjectLine: 'Invoice PDF issue',
            category: 'BILLING',
            priority: 'HIGH',
            reporterName: 'Aarav Patel',
        );
        $this->assertTrue($ticketMail->hasFrom('support@testdomain.in', 'NubiBilling Support'));
        $this->assertTrue($ticketMail->hasReplyTo('support@testdomain.in', 'NubiBilling Support'));
        $ticketMail->assertSeeInHtml('CMP-01001');
        $ticketMail->assertSeeInHtml('Invoice PDF issue');
    }

    public function test_complaint_submission_sends_ticket_raised_email_to_reporter_even_if_superuser_alerts_disabled(): void
    {
        $this->createComplaintTables();

        config([
            'security.notifications.superuser_complaint_alert_enabled' => false,
        ]);

        $reporter = $this->createReporter();
        $token = $reporter->createToken('app-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/complaints', [
                'subject' => 'GST summary mismatch',
                'description' => 'Monthly GST summary differs by 1 rupee.',
                'category' => 'REPORTS',
                'priority' => 'MEDIUM',
                'business_id' => 'biz-1',
                'business_name' => 'Acme Traders',
            ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $complaintCode = (string) $response->json('data.complaint_code');
        $this->assertNotSame('', $complaintCode);

        Mail::assertSent(ComplaintTicketRaisedMail::class, function (ComplaintTicketRaisedMail $mail) use ($complaintCode): bool {
            return $mail->hasTo('aarav@acmetraders.com')
                && $mail->hasFrom('support@testdomain.in')
                && $mail->hasReplyTo('support@testdomain.in')
                && $mail->complaintCode === $complaintCode
                && $mail->subjectLine === 'GST summary mismatch';
        });
    }

    public function test_complaint_submission_still_succeeds_if_support_mailer_throws(): void
    {
        $this->createComplaintTables();

        config([
            'security.notifications.superuser_complaint_alert_enabled' => false,
        ]);

        $reporter = $this->createReporter();
        $token = $reporter->createToken('app-token')->plainTextToken;

        Log::spy();

        $pendingMail = Mockery::mock();
        $pendingMail->shouldReceive('send')
            ->once()
            ->with(Mockery::type(ComplaintTicketRaisedMail::class))
            ->andThrow(new RuntimeException('Support SMTP unavailable'));

        $supportMailer = Mockery::mock();
        $supportMailer->shouldReceive('to')
            ->once()
            ->with('aarav@acmetraders.com')
            ->andReturn($pendingMail);

        Mail::shouldReceive('mailer')
            ->once()
            ->with('support')
            ->andReturn($supportMailer);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/complaints', [
                'subject' => 'Sync timeout',
                'description' => 'Sync timed out on slow network.',
                'business_id' => 'biz-1',
                'business_name' => 'Acme Traders',
            ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('user_complaints', [
            'subject' => 'Sync timeout',
        ]);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_auth_otp_endpoints_send_via_noreply_mailer(): void
    {
        $this->createComplaintTables();
        Schema::create('email_otps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('purpose', 50);
            $table->string('code_hash');
            $table->timestamp('expires_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $user = $this->createReporter();

        $resendPending = Mockery::mock();
        $resendPending->shouldReceive('send')
            ->once()
            ->with(Mockery::on(fn ($mail): bool => $mail instanceof SendOtpMail
                && $mail->purpose === 'REGISTRATION'
                && $mail->hasFrom('noreply@testdomain.in', 'NubiBilling NoReply')));

        $forgotPending = Mockery::mock();
        $forgotPending->shouldReceive('send')
            ->once()
            ->with(Mockery::on(fn ($mail): bool => $mail instanceof SendOtpMail
                && $mail->purpose === 'FORGOT_PASSWORD'
                && $mail->hasFrom('noreply@testdomain.in', 'NubiBilling NoReply')));

        $noreplyMailer = Mockery::mock();
        $noreplyMailer->shouldReceive('to')
            ->twice()
            ->with($user->email)
            ->andReturn($resendPending, $forgotPending);

        Mail::shouldReceive('mailer')
            ->twice()
            ->with('noreply')
            ->andReturn($noreplyMailer);

        $this->postJson('/api/v1/auth/email-otp/resend', [
            'email' => $user->email,
        ])->assertStatus(200);

        $this->postJson('/api/v1/auth/forgot-password/send-otp', [
            'email' => $user->email,
        ])->assertStatus(200);
    }

    private function createComplaintTables(): void
    {
        Schema::dropAllTables();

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
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->softDeletes();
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
    }

    private function createReporter(): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Aarav Patel',
            'email' => 'aarav@acmetraders.com',
            'phone' => '9876501234',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'USER',
            'status' => 'ACTIVE',
            'business_id' => 'biz-1',
            'email_verified_at' => now(),
            'activated_at' => now(),
            'is_deleted' => false,
        ]);
        $user->save();

        DB::table('businesses')->insert([
            'id' => 'biz-1',
            'business_id' => 'biz-1',
            'owner_uid' => (string) $user->id,
            'name' => 'Acme Traders',
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'payload' => json_encode(['fields' => ['businessId' => 'biz-1', 'ownerUid' => (string) $user->id]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
