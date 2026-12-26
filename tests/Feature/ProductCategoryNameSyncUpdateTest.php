<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureSubscriptionEntitlement;
use App\Models\User;
use App\Services\Subscription\SubscriptionLimitEnforcer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductCategoryNameSyncUpdateTest extends TestCase
{
    private User $owner;

    private string $bizId = 'BIZ-CATSYNC-1';

    private string $outletId = 'OUT-CATSYNC-1';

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
            $table->tinyInteger('is_deleted')->default(0);
            $table->timestamps();
        });

        Schema::create('business_type_category', function (Blueprint $table): void {
            $table->id();
            $table->string('business_type_id', 100);
            $table->string('category_id', 100);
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
            $table->string('slug', 120)->nullable();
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

        Schema::create('brand_business_type', function (Blueprint $table): void {
            $table->id();
            $table->string('brand_id', 100);
            $table->string('business_type_id', 100);
            $table->timestamps();
        });

        Schema::create('brand_category', function (Blueprint $table): void {
            $table->id();
            $table->string('brand_id', 100);
            $table->string('category_id', 100);
            $table->timestamps();
        });

        foreach (['products', 'product_variants', 'outlet_products', 'subcategory_attribute_templates', 'purchase_bill_items', 'hsn_codes', 'pack_sizes'] as $tbl) {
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
        (require database_path('migrations/2026_12_20_000012_add_subcategory_to_product_field_definitions_tables.php'))->up();

        DB::table('business_types')->insert([
            'id' => 'BT-ELECTRONICS',
            'name' => 'Electronics',
            'status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_categories')->insertOrIgnore([
            [
                'id' => 'SYS_CAT_MOBILETABLESTS',
                'name' => 'Mobile & Tablets',
                'slug' => 'mobile-tablets',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => 'SYS_CAT_MOBILETABLESTS', 'name' => 'Mobile & Tablets', 'status' => 'ACTIVE']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'SYS_CATEGORY_ELECTRONICS',
                'name' => 'Electronics',
                'slug' => 'electronics',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => 'SYS_CATEGORY_ELECTRONICS', 'name' => 'Electronics', 'status' => 'ACTIVE']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'SYS_CAT_INACTIVE',
                'name' => 'Old Deprecated Category',
                'slug' => 'old-deprecated',
                'status' => 'INACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => 'SYS_CAT_INACTIVE', 'name' => 'Old Deprecated Category', 'status' => 'INACTIVE']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'SYS_CAT_TILES',
                'name' => 'Ceramic Tiles',
                'slug' => 'ceramic-tiles',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => 'SYS_CAT_TILES', 'name' => 'Ceramic Tiles', 'status' => 'ACTIVE']]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('business_type_category')->insert([
            ['business_type_id' => 'BT-ELECTRONICS', 'category_id' => 'SYS_CAT_MOBILETABLESTS', 'created_at' => now(), 'updated_at' => now()],
            ['business_type_id' => 'BT-ELECTRONICS', 'category_id' => 'SYS_CATEGORY_ELECTRONICS', 'created_at' => now(), 'updated_at' => now()],
            ['business_type_id' => 'BT-TILES', 'category_id' => 'SYS_CAT_TILES', 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('product_subcategories')->insert([
            'id' => 'SYS_SUB_S',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'name' => 'Smartphones, Feature phones, Tablets, Styluses & cases',
            'slug' => 'smartphones',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['id' => 'SYS_SUB_S', 'categoryId' => 'SYS_CATEGORY_ELECTRONICS', 'name' => 'Smartphones, Feature phones, Tablets, Styluses & cases', 'status' => 'ACTIVE']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->owner = new User;
        $this->owner->forceFill([
            'id' => 'USR-CATSYNC-1',
            'name' => 'Owner',
            'email' => 'catsync@example.test',
            'phone' => '9111100088',
            'password' => Hash::make('Secret123!'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'business_id' => $this->bizId,
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $this->owner->save();

        DB::table('businesses')->insert([
            'id' => $this->bizId,
            'document_path' => "businesses/{$this->bizId}",
            'business_id' => $this->bizId,
            'owner_uid' => $this->owner->id,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'businessId' => $this->bizId,
                'ownerUid' => $this->owner->id,
                'businessName' => 'Electronics Store',
                'businessTypeId' => 'BT-ELECTRONICS',
            ]]),
        ]);

        DB::table('outlets')->insert([
            'id' => $this->outletId,
            'document_path' => "outlets/{$this->outletId}",
            'business_id' => $this->bizId,
            'outlet_id' => $this->outletId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'outletId' => $this->outletId,
                'businessId' => $this->bizId,
                'ownerUid' => $this->owner->id,
                'outletTypeId' => 'BST-ELECTRONICS_OUTLET',
                'enabledCategories' => ['SYS_CAT_MOBILETABLESTS', 'SYS_CATEGORY_ELECTRONICS'],
            ]]),
        ]);

        $this->withoutMiddleware(EnsureSubscriptionEntitlement::class);
        $this->mock(SubscriptionLimitEnforcer::class, function ($mock): void {
            $mock->shouldReceive('enforceResourceLimit')->andReturnNull();
            $mock->shouldReceive('ensureActiveSubscription')->andReturn([]);
        });
    }

    public function test_update_synchronizes_category_name_on_reclassification_preserves_on_unrelated_edit_and_rejects_invalid_category(): void
    {
        Sanctum::actingAs($this->owner);

        // Create initially under Mobile & Tablets
        $created = $this->postJson('/api/v1/products', [
            'business_id' => $this->bizId,
            'outlet_id' => $this->outletId,
            'name' => 'Galaxy S25 Demo',
            'category' => 'Mobile & Tablets',
            'categoryId' => 'SYS_CAT_MOBILETABLESTS',
            'variants' => [[
                'name' => 'SM-S931B',
                'sellingPrice' => 7999900,
            ]],
        ])->assertStatus(201);

        $productId = $created->json('data.product.productId');
        $this->assertNotEmpty($productId);

        // 1. Reclassify to Electronics while sending an arbitrary/stale client categoryName -> master name wins
        $reclassified = $this->putJson("/api/v1/products/{$productId}", [
            'businessId' => $this->bizId,
            'name' => 'Galaxy S25 Demo',
            'category' => 'Spoofed Client Label',
            'categoryName' => 'Mobile & Tablets',
            'categoryId' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory' => 'Smartphones, Feature phones, Tablets, Styluses & cases',
            'subcategoryId' => 'SYS_SUB_S',
        ])->assertStatus(200);

        $this->assertSame('SYS_CATEGORY_ELECTRONICS', $reclassified->json('data.categoryId'));
        $this->assertSame('Electronics', $reclassified->json('data.category'));
        $this->assertSame('Electronics', $reclassified->json('data.categoryName'));

        // 3. index() and show() return consistent category name and ID
        $indexRes = $this->getJson("/api/v1/products?business_id={$this->bizId}")
            ->assertStatus(200);
        $indexProd = collect($indexRes->json('data'))->firstWhere('productId', $productId);
        $this->assertNotNull($indexProd);
        $this->assertSame('SYS_CATEGORY_ELECTRONICS', $indexProd['categoryId']);
        $this->assertSame('Electronics', $indexProd['category']);

        $showRes = $this->getJson("/api/v1/products/{$productId}")
            ->assertStatus(200);
        $this->assertSame('SYS_CATEGORY_ELECTRONICS', $showRes->json('data.categoryId'));
        $this->assertSame('Electronics', $showRes->json('data.category'));

        // 2. Unrelated update omitting category preserves existing category, categoryId, and categoryName
        $unrelated = $this->putJson("/api/v1/products/{$productId}", [
            'businessId' => $this->bizId,
            'name' => 'Galaxy S25 Demo Renamed',
            'categoryName' => 'Untrusted Side Channel',
        ])->assertStatus(200);

        $this->assertSame('Galaxy S25 Demo Renamed', $unrelated->json('data.productName'));
        $this->assertSame('SYS_CATEGORY_ELECTRONICS', $unrelated->json('data.categoryId'));
        $this->assertSame('Electronics', $unrelated->json('data.category'));
        $this->assertSame('Electronics', $unrelated->json('data.categoryName'));

        // 4. Invalid category reclassification (inactive or cross-business-type) is rejected with 422
        $this->putJson("/api/v1/products/{$productId}", [
            'businessId' => $this->bizId,
            'name' => 'Galaxy S25 Demo Renamed',
            'category' => 'Old Deprecated Category',
            'categoryId' => 'SYS_CAT_INACTIVE',
        ])->assertStatus(422)->assertJsonPath('code', 'CATEGORY_INACTIVE');

        $this->putJson("/api/v1/products/{$productId}", [
            'businessId' => $this->bizId,
            'name' => 'Galaxy S25 Demo Renamed',
            'category' => 'Ceramic Tiles',
            'categoryId' => 'SYS_CAT_TILES',
        ])->assertStatus(422)->assertJsonPath('code', 'CATEGORY_BUSINESS_TYPE_MISMATCH');
    }
}
