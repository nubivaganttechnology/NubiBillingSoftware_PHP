<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Stage3IdorAuthorizationTest extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private User $staffA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMinimalSchema();
        $this->seedTenants();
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
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('activated_at')->nullable();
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
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('business_settings', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('product_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('product_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlet_products', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('service_recipes', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->string('service_product_id');
            $table->string('service_variant_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('service_recipe_items', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('recipe_id');
            $table->string('consumed_product_id');
            $table->string('consumed_variant_id')->nullable();
            $table->decimal('consumed_quantity', 12, 3);
            $table->string('unit_id');
            $table->decimal('conversion_factor', 12, 6)->default(1);
            $table->decimal('base_quantity', 12, 3);
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();
        });

        Schema::create('suppliers', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_balances', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_ledger_entries', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_bills', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('DRAFT');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_bill_items', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->decimal('returned_qty', 12, 3)->default(0);
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('PAID');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_items', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('invoice_id')->nullable();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->decimal('returned_qty', 12, 3)->default(0);
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('returns', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('user_id')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('return_no')->nullable();
            $table->string('type');
            $table->string('original_bill_id')->nullable();
            $table->string('party_id')->nullable();
            $table->string('status')->default('completed');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('units', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('name')->nullable();
            $table->string('symbol')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('unit_conversions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('salary_profiles', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('employee_id');
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('salary_periods', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('APPROVED');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('staff_attendance', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('staff_khata_transactions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('employee_id');
            $table->string('status')->default('POSTED');
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_balances', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('product_id')->nullable();
            $table->string('variant_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id');
            $table->string('outlet_id')->nullable();
            $table->string('product_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('product_purchase_options', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('product_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('business_types', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->boolean('is_deleted')->default(false);
            $table->text('payload')->nullable();
        });
    }

    private function seedTenants(): void
    {
        $this->ownerA = new User;
        $this->ownerA->forceFill([
            'id' => 'OWN-A',
            'name' => 'Owner A',
            'email' => 'ownera@idor.local',
            'phone' => '9000000011',
            'password' => Hash::make('Secret123!'),
            'business_id' => 'BUS-A',
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ])->save();

        $this->ownerB = new User;
        $this->ownerB->forceFill([
            'id' => 'OWN-B',
            'name' => 'Owner B',
            'email' => 'ownerb@idor.local',
            'phone' => '9000000022',
            'password' => Hash::make('Secret123!'),
            'business_id' => 'BUS-B',
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ])->save();

        $this->staffA = new User;
        $this->staffA->forceFill([
            'id' => 'STF-A',
            'name' => 'Staff A',
            'email' => 'staffa@idor.local',
            'phone' => '9000000033',
            'password' => Hash::make('Secret123!'),
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
            'role' => 'STAFF',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
            'activated_at' => now(),
        ])->save();

        DB::table('businesses')->insert([
            [
                'id' => 'BUS-A',
                'business_id' => 'BUS-A',
                'owner_uid' => 'OWN-A',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['businessId' => 'BUS-A', 'ownerUid' => 'OWN-A', 'businessName' => 'Business Alpha', 'settings' => ['invoicePrefix' => 'AL-']]]),
            ],
            [
                'id' => 'BUS-B',
                'business_id' => 'BUS-B',
                'owner_uid' => 'OWN-B',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['businessId' => 'BUS-B', 'ownerUid' => 'OWN-B', 'businessName' => 'Business Beta', 'settings' => ['invoicePrefix' => 'BT-']]]),
            ],
        ]);

        DB::table('outlets')->insert([
            ['id' => 'OUT-A', 'business_id' => 'BUS-A', 'outlet_id' => 'OUT-A', 'status' => 'active', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['outletId' => 'OUT-A', 'outletName' => 'Alpha Main']])],
            ['id' => 'OUT-B', 'business_id' => 'BUS-B', 'outlet_id' => 'OUT-B', 'status' => 'active', 'is_deleted' => 0, 'payload' => json_encode(['fields' => ['outletId' => 'OUT-B', 'outletName' => 'Beta Main']])],
        ]);

        DB::table('employees')->insert([
            [
                'id' => 'EMP-A',
                'business_id' => 'BUS-A',
                'outlet_id' => 'OUT-A',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => [
                    'employeeId' => 'EMP-A',
                    'uid' => 'STF-A',
                    'businessId' => 'BUS-A',
                    'businessIds' => ['BUS-A'],
                    'outletIds' => ['OUT-A'],
                    'permissions' => ['salary.view', 'staff_salary', 'product.read', 'product.create', 'product.update', 'supplier.read', 'supplier.update', 'purchase.create', 'sales.create', 'sales.return'],
                    'status' => 'ACTIVE',
                ]]),
            ],
            [
                'id' => 'EMP-B',
                'business_id' => 'BUS-B',
                'outlet_id' => 'OUT-B',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => [
                    'employeeId' => 'EMP-B',
                    'uid' => 'OWN-B',
                    'businessId' => 'BUS-B',
                    'businessIds' => ['BUS-B'],
                    'outletIds' => ['OUT-B'],
                    'permissions' => ['*'],
                    'status' => 'ACTIVE',
                ]]),
            ],
        ]);

        DB::table('products')->insert([
            [
                'id' => 'PROD-A',
                'business_id' => 'BUS-A',
                'product_id' => 'PROD-A',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['productId' => 'PROD-A', 'businessId' => 'BUS-A', 'name' => 'Alpha Paint']]),
            ],
            [
                'id' => 'PROD-B',
                'business_id' => 'BUS-B',
                'product_id' => 'PROD-B',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['productId' => 'PROD-B', 'businessId' => 'BUS-B', 'name' => 'Beta Cement']]),
            ],
        ]);

        DB::table('service_recipes')->insert([
            'id' => 'RECIPE-B',
            'business_id' => 'BUS-B',
            'service_product_id' => 'PROD-B',
            'name' => 'Beta Secret Formula',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['id' => 'RECIPE-B', 'businessId' => 'BUS-B', 'name' => 'Beta Secret Formula']]),
        ]);

        DB::table('suppliers')->insert([
            [
                'id' => 'SUP-A',
                'business_id' => 'BUS-A',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['supplierId' => 'SUP-A', 'name' => 'Alpha Vendor']]),
            ],
            [
                'id' => 'SUP-B',
                'business_id' => 'BUS-B',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['supplierId' => 'SUP-B', 'name' => 'Beta Vendor']]),
            ],
        ]);

        DB::table('supplier_businesses')->insert([
            [
                'id' => 'SUP-A_BUS-A',
                'business_id' => 'BUS-A',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['supplierId' => 'SUP-A', 'businessId' => 'BUS-A']]),
            ],
            [
                'id' => 'SUP-B_BUS-B',
                'business_id' => 'BUS-B',
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['supplierId' => 'SUP-B', 'businessId' => 'BUS-B']]),
            ],
        ]);

        DB::table('customers')->insert([
            'id' => 'CUST-B',
            'business_id' => 'BUS-B',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['customerId' => 'CUST-B', 'name' => 'Beta Customer']]),
        ]);

        DB::table('purchase_bills')->insert([
            'id' => 'PB-B',
            'business_id' => 'BUS-B',
            'outlet_id' => 'OUT-B',
            'status' => 'DRAFT',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['purchaseBillId' => 'PB-B', 'businessId' => 'BUS-B', 'outletId' => 'OUT-B', 'supplierId' => 'SUP-B', 'supplierBusinessId' => 'SUP-B_BUS-B', 'status' => 'DRAFT', 'grandTotal' => 10000, 'items' => []]]),
        ]);

        DB::table('invoices')->insert([
            'id' => 'INV-B',
            'business_id' => 'BUS-B',
            'outlet_id' => 'OUT-B',
            'status' => 'PAID',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['invoiceId' => 'INV-B', 'invoiceNumber' => 'BT-26-00001', 'businessId' => 'BUS-B', 'outletId' => 'OUT-B', 'customerId' => 'CUST-B']]),
        ]);
    }

    public function test_business_a_cannot_read_business_b_records(): void
    {
        // Service recipes
        $this->actingAs($this->ownerA)->getJson('/api/v1/service-recipes?business_id=BUS-B')->assertStatus(403);
        $this->actingAs($this->ownerA)->getJson('/api/v1/service-recipes/RECIPE-B')->assertStatus(403);

        // Business settings
        $this->actingAs($this->ownerA)->getJson('/api/v1/businesses/BUS-B/settings')->assertStatus(403);

        // Suppliers
        $this->actingAs($this->ownerA)->getJson('/api/v1/suppliers/SUP-B?business_id=BUS-A')->assertStatus(403);
        $this->actingAs($this->ownerA)->getJson('/api/v1/suppliers/SUP-B/ledger?business_id=BUS-B')->assertStatus(403);
        $this->actingAs($this->ownerA)->getJson('/api/v1/suppliers/SUP-B/outstanding-bills?business_id=BUS-B&outlet_id=OUT-B')->assertStatus(403);

        // Products & stock history
        $this->actingAs($this->ownerA)->getJson('/api/v1/products/PROD-B')->assertStatus(403);
        $this->actingAs($this->ownerA)->getJson('/api/v1/products/PROD-B/stock-history?business_id=BUS-B')->assertStatus(403);

        // Purchases
        $this->actingAs($this->ownerA)->getJson('/api/v1/purchases/PB-B')->assertStatus(403);

        // Returnable bill
        $this->actingAs($this->ownerA)->getJson('/api/v1/bills/INV-B/returnable')->assertStatus(403);

        // Payroll employeeStatement (both owner A and staff A with salary.view)
        $this->actingAs($this->ownerA)->getJson('/api/v1/payroll/employee-statement?employee_id=EMP-B')->assertStatus(403);
        $this->actingAs($this->staffA)->getJson('/api/v1/payroll/employee-statement?employee_id=EMP-B&business_id=BUS-A')->assertStatus(403);
        $this->actingAs($this->staffA)->getJson('/api/v1/payroll/employee-statement?employee_id=EMP-B&business_id=BUS-B')->assertStatus(403);
    }

    public function test_business_a_cannot_update_or_delete_business_b_records(): void
    {
        // Service recipe update & delete
        $this->actingAs($this->ownerA)->putJson('/api/v1/service-recipes/RECIPE-B', ['name' => 'Tampered'])->assertStatus(403);
        $this->actingAs($this->ownerA)->deleteJson('/api/v1/service-recipes/RECIPE-B')->assertStatus(403);

        // Business outlet & settings update (plus mass-assignment rejection)
        $this->actingAs($this->ownerA)->putJson('/api/v1/businesses/BUS-B/outlets/OUT-B', ['outlet_name' => 'Hacked'])->assertStatus(403);
        $this->actingAs($this->ownerA)->putJson('/api/v1/businesses/BUS-B/settings', ['invoicePrefix' => 'HACK-'])->assertStatus(403);

        // Verify mass-assignment of protected fields on Business A is ignored
        $this->actingAs($this->ownerA)->putJson('/api/v1/businesses/BUS-A/settings', [
            'invoicePrefix' => 'NEW-',
            'ownerUid' => 'ATTACKER',
            'logoUrl' => 'https://evil.example/logo.png',
        ])->assertOk();
        $busA = DB::table('businesses')->where('id', 'BUS-A')->first();
        $busAFields = json_decode((string) $busA->payload, true)['fields'] ?? [];
        $this->assertSame('OWN-A', $busAFields['ownerUid']);
        $this->assertArrayNotHasKey('ownerUid', $busAFields['settings']);
        $this->assertArrayNotHasKey('logoUrl', $busAFields['settings']);

        // Supplier update & delete & payment
        $this->actingAs($this->ownerA)->putJson('/api/v1/suppliers/SUP-B', ['name' => 'Hacked Supplier', 'business_id' => 'BUS-A'])->assertStatus(403);
        $this->actingAs($this->ownerA)->deleteJson('/api/v1/suppliers/SUP-B')->assertStatus(403);
        $this->actingAs($this->ownerA)->postJson('/api/v1/suppliers/SUP-B/payments', [
            'business_id' => 'BUS-A',
            'amount' => 100,
        ])->assertStatus(403);

        // Product update & delete
        $this->actingAs($this->ownerA)->putJson('/api/v1/products/PROD-B', ['name' => 'Hacked Product'])->assertStatus(403);
        $this->actingAs($this->ownerA)->deleteJson('/api/v1/products/PROD-B')->assertStatus(403);

        // Purchase approve
        $this->actingAs($this->ownerA)->postJson('/api/v1/purchases/PB-B/approve')->assertStatus(403);

        // Payroll storeProfile, disburse, recordAdvance with BUS-B or EMP-B
        $this->actingAs($this->ownerA)->postJson('/api/v1/payroll/profiles', [
            'business_id' => 'BUS-B',
            'employee_id' => 'EMP-B',
            'baseSalaryPaise' => 500000,
        ])->assertStatus(403);

        $this->actingAs($this->ownerA)->postJson('/api/v1/payroll/disburse', [
            'business_id' => 'BUS-B',
            'employee_id' => 'EMP-B',
        ])->assertStatus(403);

        $this->actingAs($this->ownerA)->postJson('/api/v1/payroll/advance', [
            'business_id' => 'BUS-A',
            'employee_id' => 'EMP-B',
            'amountPaise' => 1000,
        ])->assertStatus(403);
    }

    public function test_cross_business_references_and_business_id_tampering_are_rejected(): void
    {
        // Service recipe referencing BUS-B product
        $this->actingAs($this->ownerA)->postJson('/api/v1/service-recipes', [
            'business_id' => 'BUS-A',
            'name' => 'Cross Recipe',
            'service_product_id' => 'PROD-B',
            'items' => [[
                'consumed_product_id' => 'PROD-A',
                'consumed_quantity' => 1,
                'unit_id' => 'PCS',
            ]],
        ])->assertStatus(422);

        // Assign BUS-B product to BUS-A outlet
        $this->actingAs($this->ownerA)->postJson('/api/v1/outlets/OUT-A/products/assign', [
            'business_id' => 'BUS-A',
            'productIds' => ['PROD-B'],
        ])->assertStatus(403);

        // Create product under BUS-B by tampering business_id
        $this->actingAs($this->ownerA)->postJson('/api/v1/products', [
            'business_id' => 'BUS-B',
            'name' => 'Injected Product',
        ])->assertStatus(403);

        // Purchase referencing BUS-B supplier
        $this->actingAs($this->ownerA)->postJson('/api/v1/purchases', [
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
            'supplier_id' => 'SUP-B',
            'items' => [[
                'product_id' => 'PROD-A',
                'quantity' => 1,
                'rate' => 1000,
            ]],
        ])->assertStatus(403);

        // Purchase referencing BUS-B product
        $this->actingAs($this->ownerA)->postJson('/api/v1/purchases', [
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
            'supplier_id' => 'SUP-A',
            'items' => [[
                'product_id' => 'PROD-B',
                'quantity' => 1,
                'rate' => 1000,
            ]],
        ])->assertStatus(403);

        // Invoice tampering business_id, outlet_id, customer_id, and product_id
        $this->actingAs($this->ownerA)->postJson('/api/v1/invoices', [
            'business_id' => 'BUS-B',
            'outlet_id' => 'OUT-B',
            'lines' => [['product_id' => 'PROD-B', 'quantity' => 1, 'unit_price_paise' => 1000]],
        ])->assertStatus(403);

        $this->actingAs($this->ownerA)->postJson('/api/v1/invoices', [
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-B',
            'lines' => [['product_id' => 'PROD-A', 'quantity' => 1, 'unit_price_paise' => 1000]],
        ])->assertStatus(403);

        $this->actingAs($this->ownerA)->postJson('/api/v1/invoices', [
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
            'customer_id' => 'CUST-B',
            'lines' => [['product_id' => 'PROD-A', 'quantity' => 1, 'unit_price_paise' => 1000]],
        ])->assertStatus(403);

        $this->actingAs($this->ownerA)->postJson('/api/v1/invoices', [
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
            'lines' => [['product_id' => 'PROD-B', 'quantity' => 1, 'unit_price_paise' => 1000]],
        ])->assertStatus(422);

        // Return referencing BUS-B invoice or BUS-B product
        $this->actingAs($this->ownerA)->postJson('/api/v1/returns', [
            'business_id' => 'BUS-A',
            'type' => 'sale_return',
            'original_bill_id' => 'INV-B',
            'items' => [[
                'product_id' => 'PROD-A',
                'qty_returned' => 1,
                'unit_price' => 10,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(422);

        $this->actingAs($this->ownerA)->postJson('/api/v1/returns', [
            'business_id' => 'BUS-A',
            'type' => 'sale_return',
            'items' => [[
                'product_id' => 'PROD-B',
                'qty_returned' => 1,
                'unit_price' => 10,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(422);
    }

    public function test_authorized_same_business_operations_succeed(): void
    {
        // Service recipe CRUD within Business A
        $createRecipe = $this->actingAs($this->ownerA)->postJson('/api/v1/service-recipes', [
            'business_id' => 'BUS-A',
            'name' => 'Alpha Tint Mix',
            'service_product_id' => 'PROD-A',
            'items' => [[
                'consumed_product_id' => 'PROD-A',
                'consumed_quantity' => 1,
                'unit_id' => 'PCS',
            ]],
        ]);
        $createRecipe->assertStatus(201);
        $recipeId = $createRecipe->json('data.id');

        $this->actingAs($this->ownerA)->getJson("/api/v1/service-recipes/{$recipeId}")->assertOk();
        $this->actingAs($this->ownerA)->putJson("/api/v1/service-recipes/{$recipeId}", ['name' => 'Alpha Tint Mix v2'])->assertOk();
        $this->actingAs($this->ownerA)->deleteJson("/api/v1/service-recipes/{$recipeId}")->assertOk();

        // Assign & remove own product in own outlet
        $this->actingAs($this->ownerA)->postJson('/api/v1/outlets/OUT-A/products/assign', [
            'business_id' => 'BUS-A',
            'productIds' => ['PROD-A'],
        ])->assertOk();
        $this->actingAs($this->ownerA)->postJson('/api/v1/outlets/OUT-A/products/remove', [
            'business_id' => 'BUS-A',
            'productIds' => ['PROD-A'],
        ])->assertOk();

        // Update own supplier & outlet
        $this->actingAs($this->ownerA)->putJson('/api/v1/suppliers/SUP-A', [
            'business_id' => 'BUS-A',
            'name' => 'Alpha Vendor Updated',
        ])->assertOk();
        $this->actingAs($this->ownerA)->putJson('/api/v1/businesses/BUS-A/outlets/OUT-A', [
            'outlet_name' => 'Alpha Main Updated',
        ])->assertOk();

        // Store salary profile for own employee
        $this->actingAs($this->ownerA)->postJson('/api/v1/payroll/profiles', [
            'business_id' => 'BUS-A',
            'outlet_id' => 'OUT-A',
            'employee_id' => 'EMP-A',
            'baseSalaryPaise' => 2500000,
        ])->assertStatus(201);
    }
}
