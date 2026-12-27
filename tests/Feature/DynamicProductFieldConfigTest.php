<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureSubscriptionEntitlement;
use App\Models\Business;
use App\Models\ProductFieldDefinition;
use App\Models\User;
use App\Services\Subscription\SubscriptionLimitEnforcer;
use App\Http\Controllers\Api\V1\SyncController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DynamicProductFieldConfigTest extends TestCase
{
    private User $superAdmin;

    private User $ordinaryAdmin;

    private User $ownerA;

    private User $ownerB;

    private Business $bizA;

    private Business $bizB;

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

        Schema::create('business_types', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('name', 120)->nullable();
            $table->string('status', 32)->default('active');
            $table->timestamps();
        });
        DB::table('business_types')->insert([
            'id' => 'BT-ELECTRICAL',
            'name' => 'Electrical',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('product_categories', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('name', 120);
            $table->string('slug', 120)->nullable();
            $table->text('description')->nullable();
            $table->integer('display_order')->default(0);
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('business_type_category', function (Blueprint $table): void {
            $table->id();
            $table->string('business_type_id', 100);
            $table->string('category_id', 100);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('business_id', 100)->nullable()->index();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('status', 50)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('business_id', 100)->nullable()->index();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('status', 50)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlet_products', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('status', 50)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('product_subcategories', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('category_id', 100)->index();
            $table->string('name', 120);
            $table->string('slug', 120)->nullable();
            $table->integer('display_order')->default(0);
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('super_admin_id', 255)->nullable();
            $table->string('module', 100)->nullable();
            $table->string('record_id', 255)->nullable();
            $table->string('action', 50)->nullable();
            $table->json('previous_values')->nullable();
            $table->json('updated_values')->nullable();
            $table->string('status', 50)->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_12_14_000011_create_product_field_definitions_tables.php'))->up();
        (require database_path('migrations/2026_12_20_000012_add_subcategory_to_product_field_definitions_tables.php'))->up();

        DB::table('product_categories')->insertOrIgnore([
            'id' => 'CAT_PAINTS',
            'name' => 'Paints',
            'slug' => 'paints',
            'display_order' => 2,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_subcategories')->insert([
            [
                'id' => 'SUB_ELEC_MOBILE',
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'name' => 'Mobile',
                'slug' => 'mobile',
                'display_order' => 1,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'SUB_ELEC_TV',
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'name' => 'Television',
                'slug' => 'television',
                'display_order' => 2,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'SUB_PAINTS_WALL',
                'category_id' => 'CAT_PAINTS',
                'name' => 'Wall Paint',
                'slug' => 'wall-paint',
                'display_order' => 1,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->superAdmin = $this->createUser('SU-CFG-1', 'SUPER_ADMIN', 'su-cfg@example.test');
        $this->ordinaryAdmin = $this->createUser('ADM-CFG-1', 'ADMIN', 'adm-cfg@example.test');
        $this->ownerA = $this->createUser('OWN-CFG-A', 'OWNER', 'own-a@example.test', 'BIZ-CFG-A');
        $this->ownerB = $this->createUser('OWN-CFG-B', 'OWNER', 'own-b@example.test', 'BIZ-CFG-B');

        $this->bizA = $this->createBusiness('BIZ-CFG-A', (string) $this->ownerA->id);
        $this->bizB = $this->createBusiness('BIZ-CFG-B', (string) $this->ownerB->id);

        // Isolate this test from subscription billing tables while keeping business ownership & permissions intact.
        $this->withoutMiddleware(EnsureSubscriptionEntitlement::class);
        $this->mock(SubscriptionLimitEnforcer::class, function ($mock): void {
            $mock->shouldReceive('enforceResourceLimit')->andReturnNull();
        });
    }

    public function test_authorization_and_electronics_pilot_category_seed(): void
    {
        $this->assertTrue(
            DB::table('product_categories')->where('id', 'SYS_CATEGORY_ELECTRONICS')->exists()
        );

        $payload = [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'model_number',
            'field_label' => 'Model Number',
            'field_type' => 'TEXT',
        ];

        $this->postJson('/api/v1/superuser/field-definitions', $payload)->assertStatus(401);

        Sanctum::actingAs($this->ownerA);
        $this->postJson('/api/v1/superuser/field-definitions', $payload)->assertStatus(403);

        Sanctum::actingAs($this->ordinaryAdmin);
        $this->postJson('/api/v1/superuser/field-definitions', $payload)->assertStatus(403);

        Sanctum::actingAs($this->superAdmin);
        $res = $this->postJson('/api/v1/superuser/field-definitions', $payload)->assertStatus(201);
        $res->assertJsonPath('data.definition.field_key', 'model_number');
        $res->assertJsonPath('data.config_version', 1);

        // Business B cannot query Business A's endpoint
        Sanctum::actingAs($this->ownerB);
        $this->getJson('/api/v1/product-field-definitions?business_id=BIZ-CFG-A&category_id=SYS_CATEGORY_ELECTRONICS')
            ->assertStatus(403);
    }

    public function test_rejects_arbitrary_expressions_sql_invalid_constraints_and_key_mutation(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Unsafe executable/SQL rule rejected
        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'unsafe_rule',
            'field_label' => 'Unsafe',
            'field_type' => 'TEXT',
            'validation_rules' => [
                'sql' => 'SELECT * FROM users',
            ],
        ])->assertStatus(422);

        // Non-product entity rejected in Phase 1
        $this->postJson('/api/v1/superuser/field-definitions', [
            'entity_type' => 'CUSTOMER',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'cust_field',
            'field_label' => 'Customer Field',
            'field_type' => 'TEXT',
        ])->assertStatus(422);

        // Choice type without options rejected
        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'voltage_rating',
            'field_label' => 'Voltage Rating',
            'field_type' => 'DROPDOWN',
            'options' => [],
        ])->assertStatus(422);

        // Create valid definition and confirm field_key immutability on edit
        $created = $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'wattage',
            'field_label' => 'Power Wattage',
            'field_type' => 'NUMBER',
            'validation_rules' => ['min' => 1, 'max' => 5000],
        ])->assertStatus(201);

        $defId = (string) $created->json('data.definition.id');
        $this->putJson("/api/v1/superuser/field-definitions/{$defId}", [
            'field_key' => 'changed_key',
            'field_label' => 'Wattage Updated',
        ])->assertStatus(422);
    }

    public function test_all_seven_types_versioning_tenant_isolation_and_server_validation(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $definitions = [
            [
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'field_key' => 'model_code',
                'field_label' => 'Model Code',
                'field_type' => 'TEXT',
                'is_required' => true,
                'validation_rules' => ['min_length' => 3, 'max_length' => 32],
                'display_order' => 10,
            ],
            [
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'field_key' => 'warranty_months',
                'field_label' => 'Warranty (Months)',
                'field_type' => 'NUMBER',
                'is_required' => true,
                'validation_rules' => ['min' => 0, 'max' => 120],
                'display_order' => 20,
            ],
            [
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'field_key' => 'power_rating_kw',
                'field_label' => 'Power Rating (kW)',
                'field_type' => 'DECIMAL',
                'is_required' => false,
                'validation_rules' => ['min' => 0.1, 'max' => 50.0, 'decimal_places' => 2],
                'display_order' => 30,
            ],
            [
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'field_key' => 'serial_tracking_enabled',
                'field_label' => 'Serial Tracking Required',
                'field_type' => 'BOOLEAN',
                'is_required' => true,
                'display_order' => 40,
            ],
            [
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'field_key' => 'release_date',
                'field_label' => 'Release Date',
                'field_type' => 'DATE',
                'is_required' => false,
                'validation_rules' => ['min_date' => '2020-01-01', 'max_date' => '2030-12-31'],
                'display_order' => 50,
            ],
            [
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'field_key' => 'energy_star_rating',
                'field_label' => 'Energy Rating',
                'field_type' => 'DROPDOWN',
                'is_required' => true,
                'options' => ['3 Star', '4 Star', '5 Star'],
                'display_order' => 60,
            ],
            [
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'field_key' => 'connectivity_ports',
                'field_label' => 'Connectivity Ports',
                'field_type' => 'MULTI_SELECT',
                'is_required' => false,
                'options' => ['HDMI', 'USB-C', 'Ethernet', 'Wi-Fi'],
                'validation_rules' => ['min_selected' => 1, 'max_selected' => 3],
                'display_order' => 70,
            ],
        ];

        $ids = [];
        foreach ($definitions as $idx => $def) {
            $r = $this->postJson('/api/v1/superuser/field-definitions', $def)->assertStatus(201);
            $ids[] = (string) $r->json('data.definition.id');
            $this->assertSame($idx + 1, (int) $r->json('data.config_version'));
        }

        // Reorder first two fields and confirm config_version increments
        $reorderRes = $this->postJson('/api/v1/superuser/field-definitions/reorder', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'ordered_ids' => array_merge([$ids[1], $ids[0]], array_slice($ids, 2)),
        ])->assertStatus(200);
        $this->assertSame(8, (int) $reorderRes->json('data.config_version'));

        // Business-scoped field for bizA MUST NOT leak to bizB
        $bizADef = $this->postJson('/api/v1/superuser/field-definitions', [
            'business_id' => $this->bizA->id,
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'biz_a_asset_tag',
            'field_label' => 'Biz A Asset Tag',
            'field_type' => 'TEXT',
            'is_required' => false,
            'display_order' => 80,
        ])->assertStatus(201);
        $this->assertSame(9, (int) $bizADef->json('data.config_version'));

        Sanctum::actingAs($this->ownerA);
        $resA = $this->getJson("/api/v1/product-field-definitions?business_id={$this->bizA->id}&category_id=SYS_CATEGORY_ELECTRONICS")
            ->assertStatus(200);
        $keysA = array_column($resA->json('data.fields'), 'field_key');
        $this->assertContains('biz_a_asset_tag', $keysA);
        $this->assertSame('warranty_months', $keysA[0]);

        Sanctum::actingAs($this->ownerB);
        $resB = $this->getJson("/api/v1/product-field-definitions?business_id={$this->bizB->id}&category_id=SYS_CATEGORY_ELECTRONICS")
            ->assertStatus(200);
        $keysB = array_column($resB->json('data.fields'), 'field_key');
        $this->assertNotContains('biz_a_asset_tag', $keysB);

        // Business B cannot submit Business A's field key (strict tenant isolation)
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizB->id,
            'name' => 'Smart TV 55',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'custom_fields' => [
                'model_code' => 'TV55-PRO',
                'warranty_months' => 24,
                'serial_tracking_enabled' => true,
                'energy_star_rating' => '5 Star',
                'biz_a_asset_tag' => 'LEAK-ATTEMPT',
            ],
        ])->assertStatus(422);

        // Missing required fields & invalid constraint values rejected by server
        Sanctum::actingAs($this->ownerA);
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Invalid Fridge',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'custom_fields' => [
                'model_code' => 'A', // too short
                'warranty_months' => 12.5, // not whole integer
                'power_rating_kw' => 1.2345, // too many decimals
                'serial_tracking_enabled' => 'maybe', // invalid bool
                'release_date' => '2026-02-30', // invalid date
                'energy_star_rating' => '9 Star', // invalid dropdown option
                'connectivity_ports' => ['HDMI', 'INVALID_PORT'],
            ],
        ])->assertStatus(422);

        // Valid product creation with all 7 field types persists customFields + version
        Sanctum::actingAs($this->ownerA);
        $validProd = $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Inverter AC 1.5T',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_TV',
            'custom_fields' => [
                'model_code' => 'AC-INV-150',
                'warranty_months' => 24,
                'power_rating_kw' => 1.45,
                'serial_tracking_enabled' => true,
                'release_date' => '2026-06-15',
                'energy_star_rating' => '5 Star',
                'connectivity_ports' => ['Wi-Fi', 'USB-C'],
                'biz_a_asset_tag' => 'ASSET-A-01',
            ],
        ])->assertStatus(201);

        $productId = (string) $validProd->json('data.product.productId');
        $this->assertSame('AC-INV-150', $validProd->json('data.product.customFields.model_code'));
        $this->assertSame(9, (int) $validProd->json('data.product.customFieldConfigVersion'));

        // Disable required dropdown field (energy_star_rating) -> no longer required,
        // existing product retains historical value safely, new writes to disabled field rejected.
        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/v1/superuser/field-definitions/{$ids[5]}/toggle", [
            'is_enabled' => false,
        ])->assertStatus(200);

        Sanctum::actingAs($this->ownerA);
        // Updating other active fields preserves historical energy_star_rating safely
        $updatedProd = $this->putJson("/api/v1/products/{$productId}", [
            'custom_fields' => [
                'model_code' => 'AC-INV-150-V2',
                'warranty_months' => 36,
                'serial_tracking_enabled' => false,
                'energy_star_rating' => '5 Star',
            ],
        ])->assertStatus(200);
        $this->assertSame('5 Star', $updatedProd->json('data.customFields.energy_star_rating'));

        // Attempting to write a NEW value into disabled energy_star_rating fails closed
        $this->putJson("/api/v1/products/{$productId}", [
            'custom_fields' => [
                'model_code' => 'AC-INV-150-V2',
                'warranty_months' => 36,
                'serial_tracking_enabled' => false,
                'energy_star_rating' => '4 Star',
            ],
        ])->assertStatus(422);

        // New product omitting disabled energy_star_rating succeeds cleanly
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Smart Plug',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_TV',
            'custom_fields' => [
                'model_code' => 'PLUG-01',
                'warranty_months' => 12,
                'serial_tracking_enabled' => true,
            ],
        ])->assertStatus(201);

        // Unknown fields on create or update rejected cleanly
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Unknown Field Product',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'custom_fields' => [
                'model_code' => 'UNK-01',
                'warranty_months' => 12,
                'serial_tracking_enabled' => true,
                'hacker_injected_key' => 'evil',
            ],
        ])->assertStatus(422);
    }

    public function test_sync_commit_enforces_product_custom_field_validation_parity_and_atomicity(): void
    {
        if (! Schema::hasTable('brands')) {
            Schema::create('brands', function (Blueprint $table): void {
                $table->string('id', 100)->primary();
                $table->string('document_path', 500)->nullable();
                $table->string('business_id', 100)->nullable()->index();
                $table->string('tenant_id', 100)->nullable();
                $table->string('status', 50)->default('ACTIVE');
                $table->tinyInteger('is_deleted')->default(0);
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }

        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'warranty_months',
            'field_label' => 'Warranty Months',
            'field_type' => 'NUMBER',
            'is_required' => true,
            'validation_rules' => ['min' => 0, 'max' => 60],
            'display_order' => 10,
        ])->assertStatus(201);

        $ratingRes = $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'energy_rating',
            'field_label' => 'Energy Rating',
            'field_type' => 'DROPDOWN',
            'is_required' => true,
            'options' => ['3 Star', '4 Star', '5 Star'],
            'display_order' => 20,
        ])->assertStatus(201);
        $ratingId = (string) $ratingRes->json('data.definition.id');

        $this->postJson('/api/v1/superuser/field-definitions', [
            'business_id' => $this->bizA->id,
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'biz_a_asset_tag',
            'field_label' => 'Biz A Asset Tag',
            'field_type' => 'TEXT',
            'is_required' => false,
            'display_order' => 30,
        ])->assertStatus(201);

        // 1. Valid custom fields pass through /api/v1/sync/documents:commit atomically
        Sanctum::actingAs($this->ownerA);
        $this->postJson('/api/v1/sync/documents:commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/products/PROD-SYNC-1',
                        'fields' => SyncController::encodeFields([
                            'productId' => 'PROD-SYNC-1',
                            'businessId' => $this->bizA->id,
                            'tenantId' => $this->ownerA->id,
                            'productName' => 'Sync Smart Fridge',
                            'categoryId' => 'SYS_CATEGORY_ELECTRONICS',
                            'subcategoryId' => 'SUB_ELEC_TV',
                            'status' => 'ACTIVE',
                            'customFields' => [
                                'warranty_months' => 24,
                                'energy_rating' => '5 Star',
                                'biz_a_asset_tag' => 'TAG-A-9',
                            ],
                        ]),
                    ],
                ],
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/product_variants/VAR-SYNC-1',
                        'fields' => SyncController::encodeFields([
                            'variantId' => 'VAR-SYNC-1',
                            'productId' => 'PROD-SYNC-1',
                            'businessId' => $this->bizA->id,
                            'tenantId' => $this->ownerA->id,
                            'sellingPrice' => 3200000,
                            'status' => 'ACTIVE',
                        ]),
                    ],
                ],
            ],
        ])->assertStatus(200);

        $savedRow = DB::table('products')->where('id', 'PROD-SYNC-1')->first();
        $this->assertNotNull($savedRow);
        $savedFields = json_decode((string) $savedRow->payload, true)['fields'] ?? [];
        $this->assertSame(24, $savedFields['customFields']['warranty_months'] ?? null);
        $this->assertSame('5 Star', $savedFields['customFields']['energy_rating'] ?? null);
        $this->assertSame('TAG-A-9', $savedFields['customFields']['biz_a_asset_tag'] ?? null);
        $this->assertSame(3, (int) ($savedFields['customFieldConfigVersion'] ?? 0));

        // 2, 3 & 6. Unknown field & invalid type/option rejected with 422 AND zero partial commit in batch
        $unknownAndInvalidRes = $this->postJson('/api/v1/sync/documents:commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/brands/BR-ATOMIC-FAIL',
                        'fields' => SyncController::encodeFields([
                            'brandId' => 'BR-ATOMIC-FAIL',
                            'businessId' => $this->bizA->id,
                            'tenantId' => $this->ownerA->id,
                            'name' => 'Should Rollback',
                            'status' => 'ACTIVE',
                        ]),
                    ],
                ],
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/products/PROD-SYNC-FAIL',
                        'fields' => SyncController::encodeFields([
                            'productId' => 'PROD-SYNC-FAIL',
                            'businessId' => $this->bizA->id,
                            'tenantId' => $this->ownerA->id,
                            'productName' => 'Broken Sync Unit',
                            'categoryId' => 'SYS_CATEGORY_ELECTRONICS',
                            'subcategoryId' => 'SUB_ELEC_TV',
                            'status' => 'ACTIVE',
                            'customFields' => [
                                'warranty_months' => 120,
                                'energy_rating' => 'Invalid Star',
                                'injected_unknown' => 'bad',
                            ],
                        ]),
                    ],
                ],
            ],
        ])->assertStatus(422);

        $unknownAndInvalidRes->assertJsonPath('error.code', 422);
        $unknownAndInvalidRes->assertJsonPath('error.status', 'INVALID_ARGUMENT');
        $this->assertArrayHasKey('custom_fields.warranty_months', $unknownAndInvalidRes->json('error.details'));
        $this->assertArrayHasKey('custom_fields.energy_rating', $unknownAndInvalidRes->json('error.details'));
        $this->assertArrayHasKey('custom_fields.injected_unknown', $unknownAndInvalidRes->json('error.details'));
        $this->assertFalse(DB::table('brands')->where('id', 'BR-ATOMIC-FAIL')->exists());
        $this->assertFalse(DB::table('products')->where('id', 'PROD-SYNC-FAIL')->exists());

        // 4. Cross-business definition isolation enforced in sync commit
        Sanctum::actingAs($this->ownerB);
        $crossBizRes = $this->postJson('/api/v1/sync/documents:commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/products/PROD-SYNC-B-LEAK',
                        'fields' => SyncController::encodeFields([
                            'productId' => 'PROD-SYNC-B-LEAK',
                            'businessId' => $this->bizB->id,
                            'tenantId' => $this->ownerB->id,
                            'productName' => 'Biz B Product',
                            'categoryId' => 'SYS_CATEGORY_ELECTRONICS',
                            'subcategoryId' => 'SUB_ELEC_TV',
                            'status' => 'ACTIVE',
                            'customFields' => [
                                'warranty_months' => 12,
                                'energy_rating' => '4 Star',
                                'biz_a_asset_tag' => 'CROSS-BIZ-ATTEMPT',
                            ],
                        ]),
                    ],
                ],
            ],
        ])->assertStatus(422);
        $this->assertArrayHasKey('custom_fields.biz_a_asset_tag', $crossBizRes->json('error.details'));
        $this->assertFalse(DB::table('products')->where('id', 'PROD-SYNC-B-LEAK')->exists());

        // 5. Configuration drift while offline: SuperUser disables energy_rating & adds new required voltage_v
        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/v1/superuser/field-definitions/{$ratingId}/toggle", [
            'is_enabled' => false,
        ])->assertStatus(200);
        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'voltage_v',
            'field_label' => 'Operating Voltage (V)',
            'field_type' => 'NUMBER',
            'is_required' => true,
            'display_order' => 25,
        ])->assertStatus(201);

        // Offline update modifying disabled energy_rating & missing new required voltage_v fails 422 cleanly
        Sanctum::actingAs($this->ownerA);
        $driftRes = $this->postJson('/api/v1/sync/documents:commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/products/PROD-SYNC-1',
                        'fields' => SyncController::encodeFields([
                            'productId' => 'PROD-SYNC-1',
                            'businessId' => $this->bizA->id,
                            'categoryId' => 'SYS_CATEGORY_ELECTRONICS',
                            'customFields' => [
                                'warranty_months' => 36,
                                'energy_rating' => '3 Star',
                            ],
                        ]),
                    ],
                ],
            ],
        ])->assertStatus(422);
        $this->assertArrayHasKey('custom_fields.energy_rating', $driftRes->json('error.details'));
        $this->assertArrayHasKey('custom_fields.voltage_v', $driftRes->json('error.details'));

        // Retry after review preserving historical energy_rating + providing voltage_v succeeds cleanly
        $this->postJson('/api/v1/sync/documents:commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/products/PROD-SYNC-1',
                        'fields' => SyncController::encodeFields([
                            'productId' => 'PROD-SYNC-1',
                            'businessId' => $this->bizA->id,
                            'categoryId' => 'SYS_CATEGORY_ELECTRONICS',
                            'customFields' => [
                                'warranty_months' => 36,
                                'energy_rating' => '5 Star',
                                'voltage_v' => 230,
                            ],
                        ]),
                    ],
                ],
            ],
        ])->assertStatus(200);

        $reconciledRow = DB::table('products')->where('id', 'PROD-SYNC-1')->first();
        $reconciledFields = json_decode((string) $reconciledRow->payload, true)['fields'] ?? [];
        $this->assertSame('5 Star', $reconciledFields['customFields']['energy_rating'] ?? null);
        $this->assertSame(230, $reconciledFields['customFields']['voltage_v'] ?? null);
        $this->assertSame(36, $reconciledFields['customFields']['warranty_months'] ?? null);
        $this->assertSame(5, (int) ($reconciledFields['customFieldConfigVersion'] ?? 0));

        // 7. Existing non-product sync operations remain unaffected
        $this->postJson('/api/v1/sync/documents:commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/brands/BR-NON-PROD-1',
                        'fields' => SyncController::encodeFields([
                            'brandId' => 'BR-NON-PROD-1',
                            'businessId' => $this->bizA->id,
                            'tenantId' => $this->ownerA->id,
                            'name' => 'Unrelated Brand',
                            'status' => 'ACTIVE',
                        ]),
                    ],
                ],
            ],
        ])->assertStatus(200);
        $this->assertTrue(DB::table('brands')->where('id', 'BR-NON-PROD-1')->exists());
    }

    public function test_index_for_business_returns_disabled_keys_without_cross_tenant_leakage(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $defA = $this->postJson('/api/v1/superuser/field-definitions', [
            'business_id' => $this->bizA->id,
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'serial_tag',
            'field_label' => 'Serial Tag',
            'field_type' => 'TEXT',
            'is_enabled' => true,
        ])->assertStatus(201);
        $defAId = (string) $defA->json('data.definition.id');

        $defB = $this->postJson('/api/v1/superuser/field-definitions', [
            'business_id' => $this->bizB->id,
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'biz_b_legacy',
            'field_label' => 'Biz B Legacy',
            'field_type' => 'TEXT',
            'is_enabled' => true,
        ])->assertStatus(201);
        $defBId = (string) $defB->json('data.definition.id');

        $this->patchJson("/api/v1/superuser/field-definitions/{$defAId}/toggle", [
            'is_enabled' => false,
        ])->assertStatus(200);

        $this->patchJson("/api/v1/superuser/field-definitions/{$defBId}/toggle", [
            'is_enabled' => false,
        ])->assertStatus(200);

        Sanctum::actingAs($this->ownerA);
        $resA = $this->getJson("/api/v1/product-field-definitions?business_id={$this->bizA->id}&category_id=SYS_CATEGORY_ELECTRONICS")
            ->assertStatus(200);
        $resA->assertJsonPath('data.disabled_keys', ['serial_tag']);
        $this->assertNotContains('serial_tag', array_column($resA->json('data.fields'), 'field_key'));

        Sanctum::actingAs($this->ownerB);
        $resB = $this->getJson("/api/v1/product-field-definitions?business_id={$this->bizB->id}&category_id=SYS_CATEGORY_ELECTRONICS")
            ->assertStatus(200);
        $resB->assertJsonPath('data.disabled_keys', ['biz_b_legacy']);
        $this->assertNotContains('serial_tag', $resB->json('data.disabled_keys'));
    }

    public function test_construction_products_preserve_legacy_custom_attributes_on_post_and_put_while_enforcing_explicit_and_electronics_rules(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/superuser/field-definitions', [
            'business_id' => $this->bizA->id,
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'warranty_months',
            'field_label' => 'Warranty Months',
            'field_type' => 'NUMBER',
            'is_required' => true,
            'validation_rules' => ['min' => 0, 'max' => 60],
        ])->assertStatus(201);

        Sanctum::actingAs($this->ownerA);

        // 1. Construction POST with legacy attributeValues.customAttributes succeeds when no dynamic definitions apply
        $cementPost = $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'OPC 53 Cement',
            'category_id' => 'SYS_CATEGORY_CEMENT',
            'attributeValues' => [
                'customAttributes' => [
                    'bagWeightKg' => '50kg',
                    'Coat Spec' => 'Portland 53',
                ],
            ],
        ])->assertStatus(201);

        $cementId = (string) $cementPost->json('data.product.productId');
        $this->assertSame('50kg', $cementPost->json('data.product.attributeValues.customAttributes.bagWeightKg'));
        $this->assertSame('Portland 53', $cementPost->json('data.product.attributeValues.customAttributes.Coat Spec'));

        // 2. Construction PUT normalizing snake_case attribute_values also preserves legacy customAttributes
        $cementPut = $this->putJson("/api/v1/products/{$cementId}", [
            'attribute_values' => [
                'customAttributes' => [
                    'bagWeightKg' => '25kg',
                    'Coat Spec' => 'Rapid Hardening',
                ],
            ],
        ])->assertStatus(200);

        $this->assertSame('25kg', $cementPut->json('data.attributeValues.customAttributes.bagWeightKg'));
        $this->assertSame('Rapid Hardening', $cementPut->json('data.attributeValues.customAttributes.Coat Spec'));

        // 3. Explicit dynamic customFields submitted into a category without definitions is still rejected
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Invalid Custom Cement',
            'category_id' => 'SYS_CATEGORY_CEMENT',
            'custom_fields' => ['injected_field' => 'bad'],
        ])->assertStatus(422);

        $this->putJson("/api/v1/products/{$cementId}", [
            'customFields' => ['injected_field' => 'bad'],
        ])->assertStatus(422);

        // 4. Electronics dynamic field validation remains strictly enforced
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Invalid Electronics TV',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'custom_fields' => ['warranty_months' => 999],
        ])->assertStatus(422);

        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Valid Electronics TV',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_TV',
            'custom_fields' => ['warranty_months' => 24],
        ])->assertStatus(201);
    }

    public function test_phase2b1_subcategory_validation_ownership_and_sentinel_uniqueness(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // 1. Subcategory belonging to another category must be rejected (422)
        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_PAINTS_WALL',
            'field_key' => 'processor',
            'field_label' => 'Processor',
            'field_type' => 'TEXT',
        ])->assertStatus(422)->assertJsonValidationErrors(['subcategory_id']);

        // 2. Unknown subcategory must be rejected (422)
        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_NON_EXISTENT',
            'field_key' => 'processor',
            'field_label' => 'Processor',
            'field_type' => 'TEXT',
        ])->assertStatus(422)->assertJsonValidationErrors(['subcategory_id']);

        // 3. Sentinel uniqueness prevents duplicate category-wide (nullable subcategory_id) fields
        $catDef = $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'warranty_months',
            'field_label' => 'Warranty Months',
            'field_type' => 'NUMBER',
        ])->assertStatus(201)->json('data.definition');
        $this->assertNull($catDef['subcategory_id']);

        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'warranty_months',
            'field_label' => 'Duplicate Category Wide',
            'field_type' => 'NUMBER',
        ])->assertStatus(422)->assertJsonValidationErrors(['field_key']);

        // 4. Same field_key IS allowed when scoped to a valid subcategory of the same category
        $subDef = $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'field_key' => 'warranty_months',
            'field_label' => 'Mobile Warranty Override',
            'field_type' => 'NUMBER',
        ])->assertStatus(201)->json('data.definition');
        $this->assertSame('SUB_ELEC_MOBILE', $subDef['subcategory_id']);

        // 5. subcategory_id is immutable on update
        $this->putJson("/api/v1/superuser/field-definitions/{$subDef['id']}", [
            'subcategory_id' => 'SUB_ELEC_TV',
        ])->assertStatus(422)->assertJsonValidationErrors(['subcategory_id']);

        // 6. Business read rejects cross-category subcategory_id
        Sanctum::actingAs($this->ownerA);
        $this->getJson('/api/v1/product-field-definitions?business_id='.$this->bizA->id.'&category_id=SYS_CATEGORY_ELECTRONICS&subcategory_id=SUB_PAINTS_WALL')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['subcategory_id']);
    }

    public function test_phase2b1_four_tier_configuration_precedence_and_versioning(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // Tier 1: GLOBAL category
        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'warranty_months',
            'field_label' => 'Global Cat Warranty',
            'field_type' => 'NUMBER',
            'is_required' => false,
            'display_order' => 10,
        ])->assertStatus(201);

        // Inherited only at GLOBAL category level
        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'bis_certified',
            'field_label' => 'BIS Certified',
            'field_type' => 'BOOLEAN',
            'display_order' => 40,
        ])->assertStatus(201);

        // Tier 2: BUSINESS category (for bizA)
        $this->postJson('/api/v1/superuser/field-definitions', [
            'business_id' => $this->bizA->id,
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'warranty_months',
            'field_label' => 'BizA Cat Warranty',
            'field_type' => 'NUMBER',
            'is_required' => true,
            'display_order' => 10,
        ])->assertStatus(201);

        // Tier 3: GLOBAL subcategory (Mobile)
        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'field_key' => 'warranty_months',
            'field_label' => 'Global Mobile Warranty',
            'field_type' => 'NUMBER',
            'is_required' => false,
            'display_order' => 10,
        ])->assertStatus(201);

        $this->postJson('/api/v1/superuser/field-definitions', [
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'field_key' => 'processor',
            'field_label' => 'Processor',
            'field_type' => 'TEXT',
            'is_required' => true,
            'display_order' => 20,
        ])->assertStatus(201);

        // Tier 4: BUSINESS subcategory (bizA + Mobile)
        $this->postJson('/api/v1/superuser/field-definitions', [
            'business_id' => $this->bizA->id,
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'field_key' => 'warranty_months',
            'field_label' => 'BizA Mobile Warranty',
            'field_type' => 'NUMBER',
            'is_required' => true,
            'validation_rules' => ['min' => 6, 'max' => 36],
            'display_order' => 10,
        ])->assertStatus(201);

        Sanctum::actingAs($this->ownerA);

        // Category-only query (no subcategory) resolves Tier 2 over Tier 1
        $catOnly = $this->getJson('/api/v1/product-field-definitions?business_id='.$this->bizA->id.'&category_id=SYS_CATEGORY_ELECTRONICS')
            ->assertStatus(200)
            ->json('data');
        $byKeyCat = collect($catOnly['fields'])->keyBy('field_key');
        $this->assertSame('BizA Cat Warranty', $byKeyCat['warranty_months']['field_label']);
        $this->assertFalse($byKeyCat->has('processor'));
        $this->assertTrue($byKeyCat->has('bis_certified'));

        // Mobile query for bizA resolves Tier 4 over Tiers 1,2,3 and inherits Tier 1 + Tier 3 extras
        $bizAMobile = $this->getJson('/api/v1/product-field-definitions?business_id='.$this->bizA->id.'&category_id=SYS_CATEGORY_ELECTRONICS&subcategory_id=SUB_ELEC_MOBILE')
            ->assertStatus(200)
            ->json('data');
        $byKeyMobileA = collect($bizAMobile['fields'])->keyBy('field_key');
        $this->assertSame('BizA Mobile Warranty', $byKeyMobileA['warranty_months']['field_label']);
        $this->assertSame('Processor', $byKeyMobileA['processor']['field_label']);
        $this->assertSame('BIS Certified', $byKeyMobileA['bis_certified']['field_label']);

        // Mobile query for bizB resolves Tier 3 (Global Mobile) over Tier 1 (Global Category) and never leaks bizA
        Sanctum::actingAs($this->ownerB);
        $bizBMobile = $this->getJson('/api/v1/product-field-definitions?business_id='.$this->bizB->id.'&category_id=SYS_CATEGORY_ELECTRONICS&subcategory_id=SUB_ELEC_MOBILE')
            ->assertStatus(200)
            ->json('data');
        $byKeyMobileB = collect($bizBMobile['fields'])->keyBy('field_key');
        $this->assertSame('Global Mobile Warranty', $byKeyMobileB['warranty_months']['field_label']);
        $this->assertGreaterThan(0, $bizAMobile['config_version']);
    }

    public function test_phase2b1_product_versus_variant_entity_separation_and_core_fields_preserved(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $prodDef = $this->postJson('/api/v1/superuser/field-definitions', [
            'entity_type' => 'PRODUCT',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'field_key' => 'processor',
            'field_label' => 'Processor',
            'field_type' => 'TEXT',
            'is_required' => true,
        ])->assertStatus(201)->json('data.definition');
        $this->assertSame('PRODUCT', $prodDef['entity_type']);

        $ramDef = $this->postJson('/api/v1/superuser/field-definitions', [
            'entity_type' => 'VARIANT',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'field_key' => 'ram',
            'field_label' => 'RAM',
            'field_type' => 'DROPDOWN',
            'options' => ['8GB', '12GB'],
            'is_required' => true,
            'display_order' => 10,
        ])->assertStatus(201)->json('data.definition');
        $this->assertSame('VARIANT', $ramDef['entity_type']);

        $storageDef = $this->postJson('/api/v1/superuser/field-definitions', [
            'entity_type' => 'VARIANT',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'field_key' => 'storage',
            'field_label' => 'Storage',
            'field_type' => 'DROPDOWN',
            'options' => ['128GB', '256GB'],
            'is_required' => true,
            'display_order' => 20,
        ])->assertStatus(201)->json('data.definition');

        // Reorder VARIANT definitions without mixing PRODUCT
        $this->postJson('/api/v1/superuser/field-definitions/reorder', [
            'entity_type' => 'VARIANT',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'ordered_ids' => [$storageDef['id'], $ramDef['id']],
        ])->assertStatus(200);

        Sanctum::actingAs($this->ownerA);
        $productCfg = $this->getJson('/api/v1/product-field-definitions?business_id='.$this->bizA->id.'&entity_type=PRODUCT&category_id=SYS_CATEGORY_ELECTRONICS&subcategory_id=SUB_ELEC_MOBILE')
            ->assertStatus(200)
            ->json('data');
        $variantCfg = $this->getJson('/api/v1/product-field-definitions?business_id='.$this->bizA->id.'&entity_type=VARIANT&category_id=SYS_CATEGORY_ELECTRONICS&subcategory_id=SUB_ELEC_MOBILE')
            ->assertStatus(200)
            ->json('data');

        $this->assertSame(['processor'], array_column($productCfg['fields'], 'field_key'));
        $this->assertSame(['storage', 'ram'], array_column($variantCfg['fields'], 'field_key'));
    }

    public function test_phase2b1_variant_custom_field_validation_persistence_and_updates(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->postJson('/api/v1/superuser/field-definitions', [
            'entity_type' => 'PRODUCT',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'field_key' => 'processor',
            'field_label' => 'Processor',
            'field_type' => 'TEXT',
            'is_required' => true,
        ])->assertStatus(201);

        $ramDef = $this->postJson('/api/v1/superuser/field-definitions', [
            'entity_type' => 'VARIANT',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'field_key' => 'ram',
            'field_label' => 'RAM',
            'field_type' => 'DROPDOWN',
            'options' => ['8GB', '12GB'],
            'is_required' => true,
        ])->assertStatus(201)->json('data.definition');

        Sanctum::actingAs($this->ownerA);

        // Missing required variant field -> 422
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Phone Pro',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'custom_fields' => ['processor' => 'Snapdragon 8'],
            'variants' => [
                [
                    'name' => 'Base',
                    'sellingPrice' => 5000000,
                    'purchaseRate' => 4200000,
                    'mrp' => 5499900,
                    'barcode' => 'BC-MISS-1',
                    'custom_fields' => [],
                ],
            ],
        ])->assertStatus(422);

        // Unknown variant field -> 422
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Phone Pro',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'custom_fields' => ['processor' => 'Snapdragon 8'],
            'variants' => [
                [
                    'name' => '8GB / 128GB',
                    'sellingPrice' => 5000000,
                    'custom_fields' => ['ram' => '8GB', 'rogue_var_key' => 'hack'],
                ],
            ],
        ])->assertStatus(422);

        // Valid create with two variants + independent core SKU/barcode/price
        $createRes = $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Phone Pro',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_MOBILE',
            'custom_fields' => ['processor' => 'Snapdragon 8'],
            'variants' => [
                [
                    'name' => '8GB Black',
                    'sku' => 'PHN-8G-BLK',
                    'barcode' => '8900001001',
                    'sellingPrice' => 5000000,
                    'purchaseRate' => 4200000,
                    'mrp' => 5499900,
                    'custom_fields' => ['ram' => '8GB'],
                ],
                [
                    'name' => '12GB Titanium',
                    'sku' => 'PHN-12G-TIT',
                    'barcode' => '8900001002',
                    'sellingPrice' => 6000000,
                    'purchaseRate' => 5000000,
                    'mrp' => 6499900,
                    'custom_fields' => ['ram' => '12GB'],
                ],
            ],
        ])->assertStatus(201);

        $product = $createRes->json('data.product');
        $productId = (string) $product['productId'];
        $this->assertSame(['processor' => 'Snapdragon 8'], $product['customFields']);
        $this->assertCount(2, $product['variants']);
        $this->assertSame(['ram' => '8GB'], $product['variants'][0]['customFields']);
        $this->assertSame('PHN-8G-BLK', $product['variants'][0]['sku']);
        $this->assertSame(5000000, $product['variants'][0]['sellingPrice']);
        $this->assertSame(['ram' => '12GB'], $product['variants'][1]['customFields']);

        // Disable 'ram' -> updating price without changing 'ram' preserves historical variant value; new write rejected
        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/v1/superuser/field-definitions/{$ramDef['id']}/toggle", [
            'is_enabled' => false,
        ])->assertStatus(200);

        Sanctum::actingAs($this->ownerA);
        $v0Id = (string) $product['variants'][0]['variantId'];
        $updateOk = $this->putJson("/api/v1/products/{$productId}", [
            'variants' => [
                [
                    'variantId' => $v0Id,
                    'sellingPrice' => 4800000,
                ],
            ],
        ])->assertStatus(200);
        $this->assertSame(4800000, $updateOk->json('data.variants.0.sellingPrice'));
        $this->assertSame(['ram' => '8GB'], $updateOk->json('data.variants.0.customFields'));

        $this->putJson("/api/v1/products/{$productId}", [
            'variants' => [
                [
                    'variantId' => $v0Id,
                    'custom_fields' => ['ram' => '12GB'],
                ],
            ],
        ])->assertStatus(422);

        // Standalone product without definitions or custom fields continues working cleanly
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA->id,
            'name' => 'Legacy Plain Item',
            'category_id' => 'CAT_PAINTS',
            'subcategory_id' => 'SUB_PAINTS_WALL',
            'variants' => [
                ['name' => '1 Ltr', 'sellingPrice' => 25000],
            ],
        ])->assertStatus(201);
    }

    public function test_phase2b1_sync_commit_validates_variant_custom_fields_and_preserves_legacy_variants(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/superuser/field-definitions', [
            'entity_type' => 'PRODUCT',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_TV',
            'field_key' => 'display_tech',
            'field_label' => 'Display Technology',
            'field_type' => 'DROPDOWN',
            'options' => ['LED', 'QLED', 'OLED'],
            'is_required' => true,
        ])->assertStatus(201);

        $this->postJson('/api/v1/superuser/field-definitions', [
            'entity_type' => 'VARIANT',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SUB_ELEC_TV',
            'field_key' => 'screen_size',
            'field_label' => 'Screen Size',
            'field_type' => 'DROPDOWN',
            'options' => ['43"', '55"', '65"'],
            'is_required' => true,
        ])->assertStatus(201);

        Sanctum::actingAs($this->ownerA);

        // Invalid variant option in sync commit -> 422 and atomic rollback (neither product nor variant saved)
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'products/PROD-SYNC-TV-1',
                        'fields' => [
                            'productId' => ['stringValue' => 'PROD-SYNC-TV-1'],
                            'businessId' => ['stringValue' => $this->bizA->id],
                            'name' => ['stringValue' => 'Smart TV'],
                            'categoryId' => ['stringValue' => 'SYS_CATEGORY_ELECTRONICS'],
                            'subcategoryId' => ['stringValue' => 'SUB_ELEC_TV'],
                            'customFields' => ['mapValue' => ['fields' => ['display_tech' => ['stringValue' => 'QLED']]]],
                        ],
                    ],
                ],
                [
                    'update' => [
                        'name' => 'product_variants/VAR-SYNC-TV-1',
                        'fields' => [
                            'variantId' => ['stringValue' => 'VAR-SYNC-TV-1'],
                            'productId' => ['stringValue' => 'PROD-SYNC-TV-1'],
                            'businessId' => ['stringValue' => $this->bizA->id],
                            'name' => ['stringValue' => '99 inch'],
                            'customFields' => ['mapValue' => ['fields' => ['screen_size' => ['stringValue' => '99"']]]],
                        ],
                    ],
                ],
            ],
        ])->assertStatus(422);

        $this->assertNull(DB::table('products')->where('id', 'PROD-SYNC-TV-1')->first());
        $this->assertNull(DB::table('product_variants')->where('id', 'VAR-SYNC-TV-1')->first());

        // Valid batch with variant written BEFORE parent product in writes array still resolves parent category/subcategory
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'product_variants/VAR-SYNC-TV-1',
                        'fields' => [
                            'variantId' => ['stringValue' => 'VAR-SYNC-TV-1'],
                            'productId' => ['stringValue' => 'PROD-SYNC-TV-1'],
                            'businessId' => ['stringValue' => $this->bizA->id],
                            'name' => ['stringValue' => '55 inch'],
                            'sellingPrice' => ['integerValue' => '4500000'],
                            'customFields' => ['mapValue' => ['fields' => ['screen_size' => ['stringValue' => '55"']]]],
                        ],
                    ],
                ],
                [
                    'update' => [
                        'name' => 'products/PROD-SYNC-TV-1',
                        'fields' => [
                            'productId' => ['stringValue' => 'PROD-SYNC-TV-1'],
                            'businessId' => ['stringValue' => $this->bizA->id],
                            'name' => ['stringValue' => 'Smart TV'],
                            'categoryId' => ['stringValue' => 'SYS_CATEGORY_ELECTRONICS'],
                            'subcategoryId' => ['stringValue' => 'SUB_ELEC_TV'],
                            'customFields' => ['mapValue' => ['fields' => ['display_tech' => ['stringValue' => 'QLED']]]],
                        ],
                    ],
                ],
            ],
        ])->assertStatus(200);

        $savedVarRow = DB::table('product_variants')->where('id', 'VAR-SYNC-TV-1')->first();
        $this->assertNotNull($savedVarRow);
        $savedVarFields = SyncController::decodeFields(json_decode((string) $savedVarRow->payload, true)['fields']);
        $this->assertSame(['screen_size' => '55"'], $savedVarFields['customFields']);
        $this->assertSame('55"', $savedVarFields['attributeValues']['customAttributes']['screen_size']);
        $this->assertSame(4500000, $savedVarFields['sellingPrice']);

        // Legacy variant without dynamic definitions preserves legacy attributeValues cleanly
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'products/PROD-SYNC-LEGACY-1',
                        'fields' => [
                            'productId' => ['stringValue' => 'PROD-SYNC-LEGACY-1'],
                            'businessId' => ['stringValue' => $this->bizA->id],
                            'name' => ['stringValue' => 'Wall Emulsion'],
                            'categoryId' => ['stringValue' => 'CAT_PAINTS'],
                            'subcategoryId' => ['stringValue' => 'SUB_PAINTS_WALL'],
                        ],
                    ],
                ],
                [
                    'update' => [
                        'name' => 'product_variants/VAR-SYNC-LEGACY-1',
                        'fields' => [
                            'variantId' => ['stringValue' => 'VAR-SYNC-LEGACY-1'],
                            'productId' => ['stringValue' => 'PROD-SYNC-LEGACY-1'],
                            'businessId' => ['stringValue' => $this->bizA->id],
                            'name' => ['stringValue' => '20L Bucket'],
                            'attributeValues' => ['mapValue' => ['fields' => ['packSize' => ['stringValue' => '20L']]]],
                        ],
                    ],
                ],
            ],
        ])->assertStatus(200);

        $legacyVarRow = DB::table('product_variants')->where('id', 'VAR-SYNC-LEGACY-1')->first();
        $legacyVarFields = SyncController::decodeFields(json_decode((string) $legacyVarRow->payload, true)['fields']);
        $this->assertSame('20L', $legacyVarFields['attributeValues']['packSize']);
    }

    private function createUser(string $id, string $role, string $email, ?string $businessId = null): User
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'name' => $id,
            'email' => $email,
            'role' => $role,
            'status' => 'ACTIVE',
            'business_id' => $businessId,
            'password' => 'hashed',
            'is_active' => true,
        ]);
        $user->save();

        return $user;
    }

    private function createBusiness(string $id, string $ownerUid): Business
    {
        $business = new Business;
        $business->forceFill([
            'id' => $id,
            'business_id' => $id,
            'owner_uid' => $ownerUid,
            'name' => "Store {$id}",
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['businessId' => $id, 'fields' => ['ownerUid' => $ownerUid]],
        ]);
        $business->save();

        return $business;
    }

    public function test_subcategory_migration_down_restores_original_unique_indexes(): void
    {
        $migration = require database_path('migrations/2026_12_20_000012_add_subcategory_to_product_field_definitions_tables.php');

        $migration->down();

        $this->assertFalse(Schema::hasColumn('product_field_definitions', 'subcategory_id'));
        $this->assertFalse(Schema::hasColumn('product_field_definitions', 'subcategory_scope_key'));
        $this->assertFalse(Schema::hasColumn('product_field_config_versions', 'subcategory_id'));
        $this->assertFalse(Schema::hasColumn('product_field_config_versions', 'subcategory_scope_key'));

        $pfdIndexes = array_map(
            static fn ($row): string => (string) ($row->name ?? ''),
            DB::select("PRAGMA index_list('product_field_definitions')")
        );
        $this->assertContains('pfd_scope_entity_cat_key_unique', $pfdIndexes);
        $this->assertNotContains('pfd_scope_entity_cat_sub_key_unique', $pfdIndexes);
        $this->assertNotContains('pfd_entity_cat_sub_enabled_order_idx', $pfdIndexes);

        $pfcvIndexes = array_map(
            static fn ($row): string => (string) ($row->name ?? ''),
            DB::select("PRAGMA index_list('product_field_config_versions')")
        );
        $this->assertContains('pfcv_scope_entity_cat_unique', $pfcvIndexes);
        $this->assertNotContains('pfcv_scope_entity_cat_sub_unique', $pfcvIndexes);

        // Re-apply up() cleanly to confirm round-trip compatibility
        $migration->up();

        $this->assertTrue(Schema::hasColumn('product_field_definitions', 'subcategory_id'));
        $this->assertTrue(Schema::hasColumn('product_field_definitions', 'subcategory_scope_key'));
        $this->assertTrue(Schema::hasColumn('product_field_config_versions', 'subcategory_id'));
        $this->assertTrue(Schema::hasColumn('product_field_config_versions', 'subcategory_scope_key'));
    }
}
