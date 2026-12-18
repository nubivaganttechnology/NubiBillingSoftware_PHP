<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessSubType;
use App\Models\BusinessSubtypeMaster;
use App\Models\BusinessType;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BusinessSubtypeMasterTest extends TestCase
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

        Schema::create('business_sub_types', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->timestamps();
        });
        Schema::create('business_type_outlet_type', function (Blueprint $table): void {
            $table->id();
            $table->string('business_type_id', 255);
            $table->string('outlet_type_id', 255);
            $table->timestamps();
            $table->unique(['business_type_id', 'outlet_type_id']);
        });
        Schema::create('business_name_reservations', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('status', 100)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function test_business_has_nullable_business_subtype_without_changing_outlet_type_relationships(): void
    {
        $this->createBusinessType('BT-HARDWARE');
        DB::table('business_sub_types')->insert([
            'id' => 'OUTLET-RETAIL',
            'status' => 'active',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('business_type_outlet_type')->insert([
            'business_type_id' => 'BT-HARDWARE',
            'outlet_type_id' => 'OUTLET-RETAIL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('businesses')->insert([
            'id' => 'BUS-EXISTING',
            'name' => 'Existing business',
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['businessTypeId' => 'BT-HARDWARE']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $business = Business::query()->findOrFail('BUS-EXISTING');
        $this->assertNull($business->business_sub_type_id);
        $this->assertNull($business->businessSubtype);
        $this->assertSame('OUTLET-RETAIL', BusinessType::query()->findOrFail('BT-HARDWARE')->outletTypes->first()->id);
        $this->assertInstanceOf(BusinessType::class, (new BusinessSubtypeMaster)->businessType()->getRelated());
        $this->assertInstanceOf(BusinessSubType::class, (new BusinessType)->outletTypes()->getRelated());
        $this->assertSame(
            ['businessTypeId' => 'BT-HARDWARE'],
            json_decode((string) DB::table('businesses')->where('id', 'BUS-EXISTING')->value('payload'), true)['fields']
        );
    }

    public function test_business_creation_assigns_a_valid_business_subtype_without_changing_payload(): void
    {
        $this->createBusinessType('BT-HARDWARE');
        $this->createSubtype('BST-PAINTS', 'BT-HARDWARE');

        $response = $this->createBusiness(['business_sub_type_id' => 'BST-PAINTS']);

        $response->assertCreated();
        $businessId = $response->json('data.business.businessId');
        $business = Business::query()->findOrFail($businessId);
        $this->assertSame('BST-PAINTS', $business->businessSubtype->id);
        $this->assertSame('BT-HARDWARE', $business->businessSubtype->businessType->id);
        $this->assertDatabaseHas('businesses', ['id' => $businessId, 'business_sub_type_id' => 'BST-PAINTS']);
        $payload = json_decode((string) DB::table('businesses')->where('id', $businessId)->value('payload'), true);
        $this->assertSame('BT-HARDWARE', $payload['fields']['businessTypeId']);
        $this->assertArrayNotHasKey('businessSubTypeId', $payload['fields']);
    }

    public function test_business_creation_rejects_a_subtype_for_a_different_business_type(): void
    {
        $this->createBusinessType('BT-HARDWARE');
        $this->createBusinessType('BT-GROCERY');
        $this->createSubtype('BST-PAINTS', 'BT-HARDWARE');

        $this->createBusiness(['business_type_id' => 'BT-GROCERY', 'business_sub_type_id' => 'BST-PAINTS'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_sub_type_id');
    }

    public function test_business_creation_rejects_inactive_and_soft_deleted_subtypes(): void
    {
        $this->createBusinessType('BT-HARDWARE');
        $this->createSubtype('BST-INACTIVE', 'BT-HARDWARE', 'inactive');
        $this->createSubtype('BST-DELETED', 'BT-HARDWARE', 'active', 1);

        $this->createBusiness(['business_sub_type_id' => 'BST-INACTIVE'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_sub_type_id');
        $this->createBusiness(['business_sub_type_id' => 'BST-DELETED'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_sub_type_id');
    }

    private function createBusinessType(string $id): void
    {
        DB::table('business_types')->insert([
            'id' => $id,
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['id' => $id, 'name' => 'Hardware']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createSubtype(string $id, string $businessTypeId, string $status = 'active', int $isDeleted = 0): void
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

    private function createBusiness(array $overrides = []): TestResponse
    {
        $user = new User;
        $user->setAttribute('id', 'USER-BUSINESS-SUBTYPE-TEST');
        $user->setAttribute('email', 'business-subtype@example.com');

        return $this->actingAs($user)->withoutMiddleware()->postJson('/api/v1/businesses', array_merge([
            'business_name' => 'Subtype Test Business',
            'business_type_id' => 'BT-HARDWARE',
            'email' => 'subtype-test@example.com',
            'phone' => '9876543210',
            'address' => '123 Test Street',
        ], $overrides));
    }
}
