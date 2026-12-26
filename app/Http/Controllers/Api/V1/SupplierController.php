<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\ApiIdempotencyService;
use App\Services\IdempotencyAbortResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupplierController extends Controller
{
    private function supplierBelongsToBusiness(string $supplierId, ?object $supplierRow, string $businessId): bool
    {
        if ($supplierRow && isset($supplierRow->business_id) && (string) $supplierRow->business_id === $businessId) {
            return true;
        }

        return DB::table('supplier_businesses')
            ->where('business_id', $businessId)
            ->where('is_deleted', 0)
            ->where(function ($q) use ($supplierId, $businessId) {
                $q->where('id', "{$supplierId}_{$businessId}")
                    ->orWhere('id', 'LIKE', "{$supplierId}_%")
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.supplierId')) = ?", [$supplierId]);
            })
            ->exists();
    }

    /**
     * List suppliers for a business with balance and search filter.
     */
    public function index(Request $request): JsonResponse
    {
        $businessId = $request->query('business_id') ?? $request->query('businessId') ?? $request->header('X-Business-Id');
        $search = trim((string) ($request->query('search') ?? $request->query('q') ?? ''));
        $statusFilter = strtoupper((string) ($request->query('status') ?? 'ACTIVE'));

        $user = $request->user();
        if (! $businessId) {
            $businessId = $user ? $user->defaultBusinessId() : null;
        }

        if (! $businessId || ($user && ! $user->canAccessBusiness($businessId))) {
            return ApiResponse::success([], 'No active business selected or unauthorized.');
        }

        // 1. Fetch balances and approved unpaid bills for this business. The
        // bill total keeps Pay Due available if a legacy balance snapshot is stale.
        $billDuesBySupplier = [];
        $isStaffRequest = strtoupper((string) $request->user()?->role) === 'STAFF';
        $billRows = DB::table('purchase_bills')
            ->where('business_id', $businessId)
            ->when($isStaffRequest && $request->query('outlet_id'), fn ($query, $outletId) => $query->where('outlet_id', $outletId))
            ->where('is_deleted', 0)
            ->where('payload->fields->status', 'APPROVED')
            ->get();
        foreach ($billRows as $billRow) {
            $billFields = json_decode($billRow->payload, true)['fields'] ?? [];
            $supplierId = (string) ($billFields['supplierId'] ?? '');
            if ($supplierId === '') {
                continue;
            }
            $grand = (int) ($billFields['grandTotal'] ?? 0);
            $paid = (int) ($billFields['paidAmount'] ?? 0);
            $due = max(0, (int) ($billFields['outstandingAmount'] ?? ($grand - $paid)));
            if ($due > 0) {
                $billDuesBySupplier[$supplierId] = ($billDuesBySupplier[$supplierId] ?? 0) + $due;
            }
        }

        $balanceRows = DB::table('supplier_balances')
            ->where('business_id', $businessId)
            ->where('is_deleted', 0)
            ->get();

        $balancesBySupplier = [];
        foreach ($balanceRows as $bRow) {
            $bPayload = json_decode($bRow->payload, true) ?: [];
            $bFields = $bPayload['fields'] ?? [];
            $sId = (string) ($bFields['supplierId'] ?? '');
            if (! $sId && str_contains($bRow->id, '_')) {
                $sId = explode('_', $bRow->id)[0];
            }
            if ($sId) {
                $balancesBySupplier[$sId] = [
                    'totalPayable' => $isStaffRequest
                        ? (int) ($billDuesBySupplier[$sId] ?? 0)
                        : max(
                            (int) ($bFields['totalPayable'] ?? 0),
                            (int) ($billDuesBySupplier[$sId] ?? 0),
                        ),
                    'unallocatedAdvance' => (int) ($bFields['unallocatedAdvance'] ?? 0),
                    'unallocatedReturnCredit' => (int) ($bFields['unallocatedReturnCredit'] ?? 0),
                    'unallocatedSupplierCredit' => (int) ($bFields['unallocatedSupplierCredit'] ?? 0),
                ];
            }
        }

        // 2. Fetch business relations from supplier_businesses
        $relationRows = DB::table('supplier_businesses')
            ->where('business_id', $businessId)
            ->where('is_deleted', 0)
            ->get();

        $relationsBySupplier = [];
        $supplierIds = [];
        foreach ($relationRows as $rRow) {
            $rPayload = json_decode($rRow->payload, true) ?: [];
            $rFields = $rPayload['fields'] ?? [];
            $sId = (string) ($rFields['supplierId'] ?? '');
            if (! $sId && str_contains($rRow->id, '_')) {
                $sId = explode('_', $rRow->id)[0];
            }
            if ($sId) {
                $supplierIds[] = $sId;
                $relationsBySupplier[$sId] = [
                    'creditLimit' => (int) ($rFields['creditLimit'] ?? 0),
                    'paymentTerms' => (int) ($rFields['paymentTerms'] ?? $rFields['paymentTermsDays'] ?? 0),
                    'openingBalance' => (int) ($rFields['openingBalance'] ?? 0),
                    'preferred' => (bool) ($rFields['preferred'] ?? false),
                    'status' => (string) ($rFields['status'] ?? $rRow->status ?? 'ACTIVE'),
                ];
            }
        }

        // 3. Fetch suppliers
        $suppliersQuery = DB::table('suppliers')
            ->where('is_deleted', 0);

        if (! empty($supplierIds)) {
            $suppliersQuery->where(function ($q) use ($supplierIds, $businessId) {
                $q->whereIn('id', $supplierIds)
                    ->orWhere('business_id', $businessId);
            });
        } else {
            $suppliersQuery->where('business_id', $businessId);
        }

        $suppliers = $suppliersQuery->orderBy('created_at', 'desc')->get();

        $data = [];
        foreach ($suppliers as $row) {
            $payload = json_decode($row->payload, true) ?: [];
            $fields = $payload['fields'] ?? [];

            $name = (string) ($fields['name'] ?? '');
            $contactName = (string) ($fields['contactName'] ?? $fields['contactPerson'] ?? '');
            $mobile = (string) ($fields['mobile'] ?? $fields['phone'] ?? '');
            $email = (string) ($fields['email'] ?? '');
            $gstin = (string) ($fields['gstin'] ?? '');
            $pan = (string) ($fields['pan'] ?? '');
            $stateCode = (string) ($fields['stateCode'] ?? '');
            $supplierType = (string) ($fields['supplierType'] ?? 'Supplier');
            $address = (string) ($fields['address'] ?? '');
            $status = (string) ($fields['status'] ?? $row->status ?? 'ACTIVE');
            $tenantId = (string) ($fields['tenantId'] ?? $fields['ownerUid'] ?? '');

            if ($search !== '') {
                $searchLower = strtolower($search);
                $matches = str_contains(strtolower($name), $searchLower)
                    || str_contains(strtolower($mobile), $searchLower)
                    || str_contains(strtolower($gstin), $searchLower)
                    || str_contains(strtolower($contactName), $searchLower);
                if (! $matches) {
                    continue;
                }
            }

            $rel = $relationsBySupplier[$row->id] ?? [
                'creditLimit' => 0,
                'paymentTerms' => 0,
                'openingBalance' => 0,
                'preferred' => false,
                'status' => $status,
            ];
            $status = strtoupper((string) $rel['status']);
            if ($statusFilter !== 'ALL' && $status !== $statusFilter) {
                continue;
            }

            $bal = $balancesBySupplier[$row->id] ?? [
                'totalPayable' => 0,
                'unallocatedAdvance' => 0,
            ];

            $data[] = [
                'supplierId' => $row->id,
                'tenantId' => $tenantId,
                'businessId' => $businessId,
                'name' => $name,
                'contactPerson' => $contactName ?: null,
                'contactName' => $contactName ?: null,
                'mobile' => $mobile ?: null,
                'phone' => $mobile ?: null,
                'whatsapp' => $fields['whatsapp'] ?? null,
                'email' => $email ?: null,
                'upiId' => $fields['upiId'] ?? null,
                'gstin' => $gstin ?: null,
                'pan' => $pan ?: null,
                'stateCode' => $stateCode ?: null,
                'supplierType' => $supplierType,
                'address' => $address ?: null,
                'creditLimit' => $rel['creditLimit'],
                'paymentTerms' => $rel['paymentTerms'],
                'paymentTermsDays' => $rel['paymentTerms'],
                'openingBalance' => $rel['openingBalance'],
                'preferred' => $rel['preferred'],
                'totalPayable' => $bal['totalPayable'],
                'unallocatedAdvance' => $bal['unallocatedAdvance'],
                'status' => $status,
                'createdAt' => $row->created_at,
                'updatedAt' => $row->updated_at,
            ];
        }
        foreach ($billDuesBySupplier as $supplierId => $billDue) {
            $balancesBySupplier[$supplierId] ??= [
                'totalPayable' => $billDue,
                'unallocatedAdvance' => 0,
                'unallocatedReturnCredit' => 0,
                'unallocatedSupplierCredit' => 0,
            ];
        }

        return ApiResponse::success($data, 'Suppliers retrieved successfully.');
    }

    /**
     * Show single supplier profile and financials.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $businessId = $request->query('business_id') ?? $request->header('X-Business-Id');
        if (! $businessId) {
            $businessId = $user ? $user->defaultBusinessId() : null;
        }

        if (! $businessId || ($user && ! $user->canAccessBusiness($businessId))) {
            return ApiResponse::error('Unauthorized access to this supplier or invalid business.', 403, null, 'FORBIDDEN');
        }

        $row = DB::table('suppliers')
            ->where('id', $id)
            ->where('is_deleted', 0)
            ->first();

        if (! $row) {
            return ApiResponse::error('Supplier not found.', 404, null, 'NOT_FOUND');
        }

        $payload = json_decode($row->payload, true) ?: [];
        $fields = $payload['fields'] ?? [];

        // Check relation
        $relRow = DB::table('supplier_businesses')
            ->where('business_id', $businessId)
            ->where(function ($q) use ($id, $businessId) {
                $q->where('id', "{$id}_{$businessId}")
                    ->orWhere('id', 'LIKE', "{$id}_%")
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.supplierId')) = ?", [$id]);
            })
            ->where('is_deleted', 0)
            ->first();

        if (! $relRow && (string) ($row->business_id ?? '') !== (string) $businessId) {
            return ApiResponse::error('Unauthorized access to this supplier.', 403, null, 'FORBIDDEN');
        }

        $relFields = $relRow ? (json_decode($relRow->payload, true)['fields'] ?? []) : [];

        // Check balance
        $balRow = DB::table('supplier_balances')
            ->where('business_id', $businessId)
            ->where(function ($q) use ($id) {
                $q->where('id', 'LIKE', "{$id}_%")
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.supplierId')) = ?", [$id]);
            })
            ->first();

        $balFields = $balRow ? (json_decode($balRow->payload, true)['fields'] ?? []) : [];

        $data = [
            'supplierId' => $row->id,
            'tenantId' => $fields['tenantId'] ?? $fields['ownerUid'] ?? '',
            'businessId' => $businessId,
            'name' => $fields['name'] ?? '',
            'contactPerson' => $fields['contactName'] ?? $fields['contactPerson'] ?? null,
            'mobile' => $fields['mobile'] ?? $fields['phone'] ?? null,
            'email' => $fields['email'] ?? null,
            'gstin' => $fields['gstin'] ?? null,
            'pan' => $fields['pan'] ?? null,
            'stateCode' => $fields['stateCode'] ?? null,
            'supplierType' => $fields['supplierType'] ?? 'Supplier',
            'address' => $fields['address'] ?? null,
            'creditLimit' => (int) ($relFields['creditLimit'] ?? 0),
            'paymentTerms' => (int) ($relFields['paymentTerms'] ?? $relFields['paymentTermsDays'] ?? 0),
            'openingBalance' => (int) ($relFields['openingBalance'] ?? 0),
            'preferred' => (bool) ($relFields['preferred'] ?? false),
            'totalPayable' => (int) ($balFields['totalPayable'] ?? 0),
            'unallocatedAdvance' => (int) ($balFields['unallocatedAdvance'] ?? 0),
            'status' => $fields['status'] ?? $row->status ?? 'ACTIVE',
            'createdAt' => $row->created_at,
            'updatedAt' => $row->updated_at,
        ];

        return ApiResponse::success($data, 'Supplier profile retrieved successfully.');
    }

    /**
     * Register a new supplier.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => 'required|string',
            'name' => 'required|string|min:2|max:255',
            'contact_person' => 'nullable|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'mobile' => 'nullable|string|max:20',
            'phone' => 'nullable|string|max:20',
            'whatsapp' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'upi_id' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]{2,256}@[A-Za-z0-9.-]{2,64}$/'],
            'gstin' => 'nullable|string|max:15',
            'pan' => 'nullable|string|max:10',
            'state_code' => 'nullable|string|max:10',
            'supplier_type' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:500',
            'credit_limit' => 'nullable|integer|min:0',
            'payment_terms_days' => 'nullable|integer|min:0',
            'opening_balance' => 'nullable|integer|min:0',
            'preferred' => 'nullable|boolean',
            'idempotency_key' => 'nullable|string|max:120',
        ]);

        $businessId = $validated['business_id'];
        $user = $request->user();
        if ($user && ! $user->canAccessBusiness($businessId)) {
            return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
        }
        $userId = (string) ($user?->id ?? 'SYSTEM');
        $name = trim($validated['name']);
        $mobile = ! empty($validated['mobile']) ? preg_replace('/\D/', '', $validated['mobile']) : (! empty($validated['phone']) ? preg_replace('/\D/', '', $validated['phone']) : null);
        $whatsapp = ! empty($validated['whatsapp']) ? preg_replace('/\D/', '', (string) $validated['whatsapp']) : null;
        $gstin = ! empty($validated['gstin']) ? strtoupper(trim($validated['gstin'])) : null;
        $email = ! empty($validated['email']) ? strtolower(trim($validated['email'])) : null;
        $pan = ! empty($validated['pan']) ? strtoupper(trim($validated['pan'])) : null;
        $contactPerson = $validated['contact_person'] ?? $validated['contact_name'] ?? null;
        $creditLimit = (int) ($validated['credit_limit'] ?? 0);
        $paymentTerms = (int) ($validated['payment_terms_days'] ?? 0);
        $openingBalance = (int) ($validated['opening_balance'] ?? 0);
        $preferred = (bool) ($validated['preferred'] ?? false);
        $upiId = ! empty($validated['upi_id']) ? trim((string) $validated['upi_id']) : null;
        $stateCode = ! empty($validated['state_code']) ? trim((string) $validated['state_code']) : null;
        $supplierType = ! empty($validated['supplier_type']) ? trim((string) $validated['supplier_type']) : 'Supplier';
        $address = ! empty($validated['address']) ? trim((string) $validated['address']) : null;

        $idempotencyService = app(ApiIdempotencyService::class);
        $idempotencyKey = $idempotencyService->resolveKey($request);
        $canonicalPayload = [
            'business_id' => $businessId,
            'name' => strtolower($name),
            'contact_person' => $contactPerson !== null ? trim((string) $contactPerson) : null,
            'mobile' => $mobile,
            'whatsapp' => $whatsapp,
            'email' => $email,
            'upi_id' => $upiId,
            'gstin' => $gstin,
            'pan' => $pan,
            'state_code' => $stateCode,
            'supplier_type' => $supplierType,
            'address' => $address,
            'credit_limit' => $creditLimit,
            'payment_terms_days' => $paymentTerms,
            'opening_balance' => $openingBalance,
            'preferred' => $preferred,
        ];

        return $idempotencyService->execute(
            userId: $userId,
            businessId: (string) $businessId,
            operation: 'supplier_create',
            idempotencyKey: $idempotencyKey,
            canonicalPayload: $canonicalPayload,
            callback: function () use (
                $businessId,
                $userId,
                $name,
                $mobile,
                $whatsapp,
                $gstin,
                $email,
                $pan,
                $contactPerson,
                $creditLimit,
                $paymentTerms,
                $openingBalance,
                $preferred,
                $upiId,
                $stateCode,
                $supplierType,
                $address
            ): array {
                // Check duplicate name or GSTIN within this business
                $businessSupplierIds = DB::table('supplier_businesses')
                    ->where('business_id', $businessId)
                    ->where('is_deleted', 0)
                    ->pluck('payload')
                    ->map(function ($p) {
                        $d = json_decode((string) $p, true) ?: [];

                        return $d['fields']['supplierId'] ?? null;
                    })
                    ->filter()
                    ->values()
                    ->all();

                $existing = DB::table('suppliers')
                    ->where('is_deleted', 0)
                    ->where(function ($q) use ($businessId, $businessSupplierIds) {
                        $q->where('business_id', $businessId);
                        if (! empty($businessSupplierIds)) {
                            $q->orWhereIn('id', $businessSupplierIds);
                        }
                    })
                    ->where(function ($q) use ($name, $gstin, $mobile) {
                        $q->whereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.name'))) = ?", [strtolower($name)]);
                        if ($gstin) {
                            $q->orWhereRaw("UPPER(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.gstin'))) = ?", [$gstin]);
                        }
                        if ($mobile) {
                            $q->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.mobile')) = ?", [$mobile]);
                        }
                    })
                    ->first();

                if ($existing) {
                    throw new IdempotencyAbortResponseException(ApiResponse::error(
                        'A supplier with this name, GSTIN, or contact number already exists.',
                        422,
                        ['name' => ['A supplier with this name, GSTIN, or contact number already exists.']],
                        'VALIDATION_FAILED'
                    ));
                }

                $supplierId = 'SUP-'.strtoupper(Str::random(32));
                $supplierBusinessId = "{$supplierId}_{$businessId}";
                $now = now()->toIso8601String();
                $dbNow = now();

                $supplierFields = [
                    'supplierId' => $supplierId,
                    'tenantId' => $userId,
                    'ownerUid' => $userId,
                    'name' => $name,
                    'contactName' => $contactPerson,
                    'mobile' => $mobile,
                    'whatsapp' => $whatsapp,
                    'email' => $email,
                    'upiId' => $upiId,
                    'gstin' => $gstin,
                    'pan' => $pan,
                    'stateCode' => $stateCode,
                    'supplierType' => $supplierType,
                    'address' => $address,
                    'status' => 'ACTIVE',
                    'createdAt' => $now,
                    'createdBy' => $userId,
                    'updatedAt' => $now,
                    'updatedBy' => $userId,
                ];

                $relationFields = [
                    'supplierBusinessId' => $supplierBusinessId,
                    'tenantId' => $userId,
                    'ownerUid' => $userId,
                    'supplierId' => $supplierId,
                    'businessId' => $businessId,
                    'creditLimit' => $creditLimit,
                    'paymentTerms' => $paymentTerms,
                    'openingBalance' => $openingBalance,
                    'preferred' => $preferred,
                    'status' => 'ACTIVE',
                    'createdAt' => $now,
                    'createdBy' => $userId,
                    'updatedAt' => $now,
                    'updatedBy' => $userId,
                ];

                $balanceFields = [
                    'supplierBusinessId' => $supplierBusinessId,
                    'tenantId' => $userId,
                    'ownerUid' => $userId,
                    'businessId' => $businessId,
                    'supplierId' => $supplierId,
                    'totalPayable' => $openingBalance,
                    'unallocatedAdvance' => 0,
                    'unallocatedReturnCredit' => 0,
                    'unallocatedSupplierCredit' => 0,
                    'updatedAt' => $now,
                ];

                // 1. Insert into suppliers
                DB::table('suppliers')->insert([
                    'id' => $supplierId,
                    'document_path' => "suppliers/{$supplierId}",
                    'business_id' => $businessId,
                    'outlet_id' => '',
                    'status' => 'ACTIVE',
                    'created_at' => $dbNow,
                    'updated_at' => $dbNow,
                    'is_deleted' => 0,
                    'payload' => json_encode(['fields' => $supplierFields]),
                ]);

                // 2. Insert into supplier_businesses
                DB::table('supplier_businesses')->insert([
                    'id' => $supplierBusinessId,
                    'document_path' => "supplier_businesses/{$supplierBusinessId}",
                    'business_id' => $businessId,
                    'outlet_id' => '',
                    'status' => 'ACTIVE',
                    'created_at' => $dbNow,
                    'updated_at' => $dbNow,
                    'is_deleted' => 0,
                    'payload' => json_encode(['fields' => $relationFields]),
                ]);

                // 3. Insert into supplier_balances
                DB::table('supplier_balances')->insert([
                    'id' => $supplierBusinessId,
                    'document_path' => "supplier_balances/{$supplierBusinessId}",
                    'business_id' => $businessId,
                    'outlet_id' => '',
                    'status' => 'ACTIVE',
                    'created_at' => $dbNow,
                    'updated_at' => $dbNow,
                    'is_deleted' => 0,
                    'payload' => json_encode(['fields' => $balanceFields]),
                ]);

                // 4. Ledger opening balance entry if applicable
                if ($openingBalance > 0) {
                    $ledgerId = "OPENING_{$supplierBusinessId}";
                    $ledgerFields = [
                        'ledgerEntryId' => $ledgerId,
                        'tenantId' => $userId,
                        'businessId' => $businessId,
                        'supplierBusinessId' => $supplierBusinessId,
                        'supplierId' => $supplierId,
                        'entryType' => 'OPENING_BALANCE',
                        'referenceType' => 'OPENING_BALANCE',
                        'referenceId' => $supplierBusinessId,
                        'debit' => 0,
                        'credit' => $openingBalance,
                        'transactionDate' => $now,
                        'createdAt' => $now,
                        'createdBy' => $userId,
                        'isReversal' => false,
                    ];

                    DB::table('supplier_ledger_entries')->insert([
                        'id' => $ledgerId,
                        'document_path' => "supplier_ledger_entries/{$ledgerId}",
                        'business_id' => $businessId,
                        'outlet_id' => '',
                        'status' => 'POSTED',
                        'created_at' => $dbNow,
                        'updated_at' => $dbNow,
                        'is_deleted' => 0,
                        'payload' => json_encode(['fields' => $ledgerFields]),
                    ]);
                }

                $data = [
                    'supplierId' => $supplierId,
                    'tenantId' => $userId,
                    'businessId' => $businessId,
                    'name' => $name,
                    'contactPerson' => $contactPerson,
                    'mobile' => $mobile,
                    'whatsapp' => $whatsapp,
                    'email' => $email,
                    'upiId' => $upiId,
                    'gstin' => $gstin,
                    'pan' => $pan,
                    'stateCode' => $stateCode,
                    'supplierType' => $supplierType,
                    'address' => $address,
                    'creditLimit' => $creditLimit,
                    'paymentTerms' => $paymentTerms,
                    'paymentTermsDays' => $paymentTerms,
                    'openingBalance' => $openingBalance,
                    'preferred' => $preferred,
                    'totalPayable' => $openingBalance,
                    'unallocatedAdvance' => 0,
                    'status' => 'ACTIVE',
                ];

                return [
                    'resource_id' => $supplierId,
                    'data' => ['supplier' => $data],
                    'message' => 'Supplier created successfully.',
                ];
            }
        );
    }

    /**
     * Update supplier profile and relation terms.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => 'nullable|string',
            'name' => 'required|string|min:2|max:255',
            'contact_person' => 'nullable|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'mobile' => 'nullable|string|max:20',
            'phone' => 'nullable|string|max:20',
            'whatsapp' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'upi_id' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]{2,256}@[A-Za-z0-9.-]{2,64}$/'],
            'gstin' => 'nullable|string|max:15',
            'pan' => 'nullable|string|max:10',
            'state_code' => 'nullable|string|max:10',
            'supplier_type' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:500',
            'credit_limit' => 'nullable|integer|min:0',
            'payment_terms_days' => 'nullable|integer|min:0',
            'preferred' => 'nullable|boolean',
        ]);

        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $row = DB::table('suppliers')->where('id', $id)->where('is_deleted', 0)->first();
        if (! $row) {
            return ApiResponse::error('Supplier not found.', 404, null, 'NOT_FOUND');
        }

        $businessId = trim((string) ($validated['business_id'] ?? $request->header('X-Business-Id') ?? $row->business_id ?? $user->defaultBusinessId() ?? ''));
        if ($businessId === '' || ! $user->canAccessBusiness($businessId)) {
            return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
        }

        if (! $this->supplierBelongsToBusiness($id, $row, $businessId)) {
            return ApiResponse::error('Unauthorized access to this supplier.', 403, null, 'FORBIDDEN');
        }

        $name = trim($validated['name']);
        $mobile = ! empty($validated['mobile']) ? preg_replace('/\D/', '', $validated['mobile']) : (! empty($validated['phone']) ? preg_replace('/\D/', '', $validated['phone']) : null);
        $gstin = ! empty($validated['gstin']) ? strtoupper(trim($validated['gstin'])) : null;
        $email = ! empty($validated['email']) ? strtolower(trim($validated['email'])) : null;

        // Check duplicate on other suppliers within the same business
        $businessSupplierIds = DB::table('supplier_businesses')
            ->where('business_id', $businessId)
            ->where('is_deleted', 0)
            ->pluck('payload')
            ->map(function ($p) {
                $d = json_decode((string) $p, true) ?: [];

                return $d['fields']['supplierId'] ?? null;
            })
            ->filter()
            ->values()
            ->all();

        $conflict = DB::table('suppliers')
            ->where('id', '!=', $id)
            ->where('is_deleted', 0)
            ->where(function ($q) use ($businessId, $businessSupplierIds) {
                $q->where('business_id', $businessId);
                if (! empty($businessSupplierIds)) {
                    $q->orWhereIn('id', $businessSupplierIds);
                }
            })
            ->where(function ($q) use ($name, $gstin) {
                $q->whereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.name'))) = ?", [strtolower($name)]);
                if ($gstin) {
                    $q->orWhereRaw("UPPER(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.gstin'))) = ?", [$gstin]);
                }
            })
            ->first();

        if ($conflict) {
            return ApiResponse::error(
                'Another supplier with this name or GSTIN already exists.',
                422,
                ['name' => ['Another supplier with this name or GSTIN already exists.']],
                'VALIDATION_FAILED'
            );
        }

        $payload = json_decode($row->payload, true) ?: [];
        $fields = $payload['fields'] ?? [];
        $now = now()->toIso8601String();

        $fields['name'] = $name;
        $fields['contactName'] = $validated['contact_person'] ?? $validated['contact_name'] ?? ($fields['contactName'] ?? null);
        if ($mobile !== null) {
            $fields['mobile'] = $mobile;
        }
        if (isset($validated['whatsapp'])) {
            $fields['whatsapp'] = $validated['whatsapp'];
        }
        if ($email !== null) {
            $fields['email'] = $email;
        }
        if (array_key_exists('upi_id', $validated)) {
            $fields['upiId'] = trim((string) $validated['upi_id']);
        }
        if ($gstin !== null) {
            $fields['gstin'] = $gstin;
        }
        if (isset($validated['pan'])) {
            $fields['pan'] = strtoupper(trim($validated['pan']));
        }
        if (isset($validated['state_code'])) {
            $fields['stateCode'] = trim($validated['state_code']);
        }
        if (isset($validated['supplier_type'])) {
            $fields['supplierType'] = trim($validated['supplier_type']);
        }
        if (isset($validated['address'])) {
            $fields['address'] = trim($validated['address']);
        }
        $fields['updatedAt'] = $now;

        $payload['fields'] = $fields;

        DB::table('suppliers')->where('id', $id)->update([
            'updated_at' => now(),
            'payload' => json_encode($payload),
        ]);

        // Update relation if exists
        $relRow = DB::table('supplier_businesses')
            ->where('business_id', $businessId)
            ->where(function ($q) use ($id) {
                $q->where('id', 'LIKE', "{$id}_%")
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.supplierId')) = ?", [$id]);
            })
            ->first();

        if ($relRow) {
            $relPayload = json_decode($relRow->payload, true) ?: [];
            $relFields = $relPayload['fields'] ?? [];
            if (isset($validated['credit_limit'])) {
                $relFields['creditLimit'] = (int) $validated['credit_limit'];
            }
            if (isset($validated['payment_terms_days'])) {
                $relFields['paymentTerms'] = (int) $validated['payment_terms_days'];
                $relFields['paymentTermsDays'] = (int) $validated['payment_terms_days'];
            }
            if (isset($validated['preferred'])) {
                $relFields['preferred'] = (bool) $validated['preferred'];
            }
            $relFields['updatedAt'] = $now;
            $relPayload['fields'] = $relFields;

            DB::table('supplier_businesses')->where('id', $relRow->id)->update([
                'updated_at' => now(),
                'payload' => json_encode($relPayload),
            ]);
        }

        return ApiResponse::success([
            'supplier' => [
                'supplierId' => $id,
                'name' => $name,
                'mobile' => $fields['mobile'] ?? null,
                'email' => $fields['email'] ?? null,
                'upiId' => $fields['upiId'] ?? null,
                'gstin' => $fields['gstin'] ?? null,
                'status' => $fields['status'] ?? 'ACTIVE',
            ],
        ], 'Supplier updated successfully.');
    }

    /**
     * Soft delete a supplier.
     */
    public function setStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => 'required|string',
            'is_active' => 'required|boolean',
        ]);
        $businessId = $validated['business_id'];
        $user = $request->user();
        if ($user && ! $user->canAccessBusiness($businessId)) {
            return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
        }
        $relation = DB::table('supplier_businesses')
            ->where('business_id', $businessId)
            ->where('is_deleted', 0)
            ->where(function ($query) use ($id) {
                $query->where('id', 'LIKE', "{$id}_%")
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.supplierId')) = ?", [$id]);
            })
            ->first();

        if (! $relation) {
            return ApiResponse::error('Supplier is not linked to this business.', 404, null, 'NOT_FOUND');
        }

        $status = $validated['is_active'] ? 'ACTIVE' : 'INACTIVE';
        $payload = json_decode((string) $relation->payload, true) ?: [];
        $fields = $payload['fields'] ?? [];
        $fields['status'] = $status;
        $fields['updatedAt'] = now()->toIso8601String();
        $payload['fields'] = $fields;
        DB::table('supplier_businesses')->where('id', $relation->id)->update([
            'status' => $status,
            'updated_at' => now(),
            'payload' => json_encode($payload),
        ]);

        return ApiResponse::success(['supplierId' => $id, 'status' => $status], 'Supplier status updated.');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $supplier = DB::table('suppliers')->where('id', $id)->first();
        if (! $supplier) {
            return ApiResponse::error('Supplier not found.', 404, null, 'NOT_FOUND');
        }

        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $accessibleBusinessIds = $user->isAdmin() ? null : $user->accessibleBusinessIds();
        if ($accessibleBusinessIds !== null) {
            $linkedAccessible = DB::table('supplier_businesses')
                ->whereIn('business_id', $accessibleBusinessIds)
                ->where('is_deleted', 0)
                ->where(function ($query) use ($id) {
                    $query->where('id', 'LIKE', "{$id}_%")
                        ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.supplierId')) = ?", [$id]);
                })
                ->exists();
            $ownsSupplierRow = isset($supplier->business_id) && $user->canAccessBusiness((string) $supplier->business_id);
            if (! $linkedAccessible && ! $ownsSupplierRow) {
                return ApiResponse::error('Unauthorized to delete this supplier.', 403, null, 'FORBIDDEN');
            }
        }

        DB::transaction(function () use ($id, $accessibleBusinessIds) {
            $relQuery = DB::table('supplier_businesses')
                ->where(function ($query) use ($id) {
                    $query->where('id', 'LIKE', "{$id}_%")
                        ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.supplierId')) = ?", [$id]);
                });

            if ($accessibleBusinessIds !== null) {
                $relQuery->whereIn('business_id', $accessibleBusinessIds);
            }

            $relQuery->update([
                'is_deleted' => 1,
                'status' => 'INACTIVE',
                'updated_at' => now(),
            ]);

            $remainingActiveLinks = DB::table('supplier_businesses')
                ->where('is_deleted', 0)
                ->where(function ($query) use ($id) {
                    $query->where('id', 'LIKE', "{$id}_%")
                        ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.supplierId')) = ?", [$id]);
                })
                ->exists();

            if (! $remainingActiveLinks) {
                DB::table('suppliers')->where('id', $id)->update([
                    'is_deleted' => 1,
                    'status' => 'INACTIVE',
                    'updated_at' => now(),
                ]);
            }
        });

        return ApiResponse::success(null, 'Supplier deleted successfully.');
    }

    /**
     * Get chronological supplier ledger entries.
     */
    public function ledger(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $businessId = $request->query('business_id') ?? $request->header('X-Business-Id');
        $outletId = $request->query('outlet_id') ?? $request->header('X-Outlet-Id');
        if (! $businessId) {
            $businessId = $user ? $user->defaultBusinessId() : null;
        }

        if (! $businessId || ! $user || ! $user->canAccessBusiness($businessId)) {
            return ApiResponse::error('Unauthorized access to this supplier ledger or invalid business.', 403, null, 'FORBIDDEN');
        }

        $supplierRow = DB::table('suppliers')->where('id', $id)->first();
        if (! $supplierRow || ! $this->supplierBelongsToBusiness($id, $supplierRow, (string) $businessId)) {
            return ApiResponse::error('Unauthorized access to this supplier ledger.', 403, null, 'FORBIDDEN');
        }

        // Auto-backfill any purchase_bills for this supplier that might be missing from supplier_ledger_entries
        $existingBills = DB::table('supplier_ledger_entries')
            ->where(function ($q) use ($id) {
                $q->where('payload->fields->supplierId', $id)
                    ->orWhere('payload->fields->supplier_id', $id)
                    ->orWhere('id', 'LIKE', "%_{$id}_%")
                    ->orWhere('id', 'LIKE', "OPENING_{$id}_%");
            })
            ->pluck('payload')
            ->map(function ($p) {
                $dec = json_decode($p, true) ?: [];

                return $dec['fields']['referenceId'] ?? null;
            })
            ->filter()
            ->values()
            ->all();

        $missingBills = DB::table('purchase_bills')
            ->where('payload->fields->supplierId', $id)
            ->when($businessId, fn ($query) => $query->where('business_id', $businessId))
            ->when($outletId && strtoupper($outletId) !== 'ALL', fn ($query) => $query->where('outlet_id', $outletId))
            ->whereNotIn('id', $existingBills)
            ->where('is_deleted', 0)
            ->get();

        foreach ($missingBills as $mb) {
            $mbPayload = json_decode($mb->payload, true) ?: [];
            $mbFields = $mbPayload['fields'] ?? [];
            $grandTotal = (int) ($mbFields['grandTotal'] ?? $mb->grand_total ?? 0);
            $created = $mbFields['createdAt'] ?? $mb->created_at ?? now()->toIso8601String();
            $supBizId = $mbFields['supplierBusinessId'] ?? "{$id}_{$businessId}";
            $ledgerBillId = "PURCHASE_BILL_{$mb->id}_1";

            $entryFields = [
                'ledgerEntryId' => $ledgerBillId,
                'tenantId' => $mbFields['tenantId'] ?? $mb->tenant_id ?? '',
                'businessId' => $businessId,
                'outletId' => $mbFields['outletId'] ?? $mb->outlet_id ?? '',
                'supplierId' => $id,
                'supplierBusinessId' => $supBizId,
                'entryType' => 'PURCHASE_BILL',
                'referenceType' => 'PURCHASE_BILL',
                'referenceId' => $mb->id,
                'debit' => 0,
                'credit' => $grandTotal,
                'transactionDate' => $created,
                'createdAt' => $created,
                'createdBy' => $mbFields['createdBy'] ?? 'SYSTEM',
                'isReversal' => false,
            ];

            DB::table('supplier_ledger_entries')->insertOrIgnore([
                'id' => $ledgerBillId,
                'document_path' => "supplier_ledger_entries/{$ledgerBillId}",
                'business_id' => $businessId,
                'outlet_id' => $mbFields['outletId'] ?? $mb->outlet_id ?? '',
                'status' => 'POSTED',
                'created_at' => $created,
                'updated_at' => $created,
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => $entryFields]),
            ]);
        }

        $query = DB::table('supplier_ledger_entries')
            ->where(function ($q) use ($id) {
                $q->where('payload->fields->supplierId', $id)
                    ->orWhere('payload->fields->supplier_id', $id)
                    ->orWhere('id', 'LIKE', "%_{$id}_%")
                    ->orWhere('id', 'LIKE', "OPENING_{$id}_%");
            });

        if ($businessId) {
            $query->where(function ($q) use ($businessId) {
                $q->where('business_id', $businessId)->orWhereNull('business_id');
            });
        }
        if ($outletId && strtoupper($outletId) !== 'ALL') {
            $query->where(function ($q) use ($outletId) {
                $q->where('outlet_id', $outletId)
                    ->orWhere('payload->fields->outletId', $outletId)
                    ->orWhere('payload->fields->outlet_id', $outletId);
            });
        }

        $entries = $query->orderBy('created_at', 'asc')->get();

        $billIds = [];
        $paymentIds = [];
        foreach ($entries as $row) {
            $payload = json_decode($row->payload, true) ?: [];
            $fields = $payload['fields'] ?? [];
            $refId = $fields['referenceId'] ?? '';
            $entryType = $fields['entryType'] ?? '';
            if ($refId) {
                if ($entryType === 'PURCHASE_BILL' || ($fields['credit'] ?? 0) > 0) {
                    $billIds[] = $refId;
                } else {
                    $paymentIds[] = $refId;
                }
            }
        }

        $billsMap = [];
        if (! empty($billIds)) {
            $bRows = DB::table('purchase_bills')->whereIn('id', array_unique($billIds))->get();
            foreach ($bRows as $b) {
                $bPayload = json_decode($b->payload, true) ?: [];
                $billsMap[$b->id] = $bPayload['fields'] ?? [];
            }
        }

        $paymentsMap = [];
        if (! empty($paymentIds)) {
            $pRows = DB::table('payments')->whereIn('id', array_unique($paymentIds))->get();
            foreach ($pRows as $p) {
                $pPayload = json_decode($p->payload, true) ?: [];
                $paymentsMap[$p->id] = $pPayload['fields'] ?? [];
            }
        }

        $data = $entries->map(function ($row) use ($billsMap, $paymentsMap) {
            $payload = json_decode($row->payload, true) ?: [];
            $fields = $payload['fields'] ?? [];
            $refId = $fields['referenceId'] ?? '';
            $entryType = $fields['entryType'] ?? 'PURCHASE_BILL';
            $debit = (int) ($fields['debit'] ?? 0);
            $credit = (int) ($fields['credit'] ?? 0);

            $voucherNo = $fields['voucherNumber'] ?? null;
            $paymentMode = $fields['paymentMode'] ?? null;
            $referenceNo = $fields['referenceNo'] ?? null;
            $itemsSummary = null;
            $particulars = $fields['particulars'] ?? null;

            if ($entryType === 'PURCHASE_BILL' || $credit > 0) {
                $bill = $billsMap[$refId] ?? null;
                if ($bill) {
                    $voucherNo = $bill['supplierInvoiceNumber'] ?? $bill['purchaseNumber'] ?? $refId;
                    $items = $bill['items'] ?? [];
                    $names = [];
                    foreach ($items as $item) {
                        $pName = $item['productName'] ?? '';
                        if ($pName) {
                            $names[] = $pName;
                        }
                    }
                    if (! empty($names)) {
                        $itemsSummary = implode(', ', array_slice($names, 0, 3));
                    }
                    $particulars = $voucherNo ? "Purchase Bill #{$voucherNo}".($itemsSummary ? " ({$itemsSummary})" : '') : 'Purchase Bill';
                } else {
                    $voucherNo = $refId;
                    $particulars = $refId ? "Purchase Bill #{$refId}" : 'Purchase Bill';
                }
            } elseif ($entryType === 'PAYMENT' || $entryType === 'SUPPLIER_PAYMENT' || $debit > 0) {
                $payment = $paymentsMap[$refId] ?? null;
                if ($payment) {
                    $paymentMode = $payment['paymentMethod'] ?? 'CASH';
                    $referenceNo = $payment['referenceNumber'] ?? null;
                    $particulars = $referenceNo ? "Payment ({$paymentMode}) Ref: {$referenceNo}" : "Supplier Payment ({$paymentMode})";
                } else {
                    $voucherNo = $refId;
                    $particulars = $refId ? "Supplier Payment #{$refId}" : 'Supplier Payment';
                }
            }

            return [
                'id' => $row->id,
                'ledgerEntryId' => $fields['ledgerEntryId'] ?? $row->id,
                'businessId' => $row->business_id,
                'outletId' => $fields['outletId'] ?? $row->outlet_id ?? '',
                'supplierId' => $fields['supplierId'] ?? '',
                'entryType' => $entryType,
                'referenceType' => $fields['referenceType'] ?? $entryType,
                'referenceId' => $refId,
                'debit' => $debit,
                'credit' => $credit,
                'transactionDate' => $fields['transactionDate'] ?? $row->created_at,
                'createdAt' => $fields['createdAt'] ?? $row->created_at,
                'createdBy' => $fields['createdBy'] ?? 'SYSTEM',
                'status' => $row->status ?? 'POSTED',
                'notes' => $fields['notes'] ?? null,
                'voucherNumber' => $voucherNo,
                'paymentMode' => $paymentMode,
                'referenceNo' => $referenceNo,
                'itemsSummary' => $itemsSummary,
                'particulars' => $particulars,
            ];
        });

        return ApiResponse::success($data, 'Supplier ledger entries retrieved successfully.');
    }

    /** List approved bills with an outstanding supplier balance. */
    public function outstandingBills(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $businessId = (string) ($request->query('business_id') ?? $request->input('business_id', ''));
        $outletId = (string) ($request->query('outlet_id') ?? $request->input('outlet_id', ''));
        if ($businessId === '' || $outletId === '') {
            return ApiResponse::error('A business and outlet context are required.', 422, null, 'WORKSPACE_REQUIRED');
        }
        if (! $user || ! $user->canAccessBusiness($businessId)) {
            return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
        }
        $outletExists = DB::table('outlets')
            ->where('id', $outletId)
            ->where('business_id', $businessId)
            ->where('is_deleted', 0)
            ->exists();
        if (! $outletExists) {
            return ApiResponse::error('Outlet does not belong to this business.', 403, null, 'FORBIDDEN');
        }
        $supplierRow = DB::table('suppliers')->where('id', $id)->first();
        if (! $supplierRow || ! $this->supplierBelongsToBusiness($id, $supplierRow, $businessId)) {
            return ApiResponse::error('Unauthorized access to this supplier.', 403, null, 'FORBIDDEN');
        }
        $supplierBusinessId = "{$id}_{$businessId}";
        $query = DB::table('purchase_bills')
            ->where('business_id', $businessId)
            ->where('is_deleted', 0)
            ->where('payload->fields->supplierBusinessId', $supplierBusinessId)
            ->where('payload->fields->status', 'APPROVED');
        if (strtoupper((string) $request->user()?->role) === 'STAFF') {
            $query->where('outlet_id', $outletId);
        }
        $rows = $query->get();
        $bills = [];
        foreach ($rows as $row) {
            $fields = json_decode($row->payload, true)['fields'] ?? [];
            $grand = (int) ($fields['grandTotal'] ?? 0);
            $paid = (int) ($fields['paidAmount'] ?? 0);
            $due = max(0, (int) ($fields['outstandingAmount'] ?? ($grand - $paid)));
            if ($due <= 0) {
                continue;
            }
            $fields['purchaseBillId'] = $row->id;
            $fields['outstandingAmount'] = $due;
            $bills[] = $fields;
        }
        usort($bills, fn ($a, $b) => strcmp(
            (string) ($a['invoiceDate'] ?? $a['createdAt'] ?? ''),
            (string) ($b['invoiceDate'] ?? $b['createdAt'] ?? '')
        ));

        return ApiResponse::success($bills, 'Outstanding supplier bills retrieved successfully.');
    }

    /**
     * Record payment to a supplier.
     */
    public function recordPayment(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => 'required|string',
            'outlet_id' => 'nullable|string',
            'purchase_bill_id' => 'nullable|string',
            'amount' => 'required|integer|min:1',
            'payment_mode' => 'nullable|string|in:CASH,UPI,BANK_TRANSFER,CHEQUE,CARD',
            'reference_no' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
            'payment_date' => 'nullable|date',
            'allow_advance' => 'nullable|boolean',
        ]);

        $businessId = $validated['business_id'];
        $user = $request->user();
        if (! $user || ! $user->canAccessBusiness($businessId)) {
            return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
        }
        $outletId = (string) ($validated['outlet_id'] ?? '');
        if ($outletId !== '') {
            $outletExists = DB::table('outlets')
                ->where('id', $outletId)
                ->where('business_id', $businessId)
                ->where('is_deleted', 0)
                ->exists();
            if (! $outletExists) {
                return ApiResponse::error('Outlet does not belong to this business.', 403, null, 'FORBIDDEN');
            }
        }
        $supplierRow = DB::table('suppliers')->where('id', $id)->first();
        if (! $supplierRow || ! $this->supplierBelongsToBusiness($id, $supplierRow, $businessId)) {
            return ApiResponse::error('Supplier does not belong to this business.', 403, null, 'FORBIDDEN');
        }
        $purchaseBillId = $request->input('purchase_bill_id') ?? $request->input('purchaseBillId');
        if ($purchaseBillId) {
            $pbExists = DB::table('purchase_bills')
                ->where('id', $purchaseBillId)
                ->where('business_id', $businessId)
                ->where('is_deleted', 0)
                ->where('payload->fields->supplierBusinessId', "{$id}_{$businessId}")
                ->exists();
            if (! $pbExists) {
                return ApiResponse::error('Purchase bill does not belong to this supplier and business.', 403, null, 'FORBIDDEN');
            }
        }
        $amount = (int) $validated['amount'];
        $mode = $validated['payment_mode'] ?? 'CASH';
        $refNo = $validated['reference_no'] ?? null;
        $notes = $validated['notes'] ?? null;
        $allowAdvance = (bool) ($validated['allow_advance'] ?? false);
        $userId = $request->user()?->id ?? 'SYSTEM';
        $paymentDate = isset($validated['payment_date'])
            ? Carbon::parse($validated['payment_date'])
            : now();
        $now = $paymentDate->toIso8601String();
        $dbNow = now();

        $supplierBusinessId = "{$id}_{$businessId}";
        $isStaff = strtoupper((string) $request->user()?->role) === 'STAFF';

        return DB::transaction(function () use (
            $id,
            $supplierBusinessId,
            $businessId,
            $outletId,
            $purchaseBillId,
            $amount,
            $mode,
            $refNo,
            $notes,
            $allowAdvance,
            $userId,
            $now,
            $dbNow,
            $isStaff,
        ) {
            // Lock the supplier balance and FIFO eligible bills in one SQL transaction.
            $balRow = DB::table('supplier_balances')
                ->where('business_id', $businessId)
                ->where(function ($q) use ($id, $supplierBusinessId) {
                    $q->where('id', $supplierBusinessId)
                        ->orWhere('payload->fields->supplierId', $id);
                })
                ->lockForUpdate()
                ->first();

            $currentPayable = 0;
            $currentAdvance = 0;
            $bPayload = [];
            $bFields = [];

            if ($balRow) {
                $bPayload = json_decode($balRow->payload, true) ?: [];
                $bFields = $bPayload['fields'] ?? [];
                $currentPayable = (int) ($bFields['totalPayable'] ?? 0);
                $currentAdvance = (int) ($bFields['unallocatedAdvance'] ?? 0);
            }

            // An explicit bill payment settles only that bill. Pay Due (no bill id)
            // allocates FIFO across all approved outstanding bills for this supplier.
            $settledBills = [];
            $remainingToAllocate = $amount;
            $billQuery = DB::table('purchase_bills')
                ->where('business_id', $businessId)
                ->where('is_deleted', 0)
                ->where('payload->fields->supplierBusinessId', $supplierBusinessId)
                ->where('payload->fields->status', 'APPROVED');
            if ($isStaff && $outletId !== '') {
                $billQuery->where('outlet_id', $outletId);
            }
            if ($purchaseBillId) {
                $billQuery->where('id', $purchaseBillId);
            }
            $billRows = $billQuery->lockForUpdate()->get()->sortBy(function ($row) {
                $fields = json_decode($row->payload, true)['fields'] ?? [];

                return $fields['invoiceDate'] ?? $row->created_at;
            })->values();
            $billDueTotal = $billRows->sum(function ($row) {
                $fields = json_decode($row->payload, true)['fields'] ?? [];
                $grand = (int) ($fields['grandTotal'] ?? 0);
                $paid = (int) ($fields['paidAmount'] ?? 0);

                return max(0, (int) ($fields['outstandingAmount'] ?? ($grand - $paid)));
            });
            if ($currentPayable <= 0) {
                $currentPayable = $billDueTotal;
            }
            $paymentDue = $isStaff ? $billDueTotal : $currentPayable;
            if (! $purchaseBillId && $paymentDue <= 0 && ! $allowAdvance) {
                return ApiResponse::error('There is no outstanding supplier due to pay.', 422, null, 'NO_SUPPLIER_DUE');
            }
            $previousDue = $paymentDue;
            foreach ($billRows as $pbRow) {
                if ($remainingToAllocate <= 0) {
                    break;
                }
                $pbPayload = json_decode($pbRow->payload, true) ?: [];
                $pbFields = $pbPayload['fields'] ?? [];
                $pbGrand = (int) ($pbFields['grandTotal'] ?? 0);
                $pbOldPaid = (int) ($pbFields['paidAmount'] ?? 0);
                $pbOutstanding = max(0, (int) ($pbFields['outstandingAmount'] ?? ($pbGrand - $pbOldPaid)));
                if ($pbOutstanding <= 0) {
                    continue;
                }
                $allocated = min($remainingToAllocate, $pbOutstanding);
                $remainingToAllocate -= $allocated;
                $pbNewPaid = min($pbGrand, $pbOldPaid + $allocated);
                $pbNewOutstanding = max(0, $pbOutstanding - $allocated);
                $pbFields['paidAmount'] = $pbNewPaid;
                $pbFields['outstandingAmount'] = $pbNewOutstanding;
                $pbFields['paymentStatus'] = $pbNewOutstanding === 0 ? 'PAID' : 'PARTIAL';
                $pbFields['updatedAt'] = $now;
                $pbFields['updatedBy'] = $userId;
                $pbFields['version'] = ((int) ($pbFields['version'] ?? 1)) + 1;
                $pbPayload['fields'] = $pbFields;
                DB::table('purchase_bills')->where('id', $pbRow->id)->update([
                    'updated_at' => $dbNow,
                    'payload' => json_encode($pbPayload),
                ]);
                $settledBills[] = [
                    'purchaseBillId' => $pbRow->id,
                    'supplierInvoiceNumber' => $pbFields['supplierInvoiceNumber'] ?? $pbFields['purchaseNumber'] ?? $pbRow->id,
                    'invoiceDate' => $pbFields['invoiceDate'] ?? null,
                    'grandTotal' => $pbGrand,
                    'paidBefore' => $pbOldPaid,
                    'allocatedAmount' => $allocated,
                    'outstandingBefore' => $pbOutstanding,
                    'outstandingAfter' => $pbNewOutstanding,
                ];
            }

            $appliedToPayable = min($amount, $paymentDue);
            $currentPayable = max(0, $currentPayable - $appliedToPayable);
            $currentAdvance += $amount - $appliedToPayable;
            $remainingDue = $isStaff
                ? max(0, $paymentDue - $appliedToPayable)
                : $currentPayable;
            $bFields['tenantId'] = $bFields['tenantId'] ?? $userId;
            $bFields['businessId'] = $businessId;
            $bFields['supplierId'] = $id;
            $bFields['supplierBusinessId'] = $supplierBusinessId;
            $bFields['totalPayable'] = $currentPayable;
            $bFields['unallocatedAdvance'] = $currentAdvance;
            $bFields['updatedAt'] = $now;
            $bPayload['fields'] = $bFields;
            if ($balRow) {
                DB::table('supplier_balances')->where('id', $balRow->id)->update([
                    'updated_at' => $dbNow,
                    'payload' => json_encode($bPayload),
                ]);
            } else {
                DB::table('supplier_balances')->insert([
                    'id' => $supplierBusinessId,
                    'document_path' => "supplier_balances/{$supplierBusinessId}",
                    'business_id' => $businessId,
                    'outlet_id' => $outletId,
                    'status' => 'ACTIVE',
                    'created_at' => $dbNow,
                    'updated_at' => $dbNow,
                    'is_deleted' => 0,
                    'payload' => json_encode($bPayload),
                ]);
            }

            // 2. Insert into payments
            $paymentId = 'PAY-'.strtoupper(Str::random(24));
            $paymentFields = [
                'paymentId' => $paymentId,
                'businessId' => $businessId,
                'outletId' => $outletId,
                'supplierId' => $id,
                'purchaseBillId' => count($settledBills) === 1 ? $settledBills[0]['purchaseBillId'] : null,
                'amount' => $amount,
                'paymentMethod' => $mode,
                'referenceNumber' => $refNo,
                'notes' => $notes,
                'createdBy' => $userId,
                'createdAt' => $now,
            ];

            DB::table('payments')->insert([
                'id' => $paymentId,
                'document_path' => "payments/{$paymentId}",
                'business_id' => $businessId,
                'outlet_id' => $outletId,
                'status' => 'COMPLETED',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => $paymentFields]),
            ]);

            // 3. Insert into supplier_ledger_entries (debit reduces payable)
            $ledgerId = 'SUPPLIER_PAYMENT_'.strtoupper(Str::random(24));
            $ledgerFields = [
                'ledgerEntryId' => $ledgerId,
                'tenantId' => $userId,
                'businessId' => $businessId,
                'outletId' => $outletId,
                'supplierBusinessId' => $supplierBusinessId,
                'supplierId' => $id,
                'entryType' => 'PAYMENT',
                'referenceType' => $settledBills ? 'PURCHASE_PAYMENT' : 'PAYMENT',
                'referenceId' => $paymentId,
                'purchaseBillId' => count($settledBills) === 1 ? $settledBills[0]['purchaseBillId'] : null,
                'debit' => $amount,
                'credit' => 0,
                'transactionDate' => $now,
                'createdAt' => $now,
                'createdBy' => $userId,
                'isReversal' => false,
                'notes' => $notes,
            ];

            DB::table('supplier_ledger_entries')->insert([
                'id' => $ledgerId,
                'document_path' => "supplier_ledger_entries/{$ledgerId}",
                'business_id' => $businessId,
                'outlet_id' => $outletId,
                'status' => 'POSTED',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
                'is_deleted' => 0,
                'payload' => json_encode(['fields' => $ledgerFields]),
            ]);

            return ApiResponse::success([
                'payment' => [
                    'id' => $paymentId,
                    'paymentId' => $paymentId,
                    'voucherNumber' => 'VCH-'.strtoupper(substr($paymentId, -8)),
                    'amount' => $amount,
                    'amountPaidPaise' => $amount,
                    'previousDuePaise' => $previousDue,
                    'remainingDuePaise' => $remainingDue,
                    'unallocatedAdvancePaise' => $currentAdvance,
                    'supplierName' => (function () use ($id) {
                        $row = DB::table('suppliers')->where('id', $id)->first();
                        $fields = $row ? ((json_decode($row->payload, true)['fields'] ?? [])) : [];

                        return $fields['name'] ?? $fields['supplierName'] ?? 'Supplier';
                    })(),
                    'paymentMode' => $mode,
                    'paymentMethod' => $mode,
                    'referenceNumber' => $refNo,
                    'referenceNo' => $refNo,
                    'paymentDate' => $now,
                    'supplierId' => $id,
                    'settledBills' => $settledBills,
                ],
                'balance' => [
                    'totalPayable' => $currentPayable,
                    'unallocatedAdvance' => $currentAdvance,
                ],
            ], 'Supplier payment recorded successfully.');
        });
    }
}
