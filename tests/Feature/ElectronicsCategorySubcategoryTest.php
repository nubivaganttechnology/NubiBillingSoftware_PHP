<?php

namespace Tests\Feature;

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

class ElectronicsCategorySubcategoryTest extends TestCase
{
    private User $owner;

    private string $bizId = 'BIZ-ELEC-TEST';

    private string $outletId = 'OUT-ELEC-TEST';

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
        (require database_path('migrations/2026_11_30_232104_create_business_subtype_masters_table.php'))->up();
        (require database_path('migrations/2026_11_30_232106_add_business_sub_type_id_to_businesses_table.php'))->up();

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
            'id' => 'SYS_CAT_MOBILETABLESTS',
            'name' => 'Mobile & Tablets',
            'slug' => 'mobiletablests',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['id' => 'SYS_CAT_MOBILETABLESTS', 'name' => 'Mobile & Tablets', 'status' => 'ACTIVE']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('business_type_category')->insert([
            ['business_type_id' => 'BT-ELECTRONICS', 'category_id' => 'SYS_CATEGORY_ELECTRONICS', 'created_at' => now(), 'updated_at' => now()],
            ['business_type_id' => 'BT-ELECTRONICS', 'category_id' => 'SYS_CAT_MOBILETABLESTS', 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('product_subcategories')->insert([
            'id' => 'SYS_SUB_S',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'name' => 'Smartphones, Feature phones, Tablets, Styluses & cases',
            'slug' => 's',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'id' => 'SYS_SUB_S',
                'subcategoryId' => 'SYS_SUB_S',
                'categoryId' => 'SYS_CATEGORY_ELECTRONICS',
                'name' => 'Smartphones, Feature phones, Tablets, Styluses & cases',
                'status' => 'ACTIVE',
            ]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('brands')->insert([
            ['id' => 'SYS_BRAND_A', 'name' => 'Apple', 'status' => 'ACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['name' => 'Apple', 'status' => 'ACTIVE']]), 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'SYS_BRAND_S', 'name' => 'Samsung', 'status' => 'ACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['name' => 'Samsung', 'status' => 'ACTIVE']]), 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->seedElectronicsDynamicFields();

        $this->owner = new User;
        $this->owner->forceFill([
            'id' => 'USR-ELEC-1',
            'name' => 'Electronics Owner',
            'email' => 'elec@example.test',
            'phone' => '9111100099',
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
                'businessName' => 'Volt Electronics',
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
                'outletName' => 'Volt Main',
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

    private function seedElectronicsDynamicFields(): void
    {
        $defs = [
            ['PFD_BRAND', 'PRODUCT', 'brand', 'Brand', 'DROPDOWN', ['Samsung', 'Apple', 'Other'], 1],
            ['PFD_RAM', 'PRODUCT', 'ram', 'Ram', 'DROPDOWN', ['4GB', '6GB', '8GB', '12GB'], 2],
            ['PFD_STORAGE', 'PRODUCT', 'storage', 'Storage', 'DROPDOWN', ['64GB', '128GB', '256GB', '512GB'], 3],
            ['PFD_PROC', 'PRODUCT', 'processor', 'Processor', 'TEXT', [], 4],
            ['PFD_OS', 'PRODUCT', 'operating_system', 'Operating System', 'DROPDOWN', ['Android', 'iOS', 'Other'], 5],
            ['PFD_COLOUR', 'VARIANT', 'colour', 'Colour', 'DROPDOWN', ['Black', 'White', 'Blue', 'Silver'], 1],
            ['PFD_WARRANTY', 'VARIANT', 'warranty', 'Warranty', 'DROPDOWN', ['6 Months', '1 Year', '2 Years'], 2],
        ];
        foreach ($defs as [$id, $entity, $key, $label, $type, $options, $order]) {
            ProductFieldDefinition::create([
                'id' => $id,
                'scope_key' => ProductFieldDefinition::GLOBAL_SCOPE_KEY,
                'business_id' => null,
                'entity_type' => $entity,
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'subcategory_id' => 'SYS_SUB_S',
                'subcategory_scope_key' => 'SYS_SUB_S',
                'field_key' => $key,
                'field_label' => $label,
                'field_type' => $type,
                'is_required' => true,
                'is_enabled' => true,
                'options' => $options,
                'display_order' => $order,
                'definition_version' => 1,
            ]);
        }
    }

    public function test_electronics_field_definitions_and_masters_relationships(): void
    {
        Sanctum::actingAs($this->owner);

        $masters = $this->getJson("/api/v1/product-masters?business_id={$this->bizId}&outlet_id={$this->outletId}")
            ->assertOk();

        $subcats = collect($masters->json('data.subcategories'));
        $sysSub = $subcats->firstWhere('id', 'SYS_SUB_S');
        $this->assertNotNull($sysSub);
        $this->assertSame('SYS_CATEGORY_ELECTRONICS', $sysSub['categoryId']);

        $prodFields = $this->getJson("/api/v1/product-field-definitions?business_id={$this->bizId}&entity_type=PRODUCT&category_id=SYS_CATEGORY_ELECTRONICS&subcategory_id=SYS_SUB_S")
            ->assertOk();
        $this->assertSame(
            ['brand', 'ram', 'storage', 'processor', 'operating_system'],
            collect($prodFields->json('data.fields'))->pluck('field_key')->all()
        );

        $varFields = $this->getJson("/api/v1/product-field-definitions?business_id={$this->bizId}&entity_type=VARIANT&category_id=SYS_CATEGORY_ELECTRONICS&subcategory_id=SYS_SUB_S")
            ->assertOk();
        $this->assertSame(
            ['colour', 'warranty'],
            collect($varFields->json('data.fields'))->pluck('field_key')->all()
        );

        // Mismatched category + subcategory must still be rejected by Laravel
        $this->getJson("/api/v1/product-field-definitions?business_id={$this->bizId}&entity_type=PRODUCT&category_id=SYS_CAT_MOBILETABLESTS&subcategory_id=SYS_SUB_S")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['subcategory_id']);
    }

    public function test_electronics_smartphone_feature_phone_stylus_save_and_mismatch_rejection(): void
    {
        Sanctum::actingAs($this->owner);

        // Electronics -> Smartphone / Feature Phone / Stylus (SYS_CATEGORY_ELECTRONICS + SYS_SUB_S)
        foreach (['Galaxy S25 Smartphone', 'Nokia 105 Feature Phone', 'Apple Pencil Stylus'] as $index => $productName) {
            $res = $this->postJson('/api/v1/products', [
                'business_id' => $this->bizId,
                'outlet_id' => $this->outletId,
                'name' => $productName,
                'brand' => 'Samsung',
                'brand_id' => 'SYS_BRAND_S',
                'category' => 'Electronics',
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'subcategory' => 'Smartphones, Feature phones, Tablets, Styluses & cases',
                'subcategoryId' => 'SYS_SUB_S',
                'customFields' => [
                    'brand' => 'Samsung',
                    'ram' => '8GB',
                    'storage' => '256GB',
                    'processor' => 'Snapdragon',
                    'operating_system' => 'Android',
                ],
                'variants' => [[
                    'name' => 'Black 1Y',
                    'sellingPrice' => 5999900 + $index,
                    'customFields' => [
                        'colour' => 'Black',
                        'warranty' => '1 Year',
                    ],
                ]],
            ]);
            $res->assertStatus(201);
            $this->assertSame('SYS_CATEGORY_ELECTRONICS', $res->json('data.product.categoryId'));
            $this->assertSame('SYS_SUB_S', $res->json('data.product.subcategoryId'));
        }

        // Mobile & Tablets without subcategory saves cleanly
        $this->postJson('/api/v1/products', [
            'business_id' => $this->bizId,
            'outlet_id' => $this->outletId,
            'name' => 'Tablet Folio Cover',
            'brand' => 'Apple',
            'brand_id' => 'SYS_BRAND_A',
            'category' => 'Mobile & Tablets',
            'category_id' => 'SYS_CAT_MOBILETABLESTS',
            'variants' => [[
                'name' => 'Standard',
                'sellingPrice' => 199900,
            ]],
        ])->assertStatus(201);

        // Invalid category/subcategory combination (SYS_CAT_MOBILETABLESTS + SYS_SUB_S) is rejected
        $mismatch = $this->postJson('/api/v1/products', [
            'business_id' => $this->bizId,
            'outlet_id' => $this->outletId,
            'name' => 'Invalid Combo Phone',
            'brand' => 'Apple',
            'brand_id' => 'SYS_BRAND_A',
            'category' => 'Mobile & Tablets',
            'category_id' => 'SYS_CAT_MOBILETABLESTS',
            'subcategory' => 'Smartphones, Feature phones, Tablets, Styluses & cases',
            'subcategoryId' => 'SYS_SUB_S',
            'variants' => [[
                'name' => 'Black',
                'sellingPrice' => 7999900,
            ]],
        ])->assertStatus(422);
        $this->assertSame('CATEGORY_SUBCATEGORY_MISMATCH', $mismatch->json('code'));
    }
}
