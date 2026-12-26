<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BusinessCatalogueIdentifierCompatibility;
use App\Services\ProductMasterContextResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductMasterContextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('business_types', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('business_id', 255)->nullable();
            $table->string('outlet_id', 255)->nullable();
            $table->string('name', 255)->nullable();
            $table->string('status', 50)->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
        $createSubtypeMasterMigration = require database_path('migrations/2026_11_30_232104_create_business_subtype_masters_table.php');
        $createSubtypeMasterMigration->up();
        $addBusinessSubtypeMigration = require database_path('migrations/2026_11_30_232106_add_business_sub_type_id_to_businesses_table.php');
        $addBusinessSubtypeMigration->up();

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('business_id', 255)->nullable();
            $table->string('outlet_id', 255)->nullable();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
        Schema::create('business_type_category', function (Blueprint $table): void {
            $table->id();
            $table->string('business_type_id', 255);
            $table->string('category_id', 255);
        });
        Schema::create('brand_business_type', function (Blueprint $table): void {
            $table->id();
            $table->string('business_type_id', 255);
            $table->string('brand_id', 255);
        });
        Schema::create('brand_category', function (Blueprint $table): void {
            $table->id();
            $table->string('brand_id', 255);
            $table->string('category_id', 255);
        });
        Schema::create('brands', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('business_id', 255)->nullable();
            $table->string('name', 255)->nullable();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
        });
        Schema::create('product_categories', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('business_id', 255)->nullable();
            $table->string('name', 255)->nullable();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
        });
        Schema::create('product_subcategories', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('business_id', 255)->nullable();
            $table->string('category_id', 255)->nullable();
            $table->string('name', 255)->nullable();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
        });
        Schema::create('units', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->string('display_name')->nullable();
            $table->string('symbol')->nullable();
            $table->boolean('allow_fractional')->nullable();
            $table->integer('decimal_precision')->nullable();
            $table->string('measurement_dimension')->nullable();
        });
        Schema::create('hsn_codes', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
        });
        Schema::create('pack_sizes', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
        });

        $this->insertBusinessType('BT-HARDWARE');
        $this->insertBusinessType('BT-GROCERY');
    }

    public function test_get_product_masters_rejects_unauthenticated_requests(): void
    {
        $this->getJson('/api/v1/product-masters?business_id=BUS-1')
            ->assertUnauthorized();
    }

    public function test_authorised_business_receives_the_compatible_product_master_response(): void
    {
        $this->insertSubtype('BST-PAINTS', 'BT-HARDWARE');
        $this->insertBusiness('BUS-1', 'OWNER-1', 'BT-HARDWARE', 'BST-PAINTS');
        $this->insertOutlet('OUT-1', 'BUS-1', 'OUTLET-RETAIL');
        $this->insertCategory('CAT-HARDWARE', 'Hardware category', 'HARDWARE');
        $this->insertCategory('CAT-GROCERY', 'Wrong category', 'BT-GROCERY');
        DB::table('product_subcategories')->insert([
            'id' => 'SUB-HARDWARE',
            'category_id' => 'CAT-HARDWARE',
            'name' => 'Hardware child',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['categoryId' => 'CAT-GROCERY', 'name' => 'Payload child']]),
        ]);
        DB::table('product_subcategories')->insert([
            'id' => 'SUB-WRONG-PARENT',
            'category_id' => 'CAT-GROCERY',
            'name' => 'Wrong relational parent',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['categoryId' => 'CAT-HARDWARE']]),
        ]);
        $this->insertBrand('BRAND-HARDWARE', null, 'Hardware brand', ['brandId' => 'PAYLOAD-BRAND', 'name' => 'Payload name']);
        $this->insertBrand('BRAND-GROCERY', null, 'Grocery brand');
        DB::table('brand_business_type')->insert(['brand_id' => 'BRAND-HARDWARE', 'business_type_id' => 'BT-HARDWARE']);
        DB::table('brand_business_type')->insert(['brand_id' => 'BRAND-GROCERY', 'business_type_id' => 'BT-GROCERY']);

        $response = $this->actingAs($this->user('OWNER-1'))
            ->getJson('/api/v1/product-masters?business_id=BUS-1&business_type_id=BT-GROCERY')
            ->assertOk();

        $response->assertJsonStructure([
            'data' => ['brands', 'categories', 'subcategories', 'units', 'hsnCodes', 'packSizes'],
        ]);
        $this->assertSame(['CAT-HARDWARE'], array_column($response->json('data.categories'), 'id'));
        $this->assertSame(['SUB-HARDWARE'], array_column($response->json('data.subcategories'), 'id'));
        $this->assertSame('CAT-HARDWARE', $response->json('data.subcategories.0.categoryId'));
        $this->assertSame(['BRAND-HARDWARE'], array_column($response->json('data.brands'), 'id'));
        $this->assertSame('Hardware brand', $response->json('data.brands.0.name'));
    }

    public function test_user_cannot_read_another_business_product_masters(): void
    {
        $this->insertBusiness('BUS-1', 'OWNER-1', 'BT-HARDWARE');
        $this->insertBusiness('BUS-2', 'OWNER-2', 'BT-HARDWARE');

        $this->actingAs($this->user('OWNER-1'))
            ->getJson('/api/v1/product-masters?business_id=BUS-2')
            ->assertForbidden();
    }

    public function test_business_type_and_subtype_are_resolved_from_authoritative_storage(): void
    {
        $this->insertSubtype('BST-PAINTS', 'BT-HARDWARE');
        $this->insertBusiness('BUS-1', 'OWNER-1', 'BT-HARDWARE', 'BST-PAINTS');
        $this->insertOutlet('OUT-1', 'BUS-1', 'PAINTS');

        $context = $this->resolveContext($this->user('OWNER-1'), ['business_id' => 'BUS-1']);

        $this->assertIsArray($context);
        $this->assertSame('BT-HARDWARE', $context['businessTypeId']);
        $this->assertSame('BST-PAINTS', $context['businessSubTypeId']);
        $this->assertSame('OUT-1', $context['outletId']);
        $this->assertSame('PAINTS', $context['outletTypeId']);
        $this->assertNotSame($context['businessSubTypeId'], $context['outletTypeId']);
    }

    public function test_null_business_subtype_is_preserved(): void
    {
        $this->insertBusiness('BUS-1', 'OWNER-1', 'BT-HARDWARE');

        $context = $this->resolveContext($this->user('OWNER-1'), ['business_id' => 'BUS-1']);

        $this->assertIsArray($context);
        $this->assertNull($context['businessSubTypeId']);
    }

    public function test_selected_outlet_must_belong_to_the_authorised_business(): void
    {
        $this->insertBusiness('BUS-1', 'OWNER-1', 'BT-HARDWARE');
        $this->insertBusiness('BUS-2', 'OWNER-2', 'BT-HARDWARE');
        $this->insertOutlet('OUT-1', 'BUS-1', 'RETAIL');
        $this->insertOutlet('OUT-2', 'BUS-2', 'WHOLESALE');

        $context = $this->resolveContext($this->user('OWNER-1'), [
            'business_id' => 'BUS-1',
            'outlet_id' => 'OUT-2',
        ]);

        $this->assertInstanceOf(JsonResponse::class, $context);
        $this->assertSame(422, $context->getStatusCode());
    }

    public function test_multiple_outlets_require_an_explicit_selection(): void
    {
        $this->insertBusiness('BUS-1', 'OWNER-1', 'BT-HARDWARE');
        $this->insertOutlet('OUT-1', 'BUS-1', 'RETAIL');
        $this->insertOutlet('OUT-2', 'BUS-1', 'WHOLESALE');

        $missingSelection = $this->actingAs($this->user('OWNER-1'))
            ->getJson('/api/v1/product-masters?business_id=BUS-1')
            ->assertUnprocessable()
            ->json('code');
        $this->assertSame('OUTLET_SELECTION_REQUIRED', $missingSelection);

        $selected = $this->resolveContext($this->user('OWNER-1'), [
            'business_id' => 'BUS-1',
            'outlet_id' => 'OUT-2',
        ]);
        $this->assertIsArray($selected);
        $this->assertSame('OUT-2', $selected['outletId']);
        $this->assertSame('WHOLESALE', $selected['outletTypeId']);
    }

    public function test_subtype_must_be_active_not_deleted_and_match_business_type(): void
    {
        $this->insertBusiness('BUS-1', 'OWNER-1', 'BT-HARDWARE');
        $this->insertSubtype('BST-INACTIVE', 'BT-HARDWARE', 'inactive');
        DB::table('businesses')->where('id', 'BUS-1')->update(['business_sub_type_id' => 'BST-INACTIVE']);
        $this->assertInvalidBusinessSubtype();

        $this->insertSubtype('BST-DELETED', 'BT-HARDWARE', 'active', 1);
        DB::table('businesses')->where('id', 'BUS-1')->update(['business_sub_type_id' => 'BST-DELETED']);
        $this->assertInvalidBusinessSubtype();

        $this->insertSubtype('BST-MISMATCH', 'BT-GROCERY');
        DB::table('businesses')->where('id', 'BUS-1')->update(['business_sub_type_id' => 'BST-MISMATCH']);
        $this->assertInvalidBusinessSubtype();
    }

    public function test_approved_identifier_aliases_are_narrow_and_type_specific(): void
    {
        $compatibility = app(BusinessCatalogueIdentifierCompatibility::class);

        $this->assertTrue($compatibility->businessTypesMatch('HARDWARE', 'BT-HARDWARE'));
        $this->assertTrue($compatibility->businessTypesMatch('BT-HARDWARE', 'HARDWARE'));
        $this->assertTrue($compatibility->businessSubtypesMatch('PAINTS', 'BST-PAINTS'));
        $this->assertTrue($compatibility->businessSubtypesMatch('BST-PAINTS', 'PAINTS'));
        $this->assertFalse($compatibility->businessTypesMatch('GROCERY', 'BT-GROCERY'));
        $this->assertFalse($compatibility->businessTypesMatch('PAINTS', 'BST-PAINTS'));
        $this->assertFalse($compatibility->businessSubtypesMatch('HARDWARE', 'BT-HARDWARE'));
        $this->assertFalse($compatibility->businessSubtypesMatch('PAINTS', 'BST-TOOLS'));
    }

    public function test_product_masters_excludes_inactive_and_deleted_categories_while_preserving_active_and_business_scopes(): void
    {
        $this->insertBusinessType('BT-ELECTRONICS');
        $this->insertBusinessType('BT-ELECTRICAL');
        $this->insertSubtype('BST-PAINTS', 'BT-HARDWARE');
        $this->insertBusiness('BUS-HW', 'OWNER-1', 'BT-HARDWARE', 'BST-PAINTS');
        $this->insertBusiness('BUS-OTHER', 'OWNER-1', 'BT-ELECTRONICS');
        $this->insertOutlet('OUT-HW', 'BUS-HW', 'BST-PAINTS');

        // Active mapped Hardware category (payload status omitted/null as in legacy rows)
        DB::table('product_categories')->insert([
            'id' => 'CAT-HW-ACTIVE',
            'name' => 'Interior Wall Coatings',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['categoryId' => 'CAT-HW-ACTIVE', 'name' => 'Interior Wall Coatings']]),
        ]);
        DB::table('business_type_category')->insert([
            'business_type_id' => 'BT-HARDWARE',
            'category_id' => 'CAT-HW-ACTIVE',
        ]);

        // Lowercase active status is preserved
        $this->insertCategory('CAT-HW-LOWER', 'Primers', 'BT-HARDWARE');

        // Inactive via SQL column (legacy Hardware inactive category case)
        DB::table('product_categories')->insert([
            'id' => 'CAT-HW-INACTIVE-COL',
            'name' => 'Metal Paints',
            'status' => 'INACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['categoryId' => 'CAT-HW-INACTIVE-COL', 'name' => 'Metal Paints', 'status' => 'INACTIVE']]),
        ]);
        DB::table('business_type_category')->insert([
            'business_type_id' => 'BT-HARDWARE',
            'category_id' => 'CAT-HW-INACTIVE-COL',
        ]);

        // Inactive via payload status even if SQL status is active
        DB::table('product_categories')->insert([
            'id' => 'CAT-HW-INACTIVE-PAYLOAD',
            'name' => 'Wallpapers',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['categoryId' => 'CAT-HW-INACTIVE-PAYLOAD', 'name' => 'Wallpapers', 'status' => 'INACTIVE']]),
        ]);
        DB::table('business_type_category')->insert([
            'business_type_id' => 'BT-HARDWARE',
            'category_id' => 'CAT-HW-INACTIVE-PAYLOAD',
        ]);

        // Soft-deleted category remains excluded even if status is ACTIVE
        DB::table('product_categories')->insert([
            'id' => 'CAT-HW-DELETED',
            'name' => 'Deleted Coatings',
            'status' => 'ACTIVE',
            'is_deleted' => 1,
            'payload' => json_encode(['fields' => ['categoryId' => 'CAT-HW-DELETED', 'name' => 'Deleted Coatings', 'status' => 'ACTIVE']]),
        ]);
        DB::table('business_type_category')->insert([
            'business_type_id' => 'BT-HARDWARE',
            'category_id' => 'CAT-HW-DELETED',
        ]);

        // Business-type isolation: Electronics & Electrical categories must not appear for Hardware
        $this->insertCategory('CAT-ELEC', 'Electronics', 'BT-ELECTRONICS');
        $this->insertCategory('CAT-ELECTRICAL', 'Switches & Sockets', 'BT-ELECTRICAL');

        // Business-scoped active categories: own business included, other business excluded
        DB::table('product_categories')->insert([
            'id' => 'CAT-BUS-HW-OWN',
            'business_id' => 'BUS-HW',
            'name' => 'Custom Hardware Mix',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['categoryId' => 'CAT-BUS-HW-OWN', 'name' => 'Custom Hardware Mix', 'status' => 'ACTIVE']]),
        ]);
        DB::table('product_categories')->insert([
            'id' => 'CAT-BUS-OTHER',
            'business_id' => 'BUS-OTHER',
            'name' => 'Other Business Category',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['categoryId' => 'CAT-BUS-OTHER', 'name' => 'Other Business Category', 'status' => 'ACTIVE']]),
        ]);

        $response = $this->actingAs($this->user('OWNER-1'))
            ->getJson('/api/v1/product-masters?business_id=BUS-HW&outlet_id=OUT-HW')
            ->assertOk();

        $returnedIds = array_column($response->json('data.categories'), 'id');
        sort($returnedIds);

        $this->assertSame(['CAT-BUS-HW-OWN', 'CAT-HW-ACTIVE', 'CAT-HW-LOWER'], $returnedIds);
        $this->assertNotContains('CAT-HW-INACTIVE-COL', $returnedIds);
        $this->assertNotContains('CAT-HW-INACTIVE-PAYLOAD', $returnedIds);
        $this->assertNotContains('CAT-HW-DELETED', $returnedIds);
        $this->assertNotContains('CAT-ELEC', $returnedIds);
        $this->assertNotContains('CAT-ELECTRICAL', $returnedIds);
        $this->assertNotContains('CAT-BUS-OTHER', $returnedIds);

        // Verify Electronics business receives only its own active category
        $elecResponse = $this->actingAs($this->user('OWNER-1'))
            ->getJson('/api/v1/product-masters?business_id=BUS-OTHER')
            ->assertOk();
        $elecIds = array_column($elecResponse->json('data.categories'), 'id');
        sort($elecIds);
        $this->assertSame(['CAT-BUS-OTHER', 'CAT-ELEC'], $elecIds);
    }

    private function assertInvalidBusinessSubtype(): void
    {
        $context = $this->resolveContext($this->user('OWNER-1'), ['business_id' => 'BUS-1']);
        $this->assertInstanceOf(JsonResponse::class, $context);
        $this->assertSame(422, $context->getStatusCode());
        $this->assertSame('BUSINESS_SUBTYPE_INVALID', $context->getData(true)['code']);
    }

    private function resolveContext(User $user, array $parameters): array|JsonResponse
    {
        $request = Request::create('/api/v1/product-masters', 'GET', $parameters);
        $request->setUserResolver(fn (): User => $user);

        return app(ProductMasterContextResolver::class)->resolve($request);
    }

    private function user(string $id, ?string $businessId = null, string $role = 'OWNER'): User
    {
        return (new User)->forceFill([
            'id' => $id,
            'business_id' => $businessId,
            'role' => $role,
            'status' => 'ACTIVE',
        ]);
    }

    private function insertBusiness(string $id, string $ownerId, string $businessTypeId, ?string $businessSubtypeId = null): void
    {
        DB::table('businesses')->insert([
            'id' => $id,
            'business_id' => $id,
            'name' => $id,
            'status' => 'active',
            'is_deleted' => 0,
            'business_sub_type_id' => $businessSubtypeId,
            'payload' => json_encode(['fields' => [
                'businessId' => $id,
                'ownerUid' => $ownerId,
                'businessTypeId' => $businessTypeId,
            ]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBusinessType(string $id): void
    {
        DB::table('business_types')->insert([
            'id' => $id,
            'status' => 'active',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertSubtype(string $id, string $businessTypeId, string $status = 'active', int $isDeleted = 0): void
    {
        DB::table('business_subtype_masters')->insert([
            'id' => $id,
            'business_type_id' => $businessTypeId,
            'name' => $id,
            'status' => $status,
            'is_deleted' => $isDeleted,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertOutlet(string $id, string $businessId, string $outletTypeId): void
    {
        DB::table('outlets')->insert([
            'id' => $id,
            'business_id' => $businessId,
            'outlet_id' => $id,
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['outletTypeId' => $outletTypeId]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertCategory(string $id, string $name, string $businessTypeId): void
    {
        DB::table('product_categories')->insert([
            'id' => $id,
            'name' => $name,
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['categoryId' => 'PAYLOAD-'.$id, 'name' => 'Payload '.$name]]),
        ]);
        DB::table('business_type_category')->insert([
            'business_type_id' => $businessTypeId,
            'category_id' => $id,
        ]);
    }

    private function insertBrand(string $id, ?string $businessId, string $name, array $payloadFields = []): void
    {
        DB::table('brands')->insert([
            'id' => $id,
            'business_id' => $businessId,
            'name' => $name,
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => $payloadFields]),
        ]);
    }
}
