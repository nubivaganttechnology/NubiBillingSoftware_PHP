<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Jobs\SendFcmNotificationJob;
use App\Services\InventoryStockService;
use App\Services\UnitConversionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockTransferController extends Controller
{
    public function __construct(private ?UnitConversionService $unitService = null)
    {
        $this->unitService ??= new UnitConversionService;
    }

    /**
     * List stock transfers for a business with optional status/location/date/search filters.
     */
    public function index(Request $request): JsonResponse
    {
        $businessId = $request->query('business_id') ?? $request->query('businessId') ?? $request->header('X-Business-Id');
        $user = $request->user();
        if (! $businessId) {
            $businessId = $user ? $user->defaultBusinessId() : null;
        }
        if (! $businessId || ($user && ! $user->canAccessBusiness((string) $businessId))) {
            return ApiResponse::success([], 'No active business selected or unauthorized.');
        }

        if (! Schema::hasTable('stock_transfers')) {
            return ApiResponse::success([], 'Stock transfers retrieved.');
        }

        $status = strtoupper(trim((string) ($request->query('status') ?? '')));
        $locationId = trim((string) ($request->query('location_id') ?? $request->query('locationId') ?? ''));
        $sourceId = trim((string) ($request->query('source_location_id') ?? $request->query('sourceLocationId') ?? ''));
        $destId = trim((string) ($request->query('destination_location_id') ?? $request->query('destinationLocationId') ?? ''));
        $productId = trim((string) ($request->query('product_id') ?? $request->query('productId') ?? ''));
        $search = strtolower(trim((string) ($request->query('search') ?? '')));
        $fromDate = trim((string) ($request->query('from_date') ?? ''));
        $toDate = trim((string) ($request->query('to_date') ?? ''));

        $query = DB::table('stock_transfers')
            ->where('business_id', (string) $businessId)
            ->where('is_deleted', 0);

        if ($status !== '' && $status !== 'ALL') {
            $query->where('status', $status);
        }
        if ($sourceId !== '') {
            $query->where('source_location_id', $sourceId);
        }
        if ($destId !== '') {
            $query->where('destination_location_id', $destId);
        }
        if ($locationId !== '') {
            $query->where(function ($q) use ($locationId) {
                $q->where('source_location_id', $locationId)
                    ->orWhere('destination_location_id', $locationId);
            });
        }
        if ($fromDate !== '') {
            $query->where('created_at', '>=', $fromDate.' 00:00:00');
        }
        if ($toDate !== '') {
            $query->where('created_at', '<=', $toDate.' 23:59:59');
        }

        $rows = $query->orderBy('created_at', 'desc')->limit(500)->get();
        $transfers = [];

        foreach ($rows as $row) {
            $fields = $this->decodeTransferFields($row);
            $items = is_array($fields['items'] ?? null) ? $fields['items'] : [];

            if ($productId !== '') {
                $hasProduct = false;
                foreach ($items as $it) {
                    if (($it['productId'] ?? '') === $productId || ($it['variantId'] ?? '') === $productId) {
                        $hasProduct = true;
                        break;
                    }
                }
                if (! $hasProduct) {
                    continue;
                }
            }

            if ($search !== '') {
                $haystack = strtolower(implode(' ', array_filter([
                    $fields['transferNumber'] ?? '',
                    $fields['sourceLocationName'] ?? '',
                    $fields['sourceLocationCode'] ?? '',
                    $fields['destinationLocationName'] ?? '',
                    $fields['destinationLocationCode'] ?? '',
                    $fields['notes'] ?? '',
                    $fields['vehicleNumber'] ?? '',
                ])));
                foreach ($items as $it) {
                    $haystack .= ' '.strtolower(($it['productName'] ?? '').' '.($it['variantName'] ?? '').' '.($it['sku'] ?? ''));
                }
                if (! str_contains($haystack, $search)) {
                    continue;
                }
            }

            $transfers[] = $fields;
        }

        return ApiResponse::success($transfers, 'Stock transfers retrieved successfully.');
    }

    /**
     * Show single stock transfer receipt details.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        if (! Schema::hasTable('stock_transfers')) {
            return ApiResponse::error('Stock transfers table not available.', 404, null, 'NOT_FOUND');
        }

        $row = DB::table('stock_transfers')
            ->where('id', $id)
            ->where('is_deleted', 0)
            ->first();

        if (! $row) {
            return ApiResponse::error('Stock transfer receipt not found.', 404, null, 'NOT_FOUND');
        }

        $user = $request->user();
        if ($user && ! $user->canAccessBusiness((string) $row->business_id)) {
            return ApiResponse::error('Unauthorized access to this stock transfer.', 403, null, 'FORBIDDEN');
        }

        return ApiResponse::success($this->decodeTransferFields($row), 'Stock transfer receipt retrieved.');
    }

    /**
     * Dispatch one or multiple stock transfers (supports single-destination and multi-destination distribute).
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $userId = (string) $user->id;
        $userName = (string) ($user->name ?: $user->email ?: 'Staff');

        $businessId = (string) ($request->input('business_id') ?? $request->input('businessId') ?? $request->header('X-Business-Id') ?? '');
        if ($businessId === '' && $user) {
            $businessId = (string) ($user->defaultBusinessId() ?? '');
        }
        if ($businessId === '' || ($user && ! $user->canAccessBusiness($businessId))) {
            return ApiResponse::error('A valid, authorized business ID is required.', 403, null, 'FORBIDDEN');
        }

        $sourceType = strtoupper(trim((string) ($request->input('sourceType') ?? $request->input('source_type') ?? '')));
        $sourceLocationId = trim((string) ($request->input('sourceLocationId') ?? $request->input('source_location_id') ?? ''));

        if (! in_array($sourceType, ['GODOWN', 'OUTLET'], true) || $sourceLocationId === '') {
            return ApiResponse::error('Select a valid source Godown or Outlet.', 422, null, 'VALIDATION_FAILED');
        }

        $rawDestinations = $request->input('destinations');
        $dispatchEntries = [];
        if (is_array($rawDestinations) && ! empty($rawDestinations)) {
            foreach ($rawDestinations as $dest) {
                if (! is_array($dest)) {
                    continue;
                }
                $dispatchEntries[] = [
                    'destinationType' => strtoupper(trim((string) ($dest['destinationType'] ?? $dest['destination_type'] ?? ''))),
                    'destinationLocationId' => trim((string) ($dest['destinationLocationId'] ?? $dest['destination_location_id'] ?? '')),
                    'notes' => $dest['notes'] ?? $request->input('notes'),
                    'vehicleNumber' => $dest['vehicleNumber'] ?? $dest['vehicle_number'] ?? $request->input('vehicleNumber') ?? $request->input('vehicle_number'),
                    'driverName' => $dest['driverName'] ?? $dest['driver_name'] ?? $request->input('driverName') ?? $request->input('driver_name'),
                    'items' => is_array($dest['items'] ?? null) ? $dest['items'] : [],
                ];
            }
        } else {
            $dispatchEntries[] = [
                'destinationType' => strtoupper(trim((string) ($request->input('destinationType') ?? $request->input('destination_type') ?? ''))),
                'destinationLocationId' => trim((string) ($request->input('destinationLocationId') ?? $request->input('destination_location_id') ?? '')),
                'notes' => $request->input('notes'),
                'vehicleNumber' => $request->input('vehicleNumber') ?? $request->input('vehicle_number'),
                'driverName' => $request->input('driverName') ?? $request->input('driver_name'),
                'items' => is_array($request->input('items')) ? $request->input('items') : [],
            ];
        }

        if (empty($dispatchEntries)) {
            return ApiResponse::error('Add at least one destination and item to transfer.', 422, null, 'VALIDATION_FAILED');
        }

        foreach ($dispatchEntries as $idx => $entry) {
            if (! in_array($entry['destinationType'], ['GODOWN', 'OUTLET'], true) || $entry['destinationLocationId'] === '') {
                return ApiResponse::error('Each transfer must specify a valid destination Godown or Outlet.', 422, null, 'VALIDATION_FAILED');
            }
            if ($entry['destinationType'] === $sourceType && $entry['destinationLocationId'] === $sourceLocationId) {
                return ApiResponse::error('Source and destination locations must be different.', 422, null, 'VALIDATION_FAILED');
            }
            if (empty($entry['items'])) {
                return ApiResponse::error('Each destination transfer must include at least one product item.', 422, null, 'VALIDATION_FAILED');
            }
        }

        $sourceMeta = $this->resolveLocationMeta($businessId, $sourceType, $sourceLocationId);
        if (! $sourceMeta) {
            return ApiResponse::error('Selected source location was not found or is inactive.', 404, null, 'SOURCE_NOT_FOUND');
        }

        $destMetas = [];
        foreach ($dispatchEntries as $idx => $entry) {
            $meta = $this->resolveLocationMeta($businessId, $entry['destinationType'], $entry['destinationLocationId']);
            if (! $meta) {
                return ApiResponse::error('A selected destination location was not found or is inactive.', 404, null, 'DESTINATION_NOT_FOUND');
            }
            $destMetas[$idx] = $meta;
        }

        $stockSvc = new InventoryStockService($this->unitService);
        $now = now()->toIso8601String();
        $dbNow = now();

        $createdTransfers = DB::transaction(function () use (
            $businessId,
            $userId,
            $userName,
            $sourceType,
            $sourceLocationId,
            $sourceMeta,
            $dispatchEntries,
            $destMetas,
            $stockSvc,
            $now,
            $dbNow
        ) {
            $costingPolicy = 'FIFO';
            $businessRow = DB::table('businesses')->where('id', $businessId)->first();
            if ($businessRow && ! empty($businessRow->costing_policy)) {
                $costingPolicy = (string) $businessRow->costing_policy;
            }

            $results = [];

            foreach ($dispatchEntries as $entryIdx => $entry) {
                $destMeta = $destMetas[$entryIdx];
                $destType = $entry['destinationType'];
                $destLocationId = $entry['destinationLocationId'];

                $transferId = 'TRF-'.strtoupper(Str::random(20));
                $transferNumber = $this->nextTransferNumber($businessId, $userId, $now, $dbNow);
                $lineItems = [];
                $totalQuantityUnits = 0.0;
                $totalCostPaise = 0;

                foreach ($entry['items'] as $itemIdx => $rawItem) {
                    $pId = trim((string) ($rawItem['productId'] ?? $rawItem['product_id'] ?? ''));
                    $vId = trim((string) ($rawItem['variantId'] ?? $rawItem['variant_id'] ?? ''));
                    if ($pId === '' && $vId === '') {
                        throw ValidationException::withMessages(['items' => 'Each transfer item requires a product or variant.']);
                    }

                    $prodMeta = $pId !== '' ? $stockSvc->resolveProductMeta($businessId, $pId) : [
                        'behaviour' => InventoryStockService::BEHAVIOUR_SEPARATE_VARIANT,
                        'baseUnitId' => 'SYS_UNIT_PIECE',
                        'baseUnitSymbol' => 'pcs',
                        'fields' => [],
                    ];
                    $invBehaviour = $prodMeta['behaviour'];

                    $target = $stockSvc->inspectStockTarget(
                        $businessId,
                        (string) ($sourceMeta['outletId'] ?? ''),
                        $pId,
                        $vId,
                        $invBehaviour,
                        $sourceType,
                        $sourceLocationId
                    );
                    $targetVariantId = $target['canonicalVariantId'] ?: ($vId ?: $pId);
                    $sourceRow = $target['canonicalRow'];
                    $currSourceMilli = $target['totalMilli'];

                    $rawQty = (float) ($rawItem['quantity'] ?? 0);
                    $scale = strtoupper((string) ($rawItem['quantityScale'] ?? $rawItem['quantity_scale'] ?? 'UNIT'));
                    $convFactor = (float) ($rawItem['conversionFactor'] ?? $rawItem['conversion_factor'] ?? 1.0);
                    if ($convFactor >= 1000 && $scale !== 'MILLI') {
                        // Legacy milli-factor compatibility
                        $convFactor = $convFactor / 1000.0;
                    }
                    if ($convFactor <= 0) {
                        $convFactor = 1.0;
                    }

                    if (isset($rawItem['baseQuantityMilli']) && (int) $rawItem['baseQuantityMilli'] > 0) {
                        $baseQtyMilli = (int) $rawItem['baseQuantityMilli'];
                        $baseQtyUnits = $this->unitService->fromMilliUnits($baseQtyMilli);
                        $displayQty = $rawQty > 0 ? $rawQty : $baseQtyUnits;
                    } elseif ($scale === 'MILLI') {
                        $qtyUnits = $rawQty / 1000.0;
                        $baseQtyUnits = $this->unitService->toBaseQuantity($qtyUnits, $convFactor);
                        $baseQtyMilli = $this->unitService->toMilliUnits($baseQtyUnits);
                        $displayQty = $qtyUnits;
                    } else {
                        $qtyUnits = $rawQty;
                        $baseQtyUnits = $this->unitService->toBaseQuantity($qtyUnits, $convFactor);
                        $baseQtyMilli = $this->unitService->toMilliUnits($baseQtyUnits);
                        $displayQty = $qtyUnits;
                    }

                    if ($baseQtyMilli <= 0) {
                        throw ValidationException::withMessages(['items' => 'Transfer quantity must be greater than zero.']);
                    }

                    $prodFields = is_array($prodMeta['fields'] ?? null) ? $prodMeta['fields'] : [];
                    $itemDisplayName = trim((string) ($rawItem['productName'] ?? $rawItem['product_name'] ?? $prodFields['productName'] ?? $prodFields['name'] ?? 'Product'));
                    $variantInfo = $this->resolveVariantSnapshot($businessId, $targetVariantId);
                    $variantDisplayName = trim((string) ($rawItem['variantName'] ?? $rawItem['variant_name'] ?? $variantInfo['variantName'] ?? ''));
                    $unitSymbol = trim((string) ($rawItem['unitSymbol'] ?? $rawItem['unit_symbol'] ?? $prodMeta['baseUnitSymbol'] ?? 'pcs'));
                    $unitId = (string) ($rawItem['unitId'] ?? $rawItem['unit_id'] ?? $prodMeta['baseUnitId'] ?? 'SYS_UNIT_PIECE');

                    if (! $sourceRow || $currSourceMilli < $baseQtyMilli) {
                        $availUnits = $this->unitService->fromMilliUnits($currSourceMilli);
                        throw ValidationException::withMessages([
                            'items' => "Insufficient stock in {$sourceMeta['name']} for '{$itemDisplayName}'. Available: {$availUnits} {$unitSymbol}, Requested: {$baseQtyUnits} {$unitSymbol}.",
                        ]);
                    }

                    $nextSourceMilli = $currSourceMilli - $baseQtyMilli;
                    $sourceBeforeUnits = $this->unitService->fromMilliUnits($currSourceMilli);
                    $sourceAfterUnits = $this->unitService->fromMilliUnits($nextSourceMilli);

                    $allocRes = $stockSvc->allocateStockBatches(
                        $businessId,
                        $sourceMeta['outletId'],
                        $pId ?: $targetVariantId,
                        $targetVariantId,
                        $baseQtyUnits,
                        $costingPolicy,
                        $sourceType,
                        $sourceLocationId
                    );
                    if (! empty($allocRes['allocations'])) {
                        $stockSvc->deductBatches($allocRes['allocations']);
                    }

                    $srcPayload = json_decode($sourceRow->payload ?? '{}', true) ?: [];
                    $srcFields = is_array($srcPayload['fields'] ?? null) ? $srcPayload['fields'] : [];
                    $avgCostPaise = $target['weightedAvgCostPaise'] > 0
                        ? $target['weightedAvgCostPaise']
                        : (int) ($srcFields['avgCostPaise'] ?? $srcFields['costPrice'] ?? $allocRes['effectiveUnitCostPaise'] ?? 0);
                    $lineCostPaise = ($allocRes['totalCogsPaise'] ?? 0) > 0
                        ? (int) $allocRes['totalCogsPaise']
                        : (int) round($baseQtyUnits * $avgCostPaise);
                    $unitCostPaise = $baseQtyUnits > 0 ? (int) round($lineCostPaise / $baseQtyUnits) : $avgCostPaise;

                    $oldSrcVal = (int) ($srcFields['totalValue'] ?? round($sourceBeforeUnits * $avgCostPaise));
                    $newSrcVal = $currSourceMilli > 0
                        ? max(0, (int) round($oldSrcVal * ($nextSourceMilli / $currSourceMilli)))
                        : 0;

                    $srcFields['quantityOnHand'] = $nextSourceMilli;
                    $srcFields['currentStock'] = $nextSourceMilli;
                    $srcFields['stockScale'] = 'MILLI';
                    $srcFields['locationType'] = $sourceType;
                    $srcFields['locationId'] = $sourceLocationId;
                    $srcFields['totalValue'] = $newSrcVal;
                    $srcFields['updatedAt'] = $now;
                    $srcPayload['fields'] = $srcFields;

                    $srcUpd = [
                        'updated_at' => $dbNow,
                        'payload' => json_encode($srcPayload),
                    ];
                    if (Schema::hasColumn('stock_balances', 'quantity_on_hand')) {
                        $srcUpd['quantity_on_hand'] = $sourceAfterUnits;
                    }
                    if (Schema::hasColumn('stock_balances', 'location_type')) {
                        $srcUpd['location_type'] = $sourceType;
                    }
                    if (Schema::hasColumn('stock_balances', 'location_id')) {
                        $srcUpd['location_id'] = $sourceLocationId;
                    }
                    DB::table('stock_balances')->where('id', $sourceRow->id)->update($srcUpd);
                    $stockSvc->consolidateExtraBalanceRows($sourceRow, $target['allRows'], $now, $dbNow);

                    // Record TRANSFER_OUT stock movement
                    $srcRackId = $rawItem['sourceRackId'] ?? $rawItem['source_rack_id'] ?? null;
                    $dstRackId = $rawItem['destinationRackId'] ?? $rawItem['destination_rack_id'] ?? null;
                    $lineId = "TRFL_{$transferId}_{$itemIdx}";
                    $movOutId = 'STM-'.strtoupper(Str::random(24));
                    DB::table('stock_movements')->insert([
                        'id' => $movOutId,
                        'document_path' => "stock_movements/{$movOutId}",
                        'business_id' => $businessId,
                        'outlet_id' => $sourceMeta['outletId'],
                        'product_id' => $pId ?: $targetVariantId,
                        'variant_id' => $targetVariantId,
                        'type' => 'transfer_out',
                        'qty_change' => -$baseQtyUnits,
                        'balance_after' => $sourceAfterUnits,
                        'reference_type' => 'stock_transfer',
                        'reference_id' => $transferId,
                        'condition' => 'in_transit',
                        'note' => "Transfer {$transferNumber}: {$sourceMeta['name']} -> {$destMeta['name']}",
                        'created_by' => $userId,
                        'created_at' => $dbNow,
                        'updated_at' => $dbNow,
                        'is_deleted' => 0,
                        'payload' => json_encode(['fields' => [
                            'movementId' => $movOutId,
                            'tenantId' => $userId,
                            'businessId' => $businessId,
                            'outletId' => $sourceMeta['outletId'],
                            'locationType' => $sourceType,
                            'locationId' => $sourceLocationId,
                            'locationName' => $sourceMeta['name'],
                            'sourceLocationType' => $sourceType,
                            'sourceLocationId' => $sourceLocationId,
                            'sourceLocationName' => $sourceMeta['name'],
                            'destinationLocationType' => $destType,
                            'destinationLocationId' => $destLocationId,
                            'destinationLocationName' => $destMeta['name'],
                            'transferNumber' => $transferNumber,
                            'rackId' => $srcRackId,
                            'productId' => $pId ?: $targetVariantId,
                            'variantId' => $targetVariantId,
                            'transactionType' => 'TRANSFER_OUT',
                            'type' => 'TRANSFER_OUT',
                            'qtyBase' => $baseQtyMilli,
                            'quantity' => $baseQtyUnits,
                            'unit' => $unitSymbol,
                            'previousQuantity' => $currSourceMilli,
                            'changedQuantity' => $baseQtyMilli,
                            'newQuantity' => $nextSourceMilli,
                            'balanceAfter' => $nextSourceMilli,
                            'balanceAfterUnits' => $sourceAfterUnits,
                            'reason' => "Dispatched to {$destMeta['name']} ({$transferNumber})",
                            'referenceId' => $transferId,
                            'sourceDocumentId' => $transferId,
                            'userId' => $userId,
                            'performedBy' => $userId,
                            'approvalStatus' => 'POSTED',
                            'createdAt' => $now,
                            'immutable' => true,
                        ]]),
                    ]);

                    // Record TRANSFER_OUT batch movements
                    if (Schema::hasTable('inventory_batch_movements')) {
                        foreach ($allocRes['allocations'] as $alloc) {
                            $bmId = 'BM_TRF_OUT_'.strtoupper(Str::random(20));
                            $allocQtyMilli = $this->unitService->toMilliUnits((float) $alloc['allocated_quantity']);
                            $bmRow = [
                                'id' => $bmId,
                                'document_path' => "inventory_batch_movements/{$bmId}",
                                'business_id' => $businessId,
                                'outlet_id' => $sourceMeta['outletId'],
                                'product_id' => $pId ?: $targetVariantId,
                                'status' => 'POSTED',
                                'created_at' => $dbNow,
                                'updated_at' => $dbNow,
                                'is_deleted' => 0,
                                'payload' => json_encode(['fields' => [
                                    'movementId' => $bmId,
                                    'tenantId' => $userId,
                                    'businessId' => $businessId,
                                    'outletId' => $sourceMeta['outletId'],
                                    'batchId' => $alloc['batch_id'],
                                    'productId' => $pId ?: $targetVariantId,
                                    'variantId' => $targetVariantId,
                                    'movementType' => 'TRANSFER_OUT',
                                    'quantity' => $allocQtyMilli,
                                    'direction' => 'OUT',
                                    'referenceType' => 'STOCK_TRANSFER',
                                    'referenceId' => $transferId,
                                    'referenceLineId' => $lineId,
                                    'locationType' => $sourceType,
                                    'locationId' => $sourceLocationId,
                                    'reason' => "Transfer {$transferNumber} to {$destMeta['name']}",
                                    'createdByUid' => $userId,
                                    'occurredAt' => $now,
                                    'status' => 'POSTED',
                                    'createdAt' => $now,
                                    'updatedAt' => $now,
                                ]]),
                            ];
                            if (Schema::hasColumn('inventory_batch_movements', 'batch_id')) {
                                $bmRow['batch_id'] = $alloc['batch_id'];
                            }
                            if (Schema::hasColumn('inventory_batch_movements', 'reference_type')) {
                                $bmRow['reference_type'] = 'stock_transfer';
                            }
                            if (Schema::hasColumn('inventory_batch_movements', 'reference_id')) {
                                $bmRow['reference_id'] = $transferId;
                            }
                            if (Schema::hasColumn('inventory_batch_movements', 'movement_type')) {
                                $bmRow['movement_type'] = 'TRANSFER_OUT';
                            }
                            if (Schema::hasColumn('inventory_batch_movements', 'quantity_changed')) {
                                $bmRow['quantity_changed'] = -((float) $alloc['allocated_quantity']);
                            }
                            DB::table('inventory_batch_movements')->insert($bmRow);
                        }
                    }

                    $totalQuantityUnits += $baseQtyUnits;
                    $totalCostPaise += $lineCostPaise;

                    $lineItems[] = [
                        'lineId' => $lineId,
                        'productId' => $pId ?: $targetVariantId,
                        'variantId' => $targetVariantId,
                        'productName' => $itemDisplayName,
                        'variantName' => $variantDisplayName,
                        'sku' => $variantInfo['sku'] ?? null,
                        'unitId' => $unitId,
                        'unitSymbol' => $unitSymbol,
                        'quantity' => $displayQty,
                        'conversionFactor' => $convFactor,
                        'baseQuantityMilli' => $baseQtyMilli,
                        'baseQuantityUnits' => $baseQtyUnits,
                        'sourceRackId' => $srcRackId,
                        'destinationRackId' => $dstRackId,
                        'unitCostPaise' => $unitCostPaise,
                        'totalCostPaise' => $lineCostPaise,
                        'sourceBeforeMilli' => $currSourceMilli,
                        'sourceAfterMilli' => $nextSourceMilli,
                        'destinationBeforeMilli' => null,
                        'destinationAfterMilli' => null,
                        'allocatedBatches' => $allocRes['allocations'],
                    ];
                }

                $docOutletId = $destMeta['outletId'] ?? $sourceMeta['outletId'];
                $fields = [
                    'id' => $transferId,
                    'transferId' => $transferId,
                    'transferNumber' => $transferNumber,
                    'tenantId' => $userId,
                    'businessId' => $businessId,
                    'outletId' => $docOutletId,
                    'sourceType' => $sourceType,
                    'sourceLocationId' => $sourceLocationId,
                    'sourceLocationName' => $sourceMeta['name'],
                    'sourceLocationCode' => $sourceMeta['code'],
                    'sourceOutletId' => $sourceMeta['outletId'],
                    'destinationType' => $destType,
                    'destinationLocationId' => $destLocationId,
                    'destinationLocationName' => $destMeta['name'],
                    'destinationLocationCode' => $destMeta['code'],
                    'destinationOutletId' => $destMeta['outletId'],
                    'status' => 'IN_TRANSIT',
                    'itemsCount' => count($lineItems),
                    'totalQuantityUnits' => round($totalQuantityUnits, 3),
                    'totalCostPaise' => $totalCostPaise,
                    'items' => $lineItems,
                    'notes' => ! empty($entry['notes']) ? trim((string) $entry['notes']) : null,
                    'vehicleNumber' => ! empty($entry['vehicleNumber']) ? trim((string) $entry['vehicleNumber']) : null,
                    'driverName' => ! empty($entry['driverName']) ? trim((string) $entry['driverName']) : null,
                    'dispatchedBy' => $userId,
                    'dispatchedByName' => $userName,
                    'dispatchedAt' => $now,
                    'receivedBy' => null,
                    'receivedByName' => null,
                    'receivedAt' => null,
                    'cancelledBy' => null,
                    'cancelledByName' => null,
                    'cancelledAt' => null,
                    'cancelReason' => null,
                    'isDeleted' => false,
                    'createdAt' => $now,
                    'updatedAt' => $now,
                ];

                DB::table('stock_transfers')->insert([
                    'id' => $transferId,
                    'document_path' => "stock_transfers/{$transferId}",
                    'business_id' => $businessId,
                    'outlet_id' => $docOutletId,
                    'tenant_id' => $userId,
                    'transfer_number' => $transferNumber,
                    'source_type' => $sourceType,
                    'source_location_id' => $sourceLocationId,
                    'source_outlet_id' => $sourceMeta['outletId'],
                    'destination_type' => $destType,
                    'destination_location_id' => $destLocationId,
                    'destination_outlet_id' => $destMeta['outletId'],
                    'status' => 'IN_TRANSIT',
                    'is_deleted' => 0,
                    'dispatched_by' => $userId,
                    'dispatched_at' => $dbNow,
                    'created_at' => $dbNow,
                    'updated_at' => $dbNow,
                    'payload' => json_encode([
                        '_documentId' => $transferId,
                        '_documentPath' => "stock_transfers/{$transferId}",
                        'fields' => $fields,
                    ]),
                ]);

                $results[] = $fields;
            }

            return $results;
        });

        $count = count($createdTransfers);
        $message = $count === 1
            ? "Stock transfer {$createdTransfers[0]['transferNumber']} dispatched (In Transit)."
            : "{$count} stock transfer receipts dispatched (In Transit).";

        $firstTransfer = $createdTransfers[0];
        SendFcmNotificationJob::dispatch(
            null,
            null,
            'Stock Transfer Dispatched',
            $count === 1
                ? "Transfer {$firstTransfer['transferNumber']} sent from {$firstTransfer['sourceLocationName']} to {$firstTransfer['destinationLocationName']}."
                : "{$count} stock transfers dispatched and in transit.",
            [
                'target_screen' => 'godowns',
                'type' => 'stock_transfer_dispatched',
                'transfer_id' => (string) ($firstTransfer['transferId'] ?? ''),
                'transfer_number' => (string) ($firstTransfer['transferNumber'] ?? ''),
                'business_id' => (string) $businessId,
            ],
            (string) $businessId
        );

        return ApiResponse::success([
            'transfer' => $createdTransfers[0],
            'transfers' => $createdTransfers,
        ], $message, 201);
    }

    /**
     * Receive an IN_TRANSIT transfer at the destination location, crediting destination stock & batches.
     */
    public function receive(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $userId = (string) $user->id;
        $userName = (string) ($user->name ?: $user->email ?: 'Staff');
        $rackOverrides = $request->input('destinationRackOverrides', []);
        $receiveNotes = $request->input('notes');
        $recLocationType = strtoupper(trim((string) ($request->input('receivedLocationType') ?? $request->input('received_location_type') ?? '')));
        $recLocationId = trim((string) ($request->input('receivedLocationId') ?? $request->input('received_location_id') ?? ''));

        return DB::transaction(function () use ($id, $user, $userId, $userName, $rackOverrides, $receiveNotes, $recLocationType, $recLocationId) {
            $row = DB::table('stock_transfers')
                ->where('id', $id)
                ->where('is_deleted', 0)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                return ApiResponse::error('Stock transfer receipt not found.', 404, null, 'NOT_FOUND');
            }

            $businessId = (string) $row->business_id;
            if ($user && ! $user->canAccessBusiness($businessId)) {
                return ApiResponse::error('Unauthorized access to this stock transfer.', 403, null, 'FORBIDDEN');
            }

            if (strtoupper((string) $row->status) !== 'IN_TRANSIT') {
                return ApiResponse::error("Only IN_TRANSIT transfers can be received (current status: {$row->status}).", 409, null, 'TRANSFER_NOT_IN_TRANSIT');
            }

            $fields = $this->decodeTransferFields($row);
            $destType = (string) $fields['destinationType'];
            $destLocationId = (string) $fields['destinationLocationId'];
            $destOutletId = $fields['destinationOutletId'] ?? ($destType === 'OUTLET' ? $destLocationId : null);
            $destName = (string) ($fields['destinationLocationName'] ?? $destLocationId);
            $destCode = (string) ($fields['destinationLocationCode'] ?? '');

            if ($recLocationType === 'GODOWN' && $recLocationId !== '') {
                if ($destType !== 'OUTLET') {
                    return ApiResponse::error('Only outlet-addressed transfers can be routed to an outlet godown on receipt.', 422, null, 'VALIDATION_FAILED');
                }
                $recMeta = $this->resolveLocationMeta($businessId, 'GODOWN', $recLocationId);
                if (! $recMeta) {
                    return ApiResponse::error('Selected receiving Godown was not found or is inactive.', 404, null, 'DESTINATION_NOT_FOUND');
                }
                if (($recMeta['outletId'] ?? null) !== $destOutletId) {
                    return ApiResponse::error('Selected Godown does not belong to the destination Outlet.', 422, null, 'VALIDATION_FAILED');
                }
                $destType = 'GODOWN';
                $destLocationId = $recMeta['id'];
                $destName = $recMeta['name'];
                $destCode = $recMeta['code'];
                $destOutletId = $recMeta['outletId'];
                $fields['destinationType'] = $destType;
                $fields['destinationLocationId'] = $destLocationId;
                $fields['destinationLocationName'] = $destName;
                $fields['destinationLocationCode'] = $destCode;
                $fields['destinationOutletId'] = $destOutletId;
            }
            $transferNumber = (string) ($fields['transferNumber'] ?? $id);
            $now = now()->toIso8601String();
            $dbNow = now();
            $stockSvc = new InventoryStockService($this->unitService);

            $updatedItems = [];
            foreach (($fields['items'] ?? []) as $item) {
                $pId = (string) ($item['productId'] ?? '');
                $vId = (string) ($item['variantId'] ?? $pId);
                $baseQtyMilli = (int) ($item['baseQuantityMilli'] ?? 0);
                $baseQtyUnits = (float) ($item['baseQuantityUnits'] ?? $this->unitService->fromMilliUnits($baseQtyMilli));
                $lineCostPaise = (int) ($item['totalCostPaise'] ?? 0);
                $unitCostPaise = (int) ($item['unitCostPaise'] ?? 0);
                $unitSymbol = (string) ($item['unitSymbol'] ?? 'pcs');
                $lineId = (string) ($item['lineId'] ?? '');
                $destRackId = is_array($rackOverrides) && isset($rackOverrides[$lineId])
                    ? ($rackOverrides[$lineId] ?: null)
                    : ($item['destinationRackId'] ?? null);

                $meta = $pId !== '' ? $stockSvc->resolveProductMeta($businessId, $pId) : [
                    'behaviour' => InventoryStockService::BEHAVIOUR_SEPARATE_VARIANT,
                    'baseUnitId' => $item['unitId'] ?? 'SYS_UNIT_PIECE',
                ];
                $behaviour = $meta['behaviour'];

                $target = $stockSvc->inspectStockTarget(
                    $businessId,
                    (string) ($destOutletId ?? ''),
                    $pId,
                    $vId,
                    $behaviour,
                    $destType,
                    $destLocationId
                );
                $targetVariantId = $target['canonicalVariantId'] ?: $vId;
                $destRow = $target['canonicalRow'];
                $destBeforeMilli = $target['totalMilli'];
                $destAfterMilli = $destBeforeMilli + $baseQtyMilli;
                $destAfterUnits = $this->unitService->fromMilliUnits($destAfterMilli);
                $destBeforeUnits = $this->unitService->fromMilliUnits($destBeforeMilli);

                if ($destRow) {
                    $oldAvgPaise = $target['weightedAvgCostPaise'] > 0 ? $target['weightedAvgCostPaise'] : $unitCostPaise;
                    $avgPaise = $stockSvc->calculateWeightedAverageCostPaise($destBeforeUnits, $oldAvgPaise, $baseQtyUnits, $lineCostPaise);
                    $dp = json_decode($destRow->payload ?? '{}', true) ?: [];
                    $df = is_array($dp['fields'] ?? null) ? $dp['fields'] : [];
                    $oldVal = (int) ($df['totalValue'] ?? round($destBeforeUnits * $oldAvgPaise));
                    $newVal = $oldVal + $lineCostPaise;

                    $df['productId'] = $pId ?: ($df['productId'] ?? null);
                    $df['variantId'] = $targetVariantId;
                    $df['outletId'] = $destOutletId;
                    $df['locationType'] = $destType;
                    $df['locationId'] = $destLocationId;
                    if ($destRackId !== null) {
                        $df['rackId'] = $destRackId;
                    }
                    $df['inventoryBehaviour'] = $behaviour;
                    $df['quantityOnHand'] = $destAfterMilli;
                    $df['currentStock'] = $destAfterMilli;
                    $df['stockScale'] = 'MILLI';
                    $df['totalValue'] = $newVal;
                    $df['averageCost'] = $avgPaise;
                    $df['avgCostPaise'] = $avgPaise;
                    $df['costPrice'] = $avgPaise;
                    $df['weightedAvgCost'] = $avgPaise;
                    $df['updatedAt'] = $now;
                    $dp['fields'] = $df;

                    $upd = [
                        'updated_at' => $dbNow,
                        'payload' => json_encode($dp),
                    ];
                    if (Schema::hasColumn('stock_balances', 'quantity_on_hand')) {
                        $upd['quantity_on_hand'] = $destAfterUnits;
                    }
                    if (Schema::hasColumn('stock_balances', 'location_type')) {
                        $upd['location_type'] = $destType;
                    }
                    if (Schema::hasColumn('stock_balances', 'location_id')) {
                        $upd['location_id'] = $destLocationId;
                    }
                    if (Schema::hasColumn('stock_balances', 'rack_id') && $destRackId !== null) {
                        $upd['rack_id'] = $destRackId;
                    }
                    DB::table('stock_balances')->where('id', $destRow->id)->update($upd);
                    $stockSvc->consolidateExtraBalanceRows($destRow, $target['allRows'], $now, $dbNow);
                } else {
                    $balId = $stockSvc->buildStockBalanceId(
                        (string) $userId,
                        $businessId,
                        $destType,
                        $destLocationId,
                        $targetVariantId
                    );
                    $df = [
                        'stockBalanceId' => $balId,
                        'tenantId' => $userId,
                        'businessId' => $businessId,
                        'outletId' => $destOutletId,
                        'locationType' => $destType,
                        'locationId' => $destLocationId,
                        'rackId' => $destRackId,
                        'productId' => $pId ?: $targetVariantId,
                        'variantId' => $targetVariantId,
                        'inventoryBehaviour' => $behaviour,
                        'quantityOnHand' => $baseQtyMilli,
                        'currentStock' => $baseQtyMilli,
                        'stockScale' => 'MILLI',
                        'baseUnitId' => $item['unitId'] ?? $meta['baseUnitId'],
                        'totalValue' => $lineCostPaise,
                        'averageCost' => $unitCostPaise,
                        'avgCostPaise' => $unitCostPaise,
                        'costPrice' => $unitCostPaise,
                        'weightedAvgCost' => $unitCostPaise,
                        'createdAt' => $now,
                        'updatedAt' => $now,
                    ];
                    $ins = [
                        'id' => $balId,
                        'document_path' => "stock_balances/{$balId}",
                        'business_id' => $businessId,
                        'outlet_id' => $destOutletId,
                        'status' => 'ACTIVE',
                        'created_at' => $dbNow,
                        'updated_at' => $dbNow,
                        'is_deleted' => 0,
                        'payload' => json_encode(['fields' => $df]),
                    ];
                    if (Schema::hasColumn('stock_balances', 'quantity_on_hand')) {
                        $ins['quantity_on_hand'] = $destAfterUnits;
                    }
                    if (Schema::hasColumn('stock_balances', 'product_id')) {
                        $ins['product_id'] = $pId ?: $targetVariantId;
                    }
                    if (Schema::hasColumn('stock_balances', 'variant_id')) {
                        $ins['variant_id'] = $targetVariantId;
                    }
                    if (Schema::hasColumn('stock_balances', 'inventory_behaviour')) {
                        $ins['inventory_behaviour'] = $behaviour;
                    }
                    if (Schema::hasColumn('stock_balances', 'location_type')) {
                        $ins['location_type'] = $destType;
                    }
                    if (Schema::hasColumn('stock_balances', 'location_id')) {
                        $ins['location_id'] = $destLocationId;
                    }
                    if (Schema::hasColumn('stock_balances', 'rack_id')) {
                        $ins['rack_id'] = $destRackId;
                    }
                    DB::table('stock_balances')->insert($ins);
                }

                // Create destination inventory batch(es)
                $allocatedBatches = is_array($item['allocatedBatches'] ?? null) ? $item['allocatedBatches'] : [];
                if (empty($allocatedBatches)) {
                    $allocatedBatches = [[
                        'allocated_quantity' => $baseQtyUnits,
                        'unit_cost_paise' => $unitCostPaise,
                        'mfg_date' => null,
                        'expiry_date' => null,
                        'mrp' => 0,
                        'selling_price' => 0,
                        'supplier_lot_no' => null,
                    ]];
                }

                if (Schema::hasTable('inventory_batches')) {
                    foreach ($allocatedBatches as $alloc) {
                        $batchQtyUnits = (float) ($alloc['allocated_quantity'] ?? $baseQtyUnits);
                        $batchQtyMilli = $this->unitService->toMilliUnits($batchQtyUnits);
                        if ($batchQtyMilli <= 0) {
                            continue;
                        }
                        $destBatchId = 'BATCH_TRF_'.strtoupper(Str::random(20));
                        $batchNo = 'BAT-TRF-'.strtoupper(Str::random(6));
                        $bCost = (int) ($alloc['unit_cost_paise'] ?? $unitCostPaise);
                        $bData = [
                            'id' => $destBatchId,
                            'document_path' => "inventory_batches/{$destBatchId}",
                            'business_id' => $businessId,
                            'outlet_id' => $destOutletId,
                            'tenant_id' => $userId,
                            'product_id' => $pId ?: $targetVariantId,
                            'status' => 'AVAILABLE',
                            'created_at' => $dbNow,
                            'updated_at' => $dbNow,
                            'is_deleted' => 0,
                            'payload' => json_encode(['fields' => [
                                'batchId' => $destBatchId,
                                'tenantId' => $userId,
                                'businessId' => $businessId,
                                'outletId' => $destOutletId,
                                'transferId' => $id,
                                'transferNumber' => $transferNumber,
                                'productId' => $pId ?: $targetVariantId,
                                'variantId' => $targetVariantId,
                                'internalBatchNo' => $batchNo,
                                'batchNumber' => $batchNo,
                                'supplierLotNo' => $alloc['supplier_lot_no'] ?? null,
                                'receivedQty' => $batchQtyMilli,
                                'availableQty' => $batchQtyMilli,
                                'originalQuantity' => $batchQtyUnits,
                                'availableQuantity' => $batchQtyUnits,
                                'purchaseRate' => $bCost,
                                'effectiveBaseUnitCost' => $bCost,
                                'mrp' => (int) ($alloc['mrp'] ?? 0),
                                'sellingPrice' => (int) ($alloc['selling_price'] ?? 0),
                                'manufacturingDate' => $alloc['mfg_date'] ?? null,
                                'mfgDate' => $alloc['mfg_date'] ?? null,
                                'expiryDate' => $alloc['expiry_date'] ?? null,
                                'storageType' => $destType,
                                'storageLocationId' => $destLocationId,
                                'rackId' => $destRackId,
                                'receivedDate' => $now,
                                'status' => 'AVAILABLE',
                                'isDeleted' => false,
                                'createdAt' => $now,
                                'updatedAt' => $now,
                            ]]),
                        ];
                        if (Schema::hasColumn('inventory_batches', 'variant_id')) {
                            $bData['variant_id'] = $targetVariantId;
                        }
                        if (Schema::hasColumn('inventory_batches', 'batch_number')) {
                            $bData['batch_number'] = $batchNo;
                        }
                        if (Schema::hasColumn('inventory_batches', 'cost_per_base_unit')) {
                            $bData['cost_per_base_unit'] = $bCost;
                        }
                        if (Schema::hasColumn('inventory_batches', 'initial_quantity')) {
                            $bData['initial_quantity'] = $batchQtyUnits;
                        }
                        if (Schema::hasColumn('inventory_batches', 'remaining_quantity')) {
                            $bData['remaining_quantity'] = $batchQtyUnits;
                        }
                        if (Schema::hasColumn('inventory_batches', 'mfg_date')) {
                            $bData['mfg_date'] = $alloc['mfg_date'] ?? null;
                        }
                        if (Schema::hasColumn('inventory_batches', 'expiry_date')) {
                            $bData['expiry_date'] = $alloc['expiry_date'] ?? null;
                        }
                        if (Schema::hasColumn('inventory_batches', 'storage_type')) {
                            $bData['storage_type'] = $destType;
                        }
                        if (Schema::hasColumn('inventory_batches', 'storage_location_id')) {
                            $bData['storage_location_id'] = $destLocationId;
                        }
                        if (Schema::hasColumn('inventory_batches', 'rack_id')) {
                            $bData['rack_id'] = $destRackId;
                        }
                        DB::table('inventory_batches')->insert($bData);

                        if (Schema::hasTable('inventory_batch_movements')) {
                            $bmId = 'BM_TRF_IN_'.strtoupper(Str::random(20));
                            $bmRow = [
                                'id' => $bmId,
                                'document_path' => "inventory_batch_movements/{$bmId}",
                                'business_id' => $businessId,
                                'outlet_id' => $destOutletId,
                                'product_id' => $pId ?: $targetVariantId,
                                'status' => 'POSTED',
                                'created_at' => $dbNow,
                                'updated_at' => $dbNow,
                                'is_deleted' => 0,
                                'payload' => json_encode(['fields' => [
                                    'movementId' => $bmId,
                                    'tenantId' => $userId,
                                    'businessId' => $businessId,
                                    'outletId' => $destOutletId,
                                    'batchId' => $destBatchId,
                                    'productId' => $pId ?: $targetVariantId,
                                    'variantId' => $targetVariantId,
                                    'movementType' => 'TRANSFER_IN',
                                    'quantity' => $batchQtyMilli,
                                    'direction' => 'IN',
                                    'referenceType' => 'STOCK_TRANSFER',
                                    'referenceId' => $id,
                                    'referenceLineId' => $lineId,
                                    'locationType' => $destType,
                                    'locationId' => $destLocationId,
                                    'reason' => "Received {$transferNumber} from {$fields['sourceLocationName']}",
                                    'createdByUid' => $userId,
                                    'occurredAt' => $now,
                                    'status' => 'POSTED',
                                    'createdAt' => $now,
                                    'updatedAt' => $now,
                                ]]),
                            ];
                            if (Schema::hasColumn('inventory_batch_movements', 'batch_id')) {
                                $bmRow['batch_id'] = $destBatchId;
                            }
                            if (Schema::hasColumn('inventory_batch_movements', 'reference_type')) {
                                $bmRow['reference_type'] = 'stock_transfer';
                            }
                            if (Schema::hasColumn('inventory_batch_movements', 'reference_id')) {
                                $bmRow['reference_id'] = $id;
                            }
                            if (Schema::hasColumn('inventory_batch_movements', 'movement_type')) {
                                $bmRow['movement_type'] = 'TRANSFER_IN';
                            }
                            if (Schema::hasColumn('inventory_batch_movements', 'quantity_changed')) {
                                $bmRow['quantity_changed'] = $batchQtyUnits;
                            }
                            DB::table('inventory_batch_movements')->insert($bmRow);
                        }
                    }
                }

                // Record TRANSFER_IN stock movement
                $movInId = 'STM-'.strtoupper(Str::random(24));
                DB::table('stock_movements')->insert([
                    'id' => $movInId,
                    'document_path' => "stock_movements/{$movInId}",
                    'business_id' => $businessId,
                    'outlet_id' => $destOutletId,
                    'product_id' => $pId ?: $targetVariantId,
                    'variant_id' => $targetVariantId,
                    'type' => 'transfer_in',
                    'qty_change' => $baseQtyUnits,
                    'balance_after' => $destAfterUnits,
                    'reference_type' => 'stock_transfer',
                    'reference_id' => $id,
                    'condition' => 'good',
                    'note' => "Received {$transferNumber} from {$fields['sourceLocationName']} into {$destName}",
                    'created_by' => $userId,
                    'created_at' => $dbNow,
                    'updated_at' => $dbNow,
                    'is_deleted' => 0,
                    'payload' => json_encode(['fields' => [
                        'movementId' => $movInId,
                        'tenantId' => $userId,
                        'businessId' => $businessId,
                        'outletId' => $destOutletId,
                        'locationType' => $destType,
                        'locationId' => $destLocationId,
                        'locationName' => $destName,
                        'sourceLocationType' => $fields['sourceType'] ?? null,
                        'sourceLocationId' => $fields['sourceLocationId'] ?? null,
                        'sourceLocationName' => $fields['sourceLocationName'] ?? '',
                        'destinationLocationType' => $destType,
                        'destinationLocationId' => $destLocationId,
                        'destinationLocationName' => $destName,
                        'transferNumber' => $transferNumber,
                        'rackId' => $destRackId,
                        'productId' => $pId ?: $targetVariantId,
                        'variantId' => $targetVariantId,
                        'transactionType' => 'TRANSFER_IN',
                        'type' => 'TRANSFER_IN',
                        'qtyBase' => $baseQtyMilli,
                        'quantity' => $baseQtyUnits,
                        'unit' => $unitSymbol,
                        'previousQuantity' => $destBeforeMilli,
                        'changedQuantity' => $baseQtyMilli,
                        'newQuantity' => $destAfterMilli,
                        'balanceAfter' => $destAfterMilli,
                        'balanceAfterUnits' => $destAfterUnits,
                        'reason' => "Received from {$fields['sourceLocationName']} ({$transferNumber})",
                        'referenceId' => $id,
                        'sourceDocumentId' => $id,
                        'userId' => $userId,
                        'performedBy' => $userId,
                        'approvalStatus' => 'POSTED',
                        'createdAt' => $now,
                        'immutable' => true,
                    ]]),
                ]);

                // Ensure outlet_products placement when destination is an Outlet or Outlet-scoped Godown
                if ($destOutletId !== null && $destOutletId !== '' && $pId !== '') {
                    $this->ensureOutletProductPlacement($businessId, $destOutletId, $pId, $targetVariantId, $now, $dbNow);
                }

                $item['destinationRackId'] = $destRackId;
                $item['destinationBeforeMilli'] = $destBeforeMilli;
                $item['destinationAfterMilli'] = $destAfterMilli;
                $updatedItems[] = $item;
            }

            $fields['status'] = 'RECEIVED';
            $fields['items'] = $updatedItems;
            $fields['receivedBy'] = $userId;
            $fields['receivedByName'] = $userName;
            $fields['receivedAt'] = $now;
            if (! empty($receiveNotes)) {
                $fields['receiveNotes'] = trim((string) $receiveNotes);
            }
            $fields['updatedAt'] = $now;

            $trfUpdate = [
                'status' => 'RECEIVED',
                'received_by' => $userId,
                'received_at' => $dbNow,
                'updated_at' => $dbNow,
                'payload' => json_encode([
                    '_documentId' => $id,
                    '_documentPath' => "stock_transfers/{$id}",
                    'fields' => $fields,
                ]),
            ];
            if (Schema::hasColumn('stock_transfers', 'destination_type')) {
                $trfUpdate['destination_type'] = $destType;
            }
            if (Schema::hasColumn('stock_transfers', 'destination_location_id')) {
                $trfUpdate['destination_location_id'] = $destLocationId;
            }
            DB::table('stock_transfers')->where('id', $id)->update($trfUpdate);

            SendFcmNotificationJob::dispatch(
                null,
                null,
                'Stock Transfer Received',
                "Transfer {$transferNumber} received into {$destName} by {$userName}.",
                [
                    'target_screen' => 'godowns',
                    'type' => 'stock_transfer_received',
                    'transfer_id' => (string) $id,
                    'transfer_number' => $transferNumber,
                    'business_id' => (string) $businessId,
                ],
                (string) $businessId
            );

            return ApiResponse::success([
                'transfer' => $fields,
            ], "Transfer {$transferNumber} received into {$destName}.");
        });
    }

    /**
     * Cancel an IN_TRANSIT transfer and restore deducted source stock and batches.
     */
    public function cancel(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $userId = (string) $user->id;
        $userName = (string) ($user->name ?: $user->email ?: 'Staff');
        $reason = trim((string) ($request->input('reason') ?? 'Cancelled before receipt'));

        return DB::transaction(function () use ($id, $user, $userId, $userName, $reason) {
            $row = DB::table('stock_transfers')
                ->where('id', $id)
                ->where('is_deleted', 0)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                return ApiResponse::error('Stock transfer receipt not found.', 404, null, 'NOT_FOUND');
            }

            $businessId = (string) $row->business_id;
            if ($user && ! $user->canAccessBusiness($businessId)) {
                return ApiResponse::error('Unauthorized access to this stock transfer.', 403, null, 'FORBIDDEN');
            }

            if (strtoupper((string) $row->status) !== 'IN_TRANSIT') {
                return ApiResponse::error("Only IN_TRANSIT transfers can be cancelled (current status: {$row->status}).", 409, null, 'TRANSFER_NOT_IN_TRANSIT');
            }

            $fields = $this->decodeTransferFields($row);
            $sourceType = (string) $fields['sourceType'];
            $sourceLocationId = (string) $fields['sourceLocationId'];
            $sourceOutletId = $fields['sourceOutletId'] ?? ($sourceType === 'OUTLET' ? $sourceLocationId : null);
            $transferNumber = (string) ($fields['transferNumber'] ?? $id);
            $now = now()->toIso8601String();
            $dbNow = now();
            $stockSvc = new InventoryStockService($this->unitService);

            foreach (($fields['items'] ?? []) as $item) {
                $pId = (string) ($item['productId'] ?? '');
                $vId = (string) ($item['variantId'] ?? $pId);
                $baseQtyMilli = (int) ($item['baseQuantityMilli'] ?? 0);
                $baseQtyUnits = (float) ($item['baseQuantityUnits'] ?? $this->unitService->fromMilliUnits($baseQtyMilli));
                $lineCostPaise = (int) ($item['totalCostPaise'] ?? 0);
                $unitSymbol = (string) ($item['unitSymbol'] ?? 'pcs');

                foreach (($item['allocatedBatches'] ?? []) as $alloc) {
                    if (! empty($alloc['batch_id']) && ! empty($alloc['allocated_quantity'])) {
                        $stockSvc->restoreBatchStock((string) $alloc['batch_id'], (float) $alloc['allocated_quantity']);
                    }
                }

                $meta = $pId !== '' ? $stockSvc->resolveProductMeta($businessId, $pId) : [
                    'behaviour' => InventoryStockService::BEHAVIOUR_SEPARATE_VARIANT,
                    'baseUnitId' => $item['unitId'] ?? 'SYS_UNIT_PIECE',
                ];
                $target = $stockSvc->inspectStockTarget(
                    $businessId,
                    (string) ($sourceOutletId ?? ''),
                    $pId,
                    $vId,
                    $meta['behaviour'],
                    $sourceType,
                    $sourceLocationId
                );
                $sourceRow = $target['canonicalRow'];
                $currMilli = $target['totalMilli'];
                $restoredMilli = $currMilli + $baseQtyMilli;
                $restoredUnits = $this->unitService->fromMilliUnits($restoredMilli);

                if ($sourceRow) {
                    $sp = json_decode($sourceRow->payload ?? '{}', true) ?: [];
                    $sf = is_array($sp['fields'] ?? null) ? $sp['fields'] : [];
                    $sf['quantityOnHand'] = $restoredMilli;
                    $sf['currentStock'] = $restoredMilli;
                    $sf['totalValue'] = ((int) ($sf['totalValue'] ?? 0)) + $lineCostPaise;
                    $sf['updatedAt'] = $now;
                    $sp['fields'] = $sf;

                    $upd = ['updated_at' => $dbNow, 'payload' => json_encode($sp)];
                    if (Schema::hasColumn('stock_balances', 'quantity_on_hand')) {
                        $upd['quantity_on_hand'] = $restoredUnits;
                    }
                    DB::table('stock_balances')->where('id', $sourceRow->id)->update($upd);
                }

                $movRevId = 'STM-'.strtoupper(Str::random(24));
                DB::table('stock_movements')->insert([
                    'id' => $movRevId,
                    'document_path' => "stock_movements/{$movRevId}",
                    'business_id' => $businessId,
                    'outlet_id' => $sourceOutletId,
                    'product_id' => $pId ?: $vId,
                    'variant_id' => $target['canonicalVariantId'] ?: $vId,
                    'type' => 'transfer_cancel_in',
                    'qty_change' => $baseQtyUnits,
                    'balance_after' => $restoredUnits,
                    'reference_type' => 'stock_transfer',
                    'reference_id' => $id,
                    'condition' => 'good',
                    'note' => "Transfer {$transferNumber} cancelled: {$reason}",
                    'created_by' => $userId,
                    'created_at' => $dbNow,
                    'updated_at' => $dbNow,
                    'is_deleted' => 0,
                    'payload' => json_encode(['fields' => [
                        'movementId' => $movRevId,
                        'tenantId' => $userId,
                        'businessId' => $businessId,
                        'outletId' => $sourceOutletId,
                        'locationType' => $sourceType,
                        'locationId' => $sourceLocationId,
                        'locationName' => $fields['sourceLocationName'] ?? '',
                        'sourceLocationType' => $fields['destinationType'] ?? null,
                        'sourceLocationId' => $fields['destinationLocationId'] ?? null,
                        'sourceLocationName' => $fields['destinationLocationName'] ?? '',
                        'destinationLocationType' => $sourceType,
                        'destinationLocationId' => $sourceLocationId,
                        'destinationLocationName' => $fields['sourceLocationName'] ?? '',
                        'transferNumber' => $transferNumber,
                        'productId' => $pId ?: $vId,
                        'variantId' => $target['canonicalVariantId'] ?: $vId,
                        'transactionType' => 'ADJUSTMENT_IN',
                        'type' => 'TRANSFER_CANCEL_IN',
                        'qtyBase' => $baseQtyMilli,
                        'quantity' => $baseQtyUnits,
                        'unit' => $unitSymbol,
                        'previousQuantity' => $currMilli,
                        'changedQuantity' => $baseQtyMilli,
                        'newQuantity' => $restoredMilli,
                        'balanceAfter' => $restoredMilli,
                        'balanceAfterUnits' => $restoredUnits,
                        'reason' => "Cancelled transfer {$transferNumber}: {$reason}",
                        'referenceId' => $id,
                        'sourceDocumentId' => $id,
                        'userId' => $userId,
                        'performedBy' => $userId,
                        'approvalStatus' => 'POSTED',
                        'createdAt' => $now,
                        'immutable' => true,
                    ]]),
                ]);
            }

            $fields['status'] = 'CANCELLED';
            $fields['cancelledBy'] = $userId;
            $fields['cancelledByName'] = $userName;
            $fields['cancelledAt'] = $now;
            $fields['cancelReason'] = $reason;
            $fields['updatedAt'] = $now;

            DB::table('stock_transfers')->where('id', $id)->update([
                'status' => 'CANCELLED',
                'cancelled_by' => $userId,
                'cancelled_at' => $dbNow,
                'updated_at' => $dbNow,
                'payload' => json_encode([
                    '_documentId' => $id,
                    '_documentPath' => "stock_transfers/{$id}",
                    'fields' => $fields,
                ]),
            ]);

            SendFcmNotificationJob::dispatch(
                null,
                null,
                'Stock Transfer Cancelled',
                "Transfer {$transferNumber} was cancelled by {$userName}. Reason: {$reason}.",
                [
                    'target_screen' => 'godowns',
                    'type' => 'stock_transfer_cancelled',
                    'transfer_id' => (string) $id,
                    'transfer_number' => $transferNumber,
                    'business_id' => (string) $businessId,
                ],
                (string) $businessId
            );

            return ApiResponse::success([
                'transfer' => $fields,
            ], "Transfer {$transferNumber} cancelled and source stock restored.");
        });
    }

    private function decodeTransferFields(object $row): array
    {
        $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : $payload;

        return array_merge($fields, [
            'transferId' => (string) ($fields['transferId'] ?? $row->id),
            'id' => (string) $row->id,
            'businessId' => (string) ($row->business_id ?? $fields['businessId'] ?? ''),
            'transferNumber' => (string) ($fields['transferNumber'] ?? $row->transfer_number ?? $row->id),
            'sourceType' => (string) ($fields['sourceType'] ?? $row->source_type ?? 'GODOWN'),
            'sourceLocationId' => (string) ($fields['sourceLocationId'] ?? $row->source_location_id ?? ''),
            'sourceOutletId' => $fields['sourceOutletId'] ?? $row->source_outlet_id,
            'destinationType' => (string) ($fields['destinationType'] ?? $row->destination_type ?? 'OUTLET'),
            'destinationLocationId' => (string) ($fields['destinationLocationId'] ?? $row->destination_location_id ?? ''),
            'destinationOutletId' => $fields['destinationOutletId'] ?? $row->destination_outlet_id,
            'status' => strtoupper((string) ($row->status ?? $fields['status'] ?? 'IN_TRANSIT')),
            'createdAt' => $fields['createdAt'] ?? $row->created_at,
            'updatedAt' => $fields['updatedAt'] ?? $row->updated_at,
        ]);
    }

    /**
     * @return ?array{id:string,type:string,name:string,code:string,outletId:?string}
     */
    private function resolveLocationMeta(string $businessId, string $locationType, string $locationId): ?array
    {
        if ($locationType === 'GODOWN') {
            $row = DB::table('storage_locations')
                ->where('id', $locationId)
                ->where('business_id', $businessId)
                ->where('is_deleted', 0)
                ->first();
            if (! $row || strtoupper((string) ($row->status ?? 'ACTIVE')) === 'INACTIVE') {
                return null;
            }
            $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
            $fields = $payload['fields'] ?? $payload;
            $type = strtoupper((string) ($fields['type'] ?? 'GODOWN'));
            if ($type !== 'GODOWN') {
                return null;
            }
            $outletId = $row->outlet_id ?: ($fields['outletId'] ?? null);
            $scope = strtoupper((string) ($fields['godownScope'] ?? ($outletId ? 'OUTLET' : 'CENTRAL')));
            if ($scope === 'CENTRAL') {
                $outletId = null;
            }

            return [
                'id' => (string) $row->id,
                'type' => 'GODOWN',
                'name' => (string) ($fields['name'] ?? $fields['godownName'] ?? 'Godown'),
                'code' => (string) ($fields['code'] ?? $fields['godownCode'] ?? ''),
                'outletId' => $outletId ? (string) $outletId : null,
            ];
        }

        if ($locationType === 'OUTLET') {
            $row = DB::table('outlets')
                ->where('id', $locationId)
                ->where('business_id', $businessId)
                ->where('is_deleted', 0)
                ->first();
            if (! $row || strtoupper((string) ($row->status ?? 'ACTIVE')) === 'INACTIVE') {
                return null;
            }
            $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
            $fields = $payload['fields'] ?? $payload;
            if (array_key_exists('isActive', $fields) && $fields['isActive'] === false) {
                return null;
            }

            return [
                'id' => (string) $row->id,
                'type' => 'OUTLET',
                'name' => (string) ($fields['outletName'] ?? $fields['name'] ?? $row->name ?? 'Outlet'),
                'code' => (string) ($fields['outletCode'] ?? $fields['code'] ?? $row->code ?? ''),
                'outletId' => (string) $row->id,
            ];
        }

        return null;
    }

    /**
     * @return array{variantName:string,sku:?string}
     */
    private function resolveVariantSnapshot(string $businessId, string $variantId): array
    {
        if (! Schema::hasTable('product_variants')) {
            return ['variantName' => '', 'sku' => null];
        }
        $vRow = DB::table('product_variants')
            ->where('business_id', $businessId)
            ->where('is_deleted', 0)
            ->where(function ($q) use ($variantId) {
                $q->where('id', $variantId)
                    ->orWhere('payload->fields->variantId', $variantId);
            })
            ->first();
        if (! $vRow) {
            return ['variantName' => '', 'sku' => null];
        }
        $vp = json_decode((string) ($vRow->payload ?? ''), true) ?: [];
        $vf = is_array($vp['fields'] ?? null) ? $vp['fields'] : [];

        return [
            'variantName' => (string) ($vf['variantName'] ?? $vf['name'] ?? ''),
            'sku' => isset($vf['sku']) ? (string) $vf['sku'] : null,
        ];
    }

    private function nextTransferNumber(string $businessId, string $userId, string $nowIso, $dbNow): string
    {
        if (! Schema::hasTable('document_sequences')) {
            $count = DB::table('stock_transfers')->where('business_id', $businessId)->count() + 1;
            return 'TRF-'.str_pad((string) $count, 6, '0', STR_PAD_LEFT);
        }

        $seqId = "{$businessId}_STOCK_TRANSFER";
        DB::table('document_sequences')->insertOrIgnore([
            'id' => $seqId,
            'document_path' => "document_sequences/{$seqId}",
            'business_id' => $businessId,
            'outlet_id' => null,
            'status' => 'ACTIVE',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => [
                'tenantId' => $userId,
                'businessId' => $businessId,
                'sequenceType' => 'STOCK_TRANSFER',
                'prefix' => 'TRF',
                'padding' => 6,
                'nextNumber' => 1,
                'createdAt' => $nowIso,
                'updatedAt' => $nowIso,
            ]]),
        ]);

        $seq = DB::table('document_sequences')->where('id', $seqId)->lockForUpdate()->first();
        $sp = json_decode((string) ($seq->payload ?? ''), true) ?: [];
        $sf = $sp['fields'] ?? $sp;
        $next = max(1, (int) ($sf['nextNumber'] ?? 1));
        $sf['nextNumber'] = $next + 1;
        $sf['updatedAt'] = $nowIso;
        $sp['fields'] = $sf;

        DB::table('document_sequences')->where('id', $seqId)->update([
            'updated_at' => $dbNow,
            'payload' => json_encode($sp),
        ]);

        return 'TRF-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private function ensureOutletProductPlacement(
        string $businessId,
        string $outletId,
        string $productId,
        string $variantId,
        string $nowIso,
        $dbNow
    ): void {
        if (! Schema::hasTable('outlet_products')) {
            return;
        }
        $existing = DB::table('outlet_products')
            ->where('business_id', $businessId)
            ->where('outlet_id', $outletId)
            ->where('is_deleted', 0)
            ->where('payload->fields->productId', $productId)
            ->first();

        if ($existing) {
            $opPayload = json_decode((string) ($existing->payload ?? ''), true) ?: [];
            $opFields = $opPayload['fields'] ?? [];
            $vIds = is_array($opFields['variantIds'] ?? null) ? $opFields['variantIds'] : [];
            $changed = false;
            if (! empty($variantId) && ! str_starts_with($variantId, 'UNIFIED_') && ! empty($vIds) && ! in_array($variantId, $vIds, true)) {
                $vIds[] = $variantId;
                $opFields['variantIds'] = $vIds;
                $changed = true;
            }
            if (($opFields['status'] ?? 'ACTIVE') !== 'ACTIVE' || ($opFields['isActive'] ?? true) === false) {
                $opFields['status'] = 'ACTIVE';
                $opFields['isActive'] = true;
                $changed = true;
            }
            if ($changed) {
                $opFields['updatedAt'] = $nowIso;
                $opPayload['fields'] = $opFields;
                DB::table('outlet_products')->where('id', $existing->id)->update([
                    'status' => 'ACTIVE',
                    'updated_at' => $dbNow,
                    'payload' => json_encode($opPayload),
                ]);
            }

            return;
        }

        $opId = "OP-{$productId}-{$outletId}";
        $opFields = [
            'outletProductId' => $opId,
            'businessId' => $businessId,
            'outletId' => $outletId,
            'productId' => $productId,
            'variantIds' => (! empty($variantId) && ! str_starts_with($variantId, 'UNIFIED_')) ? [$variantId] : null,
            'status' => 'ACTIVE',
            'isActive' => true,
            'placementSource' => 'STOCK_TRANSFER',
            'createdAt' => $nowIso,
            'updatedAt' => $nowIso,
        ];
        $opIns = [
            'id' => $opId,
            'document_path' => "outlet_products/{$opId}",
            'business_id' => $businessId,
            'outlet_id' => $outletId,
            'status' => 'ACTIVE',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
            'is_deleted' => 0,
            'payload' => json_encode(['fields' => $opFields]),
        ];
        if (Schema::hasColumn('outlet_products', 'product_id')) {
            $opIns['product_id'] = $productId;
        }
        DB::table('outlet_products')->insert($opIns);
    }
}
