<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Middleware\EnsureSubscriptionEntitlement;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\ProductFieldDefinition;
use App\Models\User;
use App\Services\Subscription\SubscriptionLimitEnforcer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CentralDisableSafeDeleteTest extends TestCase
{
    private User $superAdmin;

    private User $ordinaryAdmin;

    private User $owner;

    private Business $biz;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role', 32)->default('OWNER');
            $table->string('status', 32)->default('ACTIVE');
            $table->string('business_id', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('payload')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('owner_uid', 100)->nullable()->index();
            $table->string('business_id', 100)->nullable();
            $table->string('name')->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('status', 32)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_10_23_031755_create_personal_access_tokens_table.php'))->up();
        (require database_path('migrations/2026_11_01_110000_create_core_business_and_inventory_tables.php'))->up();
        Schema::table('units', function (Blueprint $table): void {
            foreach (['name', 'display_name', 'symbol', 'code', 'measurement_dimension'] as $col) {
                if (! Schema::hasColumn('units', $col)) {
                    $table->string($col)->nullable();
                }
            }
            if (! Schema::hasColumn('units', 'allow_fractional')) {
                $table->boolean('allow_fractional')->default(false);
            }
            if (! Schema::hasColumn('units', 'decimal_precision')) {
                $table->integer('decimal_precision')->default(0);
            }
        });
        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'master_product_id')) {
                $table->string('master_product_id', 100)->nullable();
            }
        });

        (require database_path('migrations/2026_11_29_000001_create_master_data_management_tables.php'))->up();
        (require database_path('migrations/2026_11_29_000003_create_product_variants_units_and_templates_tables.php'))->up();
        (require database_path('migrations/2026_11_30_232104_create_business_subtype_masters_table.php'))->up();
        (require database_path('migrations/2026_11_30_232106_add_business_sub_type_id_to_businesses_table.php'))->up();
        (require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php'))->up();
        (require database_path('migrations/2026_12_14_000011_create_product_field_definitions_tables.php'))->up();
        (require database_path('migrations/2026_12_20_000012_add_subcategory_to_product_field_definitions_tables.php'))->up();

        Schema::create('invoice_items', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('product_id', 100)->nullable();
            $table->string('variant_id', 100)->nullable();
            $table->string('unit_id', 64)->nullable();
            $table->decimal('conversion_factor', 16, 6)->default(1.0);
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('return_items', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('product_id', 100)->nullable();
            $table->string('variant_id', 100)->nullable();
            $table->string('unit_id', 64)->nullable();
            $table->decimal('conversion_factor', 16, 6)->default(1.0);
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        $this->superAdmin = $this->makeUser('SU-SAFE-1', 'Super Admin', 'su-safe@example.test', 'SUPER_ADMIN');
        $this->ordinaryAdmin = $this->makeUser('ADM-SAFE-1', 'Ordinary Admin', 'adm-safe@example.test', 'ADMIN');
        $this->owner = $this->makeUser('OWN-SAFE-1', 'Shop Owner', 'owner-safe@example.test', 'OWNER', 'BIZ-SAFE-1');

        $biz = new Business;
        $biz->forceFill([
            'id' => 'BIZ-SAFE-1',
            'owner_uid' => 'OWN-SAFE-1',
            'business_id' => 'BIZ-SAFE-1',
            'name' => 'Safe Lifecycle Electronics',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['businessId' => 'BIZ-SAFE-1', 'fields' => ['name' => 'Safe Lifecycle Electronics', 'ownerUid' => 'OWN-SAFE-1']],
        ]);
        $biz->save();
        $this->biz = $biz;

        $this->withoutMiddleware(EnsureSubscriptionEntitlement::class);
        $this->mock(SubscriptionLimitEnforcer::class, function ($mock): void {
            $mock->shouldReceive('enforceResourceLimit')->andReturnNull();
            $mock->shouldReceive('ensureActiveSubscription')->andReturn([]);
        });
    }

    public function test_authorization_enforced_for_dependency_and_delete_endpoints(): void
    {
        $plan = $this->createPlan('PLAN_AUTH');

        $this->getJson("/api/v1/superuser/plans/{$plan->id}/dependencies")->assertStatus(401);
        $this->deleteJson("/api/v1/superuser/plans/{$plan->id}")->assertStatus(401);

        Sanctum::actingAs($this->owner);
        $this->getJson("/api/v1/superuser/plans/{$plan->id}/dependencies")->assertStatus(403);
        $this->deleteJson("/api/v1/superuser/plans/{$plan->id}")->assertStatus(403);
        $this->getJson('/api/v1/super-admin/categories/CAT_X/dependencies')->assertStatus(403);

        Sanctum::actingAs($this->ordinaryAdmin);
        $this->getJson("/api/v1/superuser/plans/{$plan->id}/dependencies")->assertStatus(403);
        $this->deleteJson("/api/v1/superuser/plans/{$plan->id}")->assertStatus(403);

        Sanctum::actingAs($this->superAdmin);
        $this->getJson("/api/v1/superuser/plans/{$plan->id}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);
    }

    public function test_subscription_plan_disable_and_safe_delete_lifecycle(): void
    {
        $usedPlan = $this->createPlan('PLAN_USED');
        $unusedPlan = $this->createPlan('PLAN_UNUSED');

        BusinessSubscription::create([
            'id' => (string) Str::uuid(),
            'business_id' => $this->biz->id,
            'plan_id' => $usedPlan->id,
            'status' => 'ACTIVE',
            'active_business_id' => $this->biz->id,
            'plan_code_snapshot' => $usedPlan->code,
            'plan_name_snapshot' => $usedPlan->name,
            'plan_visibility_snapshot' => 'PUBLIC',
            'plan_version_snapshot' => 1,
            'price_paise_snapshot' => $usedPlan->price_paise,
            'currency_snapshot' => 'INR',
            'duration_seconds_snapshot' => $usedPlan->duration_seconds,
            'snapshot_locked_at' => now()->subDay(),
            'queue_sequence' => 1,
            'purchased_at' => now()->subDay(),
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDays(29),
            'source_channel' => 'ONLINE_CUSTOMER',
        ]);

        Sanctum::actingAs($this->superAdmin);

        // Disable used plan: kept in DB, hidden from customer public listing, subscription intact
        $this->patchJson("/api/v1/superuser/plans/{$usedPlan->id}/status", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertTrue(BusinessSubscription::query()->where('plan_id', $usedPlan->id)->where('status', 'ACTIVE')->exists());

        Sanctum::actingAs($this->owner);
        $publicPlans = $this->getJson('/api/v1/subscriptions/plans')->assertOk()->json('data.plans');
        $publicCodes = array_column($publicPlans ?? [], 'code');
        $this->assertNotContains('PLAN_USED', $publicCodes);
        $this->assertContains('PLAN_UNUSED', $publicCodes);

        // Dependency check blocks deletion of used plan
        Sanctum::actingAs($this->superAdmin);
        $this->getJson("/api/v1/superuser/plans/{$usedPlan->id}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.status', 'DISABLED')
            ->assertJsonPath('data.dependency_counts.business_subscriptions', 1);

        $this->deleteJson("/api/v1/superuser/plans/{$usedPlan->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED')
            ->assertJsonPath('data.can_delete', false);

        // Re-enable used plan restores availability
        $this->patchJson("/api/v1/superuser/plans/{$usedPlan->id}/status", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        // Unused plan can be safely deleted (soft-deleted, features preserved, audited)
        $this->getJson("/api/v1/superuser/plans/{$unusedPlan->id}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);

        $this->deleteJson("/api/v1/superuser/plans/{$unusedPlan->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'DELETED');

        $this->assertSoftDeleted('plans', ['id' => $unusedPlan->id]);
        $this->assertDatabaseHas('plan_features', ['plan_id' => $unusedPlan->id]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'subscription_plans',
            'record_id' => (string) $unusedPlan->id,
            'action' => 'PLAN_DELETED',
        ]);
    }

    public function test_category_subcategory_safe_delete_and_existing_product_update_bugfix(): void
    {
        $catActiveId = 'CAT_SAFE_ACTIVE';
        $catDisabledId = 'CAT_SAFE_DIS';
        $subDisabledId = 'SUB_SAFE_DIS';
        $subEmptyId = 'SUB_SAFE_EMPTY';

        DB::table('product_categories')->insert([
            [
                'id' => $catActiveId,
                'name' => 'Active Appliances',
                'slug' => 'active-appliances',
                'display_order' => 1,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => $catActiveId, 'name' => 'Active Appliances', 'status' => 'ACTIVE']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => $catDisabledId,
                'name' => 'Legacy Gadgets',
                'slug' => 'legacy-gadgets',
                'display_order' => 2,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => $catDisabledId, 'name' => 'Legacy Gadgets', 'status' => 'ACTIVE']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('product_subcategories')->insert([
            [
                'id' => $subDisabledId,
                'category_id' => $catDisabledId,
                'name' => 'Old Phones',
                'slug' => 'old-phones',
                'display_order' => 1,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => $subDisabledId, 'categoryId' => $catDisabledId, 'name' => 'Old Phones', 'status' => 'ACTIVE']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => $subEmptyId,
                'category_id' => $catActiveId,
                'name' => 'Empty Subcategory',
                'slug' => 'empty-sub',
                'display_order' => 1,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => $subEmptyId, 'categoryId' => $catActiveId, 'name' => 'Empty Subcategory', 'status' => 'ACTIVE']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Existing product referencing CAT_SAFE_DIS / SUB_SAFE_DIS stored with Firestore-typed payload
        DB::table('products')->insert([
            'id' => 'PROD_LEGACY_1',
            'business_id' => $this->biz->id,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => SyncController::encodeFields([
                    'id' => 'PROD_LEGACY_1',
                    'businessId' => $this->biz->id,
                    'productName' => 'Legacy Radio',
                    'categoryId' => $catDisabledId,
                    'category' => 'Legacy Gadgets',
                    'subcategoryId' => $subDisabledId,
                    'subcategory' => 'Old Phones',
                    'sellingPrice' => 999,
                    'isActive' => true,
                ]),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->superAdmin);

        // Category & Subcategory with dependencies are blocked from deletion
        $this->getJson("/api/v1/super-admin/categories/{$catDisabledId}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.subcategories', 1)
            ->assertJsonPath('data.dependency_counts.products', 1);

        $this->deleteJson("/api/v1/super-admin/categories/{$catDisabledId}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        $this->getJson("/api/v1/super-admin/subcategories/{$subDisabledId}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.products', 1);

        // Disable both legacy category and subcategory
        $this->putJson("/api/v1/super-admin/categories/{$catDisabledId}", ['status' => 'INACTIVE'])
            ->assertOk();
        $this->putJson("/api/v1/super-admin/subcategories/{$subDisabledId}", ['status' => 'INACTIVE'])
            ->assertOk();

        // Owner updates unrelated field (price/name) while keeping existing disabled category/subcategory -> MUST SUCCEED
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/products/PROD_LEGACY_1', [
            'name' => 'Legacy Radio Mk2',
            'selling_price' => 1299,
            'categoryId' => $catDisabledId,
            'subcategoryId' => $subDisabledId,
        ])->assertOk();

        // Sync commit of the same existing product updating price without changing classification -> MUST SUCCEED
        $syncResp = $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PROD_LEGACY_1',
                    'fields' => SyncController::encodeFields([
                        'id' => 'PROD_LEGACY_1',
                        'productId' => 'PROD_LEGACY_1',
                        'businessId' => $this->biz->id,
                        'name' => 'Legacy Radio Mk3',
                        'productName' => 'Legacy Radio Mk3',
                        'categoryId' => $catDisabledId,
                        'subcategoryId' => $subDisabledId,
                        'sellingPrice' => 1499,
                    ]),
                ],
            ]],
        ]);
        if ($syncResp->status() !== 200) {
            $this->fail('Sync commit failed with status '.$syncResp->status().': '.$syncResp->getContent());
        }
        $syncResp->assertOk();

        // Creating a NEW product in disabled category must still fail with CATEGORY_INACTIVE
        $this->postJson('/api/v1/products', [
            'business_id' => $this->biz->id,
            'name' => 'Brand New Radio',
            'categoryId' => $catDisabledId,
            'subcategoryId' => $subDisabledId,
            'selling_price' => 500,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'CATEGORY_INACTIVE');

        // Reassigning an active product into disabled subcategory must still fail
        DB::table('products')->insert([
            'id' => 'PROD_ACTIVE_1',
            'business_id' => $this->biz->id,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => SyncController::encodeFields([
                    'id' => 'PROD_ACTIVE_1',
                    'businessId' => $this->biz->id,
                    'productName' => 'Active Mixer',
                    'categoryId' => $catActiveId,
                    'subcategoryId' => $subEmptyId,
                    'sellingPrice' => 2000,
                ]),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson('/api/v1/products/PROD_ACTIVE_1', [
            'categoryId' => $catDisabledId,
            'subcategoryId' => $subDisabledId,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'CATEGORY_INACTIVE');

        // Historical soft-deleted product referencing SUB_SAFE_EMPTY MUST still block deletion
        Sanctum::actingAs($this->superAdmin);
        $this->getJson("/api/v1/super-admin/subcategories/{$subEmptyId}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.products', 1);

        DB::table('products')->where('id', 'PROD_ACTIVE_1')->update(['is_deleted' => 1]);
        $this->getJson("/api/v1/super-admin/subcategories/{$subEmptyId}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.historical_products', 1);

        $this->deleteJson("/api/v1/super-admin/subcategories/{$subEmptyId}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        // Truly unreferenced subcategory with zero active or historical products deletes cleanly
        DB::table('product_subcategories')->insert([
            'id' => 'SUB_TRULY_EMPTY',
            'category_id' => $catActiveId,
            'name' => 'Truly Unused Sub',
            'slug' => 'truly-unused-sub',
            'display_order' => 2,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/super-admin/subcategories/SUB_TRULY_EMPTY/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);

        $this->deleteJson('/api/v1/super-admin/subcategories/SUB_TRULY_EMPTY')
            ->assertOk()
            ->assertJsonPath('data.status', 'DELETED');
    }

    public function test_product_and_variant_field_definitions_disable_enable_and_safe_delete(): void
    {
        DB::table('product_categories')->insert([
            'id' => 'CAT_FLD',
            'name' => 'Electronics Test',
            'slug' => 'electronics-test',
            'display_order' => 1,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_subcategories')->insert([
            'id' => 'SUB_FLD',
            'category_id' => 'CAT_FLD',
            'name' => 'Phones',
            'slug' => 'phones',
            'display_order' => 1,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $prodDefUsed = ProductFieldDefinition::create([
            'id' => 'PFD_USED_PROD',
            'scope' => 'GLOBAL',
            'scope_key' => 'GLOBAL',
            'entity_type' => 'PRODUCT',
            'category_id' => 'CAT_FLD',
            'subcategory_id' => 'SUB_FLD',
            'subcategory_scope_key' => 'SUB_FLD',
            'field_key' => 'imei_number',
            'field_label' => 'IMEI Number',
            'field_type' => 'TEXT',
            'is_required' => false,
            'is_enabled' => true,
            'display_order' => 10,
            'definition_version' => 1,
        ]);

        $varDefUsed = ProductFieldDefinition::create([
            'id' => 'PFD_USED_VAR',
            'scope' => 'GLOBAL',
            'scope_key' => 'GLOBAL',
            'entity_type' => 'VARIANT',
            'category_id' => 'CAT_FLD',
            'subcategory_id' => 'SUB_FLD',
            'subcategory_scope_key' => 'SUB_FLD',
            'field_key' => 'ram_size',
            'field_label' => 'RAM Size',
            'field_type' => 'TEXT',
            'is_required' => false,
            'is_enabled' => true,
            'display_order' => 10,
            'definition_version' => 1,
        ]);

        $unusedDef = ProductFieldDefinition::create([
            'id' => 'PFD_UNUSED',
            'scope' => 'GLOBAL',
            'scope_key' => 'GLOBAL',
            'entity_type' => 'PRODUCT',
            'category_id' => 'CAT_FLD',
            'subcategory_id' => null,
            'subcategory_scope_key' => '__ALL__',
            'field_key' => 'unused_note',
            'field_label' => 'Unused Note',
            'field_type' => 'TEXT',
            'is_required' => false,
            'is_enabled' => true,
            'display_order' => 20,
            'definition_version' => 1,
        ]);

        // Historical product with saved PRODUCT custom field, and variant inheriting category/subcategory
        DB::table('products')->insert([
            'id' => 'PROD_WITH_CF',
            'business_id' => $this->biz->id,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => SyncController::encodeFields([
                    'id' => 'PROD_WITH_CF',
                    'businessId' => $this->biz->id,
                    'productName' => 'Test Handset',
                    'categoryId' => 'CAT_FLD',
                    'subcategoryId' => 'SUB_FLD',
                    'customFields' => ['imei_number' => '351111111111111'],
                ]),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_variants')->insert([
            'id' => 'VAR_WITH_CF',
            'business_id' => $this->biz->id,
            'product_id' => 'PROD_WITH_CF',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => SyncController::encodeFields([
                    'id' => 'VAR_WITH_CF',
                    'productId' => 'PROD_WITH_CF',
                    'variantName' => '8GB / 128GB',
                    'attributeValues' => [
                        'customAttributes' => ['ram_size' => '8 GB'],
                    ],
                ]),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->superAdmin);

        // Used PRODUCT field is blocked
        $this->getJson("/api/v1/superuser/field-definitions/{$prodDefUsed->id}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.product_field_values', 1);

        $this->deleteJson("/api/v1/superuser/field-definitions/{$prodDefUsed->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        // Used VARIANT field is blocked
        $this->getJson("/api/v1/superuser/field-definitions/{$varDefUsed->id}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.variant_field_values', 1);

        $this->deleteJson("/api/v1/superuser/field-definitions/{$varDefUsed->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        // Disable then re-enable logs ACTIVATE/DEACTIVATE without deleting historical values
        $this->patchJson("/api/v1/superuser/field-definitions/{$prodDefUsed->id}/toggle", ['is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.definition.is_enabled', false);
        $this->patchJson("/api/v1/superuser/field-definitions/{$prodDefUsed->id}/toggle", ['is_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.definition.is_enabled', true);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'product_field_definitions',
            'record_id' => $prodDefUsed->id,
            'action' => 'DEACTIVATE',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'product_field_definitions',
            'record_id' => $prodDefUsed->id,
            'action' => 'ACTIVATE',
        ]);
        $this->assertDatabaseHas('products', ['id' => 'PROD_WITH_CF']);

        // Unused field definition can be safely deleted
        $this->getJson("/api/v1/superuser/field-definitions/{$unusedDef->id}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);

        $this->deleteJson("/api/v1/superuser/field-definitions/{$unusedDef->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'DELETED');

        $this->assertDatabaseMissing('product_field_definitions', ['id' => $unusedDef->id]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'product_field_definitions',
            'record_id' => $unusedDef->id,
            'action' => 'DELETE',
        ]);
    }

    public function test_specification_templates_disable_and_safe_delete(): void
    {
        DB::table('product_categories')->insert([
            'id' => 'CAT_SPEC',
            'name' => 'Cables',
            'slug' => 'cables',
            'display_order' => 1,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('category_specification_templates')->insert([
            [
                'id' => 'CST_USED',
                'category_id' => 'CAT_SPEC',
                'field_key' => 'gauge_mm',
                'field_label' => 'Gauge (mm)',
                'field_type' => 'NUMBER',
                'status' => 'ACTIVE',
                'display_order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'CST_EMPTY',
                'category_id' => 'CAT_SPEC',
                'field_key' => 'jacket_type',
                'field_label' => 'Jacket Type',
                'field_type' => 'TEXT',
                'status' => 'ACTIVE',
                'display_order' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('products')->insert([
            'id' => 'PROD_SPEC_1',
            'business_id' => $this->biz->id,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => [
                    'id' => 'PROD_SPEC_1',
                    'categoryId' => 'CAT_SPEC',
                    'attributeValues' => ['gauge_mm' => '2.5'],
                ],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->getJson('/api/v1/super-admin/specification-templates/CST_USED/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.product_values', 1);

        $this->deleteJson('/api/v1/super-admin/specification-templates/CST_USED')
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        // Disable via status update
        $this->putJson('/api/v1/super-admin/specification-templates/CST_USED', ['status' => 'INACTIVE'])
            ->assertOk()
            ->assertJsonPath('data.status', 'INACTIVE');

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'specification_templates',
            'record_id' => 'CST_USED',
            'action' => 'DEACTIVATE',
        ]);

        // Unused template deletes cleanly
        $this->getJson('/api/v1/super-admin/specification-templates/CST_EMPTY/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);

        $this->deleteJson('/api/v1/super-admin/specification-templates/CST_EMPTY')
            ->assertOk()
            ->assertJsonPath('data.status', 'DELETED');

        $this->assertDatabaseMissing('category_specification_templates', ['id' => 'CST_EMPTY']);
    }

    public function test_business_type_outlet_type_and_brand_dependency_and_safe_delete(): void
    {
        DB::table('business_types')->insert([
            'id' => 'BT_UNUSED',
            'name' => 'Unused Trade',
            'slug' => 'unused-trade',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('business_sub_types')->insert([
            'id' => 'BST_USED',
            'name' => 'Showroom',
            'slug' => 'showroom',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('outlets')->insert([
            'id' => 'OUTLET_USED_1',
            'business_id' => $this->biz->id,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => SyncController::encodeFields([
                    'id' => 'OUTLET_USED_1',
                    'outletTypeId' => 'BST_USED',
                ]),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('brands')->insert([
            'id' => 'BRAND_USED',
            'name' => 'Protected Brand',
            'slug' => 'protected-brand',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('products')->insert([
            'id' => 'PROD_BRAND_1',
            'business_id' => $this->biz->id,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => SyncController::encodeFields([
                    'id' => 'PROD_BRAND_1',
                    'businessId' => $this->biz->id,
                    'brandId' => 'BRAND_USED',
                ]),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->getJson('/api/v1/super-admin/outlet-types/BST_USED/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.outlets', 1);

        $this->deleteJson('/api/v1/super-admin/outlet-types/BST_USED')
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        $this->getJson('/api/v1/super-admin/brands/BRAND_USED/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.products', 1);

        $this->deleteJson('/api/v1/super-admin/brands/BRAND_USED')
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        $this->getJson('/api/v1/super-admin/business-types/BT_UNUSED/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);

        $this->deleteJson('/api/v1/super-admin/business-types/BT_UNUSED')
            ->assertOk()
            ->assertJsonPath('data.status', 'DELETED');
    }

    public function test_authorization_hardening_rejects_ordinary_admin_on_master_data_lifecycle_routes(): void
    {
        DB::table('product_categories')->insert([
            'id' => 'CAT_AUTH_MD',
            'name' => 'Auth Category',
            'slug' => 'auth-category',
            'display_order' => 1,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Unrelated admin overview & read-only master-data list remain accessible to ADMIN
        Sanctum::actingAs($this->ordinaryAdmin);
        $this->getJson('/api/v1/super-admin/master-data/overview')->assertOk();
        $this->getJson('/api/v1/superuser/master-data/categories')->assertOk();
        $this->getJson('/api/v1/super-admin/categories')->assertOk();

        // Ordinary ADMIN receives 403 across all global master-data lifecycle/dependency/delete prefixes
        $this->getJson('/api/v1/superuser/master-data/categories/CAT_AUTH_MD/dependencies')->assertStatus(403);
        $this->putJson('/api/v1/superuser/master-data/categories/CAT_AUTH_MD', ['status' => 'INACTIVE'])->assertStatus(403);
        $this->deleteJson('/api/v1/superuser/master-data/categories/CAT_AUTH_MD')->assertStatus(403);

        $this->getJson('/api/v1/super-admin/categories/CAT_AUTH_MD/dependencies')->assertStatus(403);
        $this->putJson('/api/v1/super-admin/categories/CAT_AUTH_MD', ['status' => 'INACTIVE'])->assertStatus(403);
        $this->deleteJson('/api/v1/super-admin/categories/CAT_AUTH_MD')->assertStatus(403);

        $this->getJson('/api/super-admin/categories/CAT_AUTH_MD/dependencies')->assertStatus(403);
        $this->deleteJson('/api/super-admin/categories/CAT_AUTH_MD')->assertStatus(403);

        // Platform SuperUser retains full access
        Sanctum::actingAs($this->superAdmin);
        $this->getJson('/api/v1/superuser/master-data/categories/CAT_AUTH_MD/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);
        $this->getJson('/api/super-admin/categories/CAT_AUTH_MD/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);
        $this->putJson('/api/v1/super-admin/categories/CAT_AUTH_MD', ['status' => 'INACTIVE'])->assertOk();
    }

    public function test_pivot_associations_block_deletion_and_are_never_detached(): void
    {
        DB::table('business_types')->insert([
            'id' => 'BT_PIVOT',
            'name' => 'Retail Pivot Test',
            'slug' => 'retail-pivot-test',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('business_sub_types')->insert([
            'id' => 'BST_PIVOT',
            'name' => 'Outlet Pivot Test',
            'slug' => 'outlet-pivot-test',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_categories')->insert([
            'id' => 'CAT_PIVOT',
            'name' => 'Category Pivot Test',
            'slug' => 'category-pivot-test',
            'display_order' => 1,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('brands')->insert([
            'id' => 'BRAND_PIVOT',
            'name' => 'Brand Pivot Test',
            'slug' => 'brand-pivot-test',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('business_type_outlet_type')->insert([
            'business_type_id' => 'BT_PIVOT',
            'outlet_type_id' => 'BST_PIVOT',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('business_type_category')->insert([
            'business_type_id' => 'BT_PIVOT',
            'category_id' => 'CAT_PIVOT',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('brand_category')->insert([
            'brand_id' => 'BRAND_PIVOT',
            'category_id' => 'CAT_PIVOT',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('brand_business_type')->insert([
            'brand_id' => 'BRAND_PIVOT',
            'business_type_id' => 'BT_PIVOT',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->superAdmin);

        // Every one of the 4 records must be blocked from deletion by its M:M pivots
        $this->deleteJson('/api/v1/super-admin/business-types/BT_PIVOT')
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED')
            ->assertJsonPath('data.dependency_counts.outlet_type_associations', 1)
            ->assertJsonPath('data.dependency_counts.category_associations', 1)
            ->assertJsonPath('data.dependency_counts.brand_associations', 1);

        $this->deleteJson('/api/v1/super-admin/outlet-types/BST_PIVOT')
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED')
            ->assertJsonPath('data.dependency_counts.business_type_associations', 1);

        $this->deleteJson('/api/v1/super-admin/categories/CAT_PIVOT')
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED')
            ->assertJsonPath('data.dependency_counts.business_type_associations', 1)
            ->assertJsonPath('data.dependency_counts.brand_associations', 1);

        $this->deleteJson('/api/v1/super-admin/brands/BRAND_PIVOT')
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED')
            ->assertJsonPath('data.dependency_counts.category_associations', 1)
            ->assertJsonPath('data.dependency_counts.business_type_associations', 1);

        // Verify ZERO pivot rows were silently detached
        $this->assertDatabaseHas('business_type_outlet_type', ['business_type_id' => 'BT_PIVOT', 'outlet_type_id' => 'BST_PIVOT']);
        $this->assertDatabaseHas('business_type_category', ['business_type_id' => 'BT_PIVOT', 'category_id' => 'CAT_PIVOT']);
        $this->assertDatabaseHas('brand_category', ['brand_id' => 'BRAND_PIVOT', 'category_id' => 'CAT_PIVOT']);
        $this->assertDatabaseHas('brand_business_type', ['brand_id' => 'BRAND_PIVOT', 'business_type_id' => 'BT_PIVOT']);

        // Remove all pivot links explicitly, then verify deletion succeeds cleanly
        DB::table('business_type_outlet_type')->where('business_type_id', 'BT_PIVOT')->delete();
        DB::table('business_type_category')->where('business_type_id', 'BT_PIVOT')->delete();
        DB::table('brand_category')->where('brand_id', 'BRAND_PIVOT')->delete();
        DB::table('brand_business_type')->where('brand_id', 'BRAND_PIVOT')->delete();

        $this->deleteJson('/api/v1/super-admin/outlet-types/BST_PIVOT')->assertOk()->assertJsonPath('data.status', 'DELETED');
        $this->deleteJson('/api/v1/super-admin/categories/CAT_PIVOT')->assertOk()->assertJsonPath('data.status', 'DELETED');
        $this->deleteJson('/api/v1/super-admin/brands/BRAND_PIVOT')->assertOk()->assertJsonPath('data.status', 'DELETED');
        $this->deleteJson('/api/v1/super-admin/business-types/BT_PIVOT')->assertOk()->assertJsonPath('data.status', 'DELETED');
    }

    public function test_unit_conversion_and_central_product_variant_safe_lifecycle(): void
    {
        DB::table('units')->insert([
            [
                'id' => 'UNIT_PCS',
                'name' => 'Piece',
                'display_name' => 'Piece',
                'symbol' => 'Pc',
                'code' => 'pc',
                'measurement_dimension' => 'COUNT',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'UNIT_CRATE',
                'name' => 'Crate',
                'display_name' => 'Crate',
                'symbol' => 'Crt',
                'code' => 'crt',
                'measurement_dimension' => 'COUNT',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('central_product_master_verified')->insert([
            'id' => 'CP_VAR_TEST',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => [
                    'id' => 'CP_VAR_TEST',
                    'productName' => 'Master Soda',
                    'variants' => [],
                ],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Ordinary ADMIN cannot inspect or delete Unit Conversions / Variants
        Sanctum::actingAs($this->ordinaryAdmin);
        $this->postJson('/api/v1/super-admin/unit-conversions', [
            'from_unit_id' => 'UNIT_CRATE',
            'to_unit_id' => 'UNIT_PCS',
            'operator' => 'MULTIPLY',
            'conversion_factor' => 24,
        ])->assertStatus(403);

        Sanctum::actingAs($this->superAdmin);

        // Create Unit Conversion (verifies fixed auditService->log args)
        $ucResp = $this->postJson('/api/v1/super-admin/unit-conversions', [
            'from_unit_id' => 'UNIT_CRATE',
            'to_unit_id' => 'UNIT_PCS',
            'operator' => 'MULTIPLY',
            'conversion_factor' => 24,
            'description' => '1 Crate = 24 Pieces',
        ])->assertStatus(201);
        $ucId = (string) $ucResp->json('data.id');

        // Create two Central Product Variants (used vs unused)
        $varUsedResp = $this->postJson('/api/v1/super-admin/products/CP_VAR_TEST/variants', [
            'variant_name' => '24-Pc Crate',
            'base_unit_id' => 'UNIT_PCS',
            'purchase_unit_id' => 'UNIT_CRATE',
            'purchase_conversion_factor' => 24,
            'is_default' => true,
        ])->assertStatus(201);
        $varUsedId = (string) $varUsedResp->json('data.id');

        $varUnusedResp = $this->postJson('/api/v1/super-admin/products/CP_VAR_TEST/variants', [
            'variant_name' => 'Single Bottle',
            'base_unit_id' => 'UNIT_PCS',
            'is_default' => false,
        ])->assertStatus(201);
        $varUnusedId = (string) $varUnusedResp->json('data.id');

        // Reference varUsed in tenant product and historical return_items
        DB::table('products')->insert([
            'id' => 'PROD_REF_VAR',
            'business_id' => $this->biz->id,
            'master_product_id' => 'CP_VAR_TEST',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => SyncController::encodeFields([
                    'id' => 'PROD_REF_VAR',
                    'businessId' => $this->biz->id,
                    'masterProductId' => 'CP_VAR_TEST',
                    'masterVariantId' => $varUsedId,
                    'baseUnitId' => 'UNIT_PCS',
                    'purchaseUnitId' => 'UNIT_CRATE',
                ]),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('return_items')->insert([
            'id' => 'RET_VAR_1',
            'business_id' => $this->biz->id,
            'product_id' => 'CP_VAR_TEST',
            'variant_id' => $varUsedId,
            'unit_id' => 'UNIT_CRATE',
            'conversion_factor' => 24,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Unit conversion is blocked by central variant & product using UNIT_CRATE <-> UNIT_PCS
        $this->getJson("/api/v1/super-admin/unit-conversions/{$ucId}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.central_product_variants', 1)
            ->assertJsonPath('data.dependency_counts.products', 1);

        $this->deleteJson("/api/v1/super-admin/unit-conversions/{$ucId}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        // Disabling conversion works and logs DEACTIVATE without crash
        $this->putJson("/api/v1/super-admin/unit-conversions/{$ucId}", ['status' => 'INACTIVE'])
            ->assertOk()
            ->assertJsonPath('data.status', 'INACTIVE');
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'unit_conversions',
            'record_id' => $ucId,
            'action' => 'DEACTIVATE',
        ]);

        // Used Central Product Variant is blocked by product + return_items
        $this->getJson("/api/v1/super-admin/products/CP_VAR_TEST/variants/{$varUsedId}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.products', 1)
            ->assertJsonPath('data.dependency_counts.return_items', 1);

        $this->deleteJson("/api/v1/super-admin/products/CP_VAR_TEST/variants/{$varUsedId}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        // Disable used variant -> hidden from parent ACTIVE variants payload while row remains in DB
        $this->putJson("/api/v1/super-admin/products/CP_VAR_TEST/variants/{$varUsedId}", ['status' => 'INACTIVE'])
            ->assertOk()
            ->assertJsonPath('data.status', 'INACTIVE');

        $parentRow = DB::table('central_product_master_verified')->where('id', 'CP_VAR_TEST')->first();
        $parentVariants = json_decode((string) $parentRow->payload, true)['fields']['variants'] ?? [];
        $this->assertSame([$varUnusedId], array_column($parentVariants, 'variantId'));
        $this->assertDatabaseHas('central_product_variants', ['id' => $varUsedId, 'status' => 'INACTIVE']);

        // Unused variant can be safely deleted, updating parent payload and writing DELETE audit log
        $this->getJson("/api/v1/super-admin/products/CP_VAR_TEST/variants/{$varUnusedId}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);

        $this->deleteJson("/api/v1/super-admin/products/CP_VAR_TEST/variants/{$varUnusedId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'DELETED');

        $this->assertDatabaseMissing('central_product_variants', ['id' => $varUnusedId]);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'central_product_variants',
            'record_id' => $varUnusedId,
            'action' => 'DELETE',
        ]);

        // Separate unused conversion rule deletes cleanly
        $ucFreeResp = $this->postJson('/api/v1/super-admin/unit-conversions', [
            'from_unit_id' => 'UNIT_CRATE',
            'to_unit_id' => 'UNIT_PCS',
            'operator' => 'MULTIPLY',
            'conversion_factor' => 12,
            'business_type_id' => null,
        ])->assertStatus(201);
        $ucFreeId = (string) $ucFreeResp->json('data.id');
        // Clear product/variant pair references from earlier part of test to isolate deletion of unused conversion
        DB::table('products')->where('id', 'PROD_REF_VAR')->delete();
        DB::table('central_product_variants')->where('id', $varUsedId)->delete();
        DB::table('return_items')->where('id', 'RET_VAR_1')->delete();

        $this->deleteJson("/api/v1/super-admin/unit-conversions/{$ucFreeId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'DELETED');
        $this->assertDatabaseMissing('unit_conversions', ['id' => $ucFreeId]);
    }

    public function test_outlets_enabled_categories_and_downstream_tables_block_deletion(): void
    {
        DB::table('product_categories')->insert([
            'id' => 'CAT_OUTLET_REF',
            'name' => 'Outlet Enabled Cat',
            'slug' => 'outlet-enabled-cat',
            'display_order' => 1,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('outlets')->insert([
            'id' => 'OUT_REF_CAT',
            'business_id' => $this->biz->id,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => SyncController::encodeFields([
                    'id' => 'OUT_REF_CAT',
                    'enabledCategories' => ['CAT_OUTLET_REF'],
                ]),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('central_product_master_verified')->insert([
            'id' => 'CP_DOWNSTREAM',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['id' => 'CP_DOWNSTREAM', 'productName' => 'Downstream Product']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('outlet_products')->insert([
            'id' => 'OP_DOWNSTREAM_1',
            'business_id' => $this->biz->id,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => SyncController::encodeFields([
                    'id' => 'OP_DOWNSTREAM_1',
                    'masterProductId' => 'CP_DOWNSTREAM',
                ]),
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('return_items')->insert([
            'id' => 'RET_DOWNSTREAM_1',
            'business_id' => $this->biz->id,
            'product_id' => 'CP_DOWNSTREAM',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->getJson('/api/v1/super-admin/categories/CAT_OUTLET_REF/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.outlet_enabled_categories', 1);

        $this->getJson('/api/v1/super-admin/products/CP_DOWNSTREAM/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.outlet_products', 1)
            ->assertJsonPath('data.dependency_counts.return_items', 1);
    }

    public function test_global_and_business_field_definition_previews_use_actual_schema_columns(): void
    {
        $this->assertFalse(Schema::hasColumn('product_field_definitions', 'scope'));

        DB::table('product_categories')->insert([
            'id' => 'CAT_PFD_SCOPE',
            'name' => 'Audio Gear',
            'slug' => 'audio-gear',
            'display_order' => 1,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_subcategories')->insert([
            'id' => 'SUB_PFD_OVERRIDE',
            'category_id' => 'CAT_PFD_SCOPE',
            'name' => 'Headphones',
            'slug' => 'headphones',
            'display_order' => 1,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $otherBiz = new Business;
        $otherBiz->forceFill([
            'id' => 'BIZ-OVERRIDE-1',
            'owner_uid' => 'OWN-SAFE-1',
            'business_id' => 'BIZ-OVERRIDE-1',
            'name' => 'Override Biz',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['fields' => ['name' => 'Override Biz']],
        ]);
        $otherBiz->save();

        // Category-wide GLOBAL definition (__GLOBAL__, business_id = null, subcategory_id = null)
        $globalCatDef = ProductFieldDefinition::create([
            'id' => 'PFD_GLOBAL_CAT',
            'business_id' => null,
            'scope_key' => ProductFieldDefinition::GLOBAL_SCOPE_KEY,
            'entity_type' => 'PRODUCT',
            'category_id' => 'CAT_PFD_SCOPE',
            'subcategory_id' => null,
            'subcategory_scope_key' => ProductFieldDefinition::CATEGORY_SCOPE_KEY,
            'field_key' => 'driver_size',
            'field_label' => 'Driver Size',
            'field_type' => 'TEXT',
            'is_required' => false,
            'is_enabled' => true,
            'display_order' => 10,
            'definition_version' => 1,
        ]);

        // Global subcategory-level override for the same field_key
        ProductFieldDefinition::create([
            'id' => 'PFD_GLOBAL_SUB_OVR',
            'business_id' => null,
            'scope_key' => ProductFieldDefinition::GLOBAL_SCOPE_KEY,
            'entity_type' => 'PRODUCT',
            'category_id' => 'CAT_PFD_SCOPE',
            'subcategory_id' => 'SUB_PFD_OVERRIDE',
            'subcategory_scope_key' => 'SUB_PFD_OVERRIDE',
            'field_key' => 'driver_size',
            'field_label' => 'Headphone Driver Size',
            'field_type' => 'TEXT',
            'is_required' => false,
            'is_enabled' => true,
            'display_order' => 10,
            'definition_version' => 1,
        ]);

        // Business-level override on category-wide field_key
        $bizOverrideDef = ProductFieldDefinition::create([
            'id' => 'PFD_BIZ_CAT_OVR',
            'business_id' => $otherBiz->id,
            'scope_key' => $otherBiz->id,
            'entity_type' => 'PRODUCT',
            'category_id' => 'CAT_PFD_SCOPE',
            'subcategory_id' => null,
            'subcategory_scope_key' => ProductFieldDefinition::CATEGORY_SCOPE_KEY,
            'field_key' => 'driver_size',
            'field_label' => 'Custom Driver Size',
            'field_type' => 'TEXT',
            'is_required' => false,
            'is_enabled' => true,
            'display_order' => 10,
            'definition_version' => 1,
        ]);

        // Product in subcategory override belongs to global sub override, NOT global category field;
        // product in default biz without subcategory belongs to global category field;
        // product in BIZ-OVERRIDE-1 belongs to business override.
        DB::table('products')->insert([
            [
                'id' => 'PROD_SUB_OVR_1',
                'business_id' => $this->biz->id,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode([
                    'fields' => SyncController::encodeFields([
                        'id' => 'PROD_SUB_OVR_1',
                        'businessId' => $this->biz->id,
                        'categoryId' => 'CAT_PFD_SCOPE',
                        'subcategoryId' => 'SUB_PFD_OVERRIDE',
                        'customFields' => ['driver_size' => '40mm'],
                    ]),
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'PROD_GLOBAL_CAT_1',
                'business_id' => $this->biz->id,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode([
                    'fields' => SyncController::encodeFields([
                        'id' => 'PROD_GLOBAL_CAT_1',
                        'businessId' => $this->biz->id,
                        'categoryId' => 'CAT_PFD_SCOPE',
                        'customFields' => ['driver_size' => '50mm'],
                    ]),
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'PROD_BIZ_OVR_1',
                'business_id' => $otherBiz->id,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode([
                    'fields' => SyncController::encodeFields([
                        'id' => 'PROD_BIZ_OVR_1',
                        'businessId' => $otherBiz->id,
                        'categoryId' => 'CAT_PFD_SCOPE',
                        'customFields' => ['driver_size' => 'Custom 45mm'],
                    ]),
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->getJson("/api/v1/superuser/field-definitions/{$globalCatDef->id}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.product_field_values', 1);

        $this->getJson('/api/v1/superuser/field-definitions/PFD_GLOBAL_SUB_OVR/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.product_field_values', 1);

        $this->getJson("/api/v1/superuser/field-definitions/{$bizOverrideDef->id}/dependencies")
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.product_field_values', 1);
    }

    public function test_pm_master_records_fallback_to_payload_name_and_handle_malformed_or_null_payloads(): void
    {
        DB::table('product_categories')->insert([
            [
                'id' => 'PM_CAT_PAYLOAD_NAME',
                'name' => null,
                'slug' => null,
                'display_order' => 1,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Synced Category Name']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'PM_CAT_SQL_PREFERRED',
                'name' => 'SQL Preferred Category',
                'slug' => 'sql-preferred',
                'display_order' => 2,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Payload Secondary Category']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'PM_CAT_MALFORMED_JSON',
                'name' => '',
                'slug' => null,
                'display_order' => 3,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => '{malformed-json',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('product_subcategories')->insert([
            [
                'id' => 'PM_SUB_PAYLOAD_NAME',
                'category_id' => 'PM_CAT_SQL_PREFERRED',
                'name' => null,
                'slug' => null,
                'display_order' => 1,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Synced Subcategory Name']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'PM_SUB_NULL_PAYLOAD',
                'category_id' => 'PM_CAT_SQL_PREFERRED',
                'name' => null,
                'slug' => null,
                'display_order' => 2,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('brands')->insert([
            [
                'id' => 'PM_BRAND_PAYLOAD_NAME',
                'name' => null,
                'slug' => null,
                'display_order' => 1,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Synced Brand Name']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'PM_BRAND_SQL_PREFERRED',
                'name' => 'SQL Preferred Brand',
                'slug' => 'sql-brand',
                'display_order' => 2,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['name' => 'Payload Secondary Brand']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'PM_BRAND_EMPTY_PAYLOAD',
                'name' => null,
                'slug' => null,
                'display_order' => 3,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => []]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->getJson('/api/v1/super-admin/categories/PM_CAT_PAYLOAD_NAME/dependencies')
            ->assertOk()
            ->assertJsonPath('data.record.name', 'Synced Category Name');

        $this->getJson('/api/v1/super-admin/categories/PM_CAT_SQL_PREFERRED/dependencies')
            ->assertOk()
            ->assertJsonPath('data.record.name', 'SQL Preferred Category');

        $this->getJson('/api/v1/super-admin/categories/PM_CAT_MALFORMED_JSON/dependencies')
            ->assertOk()
            ->assertJsonPath('data.record.name', 'PM_CAT_MALFORMED_JSON');

        $this->getJson('/api/v1/super-admin/subcategories/PM_SUB_PAYLOAD_NAME/dependencies')
            ->assertOk()
            ->assertJsonPath('data.record.name', 'Synced Subcategory Name');

        $this->getJson('/api/v1/super-admin/subcategories/PM_SUB_NULL_PAYLOAD/dependencies')
            ->assertOk()
            ->assertJsonPath('data.record.name', 'PM_SUB_NULL_PAYLOAD');

        $this->getJson('/api/v1/super-admin/brands/PM_BRAND_PAYLOAD_NAME/dependencies')
            ->assertOk()
            ->assertJsonPath('data.record.name', 'Synced Brand Name');

        $this->getJson('/api/v1/super-admin/brands/PM_BRAND_SQL_PREFERRED/dependencies')
            ->assertOk()
            ->assertJsonPath('data.record.name', 'SQL Preferred Brand');

        $this->getJson('/api/v1/super-admin/brands/PM_BRAND_EMPTY_PAYLOAD/dependencies')
            ->assertOk()
            ->assertJsonPath('data.record.name', 'PM_BRAND_EMPTY_PAYLOAD');
    }

    public function test_unit_conversion_dependency_checks_cover_commercial_unit_and_unit_id_alongside_base_purchase_and_sales_units(): void
    {
        DB::table('units')->insert([
            ['id' => 'U_BASE', 'name' => 'Piece', 'code' => 'PCS', 'symbol' => 'pcs', 'status' => 'ACTIVE', 'is_deleted' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'U_PUR', 'name' => 'Box', 'code' => 'BOX', 'symbol' => 'box', 'status' => 'ACTIVE', 'is_deleted' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'U_SALES', 'name' => 'Pack', 'code' => 'PACK', 'symbol' => 'pack', 'status' => 'ACTIVE', 'is_deleted' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'U_COMM', 'name' => 'Bucket', 'code' => 'BKT', 'symbol' => 'bkt', 'status' => 'ACTIVE', 'is_deleted' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'U_ALT', 'name' => 'Bundle', 'code' => 'BDL', 'symbol' => 'bdl', 'status' => 'ACTIVE', 'is_deleted' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'U_UNUSED', 'name' => 'Roll', 'code' => 'ROLL', 'symbol' => 'roll', 'status' => 'ACTIVE', 'is_deleted' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('unit_conversions')->insert([
            ['id' => 'UC_BASE_SCOPED', 'from_unit_id' => 'U_BASE', 'to_unit_id' => 'U_UNUSED', 'operator' => 'MULTIPLY', 'conversion_factor' => 2, 'product_id' => 'PROD_U_1', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'UC_PUR', 'from_unit_id' => 'U_PUR', 'to_unit_id' => 'U_BASE', 'operator' => 'MULTIPLY', 'conversion_factor' => 10, 'product_id' => null, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'UC_SALES', 'from_unit_id' => 'U_SALES', 'to_unit_id' => 'U_BASE', 'operator' => 'MULTIPLY', 'conversion_factor' => 5, 'product_id' => null, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'UC_COMM', 'from_unit_id' => 'U_COMM', 'to_unit_id' => 'U_BASE', 'operator' => 'MULTIPLY', 'conversion_factor' => 20, 'product_id' => null, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'UC_ALT', 'from_unit_id' => 'U_ALT', 'to_unit_id' => 'U_BASE', 'operator' => 'MULTIPLY', 'conversion_factor' => 12, 'product_id' => null, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'UC_FREE', 'from_unit_id' => 'U_UNUSED', 'to_unit_id' => 'U_ALT', 'operator' => 'MULTIPLY', 'conversion_factor' => 50, 'product_id' => null, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('product_variants')->insert([
            [
                'id' => 'VAR_PUR',
                'business_id' => $this->biz->id,
                'product_id' => 'PROD_U_1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['id' => 'VAR_PUR', 'baseUnitId' => 'U_BASE', 'purchaseUnitId' => 'U_PUR'])]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'VAR_SALES',
                'business_id' => $this->biz->id,
                'product_id' => 'PROD_U_1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['id' => 'VAR_SALES', 'baseUnitId' => 'U_BASE', 'defaultSalesUnitId' => 'U_SALES'])]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'VAR_COMM',
                'business_id' => $this->biz->id,
                'product_id' => 'PROD_U_1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['id' => 'VAR_COMM', 'baseUnitId' => 'U_BASE', 'commercialUnitId' => 'U_COMM'])]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'VAR_ALT',
                'business_id' => $this->biz->id,
                'product_id' => 'PROD_U_1',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => SyncController::encodeFields(['id' => 'VAR_ALT', 'baseUnitId' => 'U_BASE', 'unitId' => 'U_ALT'])]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->getJson('/api/v1/super-admin/unit-conversions/UC_BASE_SCOPED/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.dependency_counts.product_variants', 4);

        $this->deleteJson('/api/v1/super-admin/unit-conversions/UC_BASE_SCOPED')
            ->assertStatus(422)
            ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');

        foreach (['UC_PUR', 'UC_SALES', 'UC_COMM', 'UC_ALT'] as $blockedUcId) {
            $this->getJson("/api/v1/super-admin/unit-conversions/{$blockedUcId}/dependencies")
                ->assertOk()
                ->assertJsonPath('data.can_delete', false)
                ->assertJsonPath('data.dependency_counts.product_variants', 1);

            $this->deleteJson("/api/v1/super-admin/unit-conversions/{$blockedUcId}")
                ->assertStatus(422)
                ->assertJsonPath('code', 'DEPENDENCY_BLOCKED');
        }

        $this->getJson('/api/v1/super-admin/unit-conversions/UC_FREE/dependencies')
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);

        $this->deleteJson('/api/v1/super-admin/unit-conversions/UC_FREE')
            ->assertOk()
            ->assertJsonPath('data.status', 'DELETED');
    }

    private function createPlan(string $code): Plan
    {
        $plan = Plan::create([
            'code' => $code,
            'name' => "{$code} Name",
            'description' => 'Test plan',
            'visibility' => 'PUBLIC',
            'price_paise' => 49900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        PlanFeature::create([
            'plan_id' => $plan->id,
            'feature_key' => 'billing',
            'is_enabled' => true,
        ]);

        PlanLimit::create([
            'plan_id' => $plan->id,
            'limit_key' => 'products',
            'limit_value' => 100,
            'period_type' => PlanLimit::PERIOD_TOTAL,
        ]);

        return $plan;
    }

    private function makeUser(string $id, string $name, string $email, string $role, ?string $businessId = null): User
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'password' => 'hashed',
            'role' => $role,
            'status' => 'ACTIVE',
            'business_id' => $businessId,
            'is_active' => true,
        ]);
        $user->save();

        return $user;
    }
}
