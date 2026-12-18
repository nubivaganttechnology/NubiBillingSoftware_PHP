<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessFeatureEntitlement;
use App\Models\BusinessLimitOverride;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\User;
use App\Services\Subscription\SubscriptionLifecycleService;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionEnforcementMiddlewareTest extends TestCase
{
    private User $owner;

    private Business $biz;

    private SubscriptionPurchaseService $purchases;

    private SubscriptionLifecycleService $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createErpTables();

        (require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000004_add_signing_active_slot_and_license_idempotency.php'))->up();
        (require database_path('migrations/2026_12_10_000005_create_subscription_gateway_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php'))->up();

        $this->owner = new User;
        $this->owner->forceFill([
            'id' => 'OWNER-ENF',
            'name' => 'Owner Enf',
            'email' => 'ownerenf@example.com',
            'password' => bcrypt('Secret#123'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $this->owner->save();

        $this->biz = new Business;
        $this->biz->forceFill([
            'id' => 'BIZ-ENF',
            'owner_uid' => 'OWNER-ENF',
            'name' => 'Enforcement Store',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['businessId' => 'BIZ-ENF', 'ownerUid' => 'OWNER-ENF'],
        ]);
        $this->biz->save();

        DB::table('outlets')->insert([
            'id' => 'OUT-1',
            'business_id' => 'BIZ-ENF',
            'outlet_id' => 'OUT-1',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['outletId' => 'OUT-1', 'businessId' => 'BIZ-ENF']]),
        ]);

        $this->purchases = app(SubscriptionPurchaseService::class);
        $this->lifecycle = app(SubscriptionLifecycleService::class);
    }

    private function createErpTables(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role', 32)->default('OWNER');
            $table->string('status', 32)->default('ACTIVE');
            $table->boolean('is_active')->default(true);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('owner_uid', 100)->nullable();
            $table->string('name')->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('status', 32)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('business_sub_types', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->json('payload')->nullable();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('document_path')->nullable();
            $table->string('status', 32)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('product_id', 100)->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('status', 32)->default('FINALIZED');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('status', 32)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('storage_locations', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('app_remote_feature_flags', function (Blueprint $table): void {
            $table->id();
            $table->string('feature_key')->unique();
            $table->string('feature_name');
            $table->string('category')->default('MODULE');
            $table->boolean('is_enabled')->default(true);
            $table->string('target_business_id')->nullable();
            $table->string('target_platform')->nullable();
            $table->string('min_app_version')->nullable();
            $table->string('disabled_reason')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('business_settings', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('migration_batches', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100);
            $table->string('outlet_id', 100)->nullable();
            $table->string('source_software', 100);
            $table->string('cutoff_date')->nullable();
            $table->string('date_from')->nullable();
            $table->string('date_to')->nullable();
            $table->string('status', 32)->default('DRAFT');
            $table->string('created_by', 100)->nullable();
            $table->string('approved_by', 100)->nullable();
            $table->timestamps();
        });

        Schema::create('migration_logs', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('batch_id', 100);
            $table->string('business_id', 100);
            $table->string('user_id', 100)->nullable();
            $table->string('action', 64);
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('historical_stock_adjustments', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('batch_id', 100);
            $table->string('business_id', 100);
            $table->timestamps();
        });

        Schema::create('migration_errors', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('batch_id', 100);
            $table->string('business_id', 100);
            $table->timestamps();
        });

        Schema::create('brands', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('measurement_units', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('name', 100)->nullable();
            $table->string('symbol', 32)->nullable();
            $table->string('display_name', 100)->nullable();
            $table->boolean('allow_fractional')->default(true);
            $table->integer('decimal_precision')->default(2);
            $table->string('measurement_dimension', 32)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function test_expired_and_unsubscribed_business_locks_erp_while_keeping_auth_and_renewal_accessible(): void
    {
        Sanctum::actingAs($this->owner);

        // Unsubscribed business -> ERP operational routes locked; businesses/subscriptions remain open
        $this->getJson('/api/v1/products?business_id=BIZ-ENF')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_REQUIRED');

        $this->getJson('/api/v1/businesses')->assertStatus(200);
        $this->getJson('/api/v1/subscriptions/current?business_id=BIZ-ENF')->assertStatus(200);
        $this->getJson('/api/v1/auth/me')->assertStatus(200);

        // Sync commit on unsubscribed business fails closed without altering data
        DB::table('products')->insert([
            'id' => 'PRD-OLD-1',
            'business_id' => 'BIZ-ENF',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['productId' => 'PRD-OLD-1', 'businessId' => 'BIZ-ENF']]),
        ]);

        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-NEW-1',
                    'fields' => ['businessId' => 'BIZ-ENF', 'name' => 'Blocked'],
                ],
            ]],
        ])->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_REQUIRED');

        $this->assertTrue(DB::table('products')->where('id', 'PRD-OLD-1')->where('is_deleted', 0)->exists());
        $this->assertFalse(DB::table('products')->where('id', 'PRD-NEW-1')->exists());

        // Short 60-second plan expires cleanly with zero grace period
        $plan = Plan::create([
            'code' => 'SHORT_60',
            'name' => 'Short',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 1000,
            'currency' => 'INR',
            'duration_seconds' => 60,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);

        $expiredAt = CarbonImmutable::now('UTC')->subSecond();
        $res = $this->purchases->purchasePublicPlan(
            'BIZ-ENF',
            $plan->id,
            'OWNER',
            'OWNER-ENF',
            'PAY_EXPIRED',
            'PAYTM',
            'idem-exp-1',
            $expiredAt->subSeconds(60),
        );

        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $res['subscription']->status);

        // Even 1 second after expiry -> zero grace period!
        $this->getJson('/api/v1/products?business_id=BIZ-ENF')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $res['subscription']->fresh()->status);
        $this->assertTrue(DB::table('products')->where('id', 'PRD-OLD-1')->where('is_deleted', 0)->exists());
    }

    public function test_feature_gating_overrides_kill_switches_and_resource_limits(): void
    {
        $plan = Plan::create([
            'code' => 'BASIC_LIM',
            'name' => 'Basic Limited',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 9900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'inventory.godowns', 'is_enabled' => false]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'reports.gst_tax', 'is_enabled' => true]);

        PlanLimit::create(['plan_id' => $plan->id, 'limit_key' => 'max_outlets', 'limit_value' => 1, 'limit_period' => 'LIFETIME']);
        PlanLimit::create(['plan_id' => $plan->id, 'limit_key' => 'max_products', 'limit_value' => 1, 'limit_period' => 'LIFETIME']);
        PlanLimit::create(['plan_id' => $plan->id, 'limit_key' => 'max_monthly_bills', 'limit_value' => 1, 'limit_period' => 'MONTHLY']);

        $this->purchases->purchasePublicPlan('BIZ-ENF', $plan->id, 'OWNER', 'OWNER-ENF', 'PAY_LIM', 'PAYTM', 'idem-lim-1');

        Sanctum::actingAs($this->owner);

        // Feature disabled in plan -> 403 FEATURE_DISABLED
        $this->getJson('/api/v1/storage/locations?business_id=BIZ-ENF')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FEATURE_DISABLED');

        // SuperUser feature override enables inventory.godowns
        BusinessFeatureEntitlement::create([
            'business_id' => 'BIZ-ENF',
            'feature_key' => 'inventory.godowns',
            'is_enabled' => true,
            'override_reason' => 'Pilot access',
            'updated_by' => 'ADMIN-1',
        ]);

        // Global kill-switch supersedes both plan and per-business override!
        DB::table('app_remote_feature_flags')->insert([
            'feature_key' => 'inventory.godowns',
            'feature_name' => 'Godowns',
            'category' => 'MODULE',
            'is_enabled' => false,
            'disabled_reason' => 'Emergency kill-switch',
        ]);

        $this->getJson('/api/v1/storage/locations?business_id=BIZ-ENF')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FEATURE_DISABLED');

        // Resource limit max_outlets = 1 already reached by OUT-1 -> storeOutlet blocked
        $this->postJson('/api/v1/businesses/BIZ-ENF/outlets', [
            'outletName' => 'Second Outlet',
            'outletTypeId' => 'TYPE-1',
            'contactNumber' => '9876543210',
            'address' => '123 Market Road',
        ])->assertStatus(403)->assertJsonPath('code', 'RESOURCE_LIMIT_EXCEEDED');

        // Resource limit max_products = 1 enforced via SyncController::commit (and existing products kept!)
        DB::table('products')->insert([
            'id' => 'PRD-EXISTING',
            'business_id' => 'BIZ-ENF',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['productId' => 'PRD-EXISTING', 'businessId' => 'BIZ-ENF']]),
        ]);

        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-SECOND',
                    'fields' => ['businessId' => 'BIZ-ENF', 'name' => 'Second Product'],
                ],
            ]],
        ])->assertStatus(403)->assertJsonPath('code', 'RESOURCE_LIMIT_EXCEEDED');

        // Updating existing product is allowed (does not add beyond max_products)
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-EXISTING',
                    'fields' => ['businessId' => 'BIZ-ENF', 'name' => 'Updated Product'],
                ],
            ]],
        ])->assertStatus(200);

        // SuperUser limit override increases max_products to 3
        BusinessLimitOverride::create([
            'business_id' => 'BIZ-ENF',
            'limit_key' => 'max_products',
            'limit_value' => 3,
            'limit_period' => 'LIFETIME',
            'override_reason' => 'Limit bump',
            'updated_by' => 'ADMIN-1',
        ]);

        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-SECOND',
                    'fields' => ['businessId' => 'BIZ-ENF', 'name' => 'Second Product Allowed'],
                ],
            ]],
        ])->assertStatus(200);
        $this->assertTrue(DB::table('products')->where('id', 'PRD-SECOND')->exists());

        // Monthly bill limit = 1 checked with existing invoice in current UTC month
        DB::table('invoices')->insert([
            'id' => 'INV-1',
            'business_id' => 'BIZ-ENF',
            'outlet_id' => 'OUT-1',
            'status' => 'FINALIZED',
            'is_deleted' => 0,
            'payload' => json_encode([]),
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
            'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
        ]);

        $this->postJson('/api/v1/invoices', [
            'business_id' => 'BIZ-ENF',
            'outlet_id' => 'OUT-1',
            'lines' => [['product_name' => 'Item', 'quantity' => 1, 'unit_price_paise' => 100]],
        ])->assertStatus(403)->assertJsonPath('code', 'RESOURCE_LIMIT_EXCEEDED');
    }

    public function test_multi_business_resource_id_routes_and_historical_or_sync_bypass_routes_enforce_actual_business(): void
    {
        // Business B (BIZ-B) belongs to the same owner, but its subscription has expired
        $bizB = new Business;
        $bizB->forceFill([
            'id' => 'BIZ-B',
            'owner_uid' => 'OWNER-ENF',
            'name' => 'Second Store Expired',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['businessId' => 'BIZ-B', 'ownerUid' => 'OWNER-ENF'],
        ]);
        $bizB->save();

        $activePlan = Plan::create([
            'code' => 'MULTI_ACTIVE',
            'name' => 'Multi Active',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 5000,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $activePlan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);

        $shortPlan = Plan::create([
            'code' => 'MULTI_EXP',
            'name' => 'Multi Expired',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 5000,
            'currency' => 'INR',
            'duration_seconds' => 60,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $shortPlan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);

        // BIZ-ENF is default business (first owned) & ACTIVE; BIZ-B is EXPIRED
        $this->purchases->purchasePublicPlan('BIZ-ENF', $activePlan->id, 'OWNER', 'OWNER-ENF', 'PAY_M_A', 'RAZORPAY', 'm-a');
        $this->purchases->purchasePublicPlan(
            'BIZ-B',
            $shortPlan->id,
            'OWNER',
            'OWNER-ENF',
            'PAY_M_B',
            'RAZORPAY',
            'm-b',
            CarbonImmutable::now('UTC')->subSeconds(120)
        );

        DB::table('invoices')->insert([
            'id' => 'INV-B-1',
            'business_id' => 'BIZ-B',
            'outlet_id' => 'OUT-B',
            'status' => 'DUE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['invoiceId' => 'INV-B-1', 'businessId' => 'BIZ-B']]),
        ]);
        DB::table('products')->insert([
            [
                'id' => 'PRD-A-1',
                'business_id' => 'BIZ-ENF',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['productId' => 'PRD-A-1', 'businessId' => 'BIZ-ENF', 'name' => 'Item A']]),
            ],
            [
                'id' => 'PRD-B-1',
                'business_id' => 'BIZ-B',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['productId' => 'PRD-B-1', 'businessId' => 'BIZ-B', 'name' => 'Item B']]),
            ],
        ]);

        Sanctum::actingAs($this->owner);

        // Even with business_id omitted (BIZ-ENF is active default), resource {id} belonging to BIZ-B must be rejected!
        $this->postJson('/api/v1/invoices/INV-B-1/settle', ['cash_paise' => 100])
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->putJson('/api/v1/products/PRD-B-1', ['name' => 'Hijacked'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        // Conflicting explicit business_id must fail closed
        $this->putJson('/api/v1/products/PRD-B-1?business_id=BIZ-ENF', ['name' => 'Mismatch'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN');

        // Ambiguous list route without business_id must require explicit context rather than falling back silently
        $this->getJson('/api/v1/products')
            ->assertStatus(422)
            ->assertJsonPath('code', 'BUSINESS_CONTEXT_REQUIRED');

        // Active Business A resource passes enforcement
        $this->getJson('/api/v1/products/PRD-A-1')->assertStatus(200);

        // Bypass paths must fail closed for expired BIZ-B while keeping data & historical reads available
        $this->postJson('/api/v1/sync/documents/products', [
            'id' => 'PRD-B-BYPASS',
            'fields' => ['businessId' => 'BIZ-B', 'name' => 'Blocked createDocument'],
        ])->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');
        $this->assertFalse(DB::table('products')->where('id', 'PRD-B-BYPASS')->exists());

        // Protected subscription tables cannot be written via sync createDocument
        $this->postJson('/api/v1/sync/documents/business_subscriptions', [
            'id' => 'FAKE-SUB',
            'fields' => ['businessId' => 'BIZ-B', 'status' => 'ACTIVE'],
        ])->assertStatus(403);

        $this->postJson('/api/v1/historical/cutoff-date', [
            'business_id' => 'BIZ-B',
            'cutoff_date' => '2026-01-01',
        ])->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->postJson('/api/v1/historical/batches', [
            'business_id' => 'BIZ-B',
            'source_software' => 'Tally',
        ])->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->postJson('/api/v1/historical/sales', [
            'business_id' => 'BIZ-B',
        ])->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->postJson('/api/v1/historical/purchases', [
            'business_id' => 'BIZ-B',
        ])->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->postJson('/api/v1/historical/opening-stock', [
            'business_id' => 'BIZ-B',
        ])->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->postJson('/api/v1/product-masters', [
            'business_id' => 'BIZ-B',
            'type' => 'BRAND',
            'name' => 'ExpiredBrand',
        ])->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        $this->postJson('/api/v1/category-config/units', [
            'business_id' => 'BIZ-B',
            'name' => 'Box',
            'symbol' => 'BOX',
        ])->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_EXPIRED');

        // Read-only historical views remain available after expiry and existing records remain intact
        $this->getJson('/api/v1/historical/cutoff-date?business_id=BIZ-B')->assertStatus(200);
        $this->getJson('/api/v1/historical/batches?business_id=BIZ-B')->assertStatus(200);
        $this->assertTrue(DB::table('products')->where('id', 'PRD-B-1')->where('is_deleted', 0)->exists());
    }
}
