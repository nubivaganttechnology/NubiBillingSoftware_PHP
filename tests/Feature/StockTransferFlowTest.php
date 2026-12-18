<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InventoryStockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockTransferFlowTest extends TestCase
{
    private User $admin;
    private string $businessId = 'BUS-TMOMIA2JW637';
    private string $mainOutletId = 'OUT-MAIN00000001';
    private string $ranchiOutletId = 'OUT-RANCHI000002';
    private string $dhanbadOutletId = 'OUT-4VFOVBGRVHIS';
    private string $centralGodownId = 'LOC-PXGSG3KEPWLUWVUXLK6JQMSYLCBRPC0C';
    private string $eastGodownId = 'LOC-EASTGDNKEPWLUWVUXLK6JQMSYLCBRPC0D';
    private string $productId = 'PROD-UZWWYFXSCU9RFVM05IU4HZ1V';
    private string $variantId = 'VAR-OVXMUKKB8VWAKQQG0KRXXPAH';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();

        $this->createMinimalSchema();
        $this->seedFixtures();
    }

    public function test_purchase_into_godown_isolation_multi_destination_transfer_receive_and_cancel(): void
    {
        // 1. Purchase 2000 units into Central Godown (status CREATED -> approve)
        $createPurchaseRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/purchases', [
                'businessId' => $this->businessId,
                'outletId' => $this->mainOutletId,
                'supplierId' => 'SUP-1',
                'supplierName' => 'Asian Paints Depot',
                'status' => 'DRAFT',
                'storageType' => 'GODOWN',
                'storageLocationId' => $this->centralGodownId,
                'items' => [
                    [
                        'productId' => $this->productId,
                        'variantId' => $this->variantId,
                        'name' => 'Asian Paints Tractor Emulsion 1L',
                        'qty' => 2000,
                        'unitPrice' => 25000,
                        'storageType' => 'GODOWN',
                        'storageLocationId' => $this->centralGodownId,
                    ],
                ],
            ]);

        $createPurchaseRes->assertStatus(201);
        $purchaseId = $createPurchaseRes->json('data.purchaseBill.purchaseBillId') ?? $createPurchaseRes->json('data.purchaseBill.id');
        $this->assertNotEmpty($purchaseId);

        $approveRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/purchases/{$purchaseId}/approve", [
                'businessId' => $this->businessId,
                'outletId' => $this->mainOutletId,
            ]);
        $approveRes->assertStatus(200);

        // Verify Central Godown shows 2000 pcs
        $godownStockRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/locations/{$this->centralGodownId}/stock?business_id={$this->businessId}&location_type=GODOWN");
        $godownStockRes->assertStatus(200);
        $this->assertEquals(2000.0, (float) $godownStockRes->json('data.summary.totalQuantityUnits'));
        $this->assertEquals(2000.0, (float) $godownStockRes->json('data.items.0.quantityOnHandUnits'));

        // Verify POS / Outlet stock is completely isolated (0 at Main, Ranchi, Dhanbad)
        $this->assertOutletPosStock($this->mainOutletId, 0.0);
        $this->assertOutletPosStock($this->ranchiOutletId, 0.0);
        $this->assertOutletPosStock($this->dhanbadOutletId, 0.0);

        // Also assert outlet_products was NOT created for GODOWN-only purchase
        $this->assertSame(
            0,
            DB::table('outlet_products')
                ->where('business_id', $this->businessId)
                ->where('product_id', $this->productId)
                ->count()
        );

        // 2. Dispatch from Central Godown to Ranchi Outlet (500), Dhanbad Outlet (500), East Godown (200)
        $dispatchRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/transfers', [
                'businessId' => $this->businessId,
                'outletId' => $this->mainOutletId,
                'sourceType' => 'GODOWN',
                'sourceLocationId' => $this->centralGodownId,
                'referenceNote' => 'Batch dispatch from Central Godown',
                'destinations' => [
                    [
                        'destinationType' => 'OUTLET',
                        'destinationLocationId' => $this->ranchiOutletId,
                        'items' => [
                            [
                                'productId' => $this->productId,
                                'variantId' => $this->variantId,
                                'quantity' => 500,
                            ],
                        ],
                    ],
                    [
                        'destinationType' => 'OUTLET',
                        'destinationLocationId' => $this->dhanbadOutletId,
                        'items' => [
                            [
                                'productId' => $this->productId,
                                'variantId' => $this->variantId,
                                'quantity' => 500,
                            ],
                        ],
                    ],
                    [
                        'destinationType' => 'GODOWN',
                        'destinationLocationId' => $this->eastGodownId,
                        'items' => [
                            [
                                'productId' => $this->productId,
                                'variantId' => $this->variantId,
                                'quantity' => 200,
                            ],
                        ],
                    ],
                ],
            ]);

        $dispatchRes->assertStatus(201);
        $transfers = $dispatchRes->json('data.transfers');
        $this->assertCount(3, $transfers);

        $ranchiTransfer = collect($transfers)->firstWhere('destinationLocationId', $this->ranchiOutletId);
        $dhanbadTransfer = collect($transfers)->firstWhere('destinationLocationId', $this->dhanbadOutletId);
        $eastGodownTransfer = collect($transfers)->firstWhere('destinationLocationId', $this->eastGodownId);

        $this->assertSame('IN_TRANSIT', $ranchiTransfer['status']);
        $this->assertSame('TRF-000001', $transfers[0]['transferNumber']);
        $this->assertSame('TRF-000002', $transfers[1]['transferNumber']);
        $this->assertSame('TRF-000003', $transfers[2]['transferNumber']);

        // Central Godown immediately deducted: 2000 - (500 + 500 + 200) = 800
        $godownAfterDispatch = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/locations/{$this->centralGodownId}/stock?business_id={$this->businessId}&location_type=GODOWN");
        $godownAfterDispatch->assertStatus(200);
        $this->assertEquals(800.0, (float) $godownAfterDispatch->json('data.summary.totalQuantityUnits'));
        $this->assertEquals(3, (int) $godownAfterDispatch->json('data.summary.inTransitOutCount'));

        // Destinations remain 0 while IN_TRANSIT
        $this->assertOutletPosStock($this->ranchiOutletId, 0.0);
        $this->assertOutletPosStock($this->dhanbadOutletId, 0.0);

        // 3. Receive Ranchi Outlet & East Godown transfers
        $receiveRanchiRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/transfers/{$ranchiTransfer['id']}/receive", [
                'businessId' => $this->businessId,
                'outletId' => $this->ranchiOutletId,
            ]);
        $receiveRanchiRes->assertStatus(200);
        $this->assertSame('RECEIVED', $receiveRanchiRes->json('data.transfer.status'));

        $receiveEastRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/transfers/{$eastGodownTransfer['id']}/receive", [
                'businessId' => $this->businessId,
            ]);
        $receiveEastRes->assertStatus(200);
        $this->assertSame('RECEIVED', $receiveEastRes->json('data.transfer.status'));

        // Verify Ranchi POS stock is now 500 & outlet_products created; East Godown is 200
        $this->assertOutletPosStock($this->ranchiOutletId, 500.0);
        $this->assertSame(
            1,
            DB::table('outlet_products')
                ->where('business_id', $this->businessId)
                ->where('outlet_id', $this->ranchiOutletId)
                ->where('product_id', $this->productId)
                ->where('status', 'ACTIVE')
                ->count()
        );

        $eastStockRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/locations/{$this->eastGodownId}/stock?business_id={$this->businessId}&location_type=GODOWN");
        $eastStockRes->assertStatus(200);
        $this->assertEquals(200.0, (float) $eastStockRes->json('data.summary.totalQuantityUnits'));

        // 4. Cancel Dhanbad transfer before receive -> restores 500 back to Central Godown (800 -> 1300)
        $cancelDhanbadRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/transfers/{$dhanbadTransfer['id']}/cancel", [
                'businessId' => $this->businessId,
                'reason' => 'Vehicle rerouted',
            ]);
        $cancelDhanbadRes->assertStatus(200);
        $this->assertSame('CANCELLED', $cancelDhanbadRes->json('data.transfer.status'));

        $this->assertOutletPosStock($this->dhanbadOutletId, 0.0);

        $godownAfterCancel = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/locations/{$this->centralGodownId}/stock?business_id={$this->businessId}&location_type=GODOWN");
        $godownAfterCancel->assertStatus(200);
        $this->assertEquals(1300.0, (float) $godownAfterCancel->json('data.summary.totalQuantityUnits'));

        // 5. Outlet-to-Outlet transfer: Ranchi Outlet (500) -> Dhanbad Outlet (100)
        $outletTransferRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/transfers', [
                'businessId' => $this->businessId,
                'outletId' => $this->ranchiOutletId,
                'sourceType' => 'OUTLET',
                'sourceLocationId' => $this->ranchiOutletId,
                'destinationType' => 'OUTLET',
                'destinationLocationId' => $this->dhanbadOutletId,
                'items' => [
                    [
                        'productId' => $this->productId,
                        'variantId' => $this->variantId,
                        'quantity' => 100,
                    ],
                ],
            ]);
        $outletTransferRes->assertStatus(201);
        $outletTransferId = $outletTransferRes->json('data.transfer.id');
        $this->assertOutletPosStock($this->ranchiOutletId, 400.0);

        $receiveOutletRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/transfers/{$outletTransferId}/receive", [
                'businessId' => $this->businessId,
                'outletId' => $this->dhanbadOutletId,
            ]);
        $receiveOutletRes->assertStatus(200);
        $this->assertOutletPosStock($this->dhanbadOutletId, 100.0);

        // 6. Insufficient stock transfer guard rejects over-transfer (422) and leaves balances intact
        $overTransferRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/transfers', [
                'businessId' => $this->businessId,
                'outletId' => $this->mainOutletId,
                'sourceType' => 'GODOWN',
                'sourceLocationId' => $this->centralGodownId,
                'destinationType' => 'OUTLET',
                'destinationLocationId' => $this->ranchiOutletId,
                'items' => [
                    [
                        'productId' => $this->productId,
                        'variantId' => $this->variantId,
                        'quantity' => 5000,
                    ],
                ],
            ]);
        $overTransferRes->assertStatus(422);

        // 7. Verify StorageController list supports all_outlets=1 and /inventory/stock matches POS counter & outlet total balances
        $storageListRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/locations?business_id={$this->businessId}&all_outlets=1");
        $storageListRes->assertStatus(200);
        $this->assertCount(3, $storageListRes->json('data'));

        $ranchiPosRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/inventory/stock?business_id={$this->businessId}&outlet_id={$this->ranchiOutletId}");
        $ranchiPosRes->assertStatus(200);
        $ranchiRows = collect($ranchiPosRes->json('data.balances') ?? []);
        $ranchiPaint = $ranchiRows->where('variantId', $this->variantId)->firstWhere('locationType', 'OUTLET');
        $this->assertNotNull($ranchiPaint);
        $this->assertEquals(400.0, (float) ($ranchiPaint['quantityOnHandUnits'] ?? 0));
        $this->assertEquals(400000, (int) $ranchiPosRes->json("data.stockMap.{$this->variantId}"));
        $this->assertEquals(600000, (int) $ranchiPosRes->json("data.outletTotalStockMap.{$this->variantId}"));

        // 8. Verify transfer history endpoint
        $historyRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/inventory/transfers?business_id={$this->businessId}");
        $historyRes->assertStatus(200);
        $this->assertCount(4, $historyRes->json('data'));

        // 9. Verify direct APPROVED ("Confirm & Post") purchase with long MySQL-realistic IDs fits VARCHAR(100)
        $directPostRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/purchases', [
                'businessId' => $this->businessId,
                'outletId' => $this->dhanbadOutletId,
                'supplierId' => 'SUP-1',
                'status' => 'APPROVED',
                'items' => [
                    [
                        'productId' => $this->productId,
                        'variantId' => $this->variantId,
                        'quantity' => 50,
                        'rate' => 40000,
                        'storageType' => 'GODOWN',
                        'storageLocationId' => $this->eastGodownId,
                    ],
                ],
            ]);
        $directPostRes->assertStatus(201);

        $eastAfterDirect = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/locations/{$this->eastGodownId}/stock?business_id={$this->businessId}&location_type=GODOWN");
        $eastAfterDirect->assertStatus(200);
        $this->assertEquals(250.0, (float) $eastAfterDirect->json('data.summary.totalQuantityUnits'));

        foreach (DB::table('stock_balances')->pluck('id') as $sbId) {
            $this->assertLessThanOrEqual(
                100,
                strlen((string) $sbId),
                "stock_balances.id '{$sbId}' exceeds MySQL VARCHAR(100)."
            );
        }

        // 10. POS Billing from Outlet-scoped Godown (East Godown -> Ranchi Outlet) succeeds,
        // while billing directly from Central (BUSINESS-scoped) Godown is blocked (422)
        $blockedCentralPos = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/invoices', [
                'business_id' => $this->businessId,
                'outlet_id' => $this->ranchiOutletId,
                'payment_mode' => 'cash',
                'cash_paise' => 450000,
                'lines' => [
                    [
                        'product_id' => $this->productId,
                        'variant_id' => $this->variantId,
                        'product_name' => 'Asian Paints Tractor Emulsion 1L',
                        'quantity' => 10,
                        'unit_price_paise' => 45000,
                        'gst_rate_bps' => 0,
                        'location_type' => 'GODOWN',
                        'location_id' => $this->centralGodownId,
                    ],
                ],
            ]);
        $blockedCentralPos->assertStatus(422);

        $godownPosRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/invoices', [
                'business_id' => $this->businessId,
                'outlet_id' => $this->ranchiOutletId,
                'customer_name' => 'Ranchi Site Contractor',
                'payment_mode' => 'cash',
                'cash_paise' => 1125000,
                'lines' => [
                    [
                        'product_id' => $this->productId,
                        'variant_id' => $this->variantId,
                        'product_name' => 'Asian Paints Tractor Emulsion 1L',
                        'quantity' => 25,
                        'unit_price_paise' => 45000,
                        'gst_rate_bps' => 0,
                        'location_type' => 'GODOWN',
                        'location_id' => $this->eastGodownId,
                    ],
                ],
            ]);
        $godownPosRes->assertStatus(201);

        // East Godown deducted 250 -> 225, while Ranchi Outlet Counter stays untouched at 400
        $eastAfterPos = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/locations/{$this->eastGodownId}/stock?business_id={$this->businessId}&location_type=GODOWN");
        $eastAfterPos->assertStatus(200);
        $this->assertEquals(225.0, (float) $eastAfterPos->json('data.summary.totalQuantityUnits'));
        $this->assertOutletPosStock($this->ranchiOutletId, 400.0);

        // 11. Product-wise Stock Ledger tracks full From -> To chain and closing stock
        $ledgerAllRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/ledger?business_id={$this->businessId}&product_id={$this->productId}");
        $ledgerAllRes->assertStatus(200);
        $entries = $ledgerAllRes->json('data.entries');
        $this->assertNotEmpty($entries);
        $saleEntry = collect($entries)->firstWhere('movementType', 'SALE');
        $this->assertNotNull($saleEntry);
        $this->assertSame('GODOWN', $saleEntry['locationType']);
        $this->assertSame($this->eastGodownId, $saleEntry['locationId']);
        $this->assertSame('East Godown', $saleEntry['fromLocationName']);
        $this->assertSame('Ranchi Site Contractor', $saleEntry['toLocationName']);
        $this->assertEquals(25.0, (float) $saleEntry['outQtyUnits']);
        $this->assertEquals(225.0, (float) $saleEntry['balanceAfterUnits']);

        $eastLedgerRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/ledger?business_id={$this->businessId}&product_id={$this->productId}&location_type=GODOWN&location_id={$this->eastGodownId}");
        $eastLedgerRes->assertStatus(200);
        $this->assertEquals(200.0, (float) $eastLedgerRes->json('data.summary.totalTransferInUnits'));
        $this->assertEquals(50.0, (float) $eastLedgerRes->json('data.summary.totalPurchasedUnits'));
        $this->assertEquals(25.0, (float) $eastLedgerRes->json('data.summary.totalSoldUnits'));
        $this->assertEquals(225.0, (float) $eastLedgerRes->json('data.summary.closingStockUnits'));

        // 12. Outlet-wide Inventory overview sums Counter + Outlet-scoped Godowns while keeping stockMap Counter-only
        $invStockRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/inventory/stock?business_id={$this->businessId}&outlet_id={$this->ranchiOutletId}");
        $invStockRes->assertStatus(200);
        // Counter-only remains 400 (400000 milli), Outlet Total = Counter (400) + East Godown (225) = 625 (625000 milli)
        $this->assertEquals(400000, (int) $invStockRes->json("data.stockMap.{$this->variantId}"));
        $this->assertEquals(625000, (int) $invStockRes->json("data.outletTotalStockMap.{$this->variantId}"));
        $breakdown = collect($invStockRes->json("data.locationBreakdownMap.{$this->variantId}"));
        $this->assertSame(2, $breakdown->count());

        // 13. Dispatch to Ranchi Outlet (blank Godown) -> Ranchi assigns it to East Godown + Rack on Receive -> Rack stock query matches
        $ranchiBlankDisp = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/transfers', [
                'business_id' => $this->businessId,
                'sourceType' => 'GODOWN',
                'sourceLocationId' => $this->centralGodownId,
                'destinationType' => 'OUTLET',
                'destinationLocationId' => $this->ranchiOutletId,
                'items' => [
                    [
                        'productId' => $this->productId,
                        'variantId' => $this->variantId,
                        'quantity' => 15,
                    ],
                ],
            ]);
        $ranchiBlankDisp->assertStatus(201);
        $trfBlankId = $ranchiBlankDisp->json('data.transfer.transferId');
        $trfBlankLineId = $ranchiBlankDisp->json('data.transfer.items.0.lineId');

        $receiveIntoGodownRack = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/transfers/{$trfBlankId}/receive", [
                'receivedLocationType' => 'GODOWN',
                'receivedLocationId' => $this->eastGodownId,
                'destinationRackOverrides' => [
                    $trfBlankLineId => 'RACK-TEST-01',
                ],
            ]);
        $receiveIntoGodownRack->assertStatus(200);
        $this->assertSame('GODOWN', $receiveIntoGodownRack->json('data.transfer.destinationType'));
        $this->assertSame($this->eastGodownId, $receiveIntoGodownRack->json('data.transfer.destinationLocationId'));

        $rackStockRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/storage/locations/RACK-TEST-01/stock?business_id={$this->businessId}&location_type=RACK");
        $rackStockRes->assertStatus(200);
        $this->assertEquals(15.0, (float) $rackStockRes->json('data.summary.totalQuantityUnits'));
        $this->assertSame('RACK', $rackStockRes->json('data.locationType'));

        // 14. Billing directly from Ranchi Outlet Counter (no racks) succeeds even if a legacy godown/outlet ID is passed as rack_id
        $outletPosWithGodownIdAsRack = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/invoices', [
                'business_id' => $this->businessId,
                'outlet_id' => $this->ranchiOutletId,
                'payment_mode' => 'cash',
                'cash_paise' => 1350000,
                'lines' => [
                    [
                        'product_id' => $this->productId,
                        'variant_id' => $this->variantId,
                        'product_name' => 'Asian Paints Tractor Emulsion 1L',
                        'quantity' => 30,
                        'unit_price_paise' => 45000,
                        'gst_rate_bps' => 0,
                        'location_type' => 'OUTLET',
                        'location_id' => $this->ranchiOutletId,
                        'rack_id' => $this->centralGodownId,
                    ],
                ],
            ]);
        $outletPosWithGodownIdAsRack->assertStatus(201);
        $this->assertOutletPosStock($this->ranchiOutletId, 370.0);

        // 15. Updating a godown scope/outlet assignment persists and updates outletTotalStockMap
        $reassignGodownRes = $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/storage/locations/{$this->eastGodownId}?business_id={$this->businessId}", [
                'name' => 'East Godown',
                'godownScope' => 'OUTLET',
                'outletId' => $this->dhanbadOutletId,
            ]);
        $reassignGodownRes->assertStatus(200);
        $this->assertSame($this->dhanbadOutletId, $reassignGodownRes->json('data.outletId'));

        $dhanbadInvRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/inventory/stock?business_id={$this->businessId}&outlet_id={$this->dhanbadOutletId}");
        $dhanbadInvRes->assertStatus(200);
        // Dhanbad Counter (100) + reassigned East Godown (225 + 15 = 240) = 340 (340000 milli)
        $this->assertEquals(100000, (int) $dhanbadInvRes->json("data.stockMap.{$this->variantId}"));
        $this->assertEquals(340000, (int) $dhanbadInvRes->json("data.outletTotalStockMap.{$this->variantId}"));
    }

    private function assertOutletPosStock(string $outletId, float $expectedQty): void
    {
        /** @var InventoryStockService $stockService */
        $stockService = app(InventoryStockService::class);
        $inspection = $stockService->inspectStockTarget(
            $this->businessId,
            $outletId,
            $this->productId,
            $this->variantId
        );
        $this->assertEquals(
            $expectedQty,
            (float) (($inspection['totalMilli'] ?? 0) / 1000.0),
            "Expected outlet {$outletId} POS stock to be {$expectedQty}."
        );
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->unique();
            $table->string('password');
            $table->string('status')->default('active');
            $table->string('role')->default('ADMIN');
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('tokenable_type');
            $table->string('tokenable_id');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('owner_uid')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlets', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('storage_locations', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable()->index();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('storage_racks', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('product_id')->index();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('outlet_products', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->index();
            $table->string('tenant_id')->nullable();
            $table->string('product_id')->index();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_bills', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable()->index();
            $table->string('tenant_id')->nullable();
            $table->string('supplier_id')->nullable();
            $table->string('status')->default('CREATED');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_bill_items', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('purchase_bill_id')->nullable()->index();
            $table->string('product_id')->nullable()->index();
            $table->string('variant_id')->nullable();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->decimal('returned_qty', 12, 3)->default(0);
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_balances', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable()->index();
            $table->string('tenant_id')->nullable();
            $table->string('location_type', 32)->nullable()->index();
            $table->string('location_id', 100)->nullable()->index();
            $table->string('rack_id', 100)->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable()->index();
            $table->string('tenant_id')->nullable();
            $table->string('product_id')->nullable()->index();
            $table->string('variant_id')->nullable();
            $table->string('batch_number')->nullable();
            $table->bigInteger('cost_per_base_unit')->nullable();
            $table->decimal('initial_quantity', 12, 3)->default(0);
            $table->decimal('remaining_quantity', 12, 3)->default(0);
            $table->date('mfg_date')->nullable();
            $table->date('exp_date')->nullable();
            $table->string('storage_type', 32)->nullable()->index();
            $table->string('storage_location_id', 100)->nullable()->index();
            $table->string('rack_id', 100)->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable()->index();
            $table->string('tenant_id')->nullable();
            $table->string('product_id')->nullable()->index();
            $table->string('variant_id')->nullable();
            $table->string('type', 50)->nullable();
            $table->decimal('qty_change', 12, 3)->default(0);
            $table->decimal('balance_after', 12, 3)->nullable();
            $table->string('reference_type', 50)->nullable();
            $table->string('reference_id', 100)->nullable();
            $table->string('condition', 30)->nullable();
            $table->text('note')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_batch_movements', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('product_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_transfers', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('document_path', 500)->nullable();
            $table->string('business_id', 100)->index();
            $table->string('outlet_id', 100)->nullable()->index();
            $table->string('tenant_id', 100)->nullable()->index();
            $table->string('transfer_number', 64)->index();
            $table->string('source_type', 32)->index();
            $table->string('source_location_id', 100)->index();
            $table->string('source_outlet_id', 100)->nullable()->index();
            $table->string('destination_type', 32)->index();
            $table->string('destination_location_id', 100)->index();
            $table->string('destination_outlet_id', 100)->nullable()->index();
            $table->string('status', 32)->default('IN_TRANSIT')->index();
            $table->tinyInteger('is_deleted')->default(0)->index();
            $table->string('dispatched_by', 100)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->string('received_by', 100)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('cancelled_by', 100)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('document_sequences', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('product_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('suppliers', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_balances', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_ledger_entries', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('POSTED');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_businesses', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('goods_receipts', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('APPROVED');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->nullable();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('status')->default('COMPLETED');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable()->index();
            $table->string('tenant_id')->nullable();
            $table->string('customer_id')->nullable();
            $table->string('status')->default('PAID');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_items', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('document_path')->nullable();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('invoice_id')->nullable()->index();
            $table->string('product_id')->nullable()->index();
            $table->string('variant_id')->nullable()->index();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->decimal('returned_qty', 12, 3)->default(0);
            $table->string('status')->default('ACTIVE');
            $table->boolean('is_deleted')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('ledger_entries', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('business_id')->index();
            $table->string('outlet_id')->nullable();
            $table->string('party_type')->nullable();
            $table->string('party_id')->nullable();
            $table->string('type')->nullable();
            $table->bigInteger('amount_paise')->default(0);
            $table->string('reference_type')->nullable();
            $table->string('reference_id')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        $adminId = (string) Str::uuid();
        $this->admin = User::query()->create([
            'id' => $adminId,
            'name' => 'Paint Admin',
            'email' => 'paint-admin@example.com',
            'phone' => '9999900001',
            'password' => bcrypt('secret123'),
        ]);
        $this->admin->forceFill([
            'status' => 'ACTIVE',
            'role' => 'ADMIN',
            'business_id' => $this->businessId,
            'outlet_id' => $this->mainOutletId,
            'is_deleted' => false,
        ])->save();

        DB::table('businesses')->insert([
            'id' => $this->businessId,
            'business_id' => $this->businessId,
            'owner_uid' => $adminId,
            'tenant_id' => 'TEN-1',
            'name' => 'Jharkhand Paints Distribution',
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'id' => $this->businessId,
                'name' => 'Jharkhand Paints Distribution',
            ]]),
        ]);

        foreach ([
            $this->mainOutletId => 'Main Counter',
            $this->ranchiOutletId => 'Ranchi Outlet',
            $this->dhanbadOutletId => 'Dhanbad Outlet',
        ] as $outletId => $outletName) {
            DB::table('outlets')->insert([
                'id' => $outletId,
                'business_id' => $this->businessId,
                'outlet_id' => $outletId,
                'name' => $outletName,
                'status' => 'active',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => [
                    'id' => $outletId,
                    'name' => $outletName,
                ]]),
            ]);
        }

        foreach ([
            $this->centralGodownId => ['name' => 'Central Godown', 'scope' => 'CENTRAL'],
            $this->eastGodownId => ['name' => 'East Godown', 'scope' => 'OUTLET'],
        ] as $godownId => $meta) {
            DB::table('storage_locations')->insert([
                'id' => $godownId,
                'document_path' => "businesses/{$this->businessId}/storage_locations/{$godownId}",
                'business_id' => $this->businessId,
                'outlet_id' => $meta['scope'] === 'OUTLET' ? $this->ranchiOutletId : null,
                'status' => 'ACTIVE',
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => [
                    'id' => $godownId,
                    'name' => $meta['name'],
                    'type' => 'GODOWN',
                    'godownScope' => $meta['scope'],
                    'scope' => $meta['scope'],
                    'outletId' => $meta['scope'] === 'OUTLET' ? $this->ranchiOutletId : null,
                ]]),
            ]);
        }

        DB::table('storage_locations')->insert([
            'id' => 'RACK-TEST-01',
            'document_path' => "businesses/{$this->businessId}/storage_locations/RACK-TEST-01",
            'business_id' => $this->businessId,
            'outlet_id' => $this->ranchiOutletId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'id' => 'RACK-TEST-01',
                'name' => 'Rack A1',
                'code' => 'RK-A1',
                'type' => 'RACK',
                'parentLocationType' => 'GODOWN',
                'parentLocationId' => $this->eastGodownId,
                'godownId' => $this->eastGodownId,
            ]]),
        ]);

        DB::table('suppliers')->insert([
            'id' => 'SUP-1',
            'document_path' => "businesses/{$this->businessId}/suppliers/SUP-1",
            'business_id' => $this->businessId,
            'outlet_id' => $this->mainOutletId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'id' => 'SUP-1',
                'name' => 'Asian Paints Depot',
            ]]),
        ]);

        DB::table('products')->insert([
            'id' => $this->productId,
            'document_path' => "businesses/{$this->businessId}/products/{$this->productId}",
            'business_id' => $this->businessId,
            'outlet_id' => $this->mainOutletId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'id' => $this->productId,
                'name' => 'Asian Paints Tractor Emulsion 1L',
                'sku' => 'AP-TE-1L',
                'baseUnit' => 'PCS',
                'sellingPricePaise' => 32000,
                'trackStock' => true,
            ]]),
        ]);

        DB::table('product_variants')->insert([
            'id' => $this->variantId,
            'document_path' => "businesses/{$this->businessId}/product_variants/{$this->variantId}",
            'business_id' => $this->businessId,
            'outlet_id' => $this->mainOutletId,
            'product_id' => $this->productId,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'id' => $this->variantId,
                'productId' => $this->productId,
                'name' => 'White 1L',
                'sku' => 'AP-TE-1L-WHT',
                'sellingPricePaise' => 32000,
            ]]),
        ]);
    }
}
