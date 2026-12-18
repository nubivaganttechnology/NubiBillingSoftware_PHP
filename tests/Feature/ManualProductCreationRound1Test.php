<?php

namespace Tests\Feature;

use App\Exceptions\SubscriptionException;
use App\Http\Middleware\EnsureSubscriptionEntitlement;
use App\Models\ProductFieldDefinition;
use App\Models\User;
use App\Services\Subscription\SubscriptionLimitEnforcer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManualProductCreationRound1Test extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private string $bizA = 'BIZ-MAN-A';

    private string $bizB = 'BIZ-MAN-B';

    private string $outA = 'OUT-MAN-A';

    private string $outB = 'OUT-MAN-B';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->string('role', 32)->default('OWNER');
            $table->string('status', 32)->default('ACTIVE');
            $table->string('business_id', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->json('payload')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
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
            $table->string('document_path', 500)->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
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

        Schema::create('product_categories', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('name', 120);
            $table->string('slug', 120)->nullable();
            $table->text('description')->nullable();
            $table->integer('display_order')->default(0);
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('product_subcategories', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('category_id', 100)->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('name', 120);
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('brands', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('name', 120)->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        foreach (['products', 'product_variants', 'outlet_products', 'subcategory_attribute_templates', 'purchase_bill_items'] as $tbl) {
            Schema::create($tbl, function (Blueprint $table) use ($tbl): void {
                $table->string('id', 100)->primary();
                $table->string('document_path', 500)->nullable();
                $table->string('business_id', 100)->nullable()->index();
                $table->string('outlet_id', 100)->nullable();
                $table->string('tenant_id', 100)->nullable();
                if ($tbl === 'products') {
                    $table->string('master_product_id')->nullable()->unique();
                    $table->string('product_name')->nullable();
                    $table->string('brand_name')->nullable();
                    $table->string('category_name')->nullable();
                }
                $table->string('status', 50)->default('ACTIVE');
                $table->tinyInteger('is_deleted')->default(0);
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }

        Schema::create('units', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('name', 120)->nullable();
            $table->string('code', 64)->nullable();
            $table->string('display_name', 120)->nullable();
            $table->string('symbol', 32)->nullable();
            $table->boolean('allow_fractional')->default(false);
            $table->integer('decimal_precision')->default(0);
            $table->string('measurement_dimension', 64)->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_12_14_000011_create_product_field_definitions_tables.php'))->up();

        $this->ownerA = new User;
        $this->ownerA->forceFill([
            'id' => 'USR-MAN-A',
            'name' => 'Owner Alpha',
            'email' => 'alpha-man@example.test',
            'phone' => '9111100001',
            'password' => Hash::make('Secret123!'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'business_id' => $this->bizA,
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $this->ownerA->save();

        $this->ownerB = new User;
        $this->ownerB->forceFill([
            'id' => 'USR-MAN-B',
            'name' => 'Owner Beta',
            'email' => 'beta-man@example.test',
            'phone' => '9111100002',
            'password' => Hash::make('Secret123!'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'business_id' => $this->bizB,
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $this->ownerB->save();

        foreach ([[$this->bizA, $this->ownerA->id, 'Alpha Hardware'], [$this->bizB, $this->ownerB->id, 'Beta Traders']] as [$bId, $ownerId, $bName]) {
            DB::table('businesses')->insert([
                'id' => $bId,
                'document_path' => "businesses/{$bId}",
                'business_id' => $bId,
                'owner_uid' => $ownerId,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
                'payload' => json_encode(['fields' => [
                    'businessId' => $bId,
                    'ownerUid' => $ownerId,
                    'businessName' => $bName,
                ]]),
            ]);
        }

        foreach ([[$this->outA, $this->bizA, $this->ownerA->id, 'Alpha Main'], [$this->outB, $this->bizB, $this->ownerB->id, 'Beta Main']] as [$oId, $bId, $ownerId, $oName]) {
            DB::table('outlets')->insert([
                'id' => $oId,
                'document_path' => "outlets/{$oId}",
                'business_id' => $bId,
                'outlet_id' => $oId,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'created_at' => now(),
                'updated_at' => now(),
                'payload' => json_encode(['fields' => [
                    'outletId' => $oId,
                    'businessId' => $bId,
                    'ownerUid' => $ownerId,
                    'outletName' => $oName,
                ]]),
            ]);
        }

        $this->withoutMiddleware(EnsureSubscriptionEntitlement::class);
        $this->mock(SubscriptionLimitEnforcer::class, function ($mock): void {
            $mock->shouldReceive('enforceResourceLimit')->andReturnNull();
            $mock->shouldReceive('ensureActiveSubscription')->andReturn([]);
        });
    }

    public function test_standalone_manual_product_creation_without_central_master_and_outlet_listing(): void
    {
        Sanctum::actingAs($this->ownerA);

        $catRes = $this->postJson('/api/v1/product-masters', [
            'type' => 'CATEGORY',
            'name' => 'Custom Hardware Category',
            'businessId' => $this->bizA,
        ])->assertStatus(201);
        $catId = $catRes->json('data.id');

        $subRes = $this->postJson('/api/v1/product-masters', [
            'type' => 'SUBCATEGORY',
            'name' => 'Custom Subcategory',
            'categoryId' => $catId,
            'businessId' => $this->bizA,
        ])->assertStatus(201);
        $subId = $subRes->json('data.id');

        $res = $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'outlet_id' => $this->outA,
            'name' => 'Custom Brass Elbow 1/2',
            'category_id' => $catId,
            'category' => 'Custom Hardware Category',
            'subcategoryId' => $subId,
            'subcategory' => 'Custom Subcategory',
            'hsn_code' => '7412',
            'default_gst_rate_bps' => 1800,
            'selling_price' => 12500,
        ])->assertStatus(201);

        $product = $res->json('data.product');
        $this->assertSame('Custom Brass Elbow 1/2', $product['name']);
        $this->assertNull($product['masterProductId'] ?? null);
        $this->assertCount(1, $product['variants']);

        $indexRes = $this->getJson("/api/v1/products?business_id={$this->bizA}&outlet_id={$this->outA}")
            ->assertOk();
        $names = collect($indexRes->json('data'))->pluck('name')->all();
        $this->assertContains('Custom Brass Elbow 1/2', $names);
    }

    public function test_business_and_outlet_authorization_enforced(): void
    {
        Sanctum::actingAs($this->ownerA);

        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizB,
            'name' => 'Cross Business Attempt',
        ])->assertStatus(403);

        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'outlet_id' => $this->outB,
            'name' => 'Cross Outlet Attempt',
        ])->assertStatus(403);
    }

    public function test_duplicate_protection_is_scoped_per_business_and_allows_independent_businesses(): void
    {
        Sanctum::actingAs($this->ownerA);

        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'outlet_id' => $this->outA,
            'name' => 'Heavy Brass Valve',
            'brand' => 'Local Forge',
            'brand_id' => 'BR-A-1',
            'variants' => [['name' => 'Standard', 'selling_price' => 20000]],
        ])->assertStatus(201);

        // Same business + whitespace/case variant of same product & brand -> 409 DUPLICATE_PRODUCT
        $dupRes = $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'outlet_id' => $this->outA,
            'name' => '  heavy   brass valve  ',
            'brand' => 'Local Forge',
            'brand_id' => 'BR-A-1',
            'variants' => [['name' => 'Standard', 'selling_price' => 21000]],
        ])->assertStatus(409);
        $this->assertSame('DUPLICATE_PRODUCT', $dupRes->json('code'));

        // Different brand in same business is allowed
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'outlet_id' => $this->outA,
            'name' => 'Heavy Brass Valve',
            'brand' => 'Second Brand',
            'brand_id' => 'BR-A-2',
            'variants' => [['name' => 'Standard', 'selling_price' => 22000]],
        ])->assertStatus(201);

        // Independent business B can create the exact same product name & brand
        Sanctum::actingAs($this->ownerB);
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizB,
            'outlet_id' => $this->outB,
            'name' => 'Heavy Brass Valve',
            'brand' => 'Local Forge',
            'brand_id' => 'BR-A-1',
            'variants' => [['name' => 'Standard', 'selling_price' => 25000]],
        ])->assertStatus(201);
    }

    public function test_online_validation_parity_and_dynamic_custom_fields(): void
    {
        ProductFieldDefinition::create([
            'id' => 'DEF-MAN-1',
            'scope_key' => ProductFieldDefinition::GLOBAL_SCOPE_KEY,
            'business_id' => null,
            'entity_type' => 'PRODUCT',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'field_key' => 'warranty_months',
            'field_label' => 'Warranty Months',
            'field_type' => 'NUMBER',
            'is_required' => true,
            'is_enabled' => true,
            'display_order' => 1,
            'definition_version' => 1,
        ]);

        Sanctum::actingAs($this->ownerA);

        // Whitespace-only name rejected
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'name' => '   ',
        ])->assertStatus(422);

        // Negative variant price rejected
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'name' => 'Valid Product',
            'variants' => [['name' => 'Default', 'selling_price' => -100]],
        ])->assertStatus(422);

        // Invalid GST (> 28%) rejected
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'name' => 'High GST Product',
            'default_gst_rate_bps' => 4500,
        ])->assertStatus(422);

        // Invalid HSN format rejected
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'name' => 'Bad HSN Product',
            'hsn_code' => 'ABC',
        ])->assertStatus(422);

        // Dynamic field required check
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'name' => 'Smart Meter',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'customFields' => [],
        ])->assertStatus(422);

        // Valid dynamic custom field succeeds without masterProductId
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'name' => 'Smart Meter',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'hsn_code' => '9028',
            'default_gst_rate_bps' => 1800,
            'customFields' => ['warranty_months' => 24],
            'variants' => [['name' => 'Standard', 'barcode' => 'BC-MAN-001', 'selling_price' => 45000]],
        ])->assertStatus(201);

        // Duplicate barcode within same business rejected -> 409
        $dupBarcode = $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'name' => 'Other Smart Meter',
            'variants' => [['name' => 'Standard', 'barcode' => 'BC-MAN-001', 'selling_price' => 45000]],
        ])->assertStatus(409);
        $this->assertSame('DUPLICATE_BARCODE', $dupBarcode->json('code'));
    }

    public function test_subscription_product_quota_is_enforced(): void
    {
        $this->mock(SubscriptionLimitEnforcer::class, function ($mock): void {
            $mock->shouldReceive('enforceResourceLimit')
                ->with($this->bizA, 'max_products')
                ->andThrow(new SubscriptionException('Product limit reached.', 'RESOURCE_LIMIT_REACHED', 403));
        });

        Sanctum::actingAs($this->ownerA);
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizA,
            'name' => 'Over Quota Product',
        ])->assertStatus(403);
    }

    public function test_sync_commit_accepts_offline_custom_brand_and_standalone_product(): void
    {
        Sanctum::actingAs($this->ownerA);

        $this->postJson('/api/v1/sync/commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/brands/PM_BRAND_OFF_1',
                        'fields' => [
                            'brandId' => ['stringValue' => 'PM_BRAND_OFF_1'],
                            'businessId' => ['stringValue' => $this->bizA],
                            'tenantId' => ['stringValue' => $this->ownerA->id],
                            'name' => ['stringValue' => 'Offline Ironworks'],
                            'scopeType' => ['stringValue' => 'BUSINESS'],
                            'status' => ['stringValue' => 'ACTIVE'],
                        ],
                    ],
                ],
                [
                    'update' => [
                        'name' => 'projects/local/databases/(default)/documents/products/PROD-OFF-STEEL-1',
                        'fields' => [
                            'productId' => ['stringValue' => 'PROD-OFF-STEEL-1'],
                            'productCode' => ['stringValue' => 'PRD-0099'],
                            'businessId' => ['stringValue' => $this->bizA],
                            'tenantId' => ['stringValue' => $this->ownerA->id],
                            'brandId' => ['stringValue' => 'PM_BRAND_OFF_1'],
                            'brand' => ['stringValue' => 'Offline Ironworks'],
                            'categoryId' => ['stringValue' => 'SYS_CAT_CONST_STEEL_BAR'],
                            'name' => ['stringValue' => 'Offline TMT Bar 12mm'],
                            'productName' => ['stringValue' => 'Offline TMT Bar 12mm'],
                            'status' => ['stringValue' => 'ACTIVE'],
                        ],
                    ],
                ],
            ],
        ])->assertOk();

        $this->assertTrue(DB::table('brands')->where('id', 'PM_BRAND_OFF_1')->exists());
        $this->assertTrue(DB::table('products')->where('id', 'PROD-OFF-STEEL-1')->exists());
    }
}
