<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureSubscriptionEntitlement;
use App\Models\ProductFieldDefinition;
use App\Models\User;
use App\Services\BusinessCatalogueIdentifierCompatibility;
use App\Services\Subscription\SubscriptionLimitEnforcer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CrossCategoryProductAuditTest extends TestCase
{
    /** @var array<string, User> */
    private array $owners = [];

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

        $this->seedCatalogueAndTenants();

        $this->withoutMiddleware(EnsureSubscriptionEntitlement::class);
        $this->mock(SubscriptionLimitEnforcer::class, function ($mock): void {
            $mock->shouldReceive('enforceResourceLimit')->andReturnNull();
            $mock->shouldReceive('ensureActiveSubscription')->andReturn([]);
        });
    }

    private function seedCatalogueAndTenants(): void
    {
        $types = [
            'BT-ELECTRONICS' => ['Electronics', 'BST-ELECTRONICS_OUTLET'],
            'BT-ELECTRICAL' => ['Electrical', 'BST-ELECTRICAL_STORE'],
            'BT-FURNITURE' => ['Furniture', 'BST-FURNITURE_SHOWROOM'],
            'BT-GARMENTS' => ['Garments', 'BST-APPAREL'],
            'BT-TILES' => ['Tiles', 'BST-FLOORING'],
            'BT-HARDWARE' => ['Hardware', 'BST-PAINTS'],
        ];

        foreach ($types as $btId => [$btName, $outletTypeId]) {
            DB::table('business_types')->insert([
                'id' => $btId,
                'name' => $btName,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
            ]);

            $usrId = "USR-{$btId}";
            $bizId = "BIZ-{$btId}";
            $outId = "OUT-{$btId}";

            $user = new User;
            $user->forceFill([
                'id' => $usrId,
                'name' => "{$btName} Owner",
                'email' => strtolower($btId).'@example.test',
                'password' => Hash::make('Secret123!'),
                'role' => 'OWNER',
                'status' => 'ACTIVE',
                'business_id' => $bizId,
                'email_verified_at' => now(),
                'activated_at' => now(),
            ]);
            $user->save();
            $this->owners[$btId] = $user;

            DB::table('businesses')->insert([
                'id' => $bizId,
                'business_id' => $bizId,
                'owner_uid' => $usrId,
                'name' => "{$btName} Store",
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => [
                    'businessId' => $bizId,
                    'ownerUid' => $usrId,
                    'businessTypeId' => $btId,
                ]]),
            ]);

            DB::table('outlets')->insert([
                'id' => $outId,
                'business_id' => $bizId,
                'outlet_id' => $outId,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => [
                    'outletId' => $outId,
                    'businessId' => $bizId,
                    'outletTypeId' => $outletTypeId,
                ]]),
            ]);
        }

        // Extra Electronics owner for cross-business brand isolation check
        $userB = new User;
        $userB->forceFill([
            'id' => 'USR-BIZ-OTHER',
            'name' => 'Second Hardware Owner',
            'email' => 'hw2@example.test',
            'password' => Hash::make('Secret123!'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'business_id' => 'BIZ-HW-OTHER',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ]);
        $userB->save();
        $this->owners['HW_OTHER'] = $userB;

        DB::table('businesses')->insert([
            'id' => 'BIZ-HW-OTHER',
            'business_id' => 'BIZ-HW-OTHER',
            'owner_uid' => 'USR-BIZ-OTHER',
            'name' => 'Second Hardware Store',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'businessId' => 'BIZ-HW-OTHER',
                'ownerUid' => 'USR-BIZ-OTHER',
                'businessTypeId' => 'BT-HARDWARE',
            ]]),
        ]);

        // Categories mapped across all 6 business types
        $categories = [
            ['SYS_CAT_MOBILETABLESTS', 'Mobile & Tablets', 'ACTIVE', ['BT-ELECTRONICS']],
            ['SYS_CAT_ELECTRICAL_EQUIPMENT', 'Electrical Equipment', 'ACTIVE', ['BT-ELECTRICAL']],
            ['SYS_CAT_ELECTRICAL_WIRES_CABLES', 'Electrical Wires & Cables', 'ACTIVE', ['BT-ELECTRICAL']],
            ['SYS_CAT_LIGHTING_FIXTURE', 'Lighting & Fixture', 'ACTIVE', ['BT-ELECTRICAL']],
            ['SYS_CAT_SWITCHES_SOCKETS', 'Switches & Sockets', 'ACTIVE', ['BT-ELECTRICAL']],
            ['SYS_CAT_HOME_FURNITURE', 'Home Furniture', 'ACTIVE', ['BT-FURNITURE']],
            ['SYS_CAT_MODULAR_FURNITURE', 'Modular Furniture', 'ACTIVE', ['BT-FURNITURE']],
            ['SYS_CAT_OFFICE_FURNITURE', 'Office Furniture', 'ACTIVE', ['BT-FURNITURE']],
            ['SYS_CAT_OUTDOOR_FURNITUR', 'Outdoor Furniture', 'ACTIVE', ['BT-FURNITURE']],
            ['SYS_CAT_FABRICS_TEXTILES', 'Fabrics & Textiles', 'ACTIVE', ['BT-GARMENTS']],
            ['SYS_CAT_KIDS_WEAR', "Kids' Wear", 'ACTIVE', ['BT-GARMENTS']],
            ['SYS_CAT_MEN_S_WEAR', "Men's Wear", 'ACTIVE', ['BT-GARMENTS']],
            ['SYS_CAT_WOMEN_S_WEAR', "Women's Wear", 'ACTIVE', ['BT-GARMENTS']],
            ['SYS_CAT_CERAMIC_TILES', 'Ceramic Tiles', 'ACTIVE', ['BT-TILES']],
            ['SYS_CAT_FLOOR_TILES', 'Floor Tiles', 'ACTIVE', ['BT-TILES']],
            ['SYS_CAT_VITRIFIED_TILES', 'Vitrified Tiles', 'ACTIVE', ['BT-TILES']],
            ['SYS_CAT_WALL_TILES', 'Wall Tiles', 'ACTIVE', ['BT-TILES']],
            ['SYS_CATEGORY_ADHESIVES_TILING', 'Adhesives & Tiling', 'ACTIVE', ['BT-TILES', 'BT-HARDWARE']],
            ['SYS_CATEGORY_FLOOR_TILE_COATINGS', 'Floor & Tile Coatings', 'ACTIVE', ['BT-TILES', 'BT-HARDWARE']],
            ['SYS_CATEGORY_EXTERIOR_WALL_COATINGS', 'Exterior Wall Coatings', 'ACTIVE', ['BT-HARDWARE']],
            ['SYS_CATEGORY_WATERPROOFING', 'Waterproofing', 'ACTIVE', ['BT-HARDWARE']],
            ['SYS_CATEGORY_WALL_TEXTURES', 'Wall Textures', 'INACTIVE', ['BT-HARDWARE']],
        ];

        foreach ($categories as [$catId, $catName, $status, $btList]) {
            DB::table('product_categories')->insertOrIgnore([
                'id' => $catId,
                'name' => $catName,
                'status' => $status,
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => $catId, 'name' => $catName, 'status' => $status]]),
            ]);
            foreach ($btList as $bt) {
                DB::table('business_type_category')->insert([
                    'business_type_id' => $bt,
                    'category_id' => $catId,
                ]);
            }
        }
        DB::table('business_type_category')->insert([
            'business_type_id' => 'BT-ELECTRONICS',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
        ]);

        // Subcategories (including INACTIVE subcat under active category)
        $subcats = [
            ['SYS_SUB_S', 'SYS_CATEGORY_ELECTRONICS', 'Smartphones, Feature phones, Tablets, Styluses & cases', 'ACTIVE', null],
            ['SYS_SUB_TILE_ADH', 'SYS_CATEGORY_ADHESIVES_TILING', 'Tile Adhesives', 'ACTIVE', null],
            ['SYS_SUB_EPOXY', 'SYS_CATEGORY_FLOOR_TILE_COATINGS', 'Epoxy Flooring', 'ACTIVE', null],
            ['SYS_SUB_EXT_EMUL', 'SYS_CATEGORY_EXTERIOR_WALL_COATINGS', 'Luxury Exterior Emulsions', 'ACTIVE', null],
            ['SYS_SUB_WP_ROOF', 'SYS_CATEGORY_WATERPROOFING', 'Roof & Terrace Waterproofing', 'ACTIVE', null],
            ['SYS_SUB_WP_CRACK_INACT', 'SYS_CATEGORY_WATERPROOFING', 'Crack Repair', 'INACTIVE', null],
        ];
        foreach ($subcats as [$id, $catId, $name, $status, $bizId]) {
            DB::table('product_subcategories')->insert([
                'id' => $id,
                'category_id' => $catId,
                'business_id' => $bizId,
                'name' => $name,
                'status' => $status,
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['id' => $id, 'categoryId' => $catId, 'name' => $name, 'status' => $status]]),
            ]);
        }

        // Brands (active, inactive, business-scoped)
        DB::table('brands')->insert([
            ['id' => 'SYS_BRAND_A', 'business_id' => null, 'name' => 'Apple', 'status' => 'ACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['status' => 'ACTIVE']])],
            ['id' => 'SYS_BRAND_ASIAN_PAINTS', 'business_id' => null, 'name' => 'Asian Paints', 'status' => 'ACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['status' => 'ACTIVE']])],
            ['id' => 'SYS_BRAND_INDIGO', 'business_id' => null, 'name' => 'Indigo', 'status' => 'INACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['status' => 'INACTIVE']])],
            ['id' => 'BRAND-HW-BIZ-1', 'business_id' => 'BIZ-BT-HARDWARE', 'name' => 'Local Hardware Brand', 'status' => 'ACTIVE', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['status' => 'ACTIVE']])],
        ]);
        DB::table('brand_business_type')->insert([
            ['brand_id' => 'SYS_BRAND_A', 'business_type_id' => 'BT-ELECTRONICS'],
            ['brand_id' => 'SYS_BRAND_ASIAN_PAINTS', 'business_type_id' => 'BT-HARDWARE'],
            ['brand_id' => 'SYS_BRAND_INDIGO', 'business_type_id' => 'BT-HARDWARE'],
        ]);
        DB::table('brand_category')->insert([
            ['brand_id' => 'SYS_BRAND_A', 'category_id' => 'SYS_CATEGORY_ELECTRONICS'],
        ]);

        // 5 PRODUCT + 2 VARIANT Electronics PFDs scoped to (SYS_CATEGORY_ELECTRONICS, SYS_SUB_S)
        foreach (['brand', 'ram', 'storage', 'processor', 'operating_system'] as $i => $key) {
            ProductFieldDefinition::create([
                'id' => "PFD-ELEC-P-{$i}",
                'scope_key' => ProductFieldDefinition::GLOBAL_SCOPE_KEY,
                'subcategory_scope_key' => 'SYS_SUB_S',
                'business_id' => null,
                'entity_type' => 'PRODUCT',
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'subcategory_id' => 'SYS_SUB_S',
                'field_key' => $key,
                'field_label' => ucfirst(str_replace('_', ' ', $key)),
                'field_type' => 'TEXT',
                'is_required' => true,
                'is_enabled' => true,
                'display_order' => ($i + 1) * 10,
                'definition_version' => 1,
            ]);
        }
        foreach (['colour', 'warranty'] as $i => $key) {
            ProductFieldDefinition::create([
                'id' => "PFD-ELEC-V-{$i}",
                'scope_key' => ProductFieldDefinition::GLOBAL_SCOPE_KEY,
                'subcategory_scope_key' => 'SYS_SUB_S',
                'business_id' => null,
                'entity_type' => 'VARIANT',
                'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                'subcategory_id' => 'SYS_SUB_S',
                'field_key' => $key,
                'field_label' => ucfirst($key),
                'field_type' => 'TEXT',
                'is_required' => true,
                'is_enabled' => true,
                'display_order' => ($i + 1) * 10,
                'definition_version' => 1,
            ]);
        }
    }

    public function test_masters_filters_inactive_brands_and_subcategories_while_keeping_shared_and_scoped_records(): void
    {
        Sanctum::actingAs($this->owners['BT-HARDWARE']);
        $hwMasters = $this->getJson('/api/v1/product-masters?business_id=BIZ-BT-HARDWARE')
            ->assertOk()
            ->json('data');

        $brandIds = array_column($hwMasters['brands'], 'id');
        $this->assertContains('SYS_BRAND_ASIAN_PAINTS', $brandIds);
        $this->assertContains('BRAND-HW-BIZ-1', $brandIds);
        $this->assertNotContains('SYS_BRAND_INDIGO', $brandIds);
        $this->assertNotContains('SYS_BRAND_A', $brandIds);

        $subcatIds = array_column($hwMasters['subcategories'], 'id');
        $this->assertContains('SYS_SUB_WP_ROOF', $subcatIds);
        $this->assertContains('SYS_SUB_TILE_ADH', $subcatIds);
        $this->assertNotContains('SYS_SUB_WP_CRACK_INACT', $subcatIds);

        $catIds = array_column($hwMasters['categories'], 'id');
        $this->assertNotContains('SYS_CATEGORY_WALL_TEXTURES', $catIds);

        // BT-TILES gets shared categories + 0 brands without Hardware paint brands leaking
        Sanctum::actingAs($this->owners['BT-TILES']);
        $tilesMasters = $this->getJson('/api/v1/product-masters?business_id=BIZ-BT-TILES')
            ->assertOk()
            ->json('data');
        $tilesCats = array_column($tilesMasters['categories'], 'id');
        $this->assertContains('SYS_CAT_CERAMIC_TILES', $tilesCats);
        $this->assertContains('SYS_CATEGORY_ADHESIVES_TILING', $tilesCats);
        $this->assertContains('SYS_CATEGORY_FLOOR_TILE_COATINGS', $tilesCats);
        $this->assertNotContains('SYS_CATEGORY_EXTERIOR_WALL_COATINGS', $tilesCats);
        $this->assertSame([], $tilesMasters['brands']);
    }

    public function test_all_six_business_types_create_valid_products_and_enforce_validation(): void
    {
        // 1. BT-ELECTRONICS -> SYS_CATEGORY_ELECTRONICS + SYS_SUB_S with all 7 fields
        Sanctum::actingAs($this->owners['BT-ELECTRONICS']);
        $elecCreate = $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-ELECTRONICS',
            'outlet_id' => 'OUT-BT-ELECTRONICS',
            'name' => 'Galaxy Pro Phone',
            'brand_id' => 'SYS_BRAND_A',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SYS_SUB_S',
            'custom_fields' => [
                'brand' => 'Samsung',
                'ram' => '12GB',
                'storage' => '256GB',
                'processor' => 'Snapdragon',
                'operating_system' => 'Android',
            ],
            'variants' => [[
                'name' => 'Black 256GB',
                'sellingPrice' => 7500000,
                'customFields' => ['colour' => 'Black', 'warranty' => '1 Year'],
            ]],
        ])->assertStatus(201);
        $elecProdId = $elecCreate->json('data.product.productId');

        // BT-ELECTRONICS -> Mobile & Tablets standalone
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-ELECTRONICS',
            'outlet_id' => 'OUT-BT-ELECTRONICS',
            'name' => 'Stand Case',
            'category_id' => 'SYS_CAT_MOBILETABLESTS',
            'variants' => [['name' => 'Default', 'sellingPrice' => 50000]],
        ])->assertStatus(201);

        // 2. BT-TILES -> All 4 tile cats + BOTH shared categories with 0/nullable brand
        Sanctum::actingAs($this->owners['BT-TILES']);
        foreach ([
            ['SYS_CAT_CERAMIC_TILES', null],
            ['SYS_CAT_FLOOR_TILES', null],
            ['SYS_CAT_VITRIFIED_TILES', null],
            ['SYS_CAT_WALL_TILES', null],
            ['SYS_CATEGORY_ADHESIVES_TILING', 'SYS_SUB_TILE_ADH'],
            ['SYS_CATEGORY_FLOOR_TILE_COATINGS', 'SYS_SUB_EPOXY'],
        ] as [$catId, $subId]) {
            $payload = [
                'business_id' => 'BIZ-BT-TILES',
                'outlet_id' => 'OUT-BT-TILES',
                'name' => "Tile Product {$catId}",
                'category_id' => $catId,
                'variants' => [['name' => 'Std', 'sellingPrice' => 100000]],
            ];
            if ($subId !== null) {
                $payload['subcategory_id'] = $subId;
            }
            $this->postJson('/api/v1/products', $payload)->assertStatus(201);
        }

        // BT-TILES -> cannot create Hardware-only Exterior Coatings
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-TILES',
            'outlet_id' => 'OUT-BT-TILES',
            'name' => 'Forbidden Coat',
            'category_id' => 'SYS_CATEGORY_EXTERIOR_WALL_COATINGS',
            'subcategory_id' => 'SYS_SUB_EXT_EMUL',
        ])->assertStatus(422)->assertJsonPath('code', 'CATEGORY_BUSINESS_TYPE_MISMATCH');

        // 3. BT-ELECTRICAL (all 4 cats), BT-FURNITURE (all 4 cats), BT-GARMENTS (all 4 cats)
        foreach ([
            'BT-ELECTRICAL' => ['SYS_CAT_ELECTRICAL_EQUIPMENT', 'SYS_CAT_ELECTRICAL_WIRES_CABLES', 'SYS_CAT_LIGHTING_FIXTURE', 'SYS_CAT_SWITCHES_SOCKETS'],
            'BT-FURNITURE' => ['SYS_CAT_HOME_FURNITURE', 'SYS_CAT_MODULAR_FURNITURE', 'SYS_CAT_OFFICE_FURNITURE', 'SYS_CAT_OUTDOOR_FURNITUR'],
            'BT-GARMENTS' => ['SYS_CAT_FABRICS_TEXTILES', 'SYS_CAT_KIDS_WEAR', 'SYS_CAT_MEN_S_WEAR', 'SYS_CAT_WOMEN_S_WEAR'],
        ] as $bt => $cats) {
            Sanctum::actingAs($this->owners[$bt]);
            foreach ($cats as $catId) {
                $this->postJson('/api/v1/products', [
                    'business_id' => "BIZ-{$bt}",
                    'outlet_id' => "OUT-{$bt}",
                    'name' => "Item {$catId}",
                    'category_id' => $catId,
                    'variants' => [['name' => 'Default', 'sellingPrice' => 25000]],
                ])->assertStatus(201);
            }
        }

        // 4. BT-HARDWARE -> active Coatings, Waterproofing, and construction category compatibility
        Sanctum::actingAs($this->owners['BT-HARDWARE']);
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-HARDWARE',
            'outlet_id' => 'OUT-BT-HARDWARE',
            'name' => 'Apex Shield',
            'brand_id' => 'SYS_BRAND_ASIAN_PAINTS',
            'category_id' => 'SYS_CATEGORY_EXTERIOR_WALL_COATINGS',
            'subcategory_id' => 'SYS_SUB_EXT_EMUL',
            'variants' => [['name' => '1L', 'sellingPrice' => 45000]],
        ])->assertStatus(201);

        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-HARDWARE',
            'outlet_id' => 'OUT-BT-HARDWARE',
            'name' => 'Terrace Seal',
            'brand_id' => 'SYS_BRAND_ASIAN_PAINTS',
            'category_id' => 'SYS_CATEGORY_WATERPROOFING',
            'subcategory_id' => 'SYS_SUB_WP_ROOF',
            'variants' => [['name' => '5L', 'sellingPrice' => 120000]],
        ])->assertStatus(201);

        // Construction category works for BT-HARDWARE, rejected for BT-ELECTRONICS
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-HARDWARE',
            'outlet_id' => 'OUT-BT-HARDWARE',
            'name' => 'OPC 53 Cement',
            'brand_id' => 'BRAND_CONST_CEM_ULTRATECH',
            'category_id' => 'SYS_CAT_CONST_CEMENT',
            'subcategory_id' => 'SYS_SUB_CEMENT_OPC_53',
            'variants' => [['name' => '50 Kg Bag', 'sellingPrice' => 42000]],
        ])->assertStatus(201);

        Sanctum::actingAs($this->owners['BT-ELECTRONICS']);
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-ELECTRONICS',
            'outlet_id' => 'OUT-BT-ELECTRONICS',
            'name' => 'Bad Cement',
            'category_id' => 'SYS_CAT_CONST_CEMENT',
        ])->assertStatus(422)->assertJsonPath('code', 'CATEGORY_BUSINESS_TYPE_MISMATCH');

        // Reclassify Electronics product to Mobile & Tablets -> explicitly clears stale SYS_SUB_S
        $this->putJson("/api/v1/products/{$elecProdId}", [
            'categoryId' => 'SYS_CAT_MOBILETABLESTS',
            'subcategoryId' => null,
            'subcategory' => null,
        ])->assertOk()
            ->assertJsonPath('data.categoryId', 'SYS_CAT_MOBILETABLESTS')
            ->assertJsonPath('data.subcategoryId', null);
    }

    public function test_rejects_inactive_cross_business_mismatched_and_invalid_reclassifications_on_rest_and_sync(): void
    {
        Sanctum::actingAs($this->owners['BT-HARDWARE']);

        // Inactive category rejected
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-HARDWARE',
            'name' => 'Inactive Cat Test',
            'category_id' => 'SYS_CATEGORY_WALL_TEXTURES',
        ])->assertStatus(422)->assertJsonPath('code', 'CATEGORY_INACTIVE');

        // Inactive subcategory rejected
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-HARDWARE',
            'name' => 'Inactive Sub Test',
            'category_id' => 'SYS_CATEGORY_WATERPROOFING',
            'subcategory_id' => 'SYS_SUB_WP_CRACK_INACT',
        ])->assertStatus(422)->assertJsonPath('code', 'SUBCATEGORY_INACTIVE');

        // Inactive brand rejected
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-HARDWARE',
            'name' => 'Inactive Brand Test',
            'brand_id' => 'SYS_BRAND_INDIGO',
            'category_id' => 'SYS_CATEGORY_WATERPROOFING',
            'subcategory_id' => 'SYS_SUB_WP_ROOF',
        ])->assertStatus(422)->assertJsonPath('code', 'BRAND_INACTIVE');

        // Cross-business brand isolation (BIZ-HW-OTHER cannot use BIZ-BT-HARDWARE private brand)
        Sanctum::actingAs($this->owners['HW_OTHER']);
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-HW-OTHER',
            'name' => 'Cross Brand Steal',
            'brand_id' => 'BRAND-HW-BIZ-1',
            'category_id' => 'SYS_CATEGORY_WATERPROOFING',
            'subcategory_id' => 'SYS_SUB_WP_ROOF',
        ])->assertStatus(422)->assertJsonPath('code', 'BRAND_SCOPE_MISMATCH');

        // Reclassification to a category with active subcategories without providing a child fails
        Sanctum::actingAs($this->owners['BT-TILES']);
        $tile = $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-TILES',
            'outlet_id' => 'OUT-BT-TILES',
            'name' => 'Glossy Ceramic',
            'category_id' => 'SYS_CAT_CERAMIC_TILES',
            'variants' => [['name' => 'Box', 'sellingPrice' => 80000]],
        ])->assertStatus(201);
        $tileId = $tile->json('data.product.productId');

        $this->putJson("/api/v1/products/{$tileId}", [
            'categoryId' => 'SYS_CATEGORY_ADHESIVES_TILING',
        ])->assertStatus(422)->assertJsonPath('code', 'SUBCATEGORY_REQUIRED');

        // SyncController enforces the same rules (e.g. rejects cross-business category + clears stale subcat on 0-subcat reclassify)
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-SYNC-BAD-1',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-SYNC-BAD-1'],
                        'businessId' => ['stringValue' => 'BIZ-BT-TILES'],
                        'name' => ['stringValue' => 'Invalid Sync Tile'],
                        'categoryId' => ['stringValue' => 'SYS_CATEGORY_EXTERIOR_WALL_COATINGS'],
                    ],
                ],
            ]],
        ])->assertStatus(422);

        // SyncController clears stale subcategory when reclassifying to a subcategory-less category
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => "products/{$tileId}",
                    'fields' => [
                        'productId' => ['stringValue' => $tileId],
                        'businessId' => ['stringValue' => 'BIZ-BT-TILES'],
                        'name' => ['stringValue' => 'Sync Adhesives Tile'],
                        'categoryId' => ['stringValue' => 'SYS_CATEGORY_ADHESIVES_TILING'],
                        'subcategoryId' => ['stringValue' => 'SYS_SUB_TILE_ADH'],
                    ],
                ],
            ]],
        ])->assertOk();

        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => "products/{$tileId}",
                    'fields' => [
                        'productId' => ['stringValue' => $tileId],
                        'businessId' => ['stringValue' => 'BIZ-BT-TILES'],
                        'categoryId' => ['stringValue' => 'SYS_CAT_CERAMIC_TILES'],
                        'subcategoryId' => ['nullValue' => null],
                    ],
                ],
            ]],
        ])->assertOk();

        $syncTileRow = DB::table('products')->where('id', $tileId)->first();
        $syncTileFields = json_decode((string) $syncTileRow->payload, true)['fields'] ?? [];
        $this->assertSame('SYS_CAT_CERAMIC_TILES', $syncTileFields['categoryId']['stringValue'] ?? $syncTileFields['categoryId'] ?? null);
        $this->assertArrayHasKey('subcategoryId', $syncTileFields);
        $this->assertNull($syncTileFields['subcategoryId']);

        $compat = app(BusinessCatalogueIdentifierCompatibility::class);
        $this->assertTrue($compat->businessSubtypesMatch('BST-CONSTRUCTION-HARDWARE', 'BST-CONSTRUCTION_HARDWARE'));
        $this->assertTrue($compat->businessSubtypesMatch('BST-CONSTRUCTION_HARDWARE', 'BST-CONSTRUCTION-HARDWARE'));
    }

    public function test_c1_rest_and_sync_create_require_subcategory_when_active_children_exist(): void
    {
        // 1. REST Electronics create with missing subcategory -> 422 SUBCATEGORY_REQUIRED
        Sanctum::actingAs($this->owners['BT-ELECTRONICS']);
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-ELECTRONICS',
            'outlet_id' => 'OUT-BT-ELECTRONICS',
            'name' => 'Phone Missing Subcat',
            'brand_id' => 'SYS_BRAND_A',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'variants' => [['name' => 'Default', 'sellingPrice' => 100000]],
        ])->assertStatus(422)->assertJsonPath('code', 'SUBCATEGORY_REQUIRED');

        // 2. REST Electronics create with valid SYS_SUB_S -> 201 success
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-ELECTRONICS',
            'outlet_id' => 'OUT-BT-ELECTRONICS',
            'name' => 'Valid Smartphone C1',
            'brand_id' => 'SYS_BRAND_A',
            'category_id' => 'SYS_CATEGORY_ELECTRONICS',
            'subcategory_id' => 'SYS_SUB_S',
            'custom_fields' => [
                'brand' => 'Apple',
                'ram' => '8GB',
                'storage' => '256GB',
                'processor' => 'A18',
                'operating_system' => 'iOS',
            ],
            'variants' => [[
                'name' => 'Black',
                'sellingPrice' => 7000000,
                'customFields' => ['colour' => 'Black', 'warranty' => '1 Year'],
            ]],
        ])->assertStatus(201);

        // 3. REST Tile category with active subcategories and missing subcategory -> 422
        Sanctum::actingAs($this->owners['BT-TILES']);
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-TILES',
            'outlet_id' => 'OUT-BT-TILES',
            'name' => 'Adhesive Missing Subcat',
            'category_id' => 'SYS_CATEGORY_ADHESIVES_TILING',
            'variants' => [['name' => 'Bag', 'sellingPrice' => 50000]],
        ])->assertStatus(422)->assertJsonPath('code', 'SUBCATEGORY_REQUIRED');

        // 4. REST category with zero active subcategories and null subcategory -> 201 success
        $this->postJson('/api/v1/products', [
            'business_id' => 'BIZ-BT-TILES',
            'outlet_id' => 'OUT-BT-TILES',
            'name' => 'Ceramic Standalone C1',
            'category_id' => 'SYS_CAT_CERAMIC_TILES',
            'subcategory_id' => null,
            'variants' => [['name' => 'Box', 'sellingPrice' => 90000]],
        ])->assertStatus(201);

        // 5. Sync create Electronics with missing subcategory -> 422
        Sanctum::actingAs($this->owners['BT-ELECTRONICS']);
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-SYNC-C1-MISS',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-SYNC-C1-MISS'],
                        'businessId' => ['stringValue' => 'BIZ-BT-ELECTRONICS'],
                        'name' => ['stringValue' => 'Sync Phone No Subcat'],
                        'categoryId' => ['stringValue' => 'SYS_CATEGORY_ELECTRONICS'],
                    ],
                ],
            ]],
        ])->assertStatus(422);
        $this->assertFalse(DB::table('products')->where('id', 'PRD-SYNC-C1-MISS')->exists());

        // 6. Sync create Electronics with valid SYS_SUB_S -> 200 success
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-SYNC-C1-OK',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-SYNC-C1-OK'],
                        'businessId' => ['stringValue' => 'BIZ-BT-ELECTRONICS'],
                        'name' => ['stringValue' => 'Sync Phone With Subcat'],
                        'categoryId' => ['stringValue' => 'SYS_CATEGORY_ELECTRONICS'],
                        'subcategoryId' => ['stringValue' => 'SYS_SUB_S'],
                        'customFields' => [
                            'mapValue' => [
                                'fields' => [
                                    'brand' => ['stringValue' => 'Apple'],
                                    'ram' => ['stringValue' => '8GB'],
                                    'storage' => ['stringValue' => '128GB'],
                                    'processor' => ['stringValue' => 'A18'],
                                    'operating_system' => ['stringValue' => 'iOS'],
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
        ])->assertOk();
        $this->assertTrue(DB::table('products')->where('id', 'PRD-SYNC-C1-OK')->exists());

        // 7. Sync create Tile with active subcategories and missing subcategory -> 422
        Sanctum::actingAs($this->owners['BT-TILES']);
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-SYNC-TILE-MISS',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-SYNC-TILE-MISS'],
                        'businessId' => ['stringValue' => 'BIZ-BT-TILES'],
                        'name' => ['stringValue' => 'Sync Adhesive No Subcat'],
                        'categoryId' => ['stringValue' => 'SYS_CATEGORY_ADHESIVES_TILING'],
                    ],
                ],
            ]],
        ])->assertStatus(422);

        // 8. Sync create category with zero active subcategories -> 200 success
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-SYNC-TILE-OK',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-SYNC-TILE-OK'],
                        'businessId' => ['stringValue' => 'BIZ-BT-TILES'],
                        'name' => ['stringValue' => 'Sync Ceramic Tile'],
                        'categoryId' => ['stringValue' => 'SYS_CAT_CERAMIC_TILES'],
                        'subcategoryId' => ['nullValue' => null],
                    ],
                ],
            ]],
        ])->assertOk();
        $this->assertTrue(DB::table('products')->where('id', 'PRD-SYNC-TILE-OK')->exists());
    }

    public function test_c4_sync_classification_alias_precedence_reclassification_and_rollback(): void
    {
        Sanctum::actingAs($this->owners['BT-ELECTRONICS']);

        // 1. Seed existing camelCase Electronics product with customFields, then update with incoming snake_case Mobile & Tablets
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-C4-CAMEL',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-C4-CAMEL'],
                        'businessId' => ['stringValue' => 'BIZ-BT-ELECTRONICS'],
                        'productName' => ['stringValue' => 'Camel Electronics'],
                        'categoryId' => ['stringValue' => 'SYS_CATEGORY_ELECTRONICS'],
                        'subcategoryId' => ['stringValue' => 'SYS_SUB_S'],
                        'customFields' => [
                            'mapValue' => [
                                'fields' => [
                                    'brand' => ['stringValue' => 'Apple'],
                                    'ram' => ['stringValue' => '8GB'],
                                    'storage' => ['stringValue' => '256GB'],
                                    'processor' => ['stringValue' => 'A18'],
                                    'operating_system' => ['stringValue' => 'iOS'],
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
        ])->assertOk();

        // Incoming snake_case category_id overrides existing camelCase categoryId; stale customFields are cleared
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-C4-CAMEL',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-C4-CAMEL'],
                        'businessId' => ['stringValue' => 'BIZ-BT-ELECTRONICS'],
                        'category_id' => ['stringValue' => 'SYS_CAT_MOBILETABLESTS'],
                        'subcategory_id' => ['nullValue' => null],
                    ],
                ],
            ]],
        ])->assertOk();

        $camelRow = DB::table('products')->where('id', 'PRD-C4-CAMEL')->first();
        $camelFields = json_decode((string) $camelRow->payload, true)['fields'] ?? [];
        $this->assertSame('SYS_CAT_MOBILETABLESTS', $camelFields['categoryId'] ?? null);
        $this->assertArrayNotHasKey('category_id', $camelFields);
        $this->assertArrayHasKey('subcategoryId', $camelFields);
        $this->assertNull($camelFields['subcategoryId']);
        $this->assertArrayNotHasKey('subcategory_id', $camelFields);
        $this->assertSame([], $camelFields['customFields'] ?? null);
        $this->assertArrayNotHasKey('customAttributes', $camelFields['attributeValues'] ?? []);

        // 2. Existing snake_case Electronics + incoming camelCase Mobile & Tablets -> category changes cleanly
        DB::table('products')->insert([
            'id' => 'PRD-C4-SNAKE',
            'document_path' => 'products/PRD-C4-SNAKE',
            'business_id' => 'BIZ-BT-ELECTRONICS',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                'fields' => [
                    'productId' => 'PRD-C4-SNAKE',
                    'businessId' => 'BIZ-BT-ELECTRONICS',
                    'productName' => 'Snake Electronics',
                    'category_id' => 'SYS_CATEGORY_ELECTRONICS',
                    'subcategory_id' => 'SYS_SUB_S',
                ],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-C4-SNAKE',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-C4-SNAKE'],
                        'businessId' => ['stringValue' => 'BIZ-BT-ELECTRONICS'],
                        'categoryId' => ['stringValue' => 'SYS_CAT_MOBILETABLESTS'],
                        'subcategoryId' => ['nullValue' => null],
                    ],
                ],
            ]],
        ])->assertOk();

        $snakeRow = DB::table('products')->where('id', 'PRD-C4-SNAKE')->first();
        $snakeFields = json_decode((string) $snakeRow->payload, true)['fields'] ?? [];
        $this->assertSame('SYS_CAT_MOBILETABLESTS', $snakeFields['categoryId'] ?? null);
        $this->assertArrayNotHasKey('category_id', $snakeFields);
        $this->assertNull($snakeFields['subcategoryId']);
        $this->assertArrayNotHasKey('subcategory_id', $snakeFields);

        // 3 & 4. Unrelated update omitting subcategory preserves existing subcategoryId
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-C4-PRESERVE',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-C4-PRESERVE'],
                        'businessId' => ['stringValue' => 'BIZ-BT-ELECTRONICS'],
                        'productName' => ['stringValue' => 'Original Sync Phone'],
                        'categoryId' => ['stringValue' => 'SYS_CATEGORY_ELECTRONICS'],
                        'subcategoryId' => ['stringValue' => 'SYS_SUB_S'],
                        'customFields' => [
                            'mapValue' => [
                                'fields' => [
                                    'brand' => ['stringValue' => 'Apple'],
                                    'ram' => ['stringValue' => '8GB'],
                                    'storage' => ['stringValue' => '128GB'],
                                    'processor' => ['stringValue' => 'A18'],
                                    'operating_system' => ['stringValue' => 'iOS'],
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
        ])->assertOk();

        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-C4-PRESERVE',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-C4-PRESERVE'],
                        'businessId' => ['stringValue' => 'BIZ-BT-ELECTRONICS'],
                        'productName' => ['stringValue' => 'Renamed Sync Phone'],
                    ],
                ],
            ]],
        ])->assertOk();
        $unchangedRow = DB::table('products')->where('id', 'PRD-C4-PRESERVE')->first();
        $unchangedFields = json_decode((string) $unchangedRow->payload, true)['fields'] ?? [];
        $this->assertSame('SYS_SUB_S', $unchangedFields['subcategoryId'] ?? null);
        $this->assertSame('Apple', $unchangedFields['customFields']['brand'] ?? null);

        // 5 & 6. Changing to a category with active subcategories without supplying one fails AND rolls back batch atomically
        Sanctum::actingAs($this->owners['BT-TILES']);
        $this->postJson('/api/v1/sync/commit', [
            'writes' => [[
                'update' => [
                    'name' => 'products/PRD-C4-TILE-BASE',
                    'fields' => [
                        'productId' => ['stringValue' => 'PRD-C4-TILE-BASE'],
                        'businessId' => ['stringValue' => 'BIZ-BT-TILES'],
                        'name' => ['stringValue' => 'Base Ceramic Tile'],
                        'categoryId' => ['stringValue' => 'SYS_CAT_CERAMIC_TILES'],
                    ],
                ],
            ]],
        ])->assertOk();

        $this->postJson('/api/v1/sync/commit', [
            'writes' => [
                [
                    'update' => [
                        'name' => 'products/PRD-C4-BATCH-VALID',
                        'fields' => [
                            'productId' => ['stringValue' => 'PRD-C4-BATCH-VALID'],
                            'businessId' => ['stringValue' => 'BIZ-BT-TILES'],
                            'name' => ['stringValue' => 'Should Rollback Tile'],
                            'categoryId' => ['stringValue' => 'SYS_CAT_CERAMIC_TILES'],
                        ],
                    ],
                ],
                [
                    'update' => [
                        'name' => 'products/PRD-C4-TILE-BASE',
                        'fields' => [
                            'productId' => ['stringValue' => 'PRD-C4-TILE-BASE'],
                            'businessId' => ['stringValue' => 'BIZ-BT-TILES'],
                            'category_id' => ['stringValue' => 'SYS_CATEGORY_ADHESIVES_TILING'],
                        ],
                    ],
                ],
            ],
        ])->assertStatus(422);

        $this->assertFalse(DB::table('products')->where('id', 'PRD-C4-BATCH-VALID')->exists());
        $rolledBackTile = DB::table('products')->where('id', 'PRD-C4-TILE-BASE')->first();
        $rolledBackFields = json_decode((string) $rolledBackTile->payload, true)['fields'] ?? [];
        $this->assertSame('SYS_CAT_CERAMIC_TILES', $rolledBackFields['categoryId'] ?? null);
    }
}
