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

class QuotationOutOfStockConversionTest extends TestCase
{
    private User $owner;

    private string $businessId = 'bus_qtn_oos_1';

    private string $outletId = 'out_qtn_oos_1';

    private string $productId = 'prod_qtn_oos_1';

    private string $variantId = 'var_qtn_oos_1';

    private string $zeroRowProductId = 'prod_qtn_oos_2';

    private string $zeroRowVariantId = 'var_qtn_oos_2';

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
            'id' => 'usr_qtn_oos_1',
            'name' => 'Quotation OOS Owner',
            'email' => 'owner@qtnoos.test',
            'password' => bcrypt('Secret123!'),
            'role' => 'OWNER',
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $this->owner->save();

        Business::create([
            'id' => $this->businessId,
            'business_id' => $this->businessId,
            'owner_uid' => $this->owner->id,
            'name' => 'OOS Quotation Store',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['fields' => [
                'businessId' => $this->businessId,
                'ownerUid' => $this->owner->id,
                'businessName' => 'OOS Quotation Store',
                'settings' => ['allowNegativeStock' => false],
            ]],
        ]);

        DB::table('outlets')->insert([
            'id' => $this->outletId,
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'status' => 'active',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'outletId' => $this->outletId,
                'businessId' => $this->businessId,
                'ownerUid' => $this->owner->id,
                'outletName' => 'Main Counter',
            ]]),
        ]);

        // Product 1: explicit stock_balances row with 0 stock
        DB::table('products')->insert([
            'id' => $this->productId,
            'document_path' => "products/{$this->productId}",
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'productId' => $this->productId,
                'businessId' => $this->businessId,
                'name' => 'Cement Bag',
                'baseUnitId' => 'SYS_UNIT_BAG',
                'trackStock' => true,
            ]]),
        ]);

        DB::table('product_variants')->insert([
            'id' => $this->variantId,
            'document_path' => "product_variants/{$this->variantId}",
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'product_id' => $this->productId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'variantId' => $this->variantId,
                'productId' => $this->productId,
                'businessId' => $this->businessId,
                'name' => '50kg Bag',
                'sellingPrice' => 40000,
                'trackStock' => true,
            ]]),
        ]);

        $stockId = "{$this->owner->id}_{$this->outletId}_{$this->variantId}";
        DB::table('stock_balances')->insert([
            'id' => $stockId,
            'document_path' => "stock_balances/{$stockId}",
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'product_id' => $this->productId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'businessId' => $this->businessId,
                'outletId' => $this->outletId,
                'productId' => $this->productId,
                'variantId' => $this->variantId,
                'quantityOnHand' => 0,
                'currentStock' => 0,
                'stockScale' => 'MILLI',
            ]]),
        ]);

        // Product 2: tracked product with 0 opening stock and no stock_balances row yet
        DB::table('products')->insert([
            'id' => $this->zeroRowProductId,
            'document_path' => "products/{$this->zeroRowProductId}",
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'productId' => $this->zeroRowProductId,
                'businessId' => $this->businessId,
                'name' => 'Steel Rod',
                'baseUnitId' => 'SYS_UNIT_PIECE',
                'trackStock' => true,
                'currentStock' => 0,
            ]]),
        ]);

        DB::table('product_variants')->insert([
            'id' => $this->zeroRowVariantId,
            'document_path' => "product_variants/{$this->zeroRowVariantId}",
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'product_id' => $this->zeroRowProductId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'variantId' => $this->zeroRowVariantId,
                'productId' => $this->zeroRowProductId,
                'businessId' => $this->businessId,
                'name' => '12mm',
                'sellingPrice' => 50000,
                'trackStock' => true,
            ]]),
        ]);

        $plan = Plan::create([
            'code' => 'QTN_OOS_PLAN',
            'name' => 'Quotation OOS Plan',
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
            $this->owner->id,
            'PAY_QTN_OOS',
            'RAZORPAY',
            'idem-qtn-oos'
        );

        Sanctum::actingAs($this->owner);
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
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
            'business_settings', 'products', 'product_variants', 'payments',
            'document_sequences', 'customers', 'customer_balances',
            'customer_ledger_entries', 'stock_balances',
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

        Schema::create('inventory_batches', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('tenant_id', 100)->nullable();
            $table->string('product_id', 100)->nullable();
            $table->string('variant_id', 100)->nullable();
            $table->string('batch_number', 100)->nullable();
            $table->bigInteger('cost_per_base_unit')->nullable();
            $table->decimal('initial_quantity', 12, 3)->default(0);
            $table->decimal('remaining_quantity', 12, 3)->default(0);
            $table->date('mfg_date')->nullable();
            $table->date('exp_date')->nullable();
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

        Schema::create('invoices', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('status', 32)->default('PAID');
            $table->tinyInteger('is_historical')->default(0);
            $table->string('entry_source', 32)->default('normal');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_items', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('invoice_id', 100)->nullable();
            $table->string('product_id', 100)->nullable();
            $table->string('variant_id', 100)->nullable();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->decimal('returned_qty', 12, 3)->default(0);
            $table->string('status', 32)->default('ACTIVE');
            $table->tinyInteger('is_deleted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('quotations', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path')->nullable();
            $table->string('quotation_number', 64)->nullable();
            $table->string('business_id', 100)->nullable();
            $table->string('outlet_id', 100)->nullable();
            $table->string('customer_id', 100)->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->string('status', 32)->default('SAVED');
            $table->integer('grand_total_paise')->default(0);
            $table->date('valid_until')->nullable();
            $table->text('notes')->nullable();
            $table->string('converted_invoice_id', 100)->nullable();
            $table->string('converted_invoice_number', 64)->nullable();
            $table->timestamp('converted_at')->nullable();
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

    public function test_out_of_stock_quotation_saves_blocks_conversion_until_stock_replenished_and_succeeds_after(): void
    {
        // 1. Create quotation with 0-stock product (explicit stock_balances = 0)
        $saveRes = $this->postJson('/api/v1/quotations', [
            'request_id' => 'QTN_OOS_1',
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'lines' => [[
                'product_id' => $this->productId,
                'variant_id' => $this->variantId,
                'product_name' => 'Cement Bag',
                'quantity' => 2,
                'unit_id' => 'SYS_UNIT_BAG',
                'unit_symbol' => 'BAG',
                'unit_price_paise' => 40000,
                'gst_rate_bps' => 0,
                'track_stock' => true,
            ]],
        ])->assertStatus(201);

        $quotationId = $saveRes->json('data.quotationId');
        $this->assertSame(0, DB::table('invoices')->count());

        // 2. Converting while stock is 0 fails with 422 "Stock is not available" and keeps status SAVED
        $failRes = $this->postJson("/api/v1/quotations/{$quotationId}/finalize", [
            'request_id' => 'QTN_OOS_FIN_FAIL',
            'cash_paise' => 80000,
        ])->assertStatus(422);
        $this->assertStringContainsString('Stock is not available', json_encode($failRes->json()));
        $this->assertSame(0, DB::table('invoices')->count());
        $qRow = DB::table('quotations')->where('id', $quotationId)->first();
        $this->assertSame('SAVED', strtoupper((string) $qRow->status));

        // 3. Replenish stock to 5 bags (5000 milli)
        $stockId = "{$this->owner->id}_{$this->outletId}_{$this->variantId}";
        DB::table('stock_balances')->where('id', $stockId)->update([
            'payload' => json_encode(['fields' => [
                'businessId' => $this->businessId,
                'outletId' => $this->outletId,
                'productId' => $this->productId,
                'variantId' => $this->variantId,
                'quantityOnHand' => 5000,
                'currentStock' => 5000,
                'stockScale' => 'MILLI',
            ]]),
        ]);

        // 4. Converting now succeeds, marks CONVERTED, and deducts 2 bags (5000 -> 3000)
        $okRes = $this->postJson("/api/v1/quotations/{$quotationId}/finalize", [
            'request_id' => 'QTN_OOS_FIN_OK',
            'cash_paise' => 80000,
        ])->assertStatus(201);
        $this->assertNotEmpty($okRes->json('data.invoiceId'));
        $qRowAfter = DB::table('quotations')->where('id', $quotationId)->first();
        $this->assertSame('CONVERTED', strtoupper((string) $qRowAfter->status));
        $stockAfter = json_decode(DB::table('stock_balances')->where('id', $stockId)->first()->payload, true)['fields'];
        $this->assertSame(3000, (int) $stockAfter['quantityOnHand']);
    }

    public function test_zero_row_tracked_product_quotation_saves_and_blocks_finalize_unless_allow_negative_stock(): void
    {
        $saveRes = $this->postJson('/api/v1/quotations', [
            'request_id' => 'QTN_OOS_ZERO_ROW',
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'lines' => [[
                'product_id' => $this->zeroRowProductId,
                'variant_id' => $this->zeroRowVariantId,
                'product_name' => 'Steel Rod',
                'quantity' => 1,
                'unit_id' => 'SYS_UNIT_PIECE',
                'unit_symbol' => 'PCS',
                'unit_price_paise' => 50000,
                'gst_rate_bps' => 0,
                'track_stock' => true,
            ]],
        ])->assertStatus(201);

        $quotationId = $saveRes->json('data.quotationId');

        $failRes = $this->postJson("/api/v1/quotations/{$quotationId}/finalize", [
            'request_id' => 'QTN_OOS_ZERO_FIN_FAIL',
            'cash_paise' => 50000,
        ])->assertStatus(422);
        $this->assertStringContainsString('Stock is not available', json_encode($failRes->json()));
        $this->assertSame('SAVED', strtoupper((string) DB::table('quotations')->where('id', $quotationId)->first()->status));

        // Explicit allow_negative_stock overrides block
        $this->postJson("/api/v1/quotations/{$quotationId}/finalize", [
            'request_id' => 'QTN_OOS_ZERO_FIN_ALLOW',
            'cash_paise' => 50000,
            'allow_negative_stock' => true,
        ])->assertStatus(201);
        $this->assertSame('CONVERTED', strtoupper((string) DB::table('quotations')->where('id', $quotationId)->first()->status));
    }
}
