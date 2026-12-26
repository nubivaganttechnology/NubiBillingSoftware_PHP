<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SupplierCustomerIdempotencyTest extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private User $viewerStaffA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMinimalSchema();
        $this->seedFixtures();
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('role')->default('OWNER');
            $table->string('status')->default('ACTIVE');
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->integer('version')->default(1);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('owner_uid')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('suppliers', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_balances', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_ledger_entries', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('POSTED');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_balances', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_ledger_entries', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        $migration = require base_path('database/migrations/2026_12_23_000001_create_api_idempotency_keys_table.php');
        $migration->up();
    }

    private function seedFixtures(): void
    {
        $this->ownerA = new User;
        $this->ownerA->forceFill([
            'id' => 'OWN-A',
            'name' => 'Owner A',
            'email' => 'ownera@idemp.local',
            'password' => Hash::make('secret'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
        ])->save();

        $this->ownerB = new User;
        $this->ownerB->forceFill([
            'id' => 'OWN-B',
            'name' => 'Owner B',
            'email' => 'ownerb@idemp.local',
            'password' => Hash::make('secret'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'business_id' => 'BUS-B',
            'outlet_id' => 'OUT-B',
        ])->save();

        $this->viewerStaffA = new User;
        $this->viewerStaffA->forceFill([
            'id' => 'STAFF-VIEW-A',
            'name' => 'Viewer Staff',
            'email' => 'viewer@idemp.local',
            'password' => Hash::make('secret'),
            'role' => 'STAFF',
            'status' => 'ACTIVE',
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
        ])->save();

        DB::table('businesses')->insert([
            [
                'id' => 'BUS-A',
                'business_id' => 'BUS-A',
                'owner_uid' => 'OWN-A',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['businessId' => 'BUS-A', 'ownerUid' => 'OWN-A', 'status' => 'ACTIVE']]),
            ],
            [
                'id' => 'BUS-B',
                'business_id' => 'BUS-B',
                'owner_uid' => 'OWN-B',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['businessId' => 'BUS-B', 'ownerUid' => 'OWN-B', 'status' => 'ACTIVE']]),
            ],
        ]);

        DB::table('outlets')->insert([
            [
                'id' => 'OUT-A',
                'business_id' => 'BUS-A',
                'outlet_id' => 'OUT-A',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['outletId' => 'OUT-A', 'businessId' => 'BUS-A', 'status' => 'ACTIVE']]),
            ],
            [
                'id' => 'OUT-B',
                'business_id' => 'BUS-B',
                'outlet_id' => 'OUT-B',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['outletId' => 'OUT-B', 'businessId' => 'BUS-B', 'status' => 'ACTIVE']]),
            ],
        ]);

        DB::table('employees')->insert([
            [
                'id' => 'EMP-OWN-A',
                'business_id' => 'BUS-A',
                'outlet_id' => 'OUT-A',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => [
                    'employeeId' => 'EMP-OWN-A',
                    'uid' => 'OWN-A',
                    'businessId' => 'BUS-A',
                    'businessIds' => ['BUS-A'],
                    'outletIds' => ['OUT-A'],
                    'permissions' => ['*'],
                    'status' => 'ACTIVE',
                ]]),
            ],
            [
                'id' => 'EMP-VIEW-A',
                'business_id' => 'BUS-A',
                'outlet_id' => 'OUT-A',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => [
                    'employeeId' => 'EMP-VIEW-A',
                    'uid' => 'STAFF-VIEW-A',
                    'businessId' => 'BUS-A',
                    'businessIds' => ['BUS-A'],
                    'outletIds' => ['OUT-A'],
                    'permissions' => ['supplier.read', 'customer.read'],
                    'status' => 'ACTIVE',
                ]]),
            ],
        ]);
    }

    public function test_supplier_same_key_and_payload_replays_original_without_duplicates(): void
    {
        $payload = [
            'business_id' => 'BUS-A',
            'name' => 'Apple Supplier',
            'mobile' => '9876543210',
            'opening_balance' => 15000,
        ];

        $first = $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-SUP-001')
            ->postJson('/api/v1/suppliers', $payload);

        $first->assertStatus(201);
        $first->assertJsonPath('data.idempotent_replay', false);
        $supplierId = $first->json('data.supplier.supplierId');
        $this->assertNotEmpty($supplierId);

        $second = $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-SUP-001')
            ->postJson('/api/v1/suppliers', $payload);

        $second->assertStatus(200);
        $second->assertJsonPath('data.idempotent_replay', true);
        $second->assertJsonPath('data.supplier.supplierId', $supplierId);

        $this->assertSame(1, DB::table('suppliers')->count());
        $this->assertSame(1, DB::table('supplier_businesses')->count());
        $this->assertSame(1, DB::table('supplier_balances')->count());
        $this->assertSame(1, DB::table('supplier_ledger_entries')->count());
    }

    public function test_customer_same_key_and_payload_replays_original_without_duplicates(): void
    {
        $payload = [
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
            'name' => 'Anita Desai',
            'phone' => '9876500001',
            'opening_balance_paise' => 25000,
        ];

        $first = $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-CUS-001')
            ->postJson('/api/v1/customers', $payload);

        $first->assertStatus(201);
        $first->assertJsonPath('data.idempotent_replay', false);
        $customerId = $first->json('data.customer.customerId');
        $this->assertNotEmpty($customerId);

        $second = $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-CUS-001')
            ->postJson('/api/v1/customers', $payload);

        $second->assertStatus(200);
        $second->assertJsonPath('data.idempotent_replay', true);
        $second->assertJsonPath('data.customer.customerId', $customerId);

        $this->assertSame(1, DB::table('customers')->count());
        $this->assertSame(1, DB::table('customer_balances')->count());
        $this->assertSame(1, DB::table('customer_ledger_entries')->count());
    }

    public function test_same_key_with_different_payload_returns_mismatch_conflict(): void
    {
        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-MISMATCH-1')
            ->postJson('/api/v1/suppliers', [
                'business_id' => 'BUS-A',
                'name' => 'Vendor One',
                'mobile' => '9811111111',
            ])->assertStatus(201);

        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-MISMATCH-1')
            ->postJson('/api/v1/suppliers', [
                'business_id' => 'BUS-A',
                'name' => 'Vendor Two Different',
                'mobile' => '9822222222',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSE_MISMATCH');

        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-MISMATCH-C1')
            ->postJson('/api/v1/customers', [
                'business_id' => 'BUS-A',
                'outlet_id' => 'OUT-A',
                'name' => 'Customer One',
                'phone' => '9833333333',
            ])->assertStatus(201);

        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-MISMATCH-C1')
            ->postJson('/api/v1/customers', [
                'business_id' => 'BUS-A',
                'outlet_id' => 'OUT-A',
                'name' => 'Customer Two',
                'phone' => '9844444444',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSE_MISMATCH');

        $this->assertSame(1, DB::table('suppliers')->count());
        $this->assertSame(1, DB::table('customers')->count());
    }

    public function test_validation_failure_does_not_leave_stuck_processing_row(): void
    {
        // Schema validation failure (invalid mobile / phone)
        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-VAL-SUP')
            ->postJson('/api/v1/suppliers', [
                'business_id' => 'BUS-A',
                'name' => 'A', // too short (min:2)
            ])->assertStatus(422);

        $this->assertSame(0, DB::table('api_idempotency_keys')->count());

        // Seed duplicate phone then trigger business duplicate 422
        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-CUST-SEED')
            ->postJson('/api/v1/customers', [
                'business_id' => 'BUS-A',
                'outlet_id' => 'OUT-A',
                'name' => 'Existing Phone Cust',
                'phone' => '9855555555',
            ])->assertStatus(201);

        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-CUST-DUP-422')
            ->postJson('/api/v1/customers', [
                'business_id' => 'BUS-A',
                'outlet_id' => 'OUT-A',
                'name' => 'Duplicate Attempt',
                'phone' => '9855555555',
            ])->assertStatus(422);

        $this->assertNull(
            DB::table('api_idempotency_keys')
                ->where('idempotency_key', 'IDEM-CUST-DUP-422')
                ->first()
        );

        // Retrying with same key after fixing the phone succeeds cleanly
        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-CUST-DUP-422')
            ->postJson('/api/v1/customers', [
                'business_id' => 'BUS-A',
                'outlet_id' => 'OUT-A',
                'name' => 'Corrected Attempt',
                'phone' => '9866666666',
            ])->assertStatus(201);
    }

    public function test_different_key_for_existing_duplicate_still_fails_validation(): void
    {
        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-SUP-DIFF-1')
            ->postJson('/api/v1/suppliers', [
                'business_id' => 'BUS-A',
                'name' => 'Unique Traders',
                'mobile' => '9877777777',
            ])->assertStatus(201);

        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-SUP-DIFF-2')
            ->postJson('/api/v1/suppliers', [
                'business_id' => 'BUS-A',
                'name' => 'Unique Traders',
                'mobile' => '9877777777',
            ])->assertStatus(422);

        $this->assertSame(1, DB::table('suppliers')->count());
    }

    public function test_in_flight_processing_key_cannot_create_duplicate(): void
    {
        $payload = [
            'business_id' => 'BUS-A',
            'name' => 'Inflight Supplier',
            'mobile' => '9888888888',
        ];
        $canonicalHash = app(\App\Services\ApiIdempotencyService::class)->hashPayload([
            'business_id' => 'BUS-A',
            'name' => 'inflight supplier',
            'contact_person' => null,
            'mobile' => '9888888888',
            'whatsapp' => null,
            'email' => null,
            'upi_id' => null,
            'gstin' => null,
            'pan' => null,
            'state_code' => null,
            'supplier_type' => 'Supplier',
            'address' => null,
            'credit_limit' => 0,
            'payment_terms_days' => 0,
            'opening_balance' => 0,
            'preferred' => false,
        ]);

        DB::table('api_idempotency_keys')->insert([
            'user_id' => 'OWN-A',
            'business_id' => 'BUS-A',
            'operation' => 'supplier_create',
            'idempotency_key' => 'IDEM-INFLIGHT',
            'request_hash' => $canonicalHash,
            'status' => 'PROCESSING',
            'response_status' => 201,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-INFLIGHT')
            ->postJson('/api/v1/suppliers', $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_IN_PROGRESS');

        $this->assertSame(0, DB::table('suppliers')->count());
    }

    public function test_authorization_and_business_isolation_enforced(): void
    {
        $this->postJson('/api/v1/suppliers', [
            'business_id' => 'BUS-A',
            'name' => 'Unauth Supplier',
        ])->assertStatus(401);

        $this->actingAs($this->viewerStaffA)
            ->withHeader('Idempotency-Key', 'IDEM-UNAUTH-STAFF')
            ->postJson('/api/v1/suppliers', [
                'business_id' => 'BUS-A',
                'name' => 'No Perm Supplier',
            ])->assertStatus(403);

        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-CROSS-BIZ')
            ->postJson('/api/v1/suppliers', [
                'business_id' => 'BUS-B',
                'name' => 'Cross Biz Supplier',
            ])->assertStatus(403);

        $this->actingAs($this->ownerA)
            ->withHeader('Idempotency-Key', 'IDEM-CROSS-BIZ-C')
            ->postJson('/api/v1/customers', [
                'business_id' => 'BUS-B',
                'outlet_id' => 'OUT-B',
                'name' => 'Cross Biz Cust',
                'phone' => '9899999999',
            ])->assertStatus(403);

        $this->assertSame(0, DB::table('suppliers')->count());
        $this->assertSame(0, DB::table('customers')->count());
    }
}
