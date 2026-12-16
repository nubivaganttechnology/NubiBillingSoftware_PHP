<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\BusinessController;
use App\Models\LedgerEntry;
use App\Models\ReturnAudit;
use App\Models\ReturnItem;
use App\Models\ReturnModel;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReturnService
{
    /**
     * Create a new sales or purchase return inside a database transaction.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function createReturn(array $data, User $user): ReturnModel
    {
        // 1. Idempotency Check
        $idempotencyKey = $data['idempotency_key'] ?? null;
        if (! empty($idempotencyKey)) {
            $existing = ReturnModel::with(['items', 'reason', 'stockMovements', 'ledgerEntries'])
                ->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($data, $user, $idempotencyKey) {
            $now = Carbon::now();
            $nowStr = $now->toIso8601String();
            $dbNow = $now->toDateTimeString();

            $businessId = $data['business_id'] ?? $user->defaultBusinessId() ?? 'default_business';
            if (! $user->canAccessBusiness((string) $businessId)) {
                throw ValidationException::withMessages([
                    'business_id' => ['Unauthorized access to the specified business.'],
                ]);
            }
            $outletId = $data['outlet_id'] ?? null;
            if (! empty($outletId) && DB::getSchemaBuilder()->hasTable('outlets')) {
                $outletOk = DB::table('outlets')
                    ->where('id', $outletId)
                    ->where('business_id', $businessId)
                    ->where('is_deleted', 0)
                    ->exists();
                if (! $outletOk) {
                    throw ValidationException::withMessages([
                        'outlet_id' => ['The selected outlet does not belong to the authorized business.'],
                    ]);
                }
            }
            $type = $data['type']; // 'sale_return' or 'purchase_return'
            $itemsData = $data['items'] ?? [];

            if (empty($itemsData)) {
                throw ValidationException::withMessages(['items' => 'A return must contain at least one item.']);
            }

            // Verify original bill & party belong to the authorized business
            $originalBillId = $data['original_bill_id'] ?? null;
            if (! empty($originalBillId)) {
                $billTable = $type === 'sale_return' ? 'invoices' : 'purchase_bills';
                if (DB::getSchemaBuilder()->hasTable($billTable)) {
                    $billRow = DB::table($billTable)->where('id', $originalBillId)->first();
                    if (! $billRow || (string) ($billRow->business_id ?? '') !== (string) $businessId) {
                        throw ValidationException::withMessages([
                            'original_bill_id' => ['The referenced bill does not belong to the authorized business.'],
                        ]);
                    }
                }
            }

            $partyId = trim((string) ($data['party_id'] ?? ''));
            if ($partyId !== '' && $partyId !== 'walk_in') {
                if ($type === 'sale_return' && DB::getSchemaBuilder()->hasTable('customers')) {
                    $cust = DB::table('customers')->where('id', $partyId)->where('is_deleted', 0)->first();
                    if ($cust && (string) ($cust->business_id ?? '') !== (string) $businessId) {
                        throw ValidationException::withMessages([
                            'party_id' => ['The referenced customer does not belong to the authorized business.'],
                        ]);
                    }
                } elseif ($type === 'purchase_return' && DB::getSchemaBuilder()->hasTable('suppliers')) {
                    $sup = DB::table('suppliers')->where('id', $partyId)->where('is_deleted', 0)->first();
                    if ($sup) {
                        $supBelongs = ((string) ($sup->business_id ?? '') === (string) $businessId)
                            || (DB::getSchemaBuilder()->hasTable('supplier_businesses') && DB::table('supplier_businesses')
                                ->where('business_id', $businessId)
                                ->where('is_deleted', 0)
                                ->where(function ($q) use ($partyId, $businessId) {
                                    $q->where('id', "{$partyId}_{$businessId}")
                                        ->orWhere('id', 'LIKE', "{$partyId}_%");
                                })
                                ->exists());
                        if (! $supBelongs) {
                            throw ValidationException::withMessages([
                                'party_id' => ['The referenced supplier does not belong to the authorized business.'],
                            ]);
                        }
                    }
                }
            }

            // 2. Validate Over-Return Rejection against original bill items
            $this->validateReturnableQuantities($type, $itemsData, $originalBillId, (string) $businessId);

            // 3. Sequential Return Number Generation
            $returnNo = $this->generateReturnNumber($user->id, $businessId, $type);

            // 4. Calculate Tax & Totals
            $partyStateCode = $data['party_state_code'] ?? null;
            $businessStateCode = $data['business_state_code'] ?? null;
            $isInterState = (! empty($partyStateCode) && ! empty($businessStateCode) && $partyStateCode !== $businessStateCode);

            $subtotal = 0.00;
            $cgstTotal = 0.00;
            $sgstTotal = 0.00;
            $igstTotal = 0.00;
            $taxTotal = 0.00;
            $grandTotal = 0.00;

            $calculatedItems = [];
            foreach ($itemsData as $item) {
                $qty = (float) ($item['qty_returned'] ?? 0);
                $unitPrice = (float) ($item['unit_price'] ?? 0);
                $discount = (float) ($item['discount_amount'] ?? 0);
                $taxRate = (float) ($item['tax_rate'] ?? 0);
                $condition = $item['condition'] ?? 'resalable';
                // If condition is damaged or expired, restock is false by default unless explicitly specified
                $restock = isset($item['restock']) ? (bool) $item['restock'] : ($condition === 'resalable');

                $taxableAmount = round(max(0, ($qty * $unitPrice) - $discount), 2);

                if ($isInterState) {
                    $cgst = 0.00;
                    $sgst = 0.00;
                    $igst = round($taxableAmount * ($taxRate / 100), 2);
                } else {
                    $cgst = round($taxableAmount * (($taxRate / 2) / 100), 2);
                    $sgst = round($taxableAmount * (($taxRate / 2) / 100), 2);
                    $igst = 0.00;
                }

                $taxAmount = $cgst + $sgst + $igst;
                $lineTotal = $taxableAmount + $taxAmount;

                $subtotal += $taxableAmount;
                $cgstTotal += $cgst;
                $sgstTotal += $sgst;
                $igstTotal += $igst;
                $taxTotal += $taxAmount;
                $grandTotal += $lineTotal;

                $resolvedProductName = trim((string) ($item['product_name'] ?? ''));
                $vIdCheck = ! empty($item['variant_id']) ? (string) $item['variant_id'] : null;
                if ($vIdCheck && str_starts_with($vIdCheck, 'VAR-') && DB::getSchemaBuilder()->hasTable('product_variants')) {
                    $variantRow = DB::table('product_variants')->where('id', $vIdCheck)->first();
                    if ($variantRow && isset($variantRow->business_id) && (string) $variantRow->business_id !== (string) $businessId) {
                        throw ValidationException::withMessages([
                            'items' => ['Referenced product variant does not belong to the authorized business.'],
                        ]);
                    }
                }
                if (! empty($item['product_id']) && DB::getSchemaBuilder()->hasTable('products')) {
                    $prodCheck = DB::table('products')->where('id', $item['product_id'])->first();
                    if ($prodCheck && isset($prodCheck->business_id) && (string) $prodCheck->business_id !== (string) $businessId) {
                        throw ValidationException::withMessages([
                            'items' => ['Referenced product does not belong to the authorized business.'],
                        ]);
                    }
                }
                if ($resolvedProductName === '' || strcasecmp($resolvedProductName, 'Item') === 0) {
                    $vId = $item['variant_id'] ?? $item['product_id'] ?? null;
                    if ($vId && str_starts_with($vId, 'VAR-')) {
                        $variant = DB::table('product_variants')
                            ->where('id', $vId)
                            ->where('business_id', $businessId)
                            ->first();
                        if ($variant) {
                            $vp = json_decode((string) $variant->payload, true) ?: [];
                            $vf = $vp['fields'] ?? [];
                            $pName = $vf['productName'] ?? $vf['name'] ?? null;
                            $vName = $vf['variantName'] ?? $vf['displayName'] ?? null;
                            if ($pName) {
                                $resolvedProductName = $pName.($vName && $vName !== $pName ? " • {$vName}" : '');
                            }
                        }
                    }
                    if (($resolvedProductName === '' || strcasecmp($resolvedProductName, 'Item') === 0) && ! empty($item['product_id'])) {
                        $prod = DB::table('products')
                            ->where('id', $item['product_id'])
                            ->where('business_id', $businessId)
                            ->first();
                        if ($prod) {
                            $pp = json_decode((string) $prod->payload, true) ?: [];
                            $pf = $pp['fields'] ?? [];
                            if (! empty($pf['name']) || ! empty($pf['productName'])) {
                                $resolvedProductName = (string) ($pf['name'] ?? $pf['productName']);
                            }
                        }
                    }
                }
                if ($resolvedProductName === '') {
                    $resolvedProductName = 'Item';
                }

                $origUnit = ! empty($item['unit']) ? (string) $item['unit'] : null;
                $convFactor = (float) ($item['conversion_factor'] ?? 1.0);
                if (! empty($item['original_bill_item_id'])) {
                    $origTable = ($type === 'sale_return') ? 'invoice_items' : 'purchase_bill_items';
                    if (DB::getSchemaBuilder()->hasTable($origTable)) {
                        $origRow = DB::table($origTable)
                            ->where('id', $item['original_bill_item_id'])
                            ->where('business_id', $businessId)
                            ->first();
                        if ($origRow) {
                            $origP = json_decode((string) ($origRow->payload ?? '{}'), true) ?: [];
                            $origF = $origP['fields'] ?? [];
                            if ($origUnit === null || $origUnit === '') {
                                $origUnit = (string) ($origF['unitSymbol'] ?? $origF['unit'] ?? ($origRow->unit_symbol ?? ''));
                            }
                            if (! isset($item['conversion_factor']) && isset($origF['conversionFactor']) && (float) $origF['conversionFactor'] > 0) {
                                $convFactor = (float) $origF['conversionFactor'];
                                if ($convFactor >= 1000 && $type === 'purchase_return' && (($origF['quantityScale'] ?? '') === 'MILLI' || ((($origF['quantityScale'] ?? '') === '') && (float) ($origF['quantity'] ?? 0) >= 1000))) {
                                    $convFactor = $convFactor / 1000.0;
                                }
                            }
                        }
                    }
                }
                if ($convFactor <= 0) {
                    $convFactor = 1.0;
                }
                $baseQty = round($qty * $convFactor, 3);

                $rowData = [
                    'id' => (string) Str::uuid(),
                    'original_bill_item_id' => $item['original_bill_item_id'] ?? null,
                    'product_id' => ! empty($item['product_id']) ? (string) $item['product_id'] : ($item['original_bill_item_id'] ?? 'item'),
                    'variant_id' => ! empty($item['variant_id']) ? (string) $item['variant_id'] : null,
                    'product_name' => $resolvedProductName,
                    'hsn_code' => ! empty($item['hsn_code']) ? (string) $item['hsn_code'] : null,
                    'unit' => $origUnit !== '' ? $origUnit : null,
                    'qty_returned' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_amount' => $discount,
                    'taxable_amount' => $taxableAmount,
                    'tax_rate' => $taxRate,
                    'cgst_amount' => $cgst,
                    'sgst_amount' => $sgst,
                    'igst_amount' => $igst,
                    'tax_amount' => $taxAmount,
                    'line_total' => $lineTotal,
                    'condition' => $condition,
                    'restock' => $restock,
                    'batch_number' => ! empty($item['batch_number']) ? (string) $item['batch_number'] : null,
                    'expiry_date' => ! empty($item['expiry_date']) ? Carbon::parse($item['expiry_date'])->toDateString() : null,
                ];
                if (Schema::hasColumn('return_items', 'conversion_factor')) {
                    $rowData['unit_symbol'] = $origUnit;
                    $rowData['conversion_factor'] = $convFactor;
                    $rowData['base_quantity'] = $baseQty;
                }
                $calculatedItems[] = $rowData;
            }

            // 5. Create Return Header Record
            $returnId = (string) Str::uuid();
            $refundMode = $data['refund_mode'] ?? 'adjust_to_ledger';

            $returnAttributes = [
                'id' => $returnId,
                'user_id' => $user->id,
                'business_id' => $businessId,
                'outlet_id' => $outletId,
                'return_no' => $returnNo,
                'type' => $type,
                'original_bill_id' => $data['original_bill_id'] ?? null,
                'original_bill_no' => $data['original_bill_no'] ?? null,
                'original_bill_date' => ! empty($data['original_bill_date']) ? Carbon::parse($data['original_bill_date'])->toDateString() : null,
                'party_id' => ! empty($data['party_id']) ? $data['party_id'] : 'walk_in',
                'party_name' => $data['party_name'] ?? null,
                'party_phone' => $data['party_phone'] ?? null,
                'party_gstin' => $data['party_gstin'] ?? null,
                'party_state_code' => $partyStateCode,
                'business_state_code' => $businessStateCode,
                'return_date' => ! empty($data['return_date']) ? Carbon::parse($data['return_date'])->toDateString() : $now->toDateString(),
                'reason_id' => ! empty($data['reason_id']) ? $data['reason_id'] : null,
                'reason_note' => $data['reason_note'] ?? null,
                'refund_mode' => $refundMode,
                'inventory_destination' => ! empty($data['inventory_destination']) ? strtoupper(trim($data['inventory_destination'])) : 'NEW_INVENTORY',
                'idempotency_key' => $idempotencyKey,
                'subtotal' => $subtotal,
                'cgst_total' => $cgstTotal,
                'sgst_total' => $sgstTotal,
                'igst_total' => $igstTotal,
                'tax_total' => $taxTotal,
                'grand_total' => $grandTotal,
                'status' => 'completed',
                'created_by' => $user->id,
            ];

            if (Schema::hasColumn('returns', 'business_logo_path')) {
                $logoSnapshot = BusinessController::resolveActiveLogoSnapshot($businessId);
                $returnAttributes['business_logo_url'] = $logoSnapshot['businessLogoUrl'];
                $returnAttributes['business_logo_path'] = $logoSnapshot['businessLogoPath'];
                $returnAttributes['business_logo_version'] = $logoSnapshot['businessLogoVersion'];
                $returnAttributes['business_logo_hash'] = $logoSnapshot['businessLogoHash'];
                $returnAttributes['has_business_logo_snapshot'] = (bool) $logoSnapshot['hasBusinessLogoSnapshot'];
            }

            if (Schema::hasColumn('returns', 'business_signature_path')) {
                $signatureSnapshot = BusinessController::resolveActiveSignatureSnapshot($businessId);
                $returnAttributes['business_signature_url'] = $signatureSnapshot['businessSignatureUrl'];
                $returnAttributes['business_signature_path'] = $signatureSnapshot['businessSignaturePath'];
                $returnAttributes['business_signature_version'] = $signatureSnapshot['businessSignatureVersion'];
                $returnAttributes['business_signature_hash'] = $signatureSnapshot['businessSignatureHash'];
                $returnAttributes['business_signatory_name'] = $signatureSnapshot['businessSignatoryName'];
                $returnAttributes['business_signatory_designation'] = $signatureSnapshot['businessSignatoryDesignation'];
                $returnAttributes['business_signature_enabled'] = (bool) $signatureSnapshot['businessSignatureEnabled'];
                $returnAttributes['has_business_signature_snapshot'] = (bool) $signatureSnapshot['hasBusinessSignatureSnapshot'];
            }

            $returnRecord = ReturnModel::create($returnAttributes);

            // 6. Create Return Items
            foreach ($calculatedItems as $cItem) {
                ReturnItem::create(array_merge($cItem, [
                    'return_id' => $returnId,
                ]));
            }

            // 7. Update Stock and Record Stock Movements
            $this->applyStockEffects($returnRecord, $calculatedItems, $user);

            // 8. Update Party Ledger and Record Ledger Entries
            $this->applyLedgerEffects($returnRecord, $user);

            // 9. Update returned_qty on original bill items
            $this->updateOriginalBillReturnedQuantities($type, $calculatedItems, (string) $businessId);

            // 10. Audit History Log
            ReturnAudit::create([
                'id' => (string) Str::uuid(),
                'return_id' => $returnId,
                'user_id' => $user->id,
                'action' => 'created',
                'new_values' => $returnRecord->toArray(),
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);

            return $returnRecord->load(['items', 'reason', 'stockMovements', 'ledgerEntries']);
        });
    }

    /**
     * Cancel an existing return with full compensating stock and ledger reversals.
     *
     * @throws ValidationException
     */
    public function cancelReturn(string $returnId, string $reason, User $user): ReturnModel
    {
        return DB::transaction(function () use ($returnId, $reason, $user) {
            $return = ReturnModel::with(['items', 'stockMovements', 'ledgerEntries'])
                ->where('id', $returnId)
                ->lockForUpdate()
                ->first();

            if (! $return) {
                throw ValidationException::withMessages(['return' => 'Return not found.']);
            }

            if ($return->isCancelled()) {
                throw ValidationException::withMessages(['return' => 'Return is already cancelled.']);
            }

            $oldValues = $return->toArray();
            $now = Carbon::now();

            // 1. Reverse Stock Effects via Compensating Stock Movements
            $this->reverseStockEffects($return, $user);

            // 2. Reverse Ledger Effects via Compensating Ledger Entries
            $this->reverseLedgerEffects($return, $user);

            // 3. Deduct returned_qty from original bill items
            $this->reverseOriginalBillReturnedQuantities($return);

            // 4. Mark Return as Cancelled
            $return->update([
                'status' => 'cancelled',
                'cancellation_reason' => $reason,
                'cancelled_at' => $now,
            ]);

            // 5. Audit History Log
            ReturnAudit::create([
                'id' => (string) Str::uuid(),
                'return_id' => $return->id,
                'user_id' => $user->id,
                'action' => 'cancelled',
                'old_values' => $oldValues,
                'new_values' => $return->fresh()->toArray(),
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);

            return $return->fresh(['items', 'reason', 'stockMovements', 'ledgerEntries']);
        });
    }

    /**
     * Validate that returned quantities do not exceed original purchased/sold quantities.
     *
     * @param  array<int, array<string, mixed>>  $items
     *
     * @throws ValidationException
     */
    protected function validateReturnableQuantities(string $type, array $items, ?string $originalBillId, ?string $businessId = null): void
    {
        if (empty($originalBillId)) {
            // Standalone returns without original bill are allowed
            return;
        }

        foreach ($items as $item) {
            $originalItemId = $item['original_bill_item_id'] ?? null;
            $qtyToReturn = (float) ($item['qty_returned'] ?? 0);
            $productName = $item['product_name'] ?? 'Item';

            if ($qtyToReturn <= 0) {
                throw ValidationException::withMessages([
                    'items' => "Quantity returned for '{$productName}' must be greater than zero.",
                ]);
            }

            if (! empty($originalItemId)) {
                $originalItem = null;
                if ($type === 'sale_return' && DB::getSchemaBuilder()->hasTable('invoice_items')) {
                    $q = DB::table('invoice_items')->where('id', $originalItemId);
                    if ($businessId !== null) {
                        $q->where('business_id', $businessId);
                    }
                    $originalItem = $q->first();
                } elseif ($type === 'purchase_return' && DB::getSchemaBuilder()->hasTable('purchase_bill_items')) {
                    $q = DB::table('purchase_bill_items')->where('id', $originalItemId);
                    if ($businessId !== null) {
                        $q->where('business_id', $businessId);
                    }
                    $originalItem = $q->first();
                }

                if ($originalItem) {
                    $soldQty = 0.0;
                    $alreadyReturned = 0.0;

                    if (isset($originalItem->quantity)) {
                        $soldQty = (float) $originalItem->quantity;
                    }
                    if (isset($originalItem->returned_qty)) {
                        $alreadyReturned = (float) $originalItem->returned_qty;
                    }

                    // Fallback to parse JSON payload if present
                    if ($soldQty <= 0 && ! empty($originalItem->payload)) {
                        $payload = json_decode($originalItem->payload, true) ?: [];
                        $fields = $payload['fields'] ?? [];
                        $soldQty = (float) ($fields['quantity'] ?? $fields['orderedQuantity'] ?? 0);
                        $alreadyReturned = (float) ($fields['returnedQty'] ?? 0);
                    }

                    $remainingReturnable = max(0.0, $soldQty - $alreadyReturned);

                    if ($soldQty > 0 && $qtyToReturn > ($remainingReturnable + 0.0001)) {
                        throw ValidationException::withMessages([
                            'items' => "Return quantity for '{$productName}' exceeds returnable quantity. Available: {$remainingReturnable}, Requested: {$qtyToReturn}.",
                        ]);
                    }
                } elseif (! empty($originalBillId) && $type === 'sale_return' && DB::getSchemaBuilder()->hasTable('invoices')) {
                    $invQ = DB::table('invoices')->where('id', $originalBillId);
                    if ($businessId !== null) {
                        $invQ->where('business_id', $businessId);
                    }
                    $inv = $invQ->first();
                    if ($inv && ! empty($inv->payload)) {
                        $invPayload = json_decode($inv->payload, true) ?: [];
                        $invItems = $invPayload['fields']['items'] ?? [];
                        $soldQty = 0.0;
                        $alreadyReturned = 0.0;
                        foreach ($invItems as $invItem) {
                            if (($invItem['itemId'] ?? null) === $originalItemId || ($invItem['id'] ?? null) === $originalItemId) {
                                $soldQty = (float) ($invItem['quantity'] ?? 0);
                                $alreadyReturned = (float) ($invItem['returnedQty'] ?? 0);
                                break;
                            }
                        }
                        if ($soldQty > 0) {
                            $remainingReturnable = max(0.0, $soldQty - $alreadyReturned);
                            if ($qtyToReturn > ($remainingReturnable + 0.0001)) {
                                throw ValidationException::withMessages([
                                    'items' => "Return quantity for '{$productName}' exceeds returnable quantity. Available: {$remainingReturnable}, Requested: {$qtyToReturn}.",
                                ]);
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * Apply stock adjustments and record stock movements.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function applyStockEffects(ReturnModel $return, array $items, User $user): void
    {
        $businessId = $return->business_id;
        $outletId = $return->outlet_id;

        foreach ($items as $item) {
            $productId = $item['product_id'];
            $variantId = $item['variant_id'] ?? null;
            $qty = (float) ($item['base_quantity'] ?? ((float) $item['qty_returned'] * (float) ($item['conversion_factor'] ?? 1.0)));
            $condition = $item['condition'] ?? 'resalable';
            $restock = (bool) ($item['restock'] ?? false);

            if ($return->isSaleReturn()) {
                $dest = strtoupper((string) ($return->inventory_destination ?? 'NEW_INVENTORY'));
                $isOriginalHistorical = false;
                if (! empty($return->original_bill_id)) {
                    $origInv = DB::table('invoices')->where('id', $return->original_bill_id)->first();
                    if ($origInv && ($origInv->is_historical || ($origInv->entry_source ?? '') === 'historical' || str_starts_with($origInv->id, 'HIST-INV-'))) {
                        $isOriginalHistorical = true;
                    }
                }

                if ($condition === 'resalable' && $restock) {
                    if ($dest === 'OLD_INVENTORY' || ($isOriginalHistorical && $dest !== 'NEW_INVENTORY')) {
                        // Option 1: Return to Old Inventory (Historical Stock)
                        // DO NOT alter Current Inventory / stock_balances
                        $currHistBal = (float) DB::table('stock_balances')
                            ->where('business_id', $businessId)
                            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
                            ->where(function ($q) use ($productId, $variantId) {
                                $q->where('product_id', $productId)->orWhere('variant_id', $variantId ?? $productId);
                            })
                            ->sum('quantity_on_hand');

                        StockMovement::create([
                            'id' => (string) Str::uuid(),
                            'business_id' => $businessId,
                            'outlet_id' => $outletId,
                            'product_id' => $productId,
                            'variant_id' => $variantId,
                            'type' => 'sale_return',
                            'qty_change' => $qty,
                            'balance_after' => $currHistBal,
                            'reference_type' => 'historical_sale_return',
                            'reference_id' => $return->id,
                            'condition' => 'resalable',
                            'note' => "Old Sales Return {$return->return_no} returned to Old Inventory (Historical Stock)",
                            'entry_source' => 'historical',
                            'is_historical' => 1,
                            'original_transaction_date' => $return->return_date ? Carbon::parse($return->return_date)->toDateString() : now()->toDateString(),
                            'created_by' => $user->id,
                            'payload' => [
                                'fields' => [
                                    'type' => 'HISTORICAL_RETURN',
                                    'reason' => "Old Sales Return {$return->return_no} returned to Old Inventory",
                                    'productId' => $variantId ?? $productId,
                                    'variantId' => $variantId,
                                    'qtyBase' => (int) round($qty * 1000.0),
                                    'outletId' => $outletId,
                                    'businessId' => $businessId,
                                    'referenceId' => $return->id,
                                    'isHistorical' => true,
                                    'inventoryDestination' => 'OLD_INVENTORY',
                                    'createdAt' => now()->toIso8601String(),
                                ],
                            ],
                        ]);

                        // Restore available quantity on historical inventory batch if exists
                        $histBatch = DB::table('inventory_batches')
                            ->where('business_id', $businessId)
                            ->where('product_id', $productId)
                            ->where('is_deleted', 0)
                            ->orderBy('created_at', 'desc')
                            ->first();
                        if ($histBatch) {
                            $hbPayload = json_decode($histBatch->payload, true) ?: [];
                            $hbFields = $hbPayload['fields'] ?? [];
                            $hbFields['availableQty'] = ($hbFields['availableQty'] ?? 0) + $qty;
                            $hbFields['availableQuantity'] = ($hbFields['availableQuantity'] ?? 0) + $qty;
                            $hbFields['soldQty'] = max(0, ($hbFields['soldQty'] ?? 0) - $qty);
                            $hbFields['soldQuantity'] = max(0, ($hbFields['soldQuantity'] ?? 0) - $qty);
                            $hbFields['status'] = 'ACTIVE';
                            DB::table('inventory_batches')->where('id', $histBatch->id)->update([
                                'status' => 'ACTIVE',
                                'updated_at' => now(),
                                'payload' => json_encode(['fields' => $hbFields]),
                            ]);
                        }
                    } else {
                        // Option 2: Return to New Inventory (Current Operational Stock)
                        $newBalance = $this->adjustStockBalance($businessId, $outletId, $productId, $variantId, $qty);

                        // Restore to original batch if identifiable (Rule 9)
                        $batchId = $item['batch_id'] ?? null;
                        if (! $batchId && ! empty($item['original_bill_item_id']) && ! empty($return->original_bill_id)) {
                            $origMov = DB::table('stock_movements')
                                ->where('reference_id', $return->original_bill_id)
                                ->where(function ($q) use ($productId, $variantId) {
                                    $q->where('product_id', $productId);
                                    if ($variantId) {
                                        $q->orWhere('variant_id', $variantId);
                                    }
                                })
                                ->whereNotNull('batch_id')
                                ->orderByDesc('created_at')
                                ->first();
                            if ($origMov) {
                                $batchId = $origMov->batch_id;
                            }
                        }

                        if ($batchId) {
                            $stockSvc = new InventoryStockService;
                            $stockSvc->restoreBatchStock($batchId, $qty);
                        }

                        $movData = [
                            'id' => (string) Str::uuid(),
                            'business_id' => $businessId,
                            'outlet_id' => $outletId,
                            'product_id' => $productId,
                            'variant_id' => $variantId,
                            'type' => 'sale_return',
                            'qty_change' => $qty,
                            'balance_after' => $newBalance / 1000.0,
                            'reference_type' => 'return',
                            'reference_id' => $return->id,
                            'condition' => 'resalable',
                            'note' => "Sales Return {$return->return_no} added to Current Operational Stock",
                            'entry_source' => 'return',
                            'is_historical' => 0,
                            'created_by' => $user->id,
                            'payload' => [
                                'fields' => [
                                    'type' => 'RETURN',
                                    'reason' => "Sales Return {$return->return_no} restocked",
                                    'productId' => $variantId ?? $productId,
                                    'variantId' => $variantId,
                                    'batchId' => $batchId,
                                    'qtyBase' => (int) round($qty * 1000.0),
                                    'balanceAfter' => (int) $newBalance,
                                    'outletId' => $outletId,
                                    'businessId' => $businessId,
                                    'referenceId' => $return->id,
                                    'inventoryDestination' => 'NEW_INVENTORY',
                                    'createdAt' => now()->toIso8601String(),
                                ],
                            ],
                        ];
                        if (Schema::hasColumn('stock_movements', 'batch_id') && $batchId) {
                            $movData['batch_id'] = $batchId;
                        }
                        StockMovement::create($movData);
                    }
                } else {
                    // Damaged/Expired or no restock: log as wastage without increasing sellable stock
                    $currentBal = $this->getStockBalance($businessId, $outletId, $productId, $variantId);

                    StockMovement::create([
                        'id' => (string) Str::uuid(),
                        'business_id' => $businessId,
                        'outlet_id' => $outletId,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'type' => 'wastage',
                        'qty_change' => 0.000,
                        'balance_after' => $currentBal / 1000.0,
                        'reference_type' => 'return',
                        'reference_id' => $return->id,
                        'condition' => $condition,
                        'note' => "Wastage/damaged return {$return->return_no} - not restocked ({$condition})",
                        'created_by' => $user->id,
                        'payload' => [
                            'fields' => [
                                'type' => 'DAMAGE_LOSS',
                                'reason' => "Wastage/damaged return {$return->return_no} - not restocked ({$condition})",
                                'productId' => $variantId ?? $productId,
                                'variantId' => $variantId,
                                'qtyBase' => 0,
                                'balanceAfter' => (int) $currentBal,
                                'outletId' => $outletId,
                                'businessId' => $businessId,
                                'referenceId' => $return->id,
                                'createdAt' => now()->toIso8601String(),
                            ],
                        ],
                    ]);
                }
            } elseif ($return->isPurchaseReturn()) {
                // Return to supplier
                $isHistPur = false;
                if (! empty($return->original_bill_id)) {
                    $origPB = DB::table('purchase_bills')->where('id', $return->original_bill_id)->first();
                    if ($origPB && ($origPB->is_historical || ($origPB->entry_source ?? '') === 'historical' || str_starts_with($origPB->id, 'HIST-PB-'))) {
                        $isHistPur = true;
                    }
                }

                if ($isHistPur) {
                    // Historical purchase return: reduce historical stock, do NOT reduce current operational inventory
                    $currHistBal = (float) DB::table('stock_balances')
                        ->where('business_id', $businessId)
                        ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
                        ->where(function ($q) use ($productId, $variantId) {
                            $q->where('product_id', $productId)->orWhere('variant_id', $variantId ?? $productId);
                        })
                        ->sum('quantity_on_hand');

                    StockMovement::create([
                        'id' => (string) Str::uuid(),
                        'business_id' => $businessId,
                        'outlet_id' => $outletId,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'type' => 'purchase_return',
                        'qty_change' => -$qty,
                        'balance_after' => $currHistBal,
                        'reference_type' => 'historical_purchase_return',
                        'reference_id' => $return->id,
                        'condition' => $condition,
                        'note' => "Historical Purchase Return {$return->return_no} returned to supplier",
                        'entry_source' => 'historical',
                        'is_historical' => 1,
                        'original_transaction_date' => $return->return_date ? Carbon::parse($return->return_date)->toDateString() : now()->toDateString(),
                        'created_by' => $user->id,
                        'payload' => [
                            'fields' => [
                                'type' => 'HISTORICAL_PURCHASE_RETURN',
                                'reason' => "Historical Purchase Return {$return->return_no} returned to supplier",
                                'productId' => $variantId ?? $productId,
                                'variantId' => $variantId,
                                'qtyBase' => (int) round($qty * 1000.0),
                                'outletId' => $outletId,
                                'businessId' => $businessId,
                                'referenceId' => $return->id,
                                'isHistorical' => true,
                                'createdAt' => now()->toIso8601String(),
                            ],
                        ],
                    ]);

                    // Deduct available quantity from corresponding historical batch
                    $histBatch = DB::table('inventory_batches')
                        ->where('business_id', $businessId)
                        ->where('product_id', $productId)
                        ->where('is_deleted', 0)
                        ->where(function ($q) use ($return) {
                            $q->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.purchaseBillId')) = ?", [$return->original_bill_id])
                                ->orWhere('id', 'LIKE', "%{$return->original_bill_id}%");
                        })
                        ->first();
                    if ($histBatch) {
                        $hbPayload = json_decode($histBatch->payload, true) ?: [];
                        $hbFields = $hbPayload['fields'] ?? [];
                        $hbFields['availableQty'] = max(0, ($hbFields['availableQty'] ?? 0) - $qty);
                        $hbFields['availableQuantity'] = max(0, ($hbFields['availableQuantity'] ?? 0) - $qty);
                        if ($hbFields['availableQty'] <= 0) {
                            $hbFields['status'] = 'DEPLETED';
                        }
                        DB::table('inventory_batches')->where('id', $histBatch->id)->update([
                            'status' => $hbFields['status'],
                            'updated_at' => now(),
                            'payload' => json_encode(['fields' => $hbFields]),
                        ]);
                    }
                } else {
                    // Regular current purchase return: deduct current stock (-qty)
                    $newBalance = $this->adjustStockBalance($businessId, $outletId, $productId, $variantId, -$qty);

                    StockMovement::create([
                        'id' => (string) Str::uuid(),
                        'business_id' => $businessId,
                        'outlet_id' => $outletId,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'type' => 'purchase_return',
                        'qty_change' => -$qty,
                        'balance_after' => $newBalance / 1000.0,
                        'reference_type' => 'return',
                        'reference_id' => $return->id,
                        'condition' => $condition,
                        'note' => "Purchase Return {$return->return_no} returned to supplier",
                        'created_by' => $user->id,
                        'payload' => [
                            'fields' => [
                                'type' => 'ADJUST_OUT',
                                'reason' => "Purchase Return {$return->return_no} returned to supplier",
                                'productId' => $variantId ?? $productId,
                                'variantId' => $variantId,
                                'qtyBase' => (int) round($qty * 1000.0),
                                'balanceAfter' => (int) $newBalance,
                                'outletId' => $outletId,
                                'businessId' => $businessId,
                                'referenceId' => $return->id,
                                'createdAt' => now()->toIso8601String(),
                            ],
                        ],
                    ]);
                }
            }
        }
    }

    /**
     * Apply party ledger entry and customer/supplier balance updates.
     */
    protected function applyLedgerEffects(ReturnModel $return, User $user): void
    {
        $businessId = $return->business_id;
        $partyId = $return->party_id;
        $grandTotal = (float) $return->grand_total;
        $refundMode = $return->refund_mode;
        $now = Carbon::now();

        if ($return->isSaleReturn()) {
            if (in_array($refundMode, ['adjust_to_ledger', 'credit_note'], true)) {
                // Credit Note: reduces customer's pending Udhaar / receivable balance (Credit)
                $balAfter = in_array(strtolower((string) $partyId), ['walk_in', 'walk_in_customer', 'walk-in', ''], true)
                    ? null
                    : $this->updateCustomerBalance($businessId, $partyId, -$grandTotal);

                LedgerEntry::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'party_type' => 'customer',
                    'party_id' => $partyId,
                    'type' => 'credit',
                    'amount' => $grandTotal,
                    'balance_after' => $balAfter,
                    'reference_type' => 'return',
                    'reference_id' => $return->id,
                    'date' => $return->return_date ?? $now->toDateString(),
                    'note' => "Credit Note {$return->return_no} adjusted to customer ledger",
                    'is_reversal' => false,
                    'created_by' => $user->id,
                ]);
            } else {
                // Cash / UPI / Bank refund payout: record refund payment voucher
                LedgerEntry::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'party_type' => 'customer',
                    'party_id' => $partyId,
                    'type' => 'credit',
                    'amount' => $grandTotal,
                    'balance_after' => null,
                    'reference_type' => 'return',
                    'reference_id' => $return->id,
                    'date' => $return->return_date ?? $now->toDateString(),
                    'note' => "Sales Return {$return->return_no} refund payout via ".strtoupper($refundMode),
                    'is_reversal' => false,
                    'created_by' => $user->id,
                ]);
            }
        } elseif ($return->isPurchaseReturn()) {
            if (in_array($refundMode, ['adjust_to_ledger', 'credit_note'], true)) {
                // Debit Note: reduces what we owe supplier (Debit)
                $balAfter = $this->updateSupplierBalance($businessId, $partyId, -$grandTotal);

                LedgerEntry::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'party_type' => 'supplier',
                    'party_id' => $partyId,
                    'type' => 'debit',
                    'amount' => $grandTotal,
                    'balance_after' => $balAfter,
                    'reference_type' => 'return',
                    'reference_id' => $return->id,
                    'date' => $return->return_date ?? $now->toDateString(),
                    'note' => "Debit Note {$return->return_no} adjusted to supplier ledger",
                    'is_reversal' => false,
                    'created_by' => $user->id,
                ]);
            } else {
                // Cash / UPI / Bank refund received from supplier
                LedgerEntry::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'party_type' => 'supplier',
                    'party_id' => $partyId,
                    'type' => 'debit',
                    'amount' => $grandTotal,
                    'balance_after' => null,
                    'reference_type' => 'return',
                    'reference_id' => $return->id,
                    'date' => $return->return_date ?? $now->toDateString(),
                    'note' => "Purchase Return {$return->return_no} refund received via ".strtoupper($refundMode),
                    'is_reversal' => false,
                    'created_by' => $user->id,
                ]);
            }
        }
    }

    /**
     * Compensating stock reversals on cancellation.
     */
    protected function reverseStockEffects(ReturnModel $return, User $user): void
    {
        $businessId = $return->business_id;
        $outletId = $return->outlet_id;

        foreach ($return->items as $item) {
            $productId = $item->product_id;
            $variantId = $item->variant_id;
            $qty = (float) ($item->base_quantity ?? ((float) $item->qty_returned * (float) ($item['conversion_factor'] ?? $item->conversion_factor ?? 1.0)));

            if ($return->isSaleReturn()) {
                $dest = strtoupper((string) ($return->inventory_destination ?? 'NEW_INVENTORY'));
                if ($item->condition === 'resalable' && $item->restock) {
                    if ($dest === 'OLD_INVENTORY') {
                        // Reverse Old Inventory return: do not alter current operational stock
                        StockMovement::create([
                            'id' => (string) Str::uuid(),
                            'business_id' => $businessId,
                            'outlet_id' => $outletId,
                            'product_id' => $productId,
                            'variant_id' => $variantId,
                            'type' => 'adjustment',
                            'qty_change' => -$qty,
                            'balance_after' => 0,
                            'reference_type' => 'historical_sale_return',
                            'reference_id' => $return->id,
                            'condition' => 'resalable',
                            'note' => "Cancellation of Sales Return {$return->return_no} (Old Inventory reversed)",
                            'entry_source' => 'historical',
                            'is_historical' => 1,
                            'created_by' => $user->id,
                            'payload' => [
                                'fields' => [
                                    'type' => 'HISTORICAL_ADJUST_OUT',
                                    'reason' => "Cancellation of Sales Return {$return->return_no} (Old Inventory reversed)",
                                    'productId' => $variantId ?? $productId,
                                    'variantId' => $variantId,
                                    'qtyBase' => (int) round($qty * 1000.0),
                                    'outletId' => $outletId,
                                    'businessId' => $businessId,
                                    'referenceId' => $return->id,
                                    'isHistorical' => true,
                                    'createdAt' => now()->toIso8601String(),
                                ],
                            ],
                        ]);
                    } else {
                        // Deduct the restocked stock (-qty) from current operational stock
                        $newBalance = $this->adjustStockBalance($businessId, $outletId, $productId, $variantId, -$qty);

                        StockMovement::create([
                            'id' => (string) Str::uuid(),
                            'business_id' => $businessId,
                            'outlet_id' => $outletId,
                            'product_id' => $productId,
                            'variant_id' => $variantId,
                            'type' => 'adjustment',
                            'qty_change' => -$qty,
                            'balance_after' => $newBalance / 1000.0,
                            'reference_type' => 'return',
                            'reference_id' => $return->id,
                            'condition' => 'resalable',
                            'note' => "Cancellation of Sales Return {$return->return_no} (Stock reversed)",
                            'created_by' => $user->id,
                            'payload' => [
                                'fields' => [
                                    'type' => 'ADJUST_OUT',
                                    'reason' => "Cancellation of Sales Return {$return->return_no} (Stock reversed)",
                                    'productId' => $variantId ?? $productId,
                                    'variantId' => $variantId,
                                    'qtyBase' => (int) round($qty * 1000.0),
                                    'balanceAfter' => (int) $newBalance,
                                    'outletId' => $outletId,
                                    'businessId' => $businessId,
                                    'referenceId' => $return->id,
                                    'createdAt' => now()->toIso8601String(),
                                ],
                            ],
                        ]);
                    }
                }
            } elseif ($return->isPurchaseReturn()) {
                $isHistPur = false;
                if (! empty($return->original_bill_id)) {
                    $origPB = DB::table('purchase_bills')->where('id', $return->original_bill_id)->first();
                    if ($origPB && ($origPB->is_historical || ($origPB->entry_source ?? '') === 'historical' || str_starts_with($origPB->id, 'HIST-PB-'))) {
                        $isHistPur = true;
                    }
                }

                if ($isHistPur) {
                    // Re-add stock to historical stock
                    StockMovement::create([
                        'id' => (string) Str::uuid(),
                        'business_id' => $businessId,
                        'outlet_id' => $outletId,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'type' => 'adjustment',
                        'qty_change' => $qty,
                        'balance_after' => 0,
                        'reference_type' => 'historical_purchase_return',
                        'reference_id' => $return->id,
                        'condition' => $item->condition,
                        'note' => "Cancellation of Historical Purchase Return {$return->return_no} (Historical Stock restored)",
                        'entry_source' => 'historical',
                        'is_historical' => 1,
                        'created_by' => $user->id,
                        'payload' => [
                            'fields' => [
                                'type' => 'HISTORICAL_RETURN',
                                'reason' => "Cancellation of Historical Purchase Return {$return->return_no} (Historical Stock restored)",
                                'productId' => $variantId ?? $productId,
                                'variantId' => $variantId,
                                'qtyBase' => (int) round($qty * 1000.0),
                                'outletId' => $outletId,
                                'businessId' => $businessId,
                                'referenceId' => $return->id,
                                'isHistorical' => true,
                                'createdAt' => now()->toIso8601String(),
                            ],
                        ],
                    ]);
                } else {
                    // Re-add stock that was returned to supplier (+qty)
                    $newBalance = $this->adjustStockBalance($businessId, $outletId, $productId, $variantId, $qty);

                    StockMovement::create([
                        'id' => (string) Str::uuid(),
                        'business_id' => $businessId,
                        'outlet_id' => $outletId,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'type' => 'adjustment',
                        'qty_change' => $qty,
                        'balance_after' => $newBalance / 1000.0,
                        'reference_type' => 'return',
                        'reference_id' => $return->id,
                        'condition' => $item->condition,
                        'note' => "Cancellation of Purchase Return {$return->return_no} (Stock restored)",
                        'created_by' => $user->id,
                        'payload' => [
                            'fields' => [
                                'type' => 'RETURN',
                                'reason' => "Cancellation of Purchase Return {$return->return_no} (Stock restored)",
                                'productId' => $variantId ?? $productId,
                                'variantId' => $variantId,
                                'qtyBase' => (int) round($qty * 1000.0),
                                'balanceAfter' => (int) $newBalance,
                                'outletId' => $outletId,
                                'businessId' => $businessId,
                                'referenceId' => $return->id,
                                'createdAt' => now()->toIso8601String(),
                            ],
                        ],
                    ]);
                }
            }
        }
    }

    /**
     * Compensating ledger reversals on cancellation.
     */
    protected function reverseLedgerEffects(ReturnModel $return, User $user): void
    {
        $businessId = $return->business_id;
        $partyId = $return->party_id;
        $grandTotal = (float) $return->grand_total;
        $now = Carbon::now();

        if ($return->isSaleReturn()) {
            if (in_array($return->refund_mode, ['adjust_to_ledger', 'credit_note'], true)) {
                $balAfter = $this->updateCustomerBalance($businessId, $partyId, $grandTotal);

                LedgerEntry::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'party_type' => 'customer',
                    'party_id' => $partyId,
                    'type' => 'debit',
                    'amount' => $grandTotal,
                    'balance_after' => $balAfter,
                    'reference_type' => 'return',
                    'reference_id' => $return->id,
                    'date' => $now->toDateString(),
                    'note' => "Reversal of Credit Note {$return->return_no}",
                    'is_reversal' => true,
                    'created_by' => $user->id,
                ]);
            }
        } elseif ($return->isPurchaseReturn()) {
            if (in_array($return->refund_mode, ['adjust_to_ledger', 'credit_note'], true)) {
                $balAfter = $this->updateSupplierBalance($businessId, $partyId, $grandTotal);

                LedgerEntry::create([
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'party_type' => 'supplier',
                    'party_id' => $partyId,
                    'type' => 'credit',
                    'amount' => $grandTotal,
                    'balance_after' => $balAfter,
                    'reference_type' => 'return',
                    'reference_id' => $return->id,
                    'date' => $now->toDateString(),
                    'note' => "Reversal of Debit Note {$return->return_no}",
                    'is_reversal' => true,
                    'created_by' => $user->id,
                ]);
            }
        }
    }

    /**
     * Increment returned_qty on original bill items.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function updateOriginalBillReturnedQuantities(string $type, array $items, ?string $businessId = null): void
    {
        foreach ($items as $item) {
            $originalItemId = $item['original_bill_item_id'] ?? null;
            $qty = (float) $item['qty_returned'];

            if (! empty($originalItemId)) {
                $tableName = ($type === 'sale_return') ? 'invoice_items' : 'purchase_bill_items';

                if (DB::getSchemaBuilder()->hasTable($tableName)) {
                    $q = DB::table($tableName)->where('id', $originalItemId);
                    if ($businessId !== null) {
                        $q->where('business_id', $businessId);
                    }
                    $row = $q->first();
                    if ($row) {
                        $updateData = [];
                        if (DB::getSchemaBuilder()->hasColumn($tableName, 'returned_qty')) {
                            $updateData['returned_qty'] = DB::raw("returned_qty + {$qty}");
                        }

                        if (! empty($row->payload)) {
                            $payload = json_decode($row->payload, true) ?: [];
                            $fields = $payload['fields'] ?? [];
                            $fields['returnedQty'] = ((float) ($fields['returnedQty'] ?? 0)) + $qty;
                            $payload['fields'] = $fields;
                            $updateData['payload'] = json_encode($payload);
                        }

                        if (! empty($updateData)) {
                            $updQ = DB::table($tableName)->where('id', $originalItemId);
                            if ($businessId !== null) {
                                $updQ->where('business_id', $businessId);
                            }
                            $updQ->update($updateData);
                        }
                    }
                }
            }
        }
    }

    /**
     * Deduct returned_qty on original bill items when return is cancelled.
     */
    protected function reverseOriginalBillReturnedQuantities(ReturnModel $return): void
    {
        $tableName = ($return->type === 'sale_return') ? 'invoice_items' : 'purchase_bill_items';

        if (! DB::getSchemaBuilder()->hasTable($tableName)) {
            return;
        }

        foreach ($return->items as $item) {
            $originalItemId = $item->original_bill_item_id;
            $qty = (float) $item->qty_returned;

            if (! empty($originalItemId)) {
                $row = DB::table($tableName)
                    ->where('id', $originalItemId)
                    ->where('business_id', $return->business_id)
                    ->first();
                if ($row) {
                    $updateData = [];
                    if (DB::getSchemaBuilder()->hasColumn($tableName, 'returned_qty')) {
                        $updateData['returned_qty'] = DB::raw("CASE WHEN returned_qty >= {$qty} THEN returned_qty - {$qty} ELSE 0 END");
                    }

                    if (! empty($row->payload)) {
                        $payload = json_decode($row->payload, true) ?: [];
                        $fields = $payload['fields'] ?? [];
                        $fields['returnedQty'] = max(0.0, ((float) ($fields['returnedQty'] ?? 0)) - $qty);
                        $payload['fields'] = $fields;
                        $updateData['payload'] = json_encode($payload);
                    }

                    if (! empty($updateData)) {
                        DB::table($tableName)
                            ->where('id', $originalItemId)
                            ->where('business_id', $return->business_id)
                            ->update($updateData);
                    }
                }
            }
        }
    }

    /**
     * Adjust stock balance row in database and return updated balance in milli-units (thousandths).
     */
    protected function adjustStockBalance(string $businessId, ?string $outletId, string $productId, ?string $variantId, float $qtyChange): float
    {
        if (! DB::getSchemaBuilder()->hasTable('stock_balances')) {
            return $qtyChange * 1000.0;
        }

        // In NubiBilling, stock_balances stores thousandths of a unit (1 unit = 1000 milli-units).
        $milliDelta = (int) round($qtyChange * 1000.0);
        $stockSvc = new InventoryStockService;
        $meta = $productId !== '' ? $stockSvc->resolveProductMeta($businessId, $productId) : ['behaviour' => InventoryStockService::BEHAVIOUR_SEPARATE_VARIANT];
        $behaviour = $meta['behaviour'];
        $target = $stockSvc->inspectStockTarget($businessId, (string) ($outletId ?? ''), $productId, $variantId, $behaviour);
        $row = $target['canonicalRow'];
        $canonicalVariantId = $target['canonicalVariantId'] ?: ($variantId ?? $productId);

        if ($row) {
            $payload = json_decode($row->payload, true) ?: [];
            $fields = $payload['fields'] ?? [];
            $curStock = (float) $target['totalMilli'];
            $newStock = max(0.0, $curStock + $milliDelta);

            $fields['quantityOnHand'] = (int) round($newStock);
            $fields['currentStock'] = (int) round($newStock);
            $fields['stockScale'] = 'MILLI';
            $fields['inventoryBehaviour'] = $behaviour;
            if ($productId !== '') {
                $fields['productId'] = $productId;
            }
            $fields['variantId'] = $canonicalVariantId;
            $fields['updatedAt'] = Carbon::now()->toIso8601String();
            $payload['fields'] = $fields;

            $sbUp = [
                'updated_at' => Carbon::now()->toDateTimeString(),
                'payload' => json_encode($payload),
            ];
            if (Schema::hasColumn('stock_balances', 'quantity_on_hand')) {
                $sbUp['quantity_on_hand'] = $newStock / 1000.0;
            }
            if (Schema::hasColumn('stock_balances', 'product_id') && empty($row->product_id) && $productId !== '') {
                $sbUp['product_id'] = $productId;
            }
            if (Schema::hasColumn('stock_balances', 'variant_id')) {
                $sbUp['variant_id'] = $canonicalVariantId;
            }
            if (Schema::hasColumn('stock_balances', 'inventory_behaviour')) {
                $sbUp['inventory_behaviour'] = $behaviour;
            }
            DB::table('stock_balances')->where('id', $row->id)->update($sbUp);

            if ($stockSvc->isUnifiedBehaviour($behaviour)) {
                foreach ($target['allRows'] as $extraRow) {
                    if ((string) $extraRow->id === (string) $row->id) {
                        continue;
                    }
                    $ep = json_decode($extraRow->payload ?? '{}', true) ?: [];
                    $ef = $ep['fields'] ?? [];
                    $ef['quantityOnHand'] = 0;
                    $ef['currentStock'] = 0;
                    $ef['consolidatedInto'] = $row->id;
                    $ep['fields'] = $ef;
                    $extraUpd = [
                        'is_deleted' => 1,
                        'status' => 'CONSOLIDATED',
                        'updated_at' => Carbon::now()->toDateTimeString(),
                        'payload' => json_encode($ep),
                    ];
                    if (Schema::hasColumn('stock_balances', 'quantity_on_hand')) {
                        $extraUpd['quantity_on_hand'] = 0;
                    }
                    DB::table('stock_balances')->where('id', $extraRow->id)->update($extraUpd);
                }
            }

            return $newStock;
        }

        // If no stock balance row exists yet, create one in milli-units
        $newStock = max(0.0, (float) $milliDelta);
        $vId = $canonicalVariantId;
        $now = Carbon::now();
        $balanceId = "{$businessId}_OUTLET_{$outletId}_DIRECT_{$vId}";

        $balanceFields = [
            'tenantId' => $businessId,
            'businessId' => $businessId,
            'outletId' => $outletId,
            'productId' => $productId,
            'variantId' => $vId,
            'inventoryBehaviour' => $behaviour,
            'quantityOnHand' => (int) round($newStock),
            'currentStock' => (int) round($newStock),
            'stockScale' => 'MILLI',
            'avgCostPaise' => 0,
            'lastPurchasePricePaise' => 0,
            'updatedAt' => $now->toIso8601String(),
        ];

        $insertData = [
            'id' => $balanceId,
            'business_id' => $businessId,
            'outlet_id' => $outletId,
            'status' => 'ACTIVE',
            'created_at' => $now->toDateTimeString(),
            'updated_at' => $now->toDateTimeString(),
            'is_deleted' => 0,
            'payload' => json_encode([
                '_documentId' => $balanceId,
                '_documentPath' => "stock_balances/{$balanceId}",
                'fields' => $balanceFields,
            ]),
        ];
        if (Schema::hasColumn('stock_balances', 'document_path')) {
            $insertData['document_path'] = "stock_balances/{$balanceId}";
        }
        if (Schema::hasColumn('stock_balances', 'product_id')) {
            $insertData['product_id'] = $productId;
        }
        if (Schema::hasColumn('stock_balances', 'variant_id')) {
            $insertData['variant_id'] = $vId;
        }
        if (Schema::hasColumn('stock_balances', 'inventory_behaviour')) {
            $insertData['inventory_behaviour'] = $behaviour;
        }
        if (Schema::hasColumn('stock_balances', 'quantity_on_hand')) {
            $insertData['quantity_on_hand'] = $newStock / 1000.0;
        }

        DB::table('stock_balances')->insert($insertData);

        return $newStock;
    }

    /**
     * Get current stock balance for a product/variant.
     */
    protected function getStockBalance(string $businessId, ?string $outletId, string $productId, ?string $variantId): float
    {
        if (! DB::getSchemaBuilder()->hasTable('stock_balances')) {
            return 0.0;
        }

        $stockSvc = new InventoryStockService;
        $target = $stockSvc->inspectStockTarget($businessId, (string) ($outletId ?? ''), $productId, $variantId);

        return (float) $target['totalMilli'];
    }

    /**
     * Update customer balance record and return balance after.
     */
    protected function updateCustomerBalance(string $businessId, string $customerId, float $amountChange): ?float
    {
        if (! DB::getSchemaBuilder()->hasTable('customer_balances')) {
            return null;
        }

        $balRow = DB::table('customer_balances')
            ->where('business_id', $businessId)
            ->where(function ($q) use ($customerId) {
                $q->where('id', $customerId)
                    ->orWhere('payload->fields->customerId', $customerId);
            })
            ->lockForUpdate()
            ->first();

        if ($balRow) {
            $payload = json_decode($balRow->payload, true) ?: [];
            $fields = $payload['fields'] ?? [];
            $curDue = ((float) ($fields['duePaise'] ?? 0)) / 100.0;
            $newDue = max(0.0, $curDue + $amountChange);

            $fields['duePaise'] = (int) round($newDue * 100);
            $fields['updatedAt'] = Carbon::now()->toIso8601String();
            $payload['fields'] = $fields;

            DB::table('customer_balances')->where('id', $balRow->id)->update([
                'updated_at' => Carbon::now()->toDateTimeString(),
                'payload' => json_encode($payload),
            ]);

            return $newDue;
        }

        return null;
    }

    /**
     * Update supplier balance record and return balance after.
     */
    protected function updateSupplierBalance(string $businessId, string $supplierId, float $amountChange): ?float
    {
        if (! DB::getSchemaBuilder()->hasTable('supplier_balances')) {
            return null;
        }

        $balRow = DB::table('supplier_balances')
            ->where('business_id', $businessId)
            ->where(function ($q) use ($supplierId) {
                $q->where('id', $supplierId)
                    ->orWhere('payload->fields->supplierId', $supplierId);
            })
            ->lockForUpdate()
            ->first();

        if ($balRow) {
            $payload = json_decode($balRow->payload, true) ?: [];
            $fields = $payload['fields'] ?? [];
            $curBal = ((float) ($fields['balance'] ?? $fields['payableAmount'] ?? 0));
            $newBal = max(0.0, $curBal + $amountChange);

            $fields['balance'] = $newBal;
            $fields['payableAmount'] = $newBal;
            $fields['updatedAt'] = Carbon::now()->toIso8601String();
            $payload['fields'] = $fields;

            DB::table('supplier_balances')->where('id', $balRow->id)->update([
                'updated_at' => Carbon::now()->toDateTimeString(),
                'payload' => json_encode($payload),
            ]);

            return $newBal;
        }

        return null;
    }

    /**
     * Generate consecutive return number per user and type (e.g. SR-0001 or PR-0001).
     */
    protected function generateReturnNumber(string $userId, string $businessId, string $type): string
    {
        $prefix = ($type === 'sale_return') ? 'SR' : 'PR';

        $count = ReturnModel::where('user_id', $userId)
            ->where('type', $type)
            ->count();

        $nextSeq = $count + 1;

        return sprintf('%s-%04d', $prefix, $nextSeq);
    }
}
