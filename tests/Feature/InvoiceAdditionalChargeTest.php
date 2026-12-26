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

class InvoiceAdditionalChargeTest extends TestCase
{
    private User $owner;

    private string $businessId = 'bus_add_chg_1';

    private string $outletId = 'out_add_chg_1';

    private string $productId = 'prod_add_chg_1';

    private string $variantId = 'var_add_chg_1';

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
            'id' => 'usr_add_chg_1',
            'name' => 'POS Owner',
            'email' => 'owner@addchg.test',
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
            'name' => 'Add Charge Store',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => ['fields' => [
                'businessId' => $this->businessId,
                'ownerUid' => $this->owner->id,
                'businessName' => 'Add Charge Store',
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

        DB::table('products')->insert([
            'id' => $this->productId,
            'document_path' => "products/{$this->productId}",
            'business_id' => $this->businessId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'productId' => $this->productId,
                'businessId' => $this->businessId,
                'name' => 'Widget A',
                'baseUnitId' => 'SYS_UNIT_PIECE',
                'trackStock' => false,
            ]]),
        ]);

        DB::table('product_variants')->insert([
            'id' => $this->variantId,
            'document_path' => "product_variants/{$this->variantId}",
            'business_id' => $this->businessId,
            'product_id' => $this->productId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'payload' => json_encode(['fields' => [
                'variantId' => $this->variantId,
                'productId' => $this->productId,
                'businessId' => $this->businessId,
                'name' => 'Standard',
                'sellingPrice' => 10000,
                'defaultGstRateBps' => 1800,
            ]]),
        ]);

        $plan = Plan::create([
            'code' => 'ADD_CHG_PLAN',
            'name' => 'Add Charge Plan',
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
            'PAY_ADD_CHG',
            'RAZORPAY',
            'idem-add-chg'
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
            'customer_ledger_entries', 'stock_balances', 'stock_movements',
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

    public function test_intra_state_additional_charge_with_gst_persists_and_returns_in_show_and_index(): void
    {
        $res = $this->postJson('/api/v1/invoices', [
            'request_id' => 'ADD_CHG_INTRA_1',
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'tax_mode' => 'GST',
            'tax_structure' => 'INTRA_STATE',
            'cash_paise' => 14160,
            'additional_charge_paise' => 2000,
            'additional_charge_reason' => 'Handling charge',
            'additional_charge_gst_rate_bps' => 1800,
            'lines' => [[
                'product_id' => $this->productId,
                'variant_id' => $this->variantId,
                'product_name' => 'Widget A',
                'quantity' => 1,
                'unit_price_paise' => 10000,
                'gst_rate_bps' => 1800,
                'price_includes_tax' => false,
                'track_stock' => false,
            ]],
        ])->assertStatus(201);

        $invoiceId = $res->json('data.invoiceId');
        $invoice = $res->json('data.invoice');

        $this->assertSame(12000, $invoice['taxableAmount']);
        $this->assertSame(2160, $invoice['gstAmount']);
        $this->assertSame(1080, $invoice['cgstPaise']);
        $this->assertSame(1080, $invoice['sgstPaise']);
        $this->assertSame(0, $invoice['igstPaise']);
        $this->assertSame(14160, $invoice['grandTotal']);
        $this->assertSame(2000, $invoice['additionalChargePaise']);
        $this->assertSame('Handling charge', $invoice['additionalChargeReason']);
        $this->assertSame(1800, $invoice['additionalChargeGstRateBps']);
        $this->assertSame(360, $invoice['additionalChargeTaxPaise']);

        $show = $this->getJson("/api/v1/invoices/{$invoiceId}")->assertOk();

        $this->assertSame(2000, $show->json('data.additionalChargePaise'));
        $this->assertSame('Handling charge', $show->json('data.additionalChargeReason'));
        $this->assertSame(1800, $show->json('data.additionalChargeGstRateBps'));
        $this->assertSame(360, $show->json('data.additionalChargeTaxPaise'));
        $this->assertSame(14160, $show->json('data.grandTotalPaise'));

        $index = $this->getJson("/api/v1/invoices?business_id={$this->businessId}&outlet_id={$this->outletId}")
            ->assertOk();
        $first = $index->json('data.0');
        $this->assertSame(2000, $first['additionalChargePaise']);
        $this->assertSame('Handling charge', $first['additionalChargeReason']);
        $this->assertSame(1800, $first['additionalChargeGstRateBps']);
        $this->assertSame(360, $first['additionalChargeTaxPaise']);
    }

    public function test_inter_state_non_gst_validation_and_zero_charge_backward_compatibility(): void
    {
        // Inter-state: IGST = 2160
        $inter = $this->postJson('/api/v1/invoices', [
            'request_id' => 'ADD_CHG_INTER_1',
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'tax_mode' => 'GST',
            'tax_structure' => 'INTER_STATE',
            'cash_paise' => 14160,
            'additional_charge_paise' => 2000,
            'additional_charge_reason' => 'Delivery',
            'additional_charge_gst_rate_bps' => 1800,
            'lines' => [[
                'product_id' => $this->productId,
                'variant_id' => $this->variantId,
                'product_name' => 'Widget A',
                'quantity' => 1,
                'unit_price_paise' => 10000,
                'gst_rate_bps' => 1800,
                'price_includes_tax' => false,
                'track_stock' => false,
            ]],
        ])->assertStatus(201);

        $this->assertSame(0, $inter->json('data.invoice.cgstPaise'));
        $this->assertSame(0, $inter->json('data.invoice.sgstPaise'));
        $this->assertSame(2160, $inter->json('data.invoice.igstPaise'));
        $this->assertSame(14160, $inter->json('data.invoice.grandTotal'));

        // Non-GST mode: GST = 0
        $nonGst = $this->postJson('/api/v1/invoices', [
            'request_id' => 'ADD_CHG_NONGST_1',
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'tax_mode' => 'NO_TAX',
            'tax_structure' => 'INTRA_STATE',
            'cash_paise' => 12000,
            'additional_charge_paise' => 2000,
            'additional_charge_reason' => 'Packing',
            'additional_charge_gst_rate_bps' => 1800,
            'lines' => [[
                'product_id' => $this->productId,
                'variant_id' => $this->variantId,
                'product_name' => 'Widget A',
                'quantity' => 1,
                'unit_price_paise' => 10000,
                'gst_rate_bps' => 1800,
                'price_includes_tax' => false,
                'track_stock' => false,
            ]],
        ])->assertStatus(201);

        $this->assertSame(12000, $nonGst->json('data.invoice.taxableAmount'));
        $this->assertSame(0, $nonGst->json('data.invoice.gstAmount'));
        $this->assertSame(0, $nonGst->json('data.invoice.additionalChargeTaxPaise'));
        $this->assertSame(12000, $nonGst->json('data.invoice.grandTotal'));

        // Missing reason when charge > 0 -> 422
        $this->postJson('/api/v1/invoices', [
            'request_id' => 'ADD_CHG_ERR_1',
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'additional_charge_paise' => 2000,
            'additional_charge_reason' => '   ',
            'lines' => [[
                'product_id' => $this->productId,
                'variant_id' => $this->variantId,
                'product_name' => 'Widget A',
                'quantity' => 1,
                'unit_price_paise' => 10000,
                'gst_rate_bps' => 1800,
                'price_includes_tax' => false,
                'track_stock' => false,
            ]],
        ])->assertStatus(422);

        // Omitted additional charge -> backward-compatible 0 / null
        $plain = $this->postJson('/api/v1/invoices', [
            'request_id' => 'ADD_CHG_ZERO_1',
            'business_id' => $this->businessId,
            'outlet_id' => $this->outletId,
            'lines' => [[
                'product_id' => $this->productId,
                'variant_id' => $this->variantId,
                'product_name' => 'Widget A',
                'quantity' => 1,
                'unit_price_paise' => 10000,
                'gst_rate_bps' => 1800,
                'price_includes_tax' => false,
                'track_stock' => false,
            ]],
        ])->assertStatus(201);

        $plainId = $plain->json('data.invoiceId');
        $plainShow = $this->getJson("/api/v1/invoices/{$plainId}")->assertOk();
        $this->assertSame(0, $plainShow->json('data.additionalChargePaise'));
        $this->assertNull($plainShow->json('data.additionalChargeReason'));
        $this->assertSame(0, $plainShow->json('data.additionalChargeGstRateBps'));
        $this->assertSame(0, $plainShow->json('data.additionalChargeTaxPaise'));
    }
}
