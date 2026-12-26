<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\User;
use App\Services\Subscription\SubscriptionPurchaseService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PurchaseCalculationParityTest extends TestCase
{
    private User $owner;

    private string $businessId = 'BIZ-PARITY';

    private string $outletId = 'OUT-PARITY';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();

        $this->createMinimalSchema();
        (require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_business_subscriptions_and_snapshots_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_create_subscription_overrides_payments_audit_and_licenses_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000004_add_signing_active_slot_and_license_idempotency.php'))->up();
        (require database_path('migrations/2026_12_10_000005_create_subscription_gateway_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000006_add_lifecycle_state_to_business_license_tokens.php'))->up();

        $this->owner = new User;
        $this->owner->forceFill([
            'id' => 'OWN-PARITY',
            'name' => 'Owner Parity',
            'email' => 'parity-owner@example.com',
            'password' => bcrypt('Secret#123'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $this->owner->save();

        Business::create([
            'id' => $this->businessId,
            'business_id' => $this->businessId,
            'owner_uid' => 'OWN-PARITY',
            'name' => 'Universal ERP Store',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['fields' => ['businessId' => $this->businessId, 'ownerUid' => 'OWN-PARITY', 'gstin' => '27ABCDE1234F1Z5']],
        ]);

        DB::table('outlets')->insert([
            'id' => $this->outletId,
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'status' => 'active',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['outletId' => $this->outletId, 'businessId' => $this->businessId]]),
        ]);

        DB::table('suppliers')->insert([
            'id' => 'SUP-PARITY',
            'document_path' => 'suppliers/SUP-PARITY',
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['supplierId' => 'SUP-PARITY', 'name' => 'Universal Supplier']]),
        ]);

        DB::table('supplier_businesses')->insert([
            'id' => "SUP-PARITY_{$this->businessId}",
            'document_path' => "supplier_businesses/SUP-PARITY_{$this->businessId}",
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['supplierId' => 'SUP-PARITY', 'businessId' => $this->businessId]]),
        ]);

        DB::table('supplier_balances')->insert([
            'id' => "SUP-PARITY_{$this->businessId}",
            'document_path' => "supplier_balances/SUP-PARITY_{$this->businessId}",
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => ['supplierId' => 'SUP-PARITY', 'supplierBusinessId' => "SUP-PARITY_{$this->businessId}", 'totalPayable' => 0]]),
        ]);

        $plan = Plan::create([
            'code' => 'PARITY_PLAN',
            'name' => 'Parity Plan',
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 10000,
            'currency' => 'INR',
            'duration_seconds' => 30 * 86400,
            'is_active' => true,
        ]);
        PlanFeature::create(['plan_id' => $plan->id, 'feature_key' => 'pos.basic', 'is_enabled' => true]);

        app(SubscriptionPurchaseService::class)->purchasePublicPlan(
            $this->businessId,
            $plan->id,
            'OWNER',
            'OWN-PARITY',
            'PAY_PARITY',
            'RAZORPAY',
            'idem-parity'
        );

        Sanctum::actingAs($this->owner);
    }

    private function createMinimalSchema(): void
    {
        foreach (['users'] as $t) {
            Schema::create($t, function (Blueprint $table): void {
                $table->string('id', 100)->primary();
                $table->string('name')->nullable();
                $table->string('email')->unique();
                $table->string('password')->nullable();
                $table->string('role', 32)->default('OWNER');
                $table->string('status', 32)->default('ACTIVE');
                $table->boolean('is_active')->default(true);
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('owner_uid', 100)->nullable();
            $table->string('name')->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('status', 32)->default('active');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        foreach ([
            'business_settings', 'suppliers', 'supplier_businesses', 'supplier_balances',
            'supplier_ledger_entries', 'products', 'product_variants', 'outlet_products',
            'goods_receipts', 'payments', 'storage_locations', 'inventory_batches',
            'inventory_batch_movements',
        ] as $tbl) {
            Schema::create($tbl, function (Blueprint $table): void {
                $table->string('id', 100)->primary();
                $table->string('document_path')->nullable();
                $table->string('business_id', 100)->nullable();
                $table->string('outlet_id', 100)->nullable();
                $table->string('tenant_id', 100)->nullable();
                $table->string('product_id', 100)->nullable();
                $table->string('status', 32)->default('ACTIVE');
                $table->tinyInteger('is_deleted')->default(0);
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }

        Schema::create('purchase_bills', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('supplier_id', 100)->nullable();
            $table->string('status', 32)->default('DRAFT');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_bill_items', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('purchase_bill_id', 100)->nullable();
            $table->string('product_id', 100)->nullable();
            $table->string('variant_id', 100)->nullable();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->decimal('returned_qty', 12, 3)->default(0);
            $table->string('status', 32)->default('DRAFT');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_balances', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('location_type', 32)->nullable();
            $table->string('location_id', 100)->nullable();
            $table->string('rack_id', 100)->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('product_id', 100)->nullable();
            $table->string('variant_id', 100)->nullable();
            $table->string('type', 50)->nullable();
            $table->decimal('qty_change', 12, 3)->default(0);
            $table->decimal('balance_after', 12, 3)->nullable();
            $table->string('reference_type', 50)->nullable();
            $table->string('reference_id', 100)->nullable();
            $table->string('condition', 30)->nullable();
            $table->text('note')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('measurement_units', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('business_id', 100)->nullable();
            $table->string('name', 100)->nullable();
            $table->string('symbol', 32)->nullable();
            $table->string('display_name', 100)->nullable();
            $table->boolean('allow_fractional')->default(true);
            $table->integer('decimal_precision')->default(2);
            $table->string('measurement_dimension', 32)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    private function seedProductAndVariant(string $prodId, string $varId, string $categoryId, string $categoryName, string $name): void
    {
        DB::table('products')->insertOrIgnore([
            'id' => $prodId,
            'business_id' => $this->businessId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'productId' => $prodId,
                'businessId' => $this->businessId,
                'categoryId' => $categoryId,
                'categoryName' => $categoryName,
                'name' => $name,
            ]]),
        ]);
        DB::table('product_variants')->insertOrIgnore([
            'id' => $varId,
            'business_id' => $this->businessId,
            'product_id' => $prodId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'variantId' => $varId,
                'productId' => $prodId,
                'name' => 'Std',
            ]]),
        ]);
    }

    public function test_universal_categories_compute_identical_totals_and_preserve_discount_gst_charges_round_off_and_tax_type(): void
    {
        $categories = [
            ['SYS_CAT_HARDWARE', 'Hardware'],
            ['SYS_CAT_ELECTRONICS', 'Electronics'],
            ['SYS_CAT_ELECTRICAL', 'Electrical'],
            ['SYS_CAT_FURNITURE', 'Furniture'],
            ['SYS_CAT_GARMENTS', 'Garments'],
            ['SYS_CAT_TILES', 'Tiles & Sanitaryware'],
            ['SYS_CAT_MOBILE', 'Mobile & Tablets'],
            ['SYS_CAT_COMPUTERS', 'Computers & Laptops'],
            ['BT-CUSTOM', 'Future Dynamic Category'],
        ];

        // Reference scenario matching Flutter PurchaseFinancialMath:
        // Row 1: qty 1.333 (1333 milli) @ ₹1,000.05 (100005 paise) => (1333 * 100005 + 500) ~/ 1000 = 133307 paise, GST 18%
        // Row 2: qty 2.500 (2500 milli) @ ₹400.00 (40000 paise) => 100000 paise, GST 12%
        // Subtotal = 233307; Bill discount = 13307 => Taxable = 220000
        // Sequential discount allocation:
        //   Pos 0: (13307 * 133307 + 116653) ~/ 233307 = 7603 -> postDisc = 125704 -> tax = (125704 * 1800 + 5000) ~/ 10000 = 22627
        //   Pos 1: remDisc = 5704 -> postDisc = 94296 -> tax = (94296 * 1200 + 5000) ~/ 10000 = 11316
        // Total tax = 33943; Charges = 5000; Negative roundOff = -43 => GrandTotal = 220000 + 33943 + 5000 - 43 = 258900
        foreach ($categories as $idx => [$catId, $catName]) {
            $this->seedProductAndVariant("PRD-U-{$idx}-A", "VAR-U-{$idx}-A", $catId, $catName, "{$catName} Item A");
            $this->seedProductAndVariant("PRD-U-{$idx}-B", "VAR-U-{$idx}-B", $catId, $catName, "{$catName} Item B");

            $taxType = ($idx % 2 === 0) ? 'INTER_STATE' : 'INTRA_STATE';
            $roundOff = ($idx % 2 === 0) ? -43 : 57; // negative and positive round-off
            $expectedGrand = ($idx % 2 === 0) ? 258900 : 259000;

            $storeRes = $this->postJson('/api/v1/purchases', [
                'business_id' => $this->businessId,
                'outlet_id' => $this->outletId,
                'supplier_id' => 'SUP-PARITY',
                'supplier_invoice_number' => "UNI-{$idx}",
                'tax_type' => $taxType,
                'discount_amount' => 13307,
                'charges_amount' => 5000,
                'round_off' => $roundOff,
                'status' => 'DRAFT',
                'items' => [
                    [
                        'product_id' => "PRD-U-{$idx}-A",
                        'variant_id' => "VAR-U-{$idx}-A",
                        'product_name' => "{$catName} Item A",
                        'quantity' => 1333,
                        'quantity_scale' => 'MILLI',
                        'rate' => 100005,
                        'gst_rate_bps' => 1800,
                    ],
                    [
                        'product_id' => "PRD-U-{$idx}-B",
                        'variant_id' => "VAR-U-{$idx}-B",
                        'product_name' => "{$catName} Item B",
                        'quantity' => 2500,
                        'quantity_scale' => 'MILLI',
                        'rate' => 40000,
                        'gst_rate_bps' => 1200,
                    ],
                ],
            ])->assertStatus(201);

            $billId = $storeRes->json('data.purchaseBill.purchaseBillId');
            $storeRes->assertJsonPath('data.purchaseBill.subtotal', 233307)
                ->assertJsonPath('data.purchaseBill.discountAmount', 13307)
                ->assertJsonPath('data.purchaseBill.taxableAmount', 220000)
                ->assertJsonPath('data.purchaseBill.chargesAmount', 5000)
                ->assertJsonPath('data.purchaseBill.roundOff', $roundOff)
                ->assertJsonPath('data.purchaseBill.taxType', $taxType)
                ->assertJsonPath('data.purchaseBill.grandTotal', $expectedGrand);

            if ($taxType === 'INTER_STATE') {
                $storeRes->assertJsonPath('data.purchaseBill.igstAmount', 33943)
                    ->assertJsonPath('data.purchaseBill.cgstAmount', 0)
                    ->assertJsonPath('data.purchaseBill.sgstAmount', 0);
            } else {
                $storeRes->assertJsonPath('data.purchaseBill.cgstAmount', 16971)
                    ->assertJsonPath('data.purchaseBill.sgstAmount', 16972)
                    ->assertJsonPath('data.purchaseBill.igstAmount', 0);
            }

            // Reopen via show() and index() -> discountAmount, chargesAmount, roundOff, taxType must survive!
            $this->getJson("/api/v1/purchases/{$billId}")
                ->assertStatus(200)
                ->assertJsonPath('data.discountAmount', 13307)
                ->assertJsonPath('data.chargesAmount', 5000)
                ->assertJsonPath('data.roundOff', $roundOff)
                ->assertJsonPath('data.taxType', $taxType)
                ->assertJsonPath('data.grandTotal', $expectedGrand);
        }

        // Index returns all preserved discountAmount & chargesAmount
        $idxRes = $this->getJson("/api/v1/purchases?business_id={$this->businessId}&outlet_id={$this->outletId}")->assertStatus(200);
        $first = collect($idxRes->json('data'))->firstWhere('supplierInvoiceNumber', 'UNI-0');
        $this->assertSame(13307, $first['discountAmount']);
        $this->assertSame(5000, $first['chargesAmount']);
        $this->assertSame(-43, $first['roundOff']);
        $this->assertSame('INTER_STATE', $first['taxType']);
    }

    public function test_mixed_category_multi_variant_and_partial_full_unpaid_approval_lifecycle(): void
    {
        $this->seedProductAndVariant('PRD-MIX-ELEC', 'VAR-MIX-ELEC-1', 'SYS_CAT_ELECTRONICS', 'Electronics', 'HP ProBook');
        $this->seedProductAndVariant('PRD-MIX-ELEC', 'VAR-MIX-ELEC-2', 'SYS_CAT_ELECTRONICS', 'Electronics', 'HP ProBook');
        $this->seedProductAndVariant('PRD-MIX-FURN', 'VAR-MIX-FURN-1', 'SYS_CAT_FURNITURE', 'Furniture', 'Office Desk');
        $this->seedProductAndVariant('PRD-MIX-FUT', 'VAR-MIX-FUT-1', 'BT-CUSTOM', 'Future Custom', 'Dynamic Widget');

        // 4 lines x 1 paisa = 4 paise gross, 2 paise discount -> deterministic sequential allocation avoids negative remainder
        $edgeRes = $this->postJson('/api/v1/purchases', [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'supplier_id' => 'SUP-PARITY',
            'supplier_invoice_number' => 'EDGE-4X1',
            'discount_amount' => 2,
            'status' => 'DRAFT',
            'items' => [
                ['product_id' => 'PRD-MIX-ELEC', 'variant_id' => 'VAR-MIX-ELEC-1', 'quantity' => 1000, 'quantity_scale' => 'MILLI', 'rate' => 1, 'gst_rate_bps' => 1800],
                ['product_id' => 'PRD-MIX-ELEC', 'variant_id' => 'VAR-MIX-ELEC-2', 'quantity' => 1000, 'quantity_scale' => 'MILLI', 'rate' => 1, 'gst_rate_bps' => 1800],
                ['product_id' => 'PRD-MIX-FURN', 'variant_id' => 'VAR-MIX-FURN-1', 'quantity' => 1000, 'quantity_scale' => 'MILLI', 'rate' => 1, 'gst_rate_bps' => 1800],
                ['product_id' => 'PRD-MIX-FUT', 'variant_id' => 'VAR-MIX-FUT-1', 'quantity' => 1000, 'quantity_scale' => 'MILLI', 'rate' => 1, 'gst_rate_bps' => 1800],
            ],
        ])->assertStatus(201);
        $this->assertSame(2, $edgeRes->json('data.purchaseBill.taxableAmount'));
        foreach ($edgeRes->json('data.purchaseBill.items') as $it) {
            $this->assertGreaterThanOrEqual(0, $it['taxableAmount']);
        }

        // Mixed-category bill worth ₹2,00,000 + ₹10,000 discount + ₹500 charges - ₹100 roundOff
        // Gross = 10000000 + 6000000 + 4000000 = 20000000; Discount = 1000000 => Taxable = 19000000
        // Charges = 50000; RoundOff = -10000; GST 0% => Grand Total = 19040000
        $mixedRes = $this->postJson('/api/v1/purchases', [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'supplier_id' => 'SUP-PARITY',
            'supplier_invoice_number' => 'MIX-2L',
            'tax_type' => 'INTER_STATE',
            'discount_amount' => 1000000,
            'charges_amount' => 50000,
            'round_off' => -10000,
            'status' => 'DRAFT',
            'items' => [
                ['product_id' => 'PRD-MIX-ELEC', 'variant_id' => 'VAR-MIX-ELEC-1', 'quantity' => 5000, 'quantity_scale' => 'MILLI', 'rate' => 2000000, 'gst_rate_bps' => 0],
                ['product_id' => 'PRD-MIX-FURN', 'variant_id' => 'VAR-MIX-FURN-1', 'quantity' => 3000, 'quantity_scale' => 'MILLI', 'rate' => 2000000, 'gst_rate_bps' => 0],
                ['product_id' => 'PRD-MIX-FUT', 'variant_id' => 'VAR-MIX-FUT-1', 'quantity' => 2000, 'quantity_scale' => 'MILLI', 'rate' => 2000000, 'gst_rate_bps' => 0],
            ],
        ])->assertStatus(201);

        $mixedBillId = $mixedRes->json('data.purchaseBill.purchaseBillId');
        $mixedRes->assertJsonPath('data.purchaseBill.subtotal', 20000000)
            ->assertJsonPath('data.purchaseBill.taxableAmount', 19000000)
            ->assertJsonPath('data.purchaseBill.roundOff', -10000)
            ->assertJsonPath('data.purchaseBill.grandTotal', 19040000);

        // Partial approval payment (₹1,00,000 paid -> ₹90,400 due) + stock + ledger verification
        $this->postJson("/api/v1/purchases/{$mixedBillId}/approve", [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'paid_amount' => 10000000,
            'payment_method' => 'UPI',
        ])->assertStatus(200)
            ->assertJsonPath('data.purchaseBill.status', 'APPROVED')
            ->assertJsonPath('data.purchaseBill.paymentStatus', 'PARTIAL')
            ->assertJsonPath('data.purchaseBill.paidAmount', 10000000)
            ->assertJsonPath('data.purchaseBill.outstandingAmount', 9040000);

        $this->assertSame(3, DB::table('inventory_batches')->where('business_id', $this->businessId)->count());
        $this->assertSame(3, DB::table('stock_balances')->where('business_id', $this->businessId)->count());
        $this->assertSame(1, DB::table('payments')->where('business_id', $this->businessId)->count());
        $bal = json_decode((string) DB::table('supplier_balances')->where('id', "SUP-PARITY_{$this->businessId}")->value('payload'), true);
        $this->assertSame(9040000, $bal['fields']['totalPayable']);

        // Negative grandTotal via excessive negative round_off must be rejected (422)
        $this->postJson('/api/v1/purchases', [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'supplier_id' => 'SUP-PARITY',
            'supplier_invoice_number' => 'NEG-RO',
            'round_off' => -50000,
            'status' => 'DRAFT',
            'items' => [
                ['product_id' => 'PRD-MIX-FUT', 'variant_id' => 'VAR-MIX-FUT-1', 'quantity' => 1000, 'quantity_scale' => 'MILLI', 'rate' => 100, 'gst_rate_bps' => 0],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'INVALID_GRAND_TOTAL');
    }

    public function test_draft_create_list_show_update_security_and_transactional_parity(): void
    {
        $this->seedProductAndVariant('PRD-DR-ELEC', 'VAR-DR-ELEC-1', 'SYS_CAT_ELECTRONICS', 'Electronics', 'Smart TV');
        $this->seedProductAndVariant('PRD-DR-FURN', 'VAR-DR-FURN-1', 'SYS_CAT_FURNITURE', 'Furniture', 'Workstation Desk');
        $this->seedProductAndVariant('PRD-DR-CUST', 'VAR-DR-CUST-1', 'BT-CUSTOM', 'Future Category', 'Future Item');

        // Seed secondary business and outlet for cross-business / cross-outlet rejection checks
        Business::create([
            'id' => 'BIZ-OTHER',
            'business_id' => 'BIZ-OTHER',
            'owner_uid' => 'OWN-OTHER',
            'name' => 'Other Owner Biz',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['fields' => ['businessId' => 'BIZ-OTHER', 'ownerUid' => 'OWN-OTHER']],
        ]);
        DB::table('outlets')->insert([
            [
                'id' => 'OUT-OTHER-BIZ',
                'business_id' => 'BIZ-OTHER',
                'outlet_id' => 'OUT-OTHER-BIZ',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['outletId' => 'OUT-OTHER-BIZ', 'businessId' => 'BIZ-OTHER']]),
            ],
            [
                'id' => 'OUT-SECOND',
                'business_id' => $this->businessId,
                'outlet_id' => 'OUT-SECOND',
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => ['outletId' => 'OUT-SECOND', 'businessId' => $this->businessId]]),
            ],
        ]);

        // 1. POST creates DRAFT with complete metadata & calculation parity
        $createRes = $this->postJson('/api/v1/purchases', [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'supplier_id' => 'SUP-PARITY',
            'supplier_invoice_number' => 'DRAFT-001',
            'tax_type' => 'INTER_STATE',
            'place_of_supply_state_code' => '29',
            'discount_amount' => 13307,
            'charges_amount' => 5000,
            'round_off' => -43,
            'status' => 'DRAFT',
            'items' => [
                [
                    'product_id' => 'PRD-DR-ELEC',
                    'variant_id' => 'VAR-DR-ELEC-1',
                    'product_name' => 'Smart TV',
                    'variant_name' => '55 Inch',
                    'quantity' => 1333,
                    'quantity_scale' => 'MILLI',
                    'rate' => 100005,
                    'gst_rate_bps' => 1800,
                ],
                [
                    'product_id' => 'PRD-DR-FURN',
                    'variant_id' => 'VAR-DR-FURN-1',
                    'product_name' => 'Workstation Desk',
                    'variant_name' => 'Oak',
                    'quantity' => 2500,
                    'quantity_scale' => 'MILLI',
                    'rate' => 40000,
                    'gst_rate_bps' => 1200,
                ],
            ],
        ])->assertStatus(201);

        $draftId = $createRes->json('data.purchaseBill.purchaseBillId');
        $this->assertNotEmpty($draftId);
        $createRes->assertJsonPath('data.purchaseBill.status', 'DRAFT')
            ->assertJsonPath('data.purchaseBill.tenantId', 'OWN-PARITY')
            ->assertJsonPath('data.purchaseBill.supplierBusinessId', "SUP-PARITY_{$this->businessId}")
            ->assertJsonPath('data.purchaseBill.placeOfSupplyStateCode', '29')
            ->assertJsonPath('data.purchaseBill.taxType', 'INTER_STATE')
            ->assertJsonPath('data.purchaseBill.discountAmount', 13307)
            ->assertJsonPath('data.purchaseBill.chargesAmount', 5000)
            ->assertJsonPath('data.purchaseBill.roundOff', -43)
            ->assertJsonPath('data.purchaseBill.grandTotal', 258900);
        $this->assertNotEmpty($createRes->json('data.purchaseBill.entryDate'));

        // 2. GET index returns newly created DRAFT (both unfiltered and status=DRAFT)
        $indexAll = $this->getJson("/api/v1/purchases?business_id={$this->businessId}&outlet_id={$this->outletId}")
            ->assertStatus(200);
        $listed = collect($indexAll->json('data'))->firstWhere('purchaseBillId', $draftId);
        $this->assertNotNull($listed);
        $this->assertSame('DRAFT', $listed['status']);
        $this->assertSame('OWN-PARITY', $listed['tenantId']);
        $this->assertSame("SUP-PARITY_{$this->businessId}", $listed['supplierBusinessId']);
        $this->assertSame('29', $listed['placeOfSupplyStateCode']);
        $this->assertNotEmpty($listed['entryDate']);
        $this->assertSame(258900, $listed['grandTotal']);
        $this->assertCount(2, $listed['items']);

        $indexDraftOnly = $this->getJson("/api/v1/purchases?business_id={$this->businessId}&outlet_id={$this->outletId}&status=DRAFT")
            ->assertStatus(200);
        $this->assertNotNull(collect($indexDraftOnly->json('data'))->firstWhere('purchaseBillId', $draftId));

        // 3. GET show returns complete draft data
        $this->getJson("/api/v1/purchases/{$draftId}")
            ->assertStatus(200)
            ->assertJsonPath('data.purchaseBillId', $draftId)
            ->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.tenantId', 'OWN-PARITY')
            ->assertJsonPath('data.placeOfSupplyStateCode', '29')
            ->assertJsonPath('data.discountAmount', 13307)
            ->assertJsonPath('data.chargesAmount', 5000)
            ->assertJsonPath('data.roundOff', -43)
            ->assertJsonPath('data.grandTotal', 258900)
            ->assertJsonCount(2, 'data.items');

        // 4. Cross-business and cross-outlet PUT updates are rejected cleanly
        $this->putJson("/api/v1/purchases/{$draftId}", [
            'business_id' => 'BIZ-OTHER',
            'outlet_id' => 'OUT-OTHER-BIZ',
            'supplier_id' => 'SUP-PARITY',
            'status' => 'DRAFT',
            'items' => [
                ['product_id' => 'PRD-DR-CUST', 'variant_id' => 'VAR-DR-CUST-1', 'quantity' => 1000, 'quantity_scale' => 'MILLI', 'rate' => 50000, 'gst_rate_bps' => 1800],
            ],
        ])->assertStatus(403);

        $this->putJson("/api/v1/purchases/{$draftId}", [
            'business_id' => $this->businessId,
            'outlet_id' => 'OUT-SECOND',
            'supplier_id' => 'SUP-PARITY',
            'status' => 'DRAFT',
            'items' => [
                ['product_id' => 'PRD-DR-CUST', 'variant_id' => 'VAR-DR-CUST-1', 'quantity' => 1000, 'quantity_scale' => 'MILLI', 'rate' => 50000, 'gst_rate_bps' => 1800],
            ],
        ])->assertStatus(403);

        // 5. PUT rejects trying to set non-DRAFT status directly via PUT
        $this->putJson("/api/v1/purchases/{$draftId}", [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'supplier_id' => 'SUP-PARITY',
            'status' => 'APPROVED',
            'items' => [
                ['product_id' => 'PRD-DR-CUST', 'variant_id' => 'VAR-DR-CUST-1', 'quantity' => 1000, 'quantity_scale' => 'MILLI', 'rate' => 50000, 'gst_rate_bps' => 1800],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'PURCHASE_NOT_DRAFT');

        // 6. PUT updates existing DRAFT transactionally without creating duplicate bills
        $updateRes = $this->putJson("/api/v1/purchases/{$draftId}", [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'supplier_id' => 'SUP-PARITY',
            'supplier_invoice_number' => 'DRAFT-001-REV2',
            'tax_type' => 'INTRA_STATE',
            'place_of_supply_state_code' => '27',
            'discount_amount' => 13307,
            'charges_amount' => 5000,
            'round_off' => 57,
            'status' => 'DRAFT',
            'items' => [
                [
                    'product_id' => 'PRD-DR-ELEC',
                    'variant_id' => 'VAR-DR-ELEC-1',
                    'quantity' => 1333,
                    'quantity_scale' => 'MILLI',
                    'rate' => 100005,
                    'gst_rate_bps' => 1800,
                ],
                [
                    'product_id' => 'PRD-DR-CUST',
                    'variant_id' => 'VAR-DR-CUST-1',
                    'quantity' => 2500,
                    'quantity_scale' => 'MILLI',
                    'rate' => 40000,
                    'gst_rate_bps' => 1200,
                ],
            ],
        ])->assertStatus(200);

        $updateRes->assertJsonPath('data.purchaseBill.purchaseBillId', $draftId)
            ->assertJsonPath('data.purchaseBill.supplierInvoiceNumber', 'DRAFT-001-REV2')
            ->assertJsonPath('data.purchaseBill.status', 'DRAFT')
            ->assertJsonPath('data.purchaseBill.version', 2)
            ->assertJsonPath('data.purchaseBill.taxType', 'INTRA_STATE')
            ->assertJsonPath('data.purchaseBill.placeOfSupplyStateCode', '27')
            ->assertJsonPath('data.purchaseBill.cgstAmount', 16971)
            ->assertJsonPath('data.purchaseBill.sgstAmount', 16972)
            ->assertJsonPath('data.purchaseBill.igstAmount', 0)
            ->assertJsonPath('data.purchaseBill.roundOff', 57)
            ->assertJsonPath('data.purchaseBill.grandTotal', 259000);

        $this->assertSame(1, DB::table('purchase_bills')->where('business_id', $this->businessId)->count());
        $this->assertSame(2, DB::table('purchase_bill_items')->where('business_id', $this->businessId)->count());

        // 7. Approve updated draft & verify PUT rejects subsequent modification
        $this->postJson("/api/v1/purchases/{$draftId}/approve", [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'paid_amount' => 259000,
            'payment_method' => 'CASH',
        ])->assertStatus(200)->assertJsonPath('data.purchaseBill.status', 'APPROVED');

        $this->putJson("/api/v1/purchases/{$draftId}", [
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'supplier_id' => 'SUP-PARITY',
            'status' => 'DRAFT',
            'items' => [
                ['product_id' => 'PRD-DR-CUST', 'variant_id' => 'VAR-DR-CUST-1', 'quantity' => 1000, 'quantity_scale' => 'MILLI', 'rate' => 50000, 'gst_rate_bps' => 1800],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'PURCHASE_NOT_DRAFT');
    }
}
