<?php

namespace Tests\Feature;

use App\Jobs\SendFcmNotificationJob;
use App\Mail\SubscriptionBillMail;
use App\Mail\SubscriptionEndingMail;
use App\Models\BusinessSubscription;
use App\Models\BusinessSubscriptionLimit;
use App\Models\Plan;
use App\Models\PlanLimit;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\FcmService;
use App\Services\Subscription\SubscriptionNotificationService;
use App\Services\Subscription\SubscriptionUpgradeAdvisorService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InAppAndSubscriptionNotificationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();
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
            $table->unsignedInteger('version')->default(1);
            $table->softDeletes();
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

        Schema::create('user_device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->uuid('user_id');
            $table->string('token')->unique();
            $table->string('platform')->default('android');
            $table->string('device_name')->nullable();
            $table->string('app_version')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('user_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->string('business_id', 100)->nullable()->index();
            $table->string('category', 40)->default('SYSTEM')->index();
            $table->string('type', 80)->default('general')->index();
            $table->string('title', 255);
            $table->text('body');
            $table->string('target_screen', 80)->nullable();
            $table->longText('data')->nullable();
            $table->string('dedupe_key', 160)->nullable()->index();
            $table->timestamp('read_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('visibility')->default('PUBLIC');
            $table->string('entitlement_mode')->default('DURATION');
            $table->string('target_business_id')->nullable();
            $table->integer('price_paise')->default(0);
            $table->string('currency')->default('INR');
            $table->integer('duration_seconds')->default(2592000);
            $table->integer('plan_version')->default(1);
            $table->boolean('requires_payment_verification')->default(true);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('plan_features', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('feature_key');
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_limits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('limit_key');
            $table->integer('limit_value')->nullable();
            $table->string('limit_period')->nullable();
            $table->timestamps();
        });

        Schema::create('business_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('business_id');
            $table->string('active_business_id')->nullable()->unique();
            $table->unsignedBigInteger('plan_id');
            $table->string('plan_code_snapshot');
            $table->string('plan_name_snapshot');
            $table->string('plan_visibility_snapshot')->default('PUBLIC');
            $table->string('entitlement_mode_snapshot')->default('DURATION');
            $table->string('target_business_id_snapshot')->nullable();
            $table->integer('plan_version_snapshot')->default(1);
            $table->integer('price_paise_snapshot')->default(0);
            $table->string('currency_snapshot')->default('INR');
            $table->integer('duration_seconds_snapshot')->default(2592000);
            $table->timestamp('snapshot_locked_at')->nullable();
            $table->string('status');
            $table->integer('queue_sequence')->default(1);
            $table->timestamp('purchased_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('terminated_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('resumed_at')->nullable();
            $table->integer('remaining_seconds_at_pause')->nullable();
            $table->string('paused_by_subscription_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->string('selected_by_actor_type')->nullable();
            $table->string('selected_by_actor_id')->nullable();
            $table->string('switch_reason')->nullable();
            $table->string('terminated_by_subscription_id')->nullable();
            $table->string('source_channel')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('business_subscription_features', function (Blueprint $table): void {
            $table->id();
            $table->uuid('business_subscription_id');
            $table->string('feature_key');
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('business_subscription_limits', function (Blueprint $table): void {
            $table->id();
            $table->uuid('business_subscription_id');
            $table->string('limit_key');
            $table->integer('limit_value')->nullable();
            $table->string('limit_period')->nullable();
            $table->timestamps();
        });

        Schema::create('business_feature_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->string('business_id');
            $table->string('feature_key');
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();
        });

        Schema::create('business_limit_overrides', function (Blueprint $table): void {
            $table->id();
            $table->string('business_id');
            $table->string('limit_key');
            $table->integer('limit_value')->nullable();
            $table->string('limit_period')->nullable();
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();
        });

        Schema::create('business_license_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('business_id');
            $table->uuid('business_subscription_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('subscription_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->string('business_id', 100);
            $table->uuid('business_subscription_id')->nullable();
            $table->uuid('related_subscription_id')->nullable();
            $table->uuid('payment_id')->nullable();
            $table->string('event_type', 64);
            $table->string('actor_type', 24);
            $table->string('actor_id', 64)->nullable();
            $table->string('reason', 255)->nullable();
            $table->json('previous_state')->nullable();
            $table->json('new_state')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->dateTime('created_at');
        });

        Schema::create('invoices', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->string('status')->default('PAID');
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();
        });
    }

    private function createUser(string $id, string $email, string $role = 'USER', ?string $businessId = 'BUS-1'): User
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'name' => ucfirst(explode('@', $email)[0]),
            'email' => $email,
            'phone' => '9876543210',
            'password' => Hash::make('StrongPass123!'),
            'role' => $role,
            'status' => 'ACTIVE',
            'business_id' => $businessId,
            'email_verified_at' => now(),
            'activated_at' => now(),
        ])->save();

        return $user;
    }

    public function test_in_app_notifications_dual_write_ownership_and_read_state(): void
    {
        $owner = $this->createUser('USR-OWNER-1', 'owner1@test.local', 'USER', 'BUS-1');
        $other = $this->createUser('USR-OTHER-1', 'other1@test.local', 'USER', 'BUS-2');

        DB::table('businesses')->insert([
            'id' => 'BUS-1',
            'business_id' => 'BUS-1',
            'owner_uid' => 'USR-OWNER-1',
            'name' => 'Alpha Mart',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
        ]);

        SendFcmNotificationJob::dispatchSync(
            null,
            null,
            'New Sales Invoice Created',
            'Invoice INV-101 created for Walk-in Customer.',
            [
                'target_screen' => 'invoice',
                'type' => 'invoice_created',
                'business_id' => 'BUS-1',
            ],
            'BUS-1'
        );

        $listRes = $this->actingAs($owner, 'sanctum')->getJson('/api/v1/notifications');
        $listRes->assertOk()
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonPath('data.notifications.0.title', 'New Sales Invoice Created')
            ->assertJsonPath('data.notifications.0.category', 'OPERATIONAL')
            ->assertJsonPath('data.notifications.0.target_screen', 'invoice');

        $notifId = (string) $listRes->json('data.notifications.0.id');

        // Another user cannot mark owner's notification read
        $this->actingAs($other, 'sanctum')
            ->postJson("/api/v1/notifications/{$notifId}/read")
            ->assertStatus(404);

        // Owner marks notification read
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/notifications/{$notifId}/read")
            ->assertOk()
            ->assertJsonPath('data.notification.is_read', true);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);
    }

    public function test_superuser_broadcast_and_targeted_feature_notifications_reach_desktop_users(): void
    {
        $superAdmin = $this->createUser('USR-SUPER', 'super@test.local', 'SUPER_ADMIN', null);
        $userA = $this->createUser('USR-A', 'usera@test.local', 'USER', 'BUS-A');
        $userB = $this->createUser('USR-B', 'userb@test.local', 'USER', 'BUS-B');

        // Broadcast feature update to all_users (zero FCM device tokens -> still delivers in-app to everyone!)
        $broadcastRes = $this->actingAs($superAdmin, 'sanctum')->postJson('/api/v1/superuser/notifications/send', [
            'topic' => 'all_users',
            'title' => 'New Feature: Smart Stock Alerts',
            'body' => 'Upcoming automatic WhatsApp reminders & live dashboard alerts!',
            'category' => 'FEATURE',
            'type' => 'upcoming_feature',
            'data' => ['target_screen' => 'whats_new'],
        ]);

        $broadcastRes->assertOk();
        $this->assertGreaterThanOrEqual(3, (int) $broadcastRes->json('data.in_app_saved'));

        $this->actingAs($userA, 'sanctum')->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonPath('data.notifications.0.type', 'upcoming_feature')
            ->assertJsonPath('data.notifications.0.target_screen', 'whats_new');

        $this->actingAs($userB, 'sanctum')->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1);

        // Targeted notification goes only to userA
        $this->actingAs($superAdmin, 'sanctum')->postJson('/api/v1/superuser/notifications/send', [
            'user_id' => 'USR-A',
            'title' => 'Special Upgrade Offer',
            'body' => 'Get 20% off on Pro Plan.',
            'category' => 'SUBSCRIPTION',
            'type' => 'subscription_offer',
            'data' => ['target_screen' => 'subscription'],
        ])->assertOk()
            ->assertJsonPath('data.in_app_saved', 1);

        $this->actingAs($userA, 'sanctum')->getJson('/api/v1/notifications/unread-count')
            ->assertJsonPath('data.unread_count', 2);
        $this->actingAs($userB, 'sanctum')->getJson('/api/v1/notifications/unread-count')
            ->assertJsonPath('data.unread_count', 1);

        // Mark all read for userA
        $this->actingAs($userA, 'sanctum')->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.marked_count', 2);
    }

    public function test_usage_based_upgrade_recommendation_notifies_and_deduplicates(): void
    {
        $owner = $this->createUser('USR-UPG-1', 'upgrade@test.local', 'USER', 'BUS-UPG');
        DB::table('businesses')->insert([
            'id' => 'BUS-UPG',
            'business_id' => 'BUS-UPG',
            'owner_uid' => 'USR-UPG-1',
            'name' => 'Fast Mart',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
        ]);

        $starterPlan = Plan::create([
            'code' => 'STARTER',
            'name' => 'Starter Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 49900,
            'duration_seconds' => 2592000,
            'is_active' => true,
        ]);
        PlanLimit::create([
            'plan_id' => $starterPlan->id,
            'limit_key' => 'max_monthly_bills',
            'limit_value' => 10,
            'limit_period' => 'MONTHLY',
        ]);

        $proPlan = Plan::create([
            'code' => 'PRO',
            'name' => 'Pro Growth Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 99900,
            'duration_seconds' => 2592000,
            'is_active' => true,
        ]);
        PlanLimit::create([
            'plan_id' => $proPlan->id,
            'limit_key' => 'max_monthly_bills',
            'limit_value' => 100,
            'limit_period' => 'MONTHLY',
        ]);

        $nowUtc = CarbonImmutable::now('UTC');
        $sub = new BusinessSubscription([
            'business_id' => 'BUS-UPG',
            'plan_id' => $starterPlan->id,
            'plan_code_snapshot' => 'STARTER',
            'plan_name_snapshot' => 'Starter Plan',
            'plan_visibility_snapshot' => Plan::VISIBILITY_PUBLIC,
            'entitlement_mode_snapshot' => Plan::MODE_DURATION,
            'price_paise_snapshot' => 49900,
            'currency_snapshot' => 'INR',
            'duration_seconds_snapshot' => 2592000,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'queue_sequence' => 1,
            'starts_at' => $nowUtc->subDays(5),
            'expires_at' => $nowUtc->addDays(25),
        ]);
        $sub->syncActiveSlot();
        $sub->save();

        BusinessSubscriptionLimit::create([
            'business_subscription_id' => $sub->id,
            'limit_key' => 'max_monthly_bills',
            'limit_value' => 10,
            'limit_period' => 'MONTHLY',
        ]);

        // Create 8 invoices (80% of 10 limit)
        for ($i = 1; $i <= 8; $i++) {
            DB::table('invoices')->insert([
                'id' => "INV-{$i}",
                'business_id' => 'BUS-UPG',
                'status' => 'PAID',
                'is_deleted' => 0,
                'created_at' => $nowUtc->format('Y-m-d H:i:s'),
                'updated_at' => $nowUtc->format('Y-m-d H:i:s'),
            ]);
        }

        $advisor = app(SubscriptionUpgradeAdvisorService::class);
        $rec1 = $advisor->evaluateAndNotify('BUS-UPG', ['max_monthly_bills'], $nowUtc);
        $this->assertNotNull($rec1);
        $this->assertSame((int) $proPlan->id, $rec1['recommended_plan_id']);

        $notifs = UserNotification::query()->where('user_id', 'USR-UPG-1')->get();
        $this->assertCount(1, $notifs);
        $this->assertSame('plan_upgrade_recommended', $notifs[0]->type);
        $this->assertSame('subscription', $notifs[0]->target_screen);
        $this->assertSame((string) $proPlan->id, (string) ($notifs[0]->data['recommended_plan_id'] ?? ''));

        // Re-running within 24h must deduplicate
        $advisor->evaluateAndNotify('BUS-UPG', ['max_monthly_bills'], $nowUtc);
        $this->assertSame(1, UserNotification::query()->where('user_id', 'USR-UPG-1')->count());
    }

    public function test_subscription_ending_and_expired_send_in_app_and_email_to_owner(): void
    {
        $ownerExpiring = $this->createUser('USR-EXP-1', 'expiring@test.local', 'USER', 'BUS-EXP-1');
        $ownerExpired = $this->createUser('USR-EXP-2', 'expired@test.local', 'USER', 'BUS-EXP-2');

        DB::table('businesses')->insert([
            [
                'id' => 'BUS-EXP-1',
                'business_id' => 'BUS-EXP-1',
                'owner_uid' => 'USR-EXP-1',
                'name' => 'Expiring Store',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
            ],
            [
                'id' => 'BUS-EXP-2',
                'business_id' => 'BUS-EXP-2',
                'owner_uid' => 'USR-EXP-2',
                'name' => 'Expired Store',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
            ],
        ]);

        $plan = Plan::create([
            'code' => 'BASIC',
            'name' => 'Basic Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 29900,
            'duration_seconds' => 2592000,
            'is_active' => true,
        ]);

        $nowUtc = CarbonImmutable::now('UTC');

        $subSoon = new BusinessSubscription([
            'business_id' => 'BUS-EXP-1',
            'plan_id' => $plan->id,
            'plan_code_snapshot' => 'BASIC',
            'plan_name_snapshot' => 'Basic Plan',
            'plan_visibility_snapshot' => Plan::VISIBILITY_PUBLIC,
            'entitlement_mode_snapshot' => Plan::MODE_DURATION,
            'price_paise_snapshot' => 29900,
            'currency_snapshot' => 'INR',
            'duration_seconds_snapshot' => 2592000,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'queue_sequence' => 1,
            'starts_at' => $nowUtc->subDays(28),
            'expires_at' => $nowUtc->addDays(2), // within 3d window
        ]);
        $subSoon->syncActiveSlot();
        $subSoon->save();

        $subEnded = new BusinessSubscription([
            'business_id' => 'BUS-EXP-2',
            'plan_id' => $plan->id,
            'plan_code_snapshot' => 'BASIC',
            'plan_name_snapshot' => 'Basic Plan',
            'plan_visibility_snapshot' => Plan::VISIBILITY_PUBLIC,
            'entitlement_mode_snapshot' => Plan::MODE_DURATION,
            'price_paise_snapshot' => 29900,
            'currency_snapshot' => 'INR',
            'duration_seconds_snapshot' => 2592000,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'queue_sequence' => 1,
            'starts_at' => $nowUtc->subDays(31),
            'expires_at' => $nowUtc->subHour(), // naturally expired
        ]);
        $subEnded->syncActiveSlot();
        $subEnded->save();

        $this->artisan('subscriptions:send-alerts')->assertSuccessful();

        Mail::assertSent(SubscriptionEndingMail::class, fn (SubscriptionEndingMail $mail): bool => $mail->hasTo('expiring@test.local')
            && $mail->statusType === 'expiring_soon'
            && $mail->businessName === 'Expiring Store');

        Mail::assertSent(SubscriptionEndingMail::class, fn (SubscriptionEndingMail $mail): bool => $mail->hasTo('expired@test.local')
            && $mail->statusType === 'expired'
            && $mail->businessName === 'Expired Store');

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => 'USR-EXP-1',
            'type' => 'subscription_expiring',
            'target_screen' => 'subscription',
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => 'USR-EXP-2',
            'type' => 'subscription_expired',
            'target_screen' => 'subscription',
        ]);

        // Expired subscription was transitioned by natural expiry engine
        $subEnded->refresh();
        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $subEnded->status);
    }

    public function test_subscription_activation_sends_bill_email_with_validity_dates_pdf_and_thank_you_once(): void
    {
        $owner = new User;
        $owner->forceFill([
            'id' => 'USR-BILL-1',
            'name' => 'Aman Gupta',
            'email' => 'aman@test.local',
            'password' => Hash::make('Secret@123'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'business_id' => 'BUS-BILL-1',
        ]);
        $owner->save();

        Storage::fake('private');
        $logoPng = file_get_contents(resource_path('assets/nubibill_logo.png'));
        Storage::disk('private')->put('business_logos/BUS-BILL-1_v1.png', $logoPng);

        DB::table('businesses')->insert([
            'id' => 'BUS-BILL-1',
            'business_id' => 'BUS-BILL-1',
            'owner_uid' => 'USR-BILL-1',
            'name' => 'Gupta Traders',
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'payload' => json_encode([
                'fields' => [
                    'name' => ['stringValue' => 'Gupta Traders'],
                    'logoPath' => ['stringValue' => 'business_logos/BUS-BILL-1_v1.png'],
                    'logoVersion' => ['stringValue' => 'v1'],
                ],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan = Plan::query()->create([
            'code' => 'PRO_30D',
            'name' => 'Pro Monthly',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'entitlement_mode' => Plan::MODE_DURATION,
            'price_paise' => 199900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'is_active' => true,
        ]);

        $nowUtc = CarbonImmutable::parse('2026-12-25 10:00:00', 'UTC');
        $sub = new BusinessSubscription([
            'business_id' => 'BUS-BILL-1',
            'plan_id' => $plan->id,
            'plan_code_snapshot' => 'PRO_30D',
            'plan_name_snapshot' => 'Pro Monthly',
            'plan_visibility_snapshot' => Plan::VISIBILITY_PUBLIC,
            'entitlement_mode_snapshot' => Plan::MODE_DURATION,
            'price_paise_snapshot' => 199900,
            'currency_snapshot' => 'INR',
            'duration_seconds_snapshot' => 2592000,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'queue_sequence' => 1,
            'purchased_at' => $nowUtc,
            'activated_at' => $nowUtc,
            'starts_at' => $nowUtc,
            'expires_at' => $nowUtc->addDays(30),
            'source_channel' => BusinessSubscription::SOURCE_ONLINE_CUSTOMER,
        ]);
        $sub->syncActiveSlot();
        $sub->save();

        $service = app(SubscriptionNotificationService::class);
        $service->notifySubscriptionActivated($sub, 'Online payment confirmed');
        // Second trigger (e.g., concurrent webhook + client reconcile) must not duplicate the bill email.
        $service->notifySubscriptionActivated($sub, 'Online payment verified');

        Mail::assertSent(SubscriptionBillMail::class, 1);

        Mail::assertSent(SubscriptionBillMail::class, function (SubscriptionBillMail $mail) use ($sub): bool {
            if (! $mail->hasTo('aman@test.local')) {
                return false;
            }
            $html = $mail->render();
            $this->assertStringContainsString('Thank you for choosing NubiBilling!', $html);
            $this->assertStringContainsString('Thank you for choosing us!', $html);
            $this->assertStringContainsString('25 Dec 2026', $html);
            $this->assertStringContainsString('24 Jan 2027', $html);
            $this->assertStringContainsString('INR 1,999.00', $html);
            $this->assertStringContainsString('data:image/png;base64,', $html);
            $this->assertNotNull($mail->businessLogoDataUri);

            $attachments = $mail->attachments();
            $this->assertCount(1, $attachments);
            $this->assertSame("NubiBilling-Subscription-Bill-{$mail->billNumber}.pdf", $attachments[0]->as);
            $this->assertSame('application/pdf', $attachments[0]->mime);
            $pdfBytes = '';
            $attachments[0]->attachWith(
                static fn () => null,
                static function (\Closure $dataResolver) use (&$pdfBytes): void {
                    $pdfBytes = (string) $dataResolver();
                }
            );
            $this->assertStringStartsWith('%PDF-', $pdfBytes);

            return $mail->subscriptionId === (string) $sub->id;
        });
    }
}
