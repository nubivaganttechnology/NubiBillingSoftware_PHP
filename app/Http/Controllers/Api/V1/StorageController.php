<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\EmployeePermissionService;
use App\Services\InventoryStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class StorageController extends Controller
{
    private function isStaff(?User $user): bool
    {
        return $user !== null && strtoupper((string) $user->role) === 'STAFF';
    }

    private function employeePermissionService(): EmployeePermissionService
    {
        return app(EmployeePermissionService::class);
    }

    /**
     * Decode storage location payload fields whether stored as plain JSON
     * or Firestore-typed REST values.
     *
     * @return array<string, mixed>
     */
    private function extractFields(object $row): array
    {
        $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
        $fields = $payload['fields'] ?? $payload;
        if (! is_array($fields)) {
            return [];
        }

        foreach ($fields as $value) {
            if (
                is_array($value)
                && array_intersect(array_keys($value), [
                    'stringValue',
                    'integerValue',
                    'doubleValue',
                    'booleanValue',
                    'timestampValue',
                    'arrayValue',
                    'mapValue',
                    'nullValue',
                ]) !== []
            ) {
                return SyncController::decodeFields($fields);
            }
        }

        return $fields;
    }

    /**
     * Strict STAFF visibility check: ACTIVE, non-deleted, OUTLET-scoped locations
     * belonging strictly to $expectedBusinessId and $assignedOutletIds.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $assignedOutletIds
     */
    private function isStaffAuthorizedLocationRow(
        User $user,
        object $row,
        array $fields,
        string $expectedBusinessId,
        array $assignedOutletIds,
    ): bool {
        $rowBusinessId = trim((string) ($row->business_id ?? $fields['businessId'] ?? ''));
        if ($rowBusinessId === '' || $rowBusinessId !== $expectedBusinessId || ! $user->canAccessBusiness($rowBusinessId)) {
            return false;
        }

        $isDeleted = (isset($row->is_deleted) && (int) $row->is_deleted === 1)
            || (($fields['isDeleted'] ?? false) === true);
        $status = strtoupper(trim((string) ($row->status ?? $fields['status'] ?? 'ACTIVE')));
        if ($isDeleted || $status !== 'ACTIVE') {
            return false;
        }

        $rowOutletId = trim((string) ($row->outlet_id ?? $fields['outletId'] ?? ''));
        $godownScope = strtoupper(trim((string) ($fields['godownScope'] ?? ($rowOutletId !== '' ? 'OUTLET' : 'CENTRAL'))));
        if ($rowOutletId === '' || $godownScope !== 'OUTLET') {
            return false;
        }

        return in_array($rowOutletId, $assignedOutletIds, true);
    }

    /**
     * List all storage locations (Godowns, Racks, Shelves) with optional filters.
     */
    public function index(Request $request): JsonResponse
    {
        $businessId = $request->query('business_id') ?? $request->query('businessId') ?? $request->header('X-Business-Id');
        $allOutlets = filter_var($request->query('all_outlets', false), FILTER_VALIDATE_BOOLEAN);
        $requestedOutletId = $request->query('outlet_id') ?? $request->query('outletId') ?? $request->header('X-Outlet-Id');
        $outletId = $allOutlets ? null : $requestedOutletId;
        $type = $request->query('type');
        $parentLocationId = $request->query('parent_location_id') ?? $request->query('parentLocationId');
        $status = strtoupper((string) ($request->query('status') ?? 'ALL'));

        $user = $request->user();
        $isStaff = $this->isStaff($user);
        if (! $businessId) {
            $businessId = $user ? $user->defaultBusinessId() : null;
        }

        if (! $businessId || ($user && ! $user->canAccessBusiness($businessId))) {
            if ($isStaff) {
                return ApiResponse::error('Unauthorized access to storage locations.', 403, null, 'FORBIDDEN');
            }

            return ApiResponse::success([], 'No active business found or unauthorized.');
        }

        $assignedOutlets = [];
        if ($isStaff) {
            $assignedOutlets = $this->employeePermissionService()->assignedOutletIds($user, (string) $businessId);
            $requestedOutletStr = $requestedOutletId !== null ? trim((string) $requestedOutletId) : '';
            if ($requestedOutletStr !== '' && strtoupper($requestedOutletStr) !== 'ALL' && ! in_array($requestedOutletStr, $assignedOutlets, true)) {
                return ApiResponse::error('Unauthorized access to requested outlet storage locations.', 403, null, 'FORBIDDEN');
            }
            if ($assignedOutlets === []) {
                return ApiResponse::success([], 'Storage locations retrieved successfully.');
            }
        }

        $query = DB::table('storage_locations')
            ->where('business_id', $businessId)
            ->where('is_deleted', 0);

        if ($isStaff) {
            $query->where('status', 'ACTIVE')
                ->whereNotNull('outlet_id')
                ->whereIn('outlet_id', $assignedOutlets);
            $requestedOutletStr = $outletId !== null ? trim((string) $outletId) : '';
            if ($requestedOutletStr !== '' && strtoupper($requestedOutletStr) !== 'ALL') {
                $query->where('outlet_id', $requestedOutletStr);
            }
        } elseif ($outletId) {
            $query->where(function ($q) use ($outletId) {
                $q->where('outlet_id', $outletId)
                    ->orWhereNull('outlet_id');
            });
        }

        if ($status !== 'ALL') {
            $query->where('status', $status);
        }

        $rows = $query->orderBy('created_at', 'desc')->get();

        $locations = [];
        foreach ($rows as $row) {
            $fields = $this->extractFields($row);

            if ($isStaff && ! $this->isStaffAuthorizedLocationRow($user, $row, $fields, (string) $businessId, $assignedOutlets)) {
                continue;
            }

            $itemType = strtoupper((string) ($fields['type'] ?? 'GODOWN'));
            if ($type && strtoupper($type) !== $itemType) {
                continue;
            }

            if ($parentLocationId) {
                $parent = $fields['parentLocationId'] ?? $fields['godownId'] ?? $fields['rackId'] ?? null;
                if ($parent !== $parentLocationId) {
                    continue;
                }
            }

            $locations[] = [
                'storageLocationId' => (string) $row->id,
                'id' => (string) $row->id,
                'businessId' => (string) ($row->business_id ?? $fields['businessId'] ?? ''),
                'tenantId' => (string) ($fields['tenantId'] ?? ''),
                'outletId' => $row->outlet_id ?? $fields['outletId'] ?? null,
                'name' => (string) ($fields['name'] ?? $fields['godownName'] ?? ''),
                'code' => (string) ($fields['code'] ?? $fields['godownCode'] ?? ''),
                'type' => $itemType,
                'status' => (string) ($row->status ?? $fields['status'] ?? 'ACTIVE'),
                'parentLocationId' => $fields['parentLocationId'] ?? $fields['godownId'] ?? $fields['rackId'] ?? null,
                'parentLocationType' => $fields['parentLocationType'] ?? null,
                'parentLocationName' => $fields['parentLocationName'] ?? null,
                'parentLocationCode' => $fields['parentLocationCode'] ?? null,
                'rackNumber' => isset($fields['rackNumber']) ? (int) $fields['rackNumber'] : null,
                'godownScope' => $fields['godownScope'] ?? ($row->outlet_id ? 'OUTLET' : 'CENTRAL'),
                'description' => $fields['description'] ?? null,
                'address' => $fields['address'] ?? null,
                'addressDetails' => $fields['addressDetails'] ?? null,
                'capacity' => $fields['capacity'] ?? null,
                'contact' => $fields['contact'] ?? null,
                'godownId' => $fields['godownId'] ?? null,
                'rackId' => $fields['rackId'] ?? null,
                'version' => (int) ($fields['version'] ?? 1),
                'createdAt' => $row->created_at,
                'updatedAt' => $row->updated_at,
            ];
        }

        return ApiResponse::success($locations, 'Storage locations retrieved successfully.');
    }

    /**
     * Get a single storage location by ID.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $row = DB::table('storage_locations')
            ->where('id', $id)
            ->where('is_deleted', 0)
            ->first();

        if (! $row) {
            return ApiResponse::error('Storage location not found.', 404, null, 'NOT_FOUND');
        }

        $user = $request->user();
        if ($user && ! $user->canAccessBusiness((string) $row->business_id)) {
            return ApiResponse::error('Unauthorized access to this storage location.', 403, null, 'FORBIDDEN');
        }

        $fields = $this->extractFields($row);
        if ($this->isStaff($user)) {
            $assignedOutlets = $this->employeePermissionService()->assignedOutletIds($user, (string) $row->business_id);
            if (! $this->isStaffAuthorizedLocationRow($user, $row, $fields, (string) $row->business_id, $assignedOutlets)) {
                return ApiResponse::error('Unauthorized access to this storage location.', 403, null, 'FORBIDDEN');
            }
        }

        $location = [
            'storageLocationId' => (string) $row->id,
            'id' => (string) $row->id,
            'businessId' => (string) ($row->business_id ?? $fields['businessId'] ?? ''),
            'tenantId' => (string) ($fields['tenantId'] ?? ''),
            'outletId' => $row->outlet_id ?? $fields['outletId'] ?? null,
            'name' => (string) ($fields['name'] ?? $fields['godownName'] ?? ''),
            'code' => (string) ($fields['code'] ?? $fields['godownCode'] ?? ''),
            'type' => strtoupper($fields['type'] ?? 'GODOWN'),
            'status' => (string) ($row->status ?? $fields['status'] ?? 'ACTIVE'),
            'parentLocationId' => $fields['parentLocationId'] ?? null,
            'parentLocationType' => $fields['parentLocationType'] ?? null,
            'parentLocationName' => $fields['parentLocationName'] ?? null,
            'parentLocationCode' => $fields['parentLocationCode'] ?? null,
            'rackNumber' => isset($fields['rackNumber']) ? (int) $fields['rackNumber'] : null,
            'godownScope' => $fields['godownScope'] ?? ($row->outlet_id ? 'OUTLET' : 'CENTRAL'),
            'description' => $fields['description'] ?? null,
            'address' => $fields['address'] ?? null,
            'addressDetails' => $fields['addressDetails'] ?? null,
            'capacity' => $fields['capacity'] ?? null,
            'contact' => $fields['contact'] ?? null,
            'godownId' => $fields['godownId'] ?? null,
            'rackId' => $fields['rackId'] ?? null,
            'version' => (int) ($fields['version'] ?? 1),
            'createdAt' => $row->created_at,
            'updatedAt' => $row->updated_at,
        ];

        return ApiResponse::success($location, 'Storage location details retrieved.');
    }

    /**
     * Create a storage location (Godown, Rack, or Shelf).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => 'nullable|string',
            'businessId' => 'nullable|string',
            'outlet_id' => 'nullable|string',
            'outletId' => 'nullable|string',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'type' => 'required|string|in:GODOWN,RACK,SHELF,godown,rack,shelf',
            'godownScope' => 'nullable|string|in:CENTRAL,OUTLET,central,outlet',
            'description' => 'nullable|string',
            'address' => 'nullable',
            'addressDetails' => 'nullable|array',
            'capacity' => 'nullable|array',
            'contact' => 'nullable|array',
            'parentLocationId' => 'nullable|string',
            'parentLocationType' => 'nullable|string',
            'parentLocationName' => 'nullable|string',
            'parentLocationCode' => 'nullable|string',
            'rackNumber' => 'nullable|integer',
        ]);

        $user = $request->user();
        $userId = (string) $user->id;

        $businessId = $validated['business_id'] ?? $validated['businessId'] ?? $request->header('X-Business-Id');
        if (! $businessId) {
            $businessId = $user ? $user->defaultBusinessId() : null;
        }

        if (! $businessId || ($user && ! $user->canAccessBusiness($businessId))) {
            return ApiResponse::error('A valid, authorized business ID is required.', 403, null, 'FORBIDDEN');
        }

        $type = strtoupper($validated['type']);
        $outletId = $validated['outlet_id'] ?? $validated['outletId'] ?? null;
        $name = trim($validated['name']);
        $code = ! empty($validated['code']) ? trim(strtoupper($validated['code'])) : null;
        $now = now()->toIso8601String();
        $nowDateTime = now();

        return DB::transaction(function () use ($businessId, $outletId, $type, $name, $code, $validated, $userId, $now, $nowDateTime) {
            $locationId = 'LOC-'.strtoupper(Str::random(32));

            // Generate or validate Code
            if ($type === 'GODOWN') {
                $scope = strtoupper($validated['godownScope'] ?? ($outletId ? 'OUTLET' : 'CENTRAL'));
                if ($scope === 'OUTLET' && empty($outletId)) {
                    return ApiResponse::error('Select an Outlet for an outlet-scoped Godown.', 422, null, 'VALIDATION_FAILED');
                }

                if (empty($code)) {
                    // Generate sequential godown code
                    $seqKey = "{$businessId}_GODOWN_SEQ";
                    $existingCount = DB::table('storage_locations')
                        ->where('business_id', $businessId)
                        ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.type')) = 'GODOWN'")
                        ->where('is_deleted', 0)
                        ->count();

                    $seqNumber = $existingCount + 1;
                    $code = sprintf('GD-%04d', $seqNumber);

                    // Check if reserved
                    while (DB::table('godown_code_reservations')->where('business_id', $businessId)->where('id', "RES_{$businessId}_{$code}")->exists()) {
                        $seqNumber++;
                        $code = sprintf('GD-%04d', $seqNumber);
                    }
                } else {
                    // Check duplicate godown code
                    $exists = DB::table('storage_locations')
                        ->where('business_id', $businessId)
                        ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.code')) = ?", [$code])
                        ->where('is_deleted', 0)
                        ->exists();

                    if ($exists) {
                        return ApiResponse::error("Godown code '{$code}' already exists in this business.", 422, null, 'DUPLICATE_CODE');
                    }
                }

                // Reserve the code
                DB::table('godown_code_reservations')->insert([
                    'id' => "RES_{$businessId}_{$code}",
                    'document_path' => "godown_code_reservations/RES_{$businessId}_{$code}",
                    'business_id' => $businessId,
                    'outlet_id' => $outletId,
                    'status' => 'RESERVED',
                    'created_at' => $nowDateTime,
                    'updated_at' => $nowDateTime,
                    'is_deleted' => 0,
                    'payload' => json_encode([
                        'fields' => [
                            'code' => $code,
                            'businessId' => $businessId,
                            'godownId' => $locationId,
                            'createdAt' => $now,
                        ],
                    ]),
                ]);
            } elseif ($type === 'RACK') {
                if (empty($code)) {
                    $code = 'RK-'.strtoupper(substr(md5($name.microtime()), 0, 6));
                }
            } else {
                if (empty($code)) {
                    $code = 'SH-'.strtoupper(substr(md5($name.microtime()), 0, 6));
                }
            }

            $fields = [
                'storageLocationId' => $locationId,
                'id' => $locationId,
                'businessId' => $businessId,
                'tenantId' => $userId,
                'outletId' => $outletId,
                'name' => $name,
                'code' => $code,
                'type' => $type,
                'status' => 'ACTIVE',
                'description' => $validated['description'] ?? null,
                'address' => is_string($validated['address'] ?? null) ? $validated['address'] : null,
                'addressDetails' => $validated['addressDetails'] ?? null,
                'godownScope' => $type === 'GODOWN' ? ($validated['godownScope'] ?? ($outletId ? 'OUTLET' : 'CENTRAL')) : null,
                'capacity' => $validated['capacity'] ?? ($type === 'GODOWN' ? ['enabled' => false] : null),
                'contact' => $validated['contact'] ?? null,
                'parentLocationId' => $validated['parentLocationId'] ?? null,
                'parentLocationType' => $validated['parentLocationType'] ?? null,
                'parentLocationName' => $validated['parentLocationName'] ?? null,
                'parentLocationCode' => $validated['parentLocationCode'] ?? null,
                'rackNumber' => $validated['rackNumber'] ?? null,
                'godownId' => $type === 'RACK' ? $validated['parentLocationId'] ?? null : null,
                'rackId' => $type === 'SHELF' ? $validated['parentLocationId'] ?? null : null,
                'version' => 1,
                'createdBy' => $userId,
                'updatedBy' => $userId,
                'createdAt' => $now,
                'updatedAt' => $now,
            ];

            $payload = [
                '_documentId' => $locationId,
                '_documentPath' => "storage_locations/{$locationId}",
                'fields' => $fields,
            ];

            DB::table('storage_locations')->insert([
                'id' => $locationId,
                'document_path' => "storage_locations/{$locationId}",
                'business_id' => $businessId,
                'outlet_id' => $outletId,
                'status' => 'ACTIVE',
                'created_at' => $nowDateTime,
                'updated_at' => $nowDateTime,
                'is_deleted' => 0,
                'payload' => json_encode($payload),
            ]);

            return ApiResponse::success([
                'storageLocationId' => $locationId,
                'id' => $locationId,
                'businessId' => $businessId,
                'tenantId' => $userId,
                'outletId' => $outletId,
                'name' => $name,
                'code' => $code,
                'type' => $type,
                'status' => 'ACTIVE',
                'parentLocationId' => $fields['parentLocationId'],
                'parentLocationType' => $fields['parentLocationType'],
                'parentLocationName' => $fields['parentLocationName'],
                'parentLocationCode' => $fields['parentLocationCode'],
                'rackNumber' => $fields['rackNumber'],
                'godownScope' => $fields['godownScope'],
                'description' => $fields['description'],
                'address' => $fields['address'],
                'addressDetails' => $fields['addressDetails'],
                'capacity' => $fields['capacity'],
                'contact' => $fields['contact'],
                'version' => 1,
                'createdAt' => $now,
                'updatedAt' => $now,
            ], "Storage {$type} '{$name}' created successfully.", 201);
        });
    }

    /**
     * Batch create racks for a parent godown or outlet.
     */
    public function batchCreateRacks(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => 'nullable|string',
            'businessId' => 'nullable|string',
            'parentLocationId' => 'required|string',
            'parentLocationType' => 'required|string|in:GODOWN,OUTLET,godown,outlet',
            'count' => 'required|integer|min:1|max:50',
            'prefix' => 'nullable|string|max:20',
        ]);

        $user = $request->user();
        $userId = (string) $user->id;

        $businessId = $validated['business_id'] ?? $validated['businessId'] ?? $request->header('X-Business-Id');
        if (! $businessId) {
            $businessId = $user ? $user->defaultBusinessId() : null;
        }

        if (! $businessId || ($user && ! $user->canAccessBusiness($businessId))) {
            return ApiResponse::error('A valid, authorized business ID is required.', 403, null, 'FORBIDDEN');
        }

        $parentLocationId = $validated['parentLocationId'];
        $parentLocationType = strtoupper($validated['parentLocationType']);
        $count = (int) $validated['count'];
        $prefix = trim($validated['prefix'] ?? 'Rack');

        // Look up parent name and code
        $parentName = 'Parent';
        $parentCode = '';
        $outletId = null;

        if ($parentLocationType === 'GODOWN') {
            $godown = DB::table('storage_locations')->where('id', $parentLocationId)->where('is_deleted', 0)->first();
            $scopeOutletId = $request->input('outlet_id') ?? $request->query('outlet_id') ?? $request->header('X-Outlet-Id');
            if (! $godown || (string) $godown->business_id !== (string) $businessId || ($godown->outlet_id && $scopeOutletId && (string) $godown->outlet_id !== (string) $scopeOutletId)) {
                return ApiResponse::error('Parent godown not found.', 404, null, 'NOT_FOUND');
            }
            $gPayload = json_decode($godown->payload, true) ?: [];
            $gFields = $gPayload['fields'] ?? $gPayload;
            $parentName = $gFields['name'] ?? $gFields['godownName'] ?? 'Godown';
            $parentCode = $gFields['code'] ?? $gFields['godownCode'] ?? '';
            $outletId = $godown->outlet_id ?? $gFields['outletId'] ?? null;
        } else {
            $outlet = DB::table('outlets')->where('id', $parentLocationId)->where('is_deleted', 0)->first();
            if ($outlet) {
                $oPayload = json_decode($outlet->payload, true) ?: [];
                $oFields = $oPayload['fields'] ?? $oPayload;
                $parentName = $oFields['name'] ?? $outlet->name ?? 'Outlet';
                $parentCode = $oFields['code'] ?? $outlet->code ?? '';
                $outletId = (string) $outlet->id;
            }
        }

        return DB::transaction(function () use ($businessId, $outletId, $parentLocationId, $parentLocationType, $parentName, $parentCode, $count, $prefix, $userId) {
            // Find highest existing rack number
            $existingRacks = DB::table('storage_locations')
                ->where('business_id', $businessId)
                ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.parentLocationId')) = ?", [$parentLocationId])
                ->where('is_deleted', 0)
                ->get();

            $maxNumber = 0;
            foreach ($existingRacks as $r) {
                $p = json_decode($r->payload, true) ?: [];
                $f = $p['fields'] ?? $p;
                $num = isset($f['rackNumber']) ? (int) $f['rackNumber'] : 0;
                if ($num > $maxNumber) {
                    $maxNumber = $num;
                }
            }

            $created = [];
            $now = now()->toIso8601String();
            $nowDateTime = now();

            for ($i = 1; $i <= $count; $i++) {
                $rackNumber = $maxNumber + $i;
                $rackName = "{$prefix} {$rackNumber}";
                $rackCode = sprintf('RK-%03d', $rackNumber);
                $locationId = 'LOC-'.strtoupper(Str::random(32));

                $fields = [
                    'storageLocationId' => $locationId,
                    'id' => $locationId,
                    'businessId' => $businessId,
                    'tenantId' => $userId,
                    'outletId' => $outletId,
                    'name' => $rackName,
                    'code' => $rackCode,
                    'type' => 'RACK',
                    'status' => 'ACTIVE',
                    'parentLocationId' => $parentLocationId,
                    'parentLocationType' => $parentLocationType,
                    'parentLocationName' => $parentName,
                    'parentLocationCode' => $parentCode,
                    'rackNumber' => $rackNumber,
                    'godownId' => $parentLocationType === 'GODOWN' ? $parentLocationId : null,
                    'version' => 1,
                    'createdBy' => $userId,
                    'updatedBy' => $userId,
                    'createdAt' => $now,
                    'updatedAt' => $now,
                ];

                $payload = [
                    '_documentId' => $locationId,
                    '_documentPath' => "storage_locations/{$locationId}",
                    'fields' => $fields,
                ];

                DB::table('storage_locations')->insert([
                    'id' => $locationId,
                    'document_path' => "storage_locations/{$locationId}",
                    'business_id' => $businessId,
                    'outlet_id' => $outletId,
                    'status' => 'ACTIVE',
                    'created_at' => $nowDateTime,
                    'updated_at' => $nowDateTime,
                    'is_deleted' => 0,
                    'payload' => json_encode($payload),
                ]);

                $created[] = [
                    'storageLocationId' => $locationId,
                    'id' => $locationId,
                    'businessId' => $businessId,
                    'tenantId' => $userId,
                    'outletId' => $outletId,
                    'name' => $rackName,
                    'code' => $rackCode,
                    'type' => 'RACK',
                    'status' => 'ACTIVE',
                    'parentLocationId' => $parentLocationId,
                    'parentLocationType' => $parentLocationType,
                    'parentLocationName' => $parentName,
                    'parentLocationCode' => $parentCode,
                    'rackNumber' => $rackNumber,
                    'version' => 1,
                    'createdAt' => $now,
                    'updatedAt' => $now,
                ];
            }

            return ApiResponse::success($created, "Successfully created {$count} racks.", 201);
        });
    }

    /**
     * Update storage location.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'code' => 'nullable|string|max:50',
            'description' => 'nullable|string',
            'address' => 'nullable',
            'addressDetails' => 'nullable|array',
            'capacity' => 'nullable|array',
            'contact' => 'nullable|array',
            'godownScope' => 'nullable|string|in:CENTRAL,OUTLET,central,outlet',
            'outletId' => 'nullable|string',
            'outlet_id' => 'nullable|string',
            'status' => 'nullable|string|in:ACTIVE,INACTIVE,active,inactive',
        ]);

        $user = $request->user();
        $userId = (string) $user->id;

        $row = DB::table('storage_locations')->where('id', $id)->where('is_deleted', 0)->first();
        $businessId = $request->input('business_id') ?? $request->query('business_id') ?? $request->header('X-Business-Id');
        $scopeOutletId = $request->query('outlet_id') ?? $request->header('X-Outlet-Id');
        if (! $row || ($businessId && (string) $row->business_id !== (string) $businessId)) {
            return ApiResponse::error('Storage location not found.', 404, null, 'NOT_FOUND');
        }
        $payload = json_decode($row->payload, true) ?: [];
        $fields = $payload['fields'] ?? $payload;
        $rowType = strtoupper((string) ($fields['type'] ?? 'GODOWN'));
        if ($rowType !== 'GODOWN' && $row->outlet_id && $scopeOutletId && (string) $row->outlet_id !== (string) $scopeOutletId) {
            return ApiResponse::error('Storage location not found.', 404, null, 'NOT_FOUND');
        }

        if ($user && ! $user->canAccessBusiness((string) $row->business_id)) {
            return ApiResponse::error('Unauthorized to access this storage location.', 403, null, 'FORBIDDEN');
        }

        $isStaff = $user && strtoupper((string) $user->role) === 'STAFF';
        $perms = $isStaff ? new EmployeePermissionService : null;
        if ($isStaff) {
            $currentOutlet = $row->outlet_id ?? ($fields['outletId'] ?? null);
            $currentScope = strtoupper((string) ($fields['godownScope'] ?? ($currentOutlet ? 'OUTLET' : 'CENTRAL')));
            if (($rowType === 'GODOWN' && $currentScope === 'CENTRAL')
                || ! is_string($currentOutlet)
                || $currentOutlet === ''
                || ! $perms->isWithinAssignedScope($user, (string) $row->business_id, $currentOutlet)) {
                return ApiResponse::error('Unauthorized to update this storage location.', 403, null, 'FORBIDDEN');
            }
        }

        $now = now()->toIso8601String();
        $nowDateTime = now();

        if (isset($validated['name'])) {
            $fields['name'] = trim($validated['name']);
            if (isset($fields['godownName'])) {
                $fields['godownName'] = $fields['name'];
            }
        }
        if (isset($validated['code'])) {
            $fields['code'] = trim(strtoupper($validated['code']));
            if (isset($fields['godownCode'])) {
                $fields['godownCode'] = $fields['code'];
            }
        }
        if (array_key_exists('description', $validated)) {
            $fields['description'] = $validated['description'];
        }
        if (array_key_exists('address', $validated)) {
            $fields['address'] = is_string($validated['address']) ? $validated['address'] : null;
        }
        if (isset($validated['addressDetails'])) {
            $fields['addressDetails'] = $validated['addressDetails'];
        }
        if (isset($validated['capacity'])) {
            $fields['capacity'] = $validated['capacity'];
        }
        if (isset($validated['contact'])) {
            $fields['contact'] = $validated['contact'];
        }
        if (isset($validated['status'])) {
            $fields['status'] = strtoupper($validated['status']);
        }

        $newOutletId = $row->outlet_id;
        $hasScopeInput = isset($validated['godownScope']);
        $hasOutletInput = array_key_exists('outletId', $validated) || array_key_exists('outlet_id', $validated);
        $shouldCascadeReassignment = false;
        if ($rowType === 'GODOWN' && ($hasScopeInput || $hasOutletInput)) {
            $assignedOutlet = trim((string) ($validated['outletId'] ?? $validated['outlet_id'] ?? ''));
            $newScope = $hasScopeInput
                ? strtoupper((string) $validated['godownScope'])
                : ($assignedOutlet !== ''
                    ? 'OUTLET'
                    : strtoupper((string) ($fields['godownScope'] ?? ($row->outlet_id ? 'OUTLET' : 'CENTRAL'))));
            if ($newScope === 'OUTLET') {
                if ($assignedOutlet === '') {
                    return ApiResponse::error('Select an Outlet for an outlet-scoped Godown.', 422, null, 'VALIDATION_FAILED');
                }
                if (! $this->isValidActiveOutletForBusiness($assignedOutlet, (string) $row->business_id)) {
                    return ApiResponse::error('Selected destination outlet is inactive, deleted, or does not belong to this business.', 422, null, 'VALIDATION_FAILED');
                }
                if ($isStaff && ! $perms->isWithinAssignedScope($user, (string) $row->business_id, $assignedOutlet)) {
                    return ApiResponse::error('Unauthorized destination outlet for employee.', 403, null, 'FORBIDDEN');
                }
                $newOutletId = $assignedOutlet;
            } else {
                if ($isStaff) {
                    return ApiResponse::error('Employees cannot reassign a Godown to central scope.', 403, null, 'FORBIDDEN');
                }
                $newOutletId = null;
            }
            $fields['godownScope'] = $newScope;
            $fields['outletId'] = $newOutletId;
            $shouldCascadeReassignment = true;
        }

        $fields['version'] = ((int) ($fields['version'] ?? 1)) + 1;
        $fields['updatedBy'] = $userId;
        $fields['updatedAt'] = $now;

        $payload['fields'] = $fields;

        DB::transaction(function () use ($id, $row, $rowType, $newOutletId, $fields, $payload, $now, $nowDateTime, $shouldCascadeReassignment): void {
            DB::table('storage_locations')
                ->where('id', $id)
                ->where('business_id', $row->business_id)
                ->update([
                    'outlet_id' => $newOutletId,
                    'status' => $fields['status'] ?? $row->status,
                    'updated_at' => $nowDateTime,
                    'payload' => json_encode($payload),
                ]);

            if ($rowType === 'GODOWN'
                && $shouldCascadeReassignment
                && Schema::hasTable('godowns')) {
                $gRow = DB::table('godowns')
                    ->where('id', $id)
                    ->where('business_id', $row->business_id)
                    ->first();
                if ($gRow) {
                    $gPayload = json_decode((string) ($gRow->payload ?? ''), true) ?: [];
                    $gFields = is_array($gPayload['fields'] ?? null) ? $gPayload['fields'] : [];
                    $gFields['godownScope'] = $fields['godownScope'] ?? ($newOutletId ? 'OUTLET' : 'CENTRAL');
                    $gFields['outletId'] = $newOutletId;
                    $gFields['updatedAt'] = $now;
                    $gPayload['fields'] = $gFields;
                    $gUpdate = [
                        'outlet_id' => $newOutletId,
                        'updated_at' => $nowDateTime,
                        'payload' => json_encode($gPayload),
                    ];
                    if (Schema::hasColumn('godowns', 'status')) {
                        $gUpdate['status'] = $fields['status'] ?? $gRow->status;
                    }
                    DB::table('godowns')->where('id', $id)->where('business_id', $row->business_id)->update($gUpdate);
                }
            }

            if ($rowType === 'GODOWN'
                && $shouldCascadeReassignment
                && Schema::hasTable('stock_balances')
                && Schema::hasColumn('stock_balances', 'location_type')
                && Schema::hasColumn('stock_balances', 'location_id')) {
                $sbRows = DB::table('stock_balances')
                    ->where('business_id', $row->business_id)
                    ->where('location_type', 'GODOWN')
                    ->where('location_id', $id)
                    ->where('is_deleted', 0)
                    ->get();
                foreach ($sbRows as $sbRow) {
                    $sbPayload = json_decode((string) ($sbRow->payload ?? ''), true) ?: [];
                    $sbFields = is_array($sbPayload['fields'] ?? null) ? $sbPayload['fields'] : [];
                    $sbFields['outletId'] = $newOutletId;
                    $sbFields['updatedAt'] = $now;
                    $sbPayload['fields'] = $sbFields;
                    DB::table('stock_balances')
                        ->where('id', $sbRow->id)
                        ->where('business_id', $row->business_id)
                        ->update([
                            'outlet_id' => $newOutletId,
                            'updated_at' => $nowDateTime,
                            'payload' => json_encode($sbPayload),
                        ]);
                }
            }
        });

        return ApiResponse::success([
            'storageLocationId' => (string) $row->id,
            'id' => (string) $row->id,
            'businessId' => (string) $row->business_id,
            'outletId' => $newOutletId,
            'godownScope' => $fields['godownScope'] ?? ($newOutletId ? 'OUTLET' : 'CENTRAL'),
            'name' => $fields['name'] ?? '',
            'code' => $fields['code'] ?? '',
            'type' => $fields['type'] ?? 'GODOWN',
            'status' => $fields['status'] ?? 'ACTIVE',
            'version' => $fields['version'],
            'updatedAt' => $now,
        ], 'Storage location updated successfully.');
    }

    /**
     * Toggle active/inactive status.
     */
    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:ACTIVE,INACTIVE,active,inactive',
        ]);

        $status = strtoupper($validated['status']);
        $user = $request->user();
        $userId = (string) $user->id;

        $row = DB::table('storage_locations')->where('id', $id)->where('is_deleted', 0)->first();
        $businessId = $request->input('business_id') ?? $request->query('business_id') ?? $request->header('X-Business-Id');
        $scopeOutletId = $request->input('outlet_id') ?? $request->query('outlet_id') ?? $request->header('X-Outlet-Id');
        if (! $row || ($businessId && (string) $row->business_id !== (string) $businessId) || ($row->outlet_id && $scopeOutletId && (string) $row->outlet_id !== (string) $scopeOutletId)) {
            return ApiResponse::error('Storage location not found.', 404, null, 'NOT_FOUND');
        }

        if ($user && ! $user->canAccessBusiness((string) $row->business_id)) {
            return ApiResponse::error('Unauthorized to access this storage location.', 403, null, 'FORBIDDEN');
        }

        $payload = json_decode($row->payload, true) ?: [];
        $fields = $payload['fields'] ?? $payload;

        $now = now()->toIso8601String();
        $fields['status'] = $status;
        $fields['version'] = ((int) ($fields['version'] ?? 1)) + 1;
        $fields['updatedBy'] = $userId;
        $fields['updatedAt'] = $now;

        $payload['fields'] = $fields;

        DB::table('storage_locations')->where('id', $id)->update([
            'status' => $status,
            'updated_at' => now(),
            'payload' => json_encode($payload),
        ]);

        return ApiResponse::success([
            'storageLocationId' => (string) $row->id,
            'id' => (string) $row->id,
            'status' => $status,
            'version' => $fields['version'],
            'updatedAt' => $now,
        ], "Storage location status updated to {$status}.");
    }

    /**
     * Stock buckets per location (godown, rack, outlet).
     */
    public function stockBuckets(Request $request): JsonResponse
    {
        $businessId = $request->query('business_id') ?? $request->query('businessId') ?? $request->header('X-Business-Id');
        $locationType = strtoupper((string) ($request->query('location_type') ?? $request->query('locationType') ?? 'OUTLET'));
        $locationId = $request->query('location_id') ?? $request->query('locationId');
        $variantId = $request->query('variant_id') ?? $request->query('variantId');

        $user = $request->user();
        if (! $businessId) {
            $businessId = $user ? $user->defaultBusinessId() : null;
        }

        if (! $businessId || ($user && ! $user->canAccessBusiness($businessId))) {
            return ApiResponse::success([], 'No active business found or unauthorized.');
        }

        $stockSvc = new InventoryStockService;
        $snapshot = $stockSvc->getConsolidatedStockSnapshot(
            (string) $businessId,
            $locationType === 'OUTLET' && $locationId ? (string) $locationId : null,
            $variantId ? (string) $variantId : null,
            $locationType,
            $locationId ? (string) $locationId : null
        );

        return ApiResponse::success($snapshot['balances'], 'Stock buckets retrieved.');
    }

    /**
     * Enriched stock inventory and in-transit summary for a specific Godown or Outlet.
     */
    public function locationStock(Request $request, string $id): JsonResponse
    {
        $businessId = $request->query('business_id') ?? $request->query('businessId') ?? $request->header('X-Business-Id');
        $locationType = strtoupper((string) ($request->query('location_type') ?? $request->query('locationType') ?? ''));

        $user = $request->user();
        if (! $businessId) {
            $businessId = $user ? $user->defaultBusinessId() : null;
        }

        if (! $businessId || ($user && ! $user->canAccessBusiness((string) $businessId))) {
            return ApiResponse::error('No active business found or unauthorized.', 403, null, 'FORBIDDEN');
        }

        if ($locationType === '') {
            $locRow = DB::table('storage_locations')
                ->where('id', $id)
                ->where('business_id', (string) $businessId)
                ->where('is_deleted', 0)
                ->first();
            if ($locRow) {
                $lp = json_decode((string) ($locRow->payload ?? ''), true) ?: [];
                $lf = is_array($lp['fields'] ?? null) ? $lp['fields'] : $lp;
                $detected = strtoupper(trim((string) ($lf['type'] ?? 'GODOWN')));
                $locationType = $detected !== '' ? $detected : 'GODOWN';
            } else {
                $locationType = 'OUTLET';
            }
        }

        $stockSvc = new InventoryStockService;
        $snapshot = $locationType === 'RACK'
            ? [
                'balances' => [],
            ]
            : $stockSvc->getConsolidatedStockSnapshot(
                (string) $businessId,
                $locationType === 'OUTLET' ? $id : null,
                null,
                $locationType,
                $id
            );

        $productNames = [];
        $productUnits = [];
        if (Schema::hasTable('products')) {
            $pRows = DB::table('products')->where('business_id', (string) $businessId)->where('is_deleted', 0)->get();
            foreach ($pRows as $pRow) {
                $pp = json_decode((string) ($pRow->payload ?? ''), true) ?: [];
                $pf = $pp['fields'] ?? [];
                $pid = (string) ($pf['productId'] ?? $pRow->id);
                $productNames[$pid] = (string) ($pf['productName'] ?? $pf['name'] ?? 'Product');
                $productUnits[$pid] = (string) ($pf['unitSymbol'] ?? $pf['baseUnitSymbol'] ?? 'pcs');
            }
        }

        $variantMeta = [];
        if (Schema::hasTable('product_variants')) {
            $vRows = DB::table('product_variants')->where('business_id', (string) $businessId)->where('is_deleted', 0)->get();
            foreach ($vRows as $vRow) {
                $vp = json_decode((string) ($vRow->payload ?? ''), true) ?: [];
                $vf = $vp['fields'] ?? [];
                $vid = (string) ($vf['variantId'] ?? $vRow->id);
                $variantMeta[$vid] = [
                    'productId' => (string) ($vf['productId'] ?? $vRow->product_id ?? ''),
                    'variantName' => (string) ($vf['variantName'] ?? $vf['name'] ?? ''),
                    'sku' => $vf['sku'] ?? null,
                    'unitSymbol' => (string) ($vf['unitSymbol'] ?? $vf['baseUnitSymbol'] ?? ''),
                ];
            }
        }

        $inTransitOutByVariant = [];
        $inTransitInByVariant = [];
        $inTransitOutCount = 0;
        $inTransitInCount = 0;

        if (Schema::hasTable('stock_transfers')) {
            $trfRows = DB::table('stock_transfers')
                ->where('business_id', (string) $businessId)
                ->where('status', 'IN_TRANSIT')
                ->where('is_deleted', 0)
                ->where(function ($q) use ($id) {
                    $q->where('source_location_id', $id)
                        ->orWhere('destination_location_id', $id);
                })
                ->get();

            foreach ($trfRows as $trf) {
                $tp = json_decode((string) ($trf->payload ?? ''), true) ?: [];
                $tf = $tp['fields'] ?? [];
                $tItems = is_array($tf['items'] ?? null) ? $tf['items'] : [];
                if ((string) $trf->source_location_id === $id) {
                    $inTransitOutCount++;
                    foreach ($tItems as $ti) {
                        $vid = (string) ($ti['variantId'] ?? $ti['productId'] ?? '');
                        $inTransitOutByVariant[$vid] = ($inTransitOutByVariant[$vid] ?? 0) + (int) ($ti['baseQuantityMilli'] ?? 0);
                    }
                }
                if ((string) $trf->destination_location_id === $id) {
                    $inTransitInCount++;
                    foreach ($tItems as $ti) {
                        $vid = (string) ($ti['variantId'] ?? $ti['productId'] ?? '');
                        $inTransitInByVariant[$vid] = ($inTransitInByVariant[$vid] ?? 0) + (int) ($ti['baseQuantityMilli'] ?? 0);
                    }
                }
            }
        }

        $rackQtyByVariant = [];
        $rackItemsByVariant = [];
        if (Schema::hasTable('inventory_batches')) {
            $bRows = DB::table('inventory_batches')
                ->where('business_id', (string) $businessId)
                ->where('is_deleted', 0)
                ->where('remaining_quantity', '>', 0)
                ->whereIn(DB::raw('UPPER(COALESCE(status, ""))'), ['ACTIVE', 'APPROVED', 'AVAILABLE'])
                ->get();
            foreach ($bRows as $bRow) {
                $bp = json_decode((string) ($bRow->payload ?? ''), true) ?: [];
                $bf = is_array($bp['fields'] ?? null) ? $bp['fields'] : $bp;
                $bLocType = strtoupper(trim((string) ($bRow->storage_type ?? $bf['storageType'] ?? 'OUTLET')));
                $bLocId = trim((string) ($bRow->storage_location_id ?? $bf['storageLocationId'] ?? $bRow->outlet_id ?? ''));
                $bRack = trim((string) ($bRow->rack_id ?? $bf['rackId'] ?? ''));
                $bVar = (string) ($bRow->variant_id ?? $bf['variantId'] ?? $bRow->product_id ?? '');
                $bProd = (string) ($bRow->product_id ?? $bf['productId'] ?? ($variantMeta[$bVar]['productId'] ?? $bVar));
                $bRem = (float) ($bRow->remaining_quantity ?? 0);

                if ($locationType === 'RACK') {
                    if ($bRack !== $id || $bVar === '') {
                        continue;
                    }
                    $costPaise = (int) ($bRow->cost_price_paise ?? $bf['costPricePaise'] ?? $bf['costPrice'] ?? 0);
                    $qtyMilli = (int) round($bRem * 1000);
                    $valPaise = (int) round($bRem * $costPaise);
                    if (! isset($rackItemsByVariant[$bVar])) {
                        $rackItemsByVariant[$bVar] = [
                            'productId' => $bProd,
                            'variantId' => $bVar,
                            'qtyMilli' => 0,
                            'qtyUnits' => 0.0,
                            'valPaise' => 0,
                            'updatedAt' => $bRow->updated_at,
                        ];
                    }
                    $rackItemsByVariant[$bVar]['qtyMilli'] += $qtyMilli;
                    $rackItemsByVariant[$bVar]['qtyUnits'] = round($rackItemsByVariant[$bVar]['qtyUnits'] + $bRem, 3);
                    $rackItemsByVariant[$bVar]['valPaise'] += $valPaise;
                    if ((string) $bRow->updated_at > (string) $rackItemsByVariant[$bVar]['updatedAt']) {
                        $rackItemsByVariant[$bVar]['updatedAt'] = $bRow->updated_at;
                    }

                    continue;
                }

                if ($locationType === 'GODOWN') {
                    if ($bLocType !== 'GODOWN' || $bLocId !== $id) {
                        continue;
                    }
                } else {
                    if ($bLocType === 'GODOWN' || (string) ($bRow->outlet_id ?? '') !== $id) {
                        continue;
                    }
                }
                if ($bRack === '' || $bVar === '') {
                    continue;
                }
                $rackQtyByVariant[$bVar][$bRack] = round(
                    ($rackQtyByVariant[$bVar][$bRack] ?? 0.0) + $bRem,
                    3
                );
            }
        }

        $items = [];
        $totalUnits = 0.0;
        $totalValuePaise = 0;

        if ($locationType === 'RACK') {
            if (Schema::hasTable('stock_balances')) {
                $sbRows = DB::table('stock_balances')
                    ->where('business_id', (string) $businessId)
                    ->where('is_deleted', 0)
                    ->get();
                foreach ($sbRows as $sbRow) {
                    $sp = json_decode((string) ($sbRow->payload ?? ''), true) ?: [];
                    $sf = is_array($sp['fields'] ?? null) ? $sp['fields'] : $sp;
                    $sbRack = trim((string) ((property_exists($sbRow, 'rack_id') ? $sbRow->rack_id : null) ?? $sf['rackId'] ?? ''));
                    if ($sbRack !== $id) {
                        continue;
                    }
                    $vId = (string) ($sf['variantId'] ?? $sbRow->variant_id ?? $sf['productId'] ?? $sbRow->product_id ?? '');
                    if ($vId === '' || isset($rackItemsByVariant[$vId])) {
                        continue;
                    }
                    $pId = (string) ($sf['productId'] ?? $sbRow->product_id ?? ($variantMeta[$vId]['productId'] ?? $vId));
                    $qtyUnits = (float) ($sbRow->quantity_on_hand ?? (($sf['quantityOnHand'] ?? 0) / 1000.0));
                    if ($qtyUnits <= 0) {
                        continue;
                    }
                    $qtyMilli = (int) round($qtyUnits * 1000);
                    $valPaise = (int) ($sf['totalValue'] ?? 0);
                    $rackItemsByVariant[$vId] = [
                        'productId' => $pId,
                        'variantId' => $vId,
                        'qtyMilli' => $qtyMilli,
                        'qtyUnits' => round($qtyUnits, 3),
                        'valPaise' => $valPaise,
                        'updatedAt' => $sbRow->updated_at,
                    ];
                }
            }

            foreach ($rackItemsByVariant as $entry) {
                $vId = $entry['variantId'];
                $pId = $entry['productId'];
                $qtyMilli = (int) $entry['qtyMilli'];
                $qtyUnits = (float) $entry['qtyUnits'];
                $valPaise = (int) $entry['valPaise'];
                $avgCost = $qtyUnits > 0.0001 ? (int) round($valPaise / $qtyUnits) : 0;

                $totalUnits += $qtyUnits;
                $totalValuePaise += $valPaise;

                $items[] = [
                    'balanceId' => "RACK_{$id}_{$vId}",
                    'locationType' => 'RACK',
                    'locationId' => $id,
                    'productId' => $pId,
                    'variantId' => $vId,
                    'productName' => $productNames[$pId] ?? ($variantMeta[$vId]['variantName'] ?? 'Product'),
                    'variantName' => $variantMeta[$vId]['variantName'] ?? '',
                    'sku' => $variantMeta[$vId]['sku'] ?? null,
                    'unitId' => 'SYS_UNIT_PIECE',
                    'unitSymbol' => ($variantMeta[$vId]['unitSymbol'] ?? '') !== ''
                        ? $variantMeta[$vId]['unitSymbol']
                        : ($productUnits[$pId] ?? 'pcs'),
                    'quantityOnHand' => $qtyMilli,
                    'quantityOnHandUnits' => $qtyUnits,
                    'avgCostPaise' => $avgCost,
                    'totalValuePaise' => $valPaise,
                    'inTransitOutMilli' => 0,
                    'inTransitInMilli' => 0,
                    'rackStocks' => [$id => $qtyUnits],
                    'updatedAt' => $entry['updatedAt'] ?? null,
                ];
            }
        } else {
            foreach ($snapshot['balances'] as $bal) {
                $vId = (string) ($bal['variantId'] ?? '');
                $pId = (string) ($bal['productId'] ?? ($variantMeta[$vId]['productId'] ?? ''));
                $qtyMilli = (int) ($bal['quantityOnHand'] ?? 0);
                $qtyUnits = (float) ($bal['quantityOnHandUnits'] ?? ($qtyMilli / 1000.0));
                $valPaise = (int) ($bal['totalValue'] ?? 0);

                $totalUnits += $qtyUnits;
                $totalValuePaise += $valPaise;

                $items[] = [
                    'balanceId' => $bal['id'],
                    'locationType' => $locationType,
                    'locationId' => $id,
                    'productId' => $pId,
                    'variantId' => $vId,
                    'productName' => $productNames[$pId] ?? ($variantMeta[$vId]['variantName'] ?? 'Product'),
                    'variantName' => $variantMeta[$vId]['variantName'] ?? '',
                    'sku' => $variantMeta[$vId]['sku'] ?? null,
                    'unitId' => $bal['baseUnitId'] ?? 'SYS_UNIT_PIECE',
                    'unitSymbol' => ($variantMeta[$vId]['unitSymbol'] ?? '') !== ''
                        ? $variantMeta[$vId]['unitSymbol']
                        : ($productUnits[$pId] ?? 'pcs'),
                    'quantityOnHand' => $qtyMilli,
                    'quantityOnHandUnits' => $qtyUnits,
                    'avgCostPaise' => (int) ($bal['avgCostPaise'] ?? 0),
                    'totalValuePaise' => $valPaise,
                    'inTransitOutMilli' => $inTransitOutByVariant[$vId] ?? 0,
                    'inTransitInMilli' => $inTransitInByVariant[$vId] ?? 0,
                    'rackStocks' => ! empty($rackQtyByVariant[$vId]) ? $rackQtyByVariant[$vId] : (object) [],
                    'updatedAt' => $bal['updatedAt'] ?? null,
                ];
            }
        }

        usort($items, fn ($a, $b) => strcmp(strtolower($a['productName']), strtolower($b['productName'])));

        return ApiResponse::success([
            'locationType' => $locationType,
            'locationId' => $id,
            'summary' => [
                'totalItems' => count($items),
                'inStockItems' => count(array_filter($items, fn ($it) => $it['quantityOnHand'] > 0)),
                'totalQuantityUnits' => round($totalUnits, 3),
                'totalValuePaise' => $totalValuePaise,
                'inTransitOutCount' => $inTransitOutCount,
                'inTransitInCount' => $inTransitInCount,
            ],
            'items' => $items,
        ], 'Location stock retrieved successfully.');
    }

    /**
     * Product-wise Godown & Outlet stock ledger showing chronological From -> To movements.
     */
    public function productLedger(Request $request): JsonResponse
    {
        $businessId = $request->query('business_id') ?? $request->query('businessId') ?? $request->header('X-Business-Id');
        $user = $request->user();
        if (! $businessId) {
            $businessId = $user?->defaultBusinessId();
        }
        if (! $businessId || ($user && ! $user->canAccessBusiness((string) $businessId))) {
            return ApiResponse::error('Unauthorized or missing business context.', 403, null, 'FORBIDDEN');
        }
        $businessId = (string) $businessId;

        $productId = trim((string) ($request->query('product_id') ?? $request->query('productId') ?? ''));
        $variantId = trim((string) ($request->query('variant_id') ?? $request->query('variantId') ?? ''));
        $locationTypeFilter = strtoupper(trim((string) ($request->query('location_type') ?? $request->query('locationType') ?? '')));
        $locationIdFilter = trim((string) ($request->query('location_id') ?? $request->query('locationId') ?? ''));
        $movementTypeFilter = strtoupper(trim((string) ($request->query('movement_type') ?? $request->query('movementType') ?? 'ALL')));
        $fromDate = trim((string) ($request->query('from_date') ?? $request->query('fromDate') ?? ''));
        $toDate = trim((string) ($request->query('to_date') ?? $request->query('toDate') ?? ''));

        // Build lookup maps for Outlets, Godowns/Racks, Products, Variants
        $outletNames = [];
        if (Schema::hasTable('outlets')) {
            foreach (DB::table('outlets')->where('business_id', $businessId)->where('is_deleted', 0)->get() as $o) {
                $op = json_decode((string) ($o->payload ?? ''), true) ?: [];
                $of = $op['fields'] ?? [];
                $outletNames[(string) $o->id] = (string) ($of['outletName'] ?? $of['name'] ?? $o->name ?? $o->id);
            }
        }

        $storageNames = [];
        $storageTypes = [];
        if (Schema::hasTable('storage_locations')) {
            foreach (DB::table('storage_locations')->where('business_id', $businessId)->where('is_deleted', 0)->get() as $sl) {
                $sp = json_decode((string) ($sl->payload ?? ''), true) ?: [];
                $sf = $sp['fields'] ?? $sp;
                $storageNames[(string) $sl->id] = (string) ($sf['name'] ?? $sf['godownName'] ?? $sl->id);
                $storageTypes[(string) $sl->id] = strtoupper((string) ($sf['type'] ?? 'GODOWN'));
            }
        }
        if (Schema::hasTable('storage_racks')) {
            foreach (DB::table('storage_racks')->where('business_id', $businessId)->where('is_deleted', 0)->get() as $rk) {
                $rp = json_decode((string) ($rk->payload ?? ''), true) ?: [];
                $rf = $rp['fields'] ?? $rp;
                $storageNames[(string) $rk->id] = (string) ($rf['name'] ?? $rk->id);
            }
        }

        $productNames = [];
        $productUnits = [];
        if (Schema::hasTable('products')) {
            foreach (DB::table('products')->where('business_id', $businessId)->where('is_deleted', 0)->get() as $pRow) {
                $pp = json_decode((string) ($pRow->payload ?? ''), true) ?: [];
                $pf = $pp['fields'] ?? [];
                $pid = (string) ($pf['productId'] ?? $pRow->id);
                $productNames[$pid] = (string) ($pf['productName'] ?? $pf['name'] ?? 'Product');
                $productUnits[$pid] = (string) ($pf['unitSymbol'] ?? $pf['baseUnitSymbol'] ?? 'pcs');
            }
        }

        $variantMeta = [];
        if (Schema::hasTable('product_variants')) {
            foreach (DB::table('product_variants')->where('business_id', $businessId)->where('is_deleted', 0)->get() as $vRow) {
                $vp = json_decode((string) ($vRow->payload ?? ''), true) ?: [];
                $vf = $vp['fields'] ?? [];
                $vid = (string) ($vf['variantId'] ?? $vRow->id);
                $variantMeta[$vid] = [
                    'productId' => (string) ($vf['productId'] ?? $vRow->product_id ?? ''),
                    'variantName' => (string) ($vf['variantName'] ?? $vf['name'] ?? ''),
                    'unitSymbol' => (string) ($vf['unitSymbol'] ?? $vf['baseUnitSymbol'] ?? ''),
                ];
            }
        }

        $transferMap = [];
        if (Schema::hasTable('stock_transfers')) {
            foreach (DB::table('stock_transfers')->where('business_id', $businessId)->where('is_deleted', 0)->get() as $trf) {
                $tp = json_decode((string) ($trf->payload ?? ''), true) ?: [];
                $tf = $tp['fields'] ?? [];
                $transferMap[(string) $trf->id] = [
                    'transferNumber' => (string) ($tf['transferNumber'] ?? $trf->transfer_number ?? $trf->id),
                    'sourceType' => strtoupper((string) ($tf['sourceType'] ?? $trf->source_type ?? '')),
                    'sourceLocationId' => (string) ($tf['sourceLocationId'] ?? $trf->source_location_id ?? ''),
                    'sourceLocationName' => (string) ($tf['sourceLocationName'] ?? ''),
                    'destinationType' => strtoupper((string) ($tf['destinationType'] ?? $trf->destination_type ?? '')),
                    'destinationLocationId' => (string) ($tf['destinationLocationId'] ?? $trf->destination_location_id ?? ''),
                    'destinationLocationName' => (string) ($tf['destinationLocationName'] ?? ''),
                ];
            }
        }

        $purchaseMap = [];
        if (Schema::hasTable('purchase_bills')) {
            foreach (DB::table('purchase_bills')->where('business_id', $businessId)->where('is_deleted', 0)->get() as $pb) {
                $pp = json_decode((string) ($pb->payload ?? ''), true) ?: [];
                $pf = $pp['fields'] ?? [];
                $purchaseMap[(string) $pb->id] = [
                    'purchaseNumber' => (string) ($pf['purchaseNumber'] ?? $pb->id),
                    'supplierName' => (string) ($pf['supplierName'] ?? 'Supplier'),
                ];
            }
        }

        $invoiceMap = [];
        if (Schema::hasTable('invoices')) {
            foreach (DB::table('invoices')->where('business_id', $businessId)->where('is_deleted', 0)->get() as $inv) {
                $ip = json_decode((string) ($inv->payload ?? ''), true) ?: [];
                $ifields = $ip['fields'] ?? [];
                $invoiceMap[(string) $inv->id] = [
                    'invoiceNumber' => (string) ($ifields['invoiceNumber'] ?? $inv->id),
                    'customerName' => (string) ($ifields['customerName'] ?? 'POS Customer'),
                ];
            }
        }

        if (! Schema::hasTable('stock_movements')) {
            return ApiResponse::success([
                'entries' => [],
                'summary' => [
                    'entryCount' => 0,
                    'totalInUnits' => 0.0,
                    'totalOutUnits' => 0.0,
                    'totalPurchasedUnits' => 0.0,
                    'totalTransferInUnits' => 0.0,
                    'totalTransferOutUnits' => 0.0,
                    'totalSoldUnits' => 0.0,
                    'netChangeUnits' => 0.0,
                    'closingStockUnits' => null,
                ],
            ], 'Stock ledger retrieved.');
        }

        $movQuery = DB::table('stock_movements')
            ->where('business_id', $businessId)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc');

        if (Schema::hasColumn('stock_movements', 'is_deleted')) {
            $movQuery->where('is_deleted', 0);
        }

        $rows = $movQuery->get();

        $resolveLocLabel = function (?string $type, ?string $locId) use ($outletNames, $storageNames): string {
            $t = strtoupper(trim((string) $type));
            $lid = trim((string) $locId);
            if ($lid === '') {
                return $t !== '' ? $t : '—';
            }
            if ($t === 'GODOWN') {
                return $storageNames[$lid] ?? $lid;
            }
            if ($t === 'OUTLET') {
                return $outletNames[$lid] ?? ($storageNames[$lid] ?? $lid);
            }

            return $storageNames[$lid] ?? $outletNames[$lid] ?? $lid;
        };

        $runningBalances = [];
        $allEntries = [];

        foreach ($rows as $row) {
            $mp = json_decode((string) ($row->payload ?? ''), true) ?: [];
            $mf = is_array($mp['fields'] ?? null) ? $mp['fields'] : $mp;

            $vId = (string) ($mf['variantId'] ?? $row->variant_id ?? '');
            $pId = (string) ($mf['productId'] ?? $row->product_id ?? '');
            if ($pId === '' && $vId !== '' && isset($variantMeta[$vId])) {
                $pId = $variantMeta[$vId]['productId'];
            }
            if ($pId === '' && str_starts_with($vId, 'UNIFIED_')) {
                $pId = substr($vId, 8);
            }

            $locType = strtoupper(trim((string) ($mf['locationType'] ?? $mf['storageType'] ?? 'OUTLET')));
            $locId = trim((string) ($mf['locationId'] ?? $mf['storageLocationId'] ?? $row->outlet_id ?? ''));
            if ($locType === '' && $locId !== '' && ($storageTypes[$locId] ?? '') === 'GODOWN') {
                $locType = 'GODOWN';
            }
            if ($locType === '') {
                $locType = 'OUTLET';
            }
            $locName = trim((string) ($mf['locationName'] ?? '')) !== ''
                ? (string) $mf['locationName']
                : $resolveLocLabel($locType, $locId);

            $rackId = trim((string) ($mf['rackId'] ?? ''));
            $rackName = $rackId !== '' ? ($storageNames[$rackId] ?? $rackId) : null;

            $rawType = strtoupper(trim((string) ($mf['type'] ?? $row->type ?? 'ADJUSTMENT')));
            $qtyChangeUnits = (float) ($row->qty_change ?? 0);
            if (abs($qtyChangeUnits) < 0.00001 && isset($mf['qtyBase'])) {
                $qtyChangeUnits = ((float) $mf['qtyBase']) / 1000.0;
            }
            if (in_array($rawType, ['SALE', 'TRANSFER_OUT', 'PURCHASE_RETURN'], true) && $qtyChangeUnits > 0) {
                $qtyChangeUnits = -$qtyChangeUnits;
            }

            $inQty = $qtyChangeUnits > 0 ? round($qtyChangeUnits, 3) : 0.0;
            $outQty = $qtyChangeUnits < 0 ? round(abs($qtyChangeUnits), 3) : 0.0;

            $runKey = "{$locType}:{$locId}::{$vId}";
            $prevRunning = $runningBalances[$runKey] ?? 0.0;
            $beforeQty = isset($mf['previousQuantity'])
                ? round(((float) $mf['previousQuantity']) / 1000.0, 3)
                : round($prevRunning, 3);
            $afterQty = $row->balance_after !== null
                ? round((float) $row->balance_after, 3)
                : (isset($mf['balanceAfterUnits'])
                    ? round((float) $mf['balanceAfterUnits'], 3)
                    : (isset($mf['balanceAfter'])
                        ? round(((float) $mf['balanceAfter']) / 1000.0, 3)
                        : round($beforeQty + $qtyChangeUnits, 3)));
            if (! isset($mf['previousQuantity']) && $row->balance_after !== null) {
                $beforeQty = round($afterQty - $qtyChangeUnits, 3);
            }
            $runningBalances[$runKey] = $afterQty;

            $refType = (string) ($row->reference_type ?? '');
            $refId = (string) ($row->reference_id ?? $mf['referenceId'] ?? '');
            $refNumber = (string) ($mf['transferNumber'] ?? '');

            $fromName = (string) ($mf['sourceLocationName'] ?? '');
            $fromType = (string) ($mf['sourceLocationType'] ?? '');
            $fromId = (string) ($mf['sourceLocationId'] ?? '');
            $toName = (string) ($mf['destinationLocationName'] ?? '');
            $toType = (string) ($mf['destinationLocationType'] ?? '');
            $toId = (string) ($mf['destinationLocationId'] ?? '');

            if ($rawType === 'PURCHASE') {
                $pbInfo = $purchaseMap[$refId] ?? null;
                $refNumber = $pbInfo['purchaseNumber'] ?? $refId;
                if ($fromName === '') {
                    $fromType = 'SUPPLIER';
                    $fromName = $pbInfo['supplierName'] ?? 'Supplier';
                }
                if ($toName === '') {
                    $toType = $locType;
                    $toId = $locId;
                    $toName = $locName.($rackName ? " ({$rackName})" : '');
                }
            } elseif (in_array($rawType, ['TRANSFER_OUT', 'TRANSFER_IN', 'TRANSFER_CANCEL_IN'], true)) {
                $trf = $transferMap[$refId] ?? null;
                if ($trf) {
                    $refNumber = $refNumber !== '' ? $refNumber : $trf['transferNumber'];
                    if ($rawType === 'TRANSFER_CANCEL_IN') {
                        $fromType = $fromType !== '' ? $fromType : $trf['destinationType'];
                        $fromId = $fromId !== '' ? $fromId : $trf['destinationLocationId'];
                        $fromName = $fromName !== '' ? $fromName : ($trf['destinationLocationName'] ?: $resolveLocLabel($fromType, $fromId));
                        $toType = $toType !== '' ? $toType : $trf['sourceType'];
                        $toId = $toId !== '' ? $toId : $trf['sourceLocationId'];
                        $toName = $toName !== '' ? $toName : ($trf['sourceLocationName'] ?: $resolveLocLabel($toType, $toId));
                    } else {
                        $fromType = $fromType !== '' ? $fromType : $trf['sourceType'];
                        $fromId = $fromId !== '' ? $fromId : $trf['sourceLocationId'];
                        $fromName = $fromName !== '' ? $fromName : ($trf['sourceLocationName'] ?: $resolveLocLabel($fromType, $fromId));
                        $toType = $toType !== '' ? $toType : $trf['destinationType'];
                        $toId = $toId !== '' ? $toId : $trf['destinationLocationId'];
                        $toName = $toName !== '' ? $toName : ($trf['destinationLocationName'] ?: $resolveLocLabel($toType, $toId));
                    }
                }
            } elseif ($rawType === 'SALE') {
                $invInfo = $invoiceMap[$refId] ?? null;
                $refNumber = $invInfo['invoiceNumber'] ?? $refId;
                if ($fromName === '') {
                    $fromType = $locType;
                    $fromId = $locId;
                    $fromName = $locName.($rackName ? " ({$rackName})" : '');
                }
                if ($toName === '') {
                    $toType = 'CUSTOMER';
                    $toName = $invInfo['customerName'] ?? 'POS Customer';
                }
            } else {
                if ($refNumber === '') {
                    $refNumber = $refId !== '' ? $refId : (string) $row->id;
                }
                if ($fromName === '') {
                    $fromName = $qtyChangeUnits >= 0 ? 'Adjustment' : $locName;
                }
                if ($toName === '') {
                    $toName = $qtyChangeUnits >= 0 ? $locName : 'Adjustment';
                }
            }

            $createdAtStr = (string) ($mf['createdAt'] ?? $row->created_at ?? '');
            $dateOnly = strlen($createdAtStr) >= 10 ? substr($createdAtStr, 0, 10) : '';

            // Apply request filters
            if ($productId !== '' && $pId !== $productId && $vId !== $productId) {
                continue;
            }
            if ($variantId !== '' && $vId !== $variantId) {
                continue;
            }
            if ($locationTypeFilter === 'RACK') {
                if ($locationIdFilter !== '' && $rackId !== $locationIdFilter) {
                    continue;
                }
            } else {
                if ($locationTypeFilter !== '' && $locationTypeFilter !== 'ALL' && $locType !== $locationTypeFilter) {
                    continue;
                }
                if ($locationIdFilter !== '' && $locId !== $locationIdFilter) {
                    continue;
                }
            }
            if ($movementTypeFilter !== '' && $movementTypeFilter !== 'ALL' && $rawType !== $movementTypeFilter) {
                continue;
            }
            if ($fromDate !== '' && $dateOnly !== '' && $dateOnly < $fromDate) {
                continue;
            }
            if ($toDate !== '' && $dateOnly !== '' && $dateOnly > $toDate) {
                continue;
            }

            $uSymbol = (string) ($mf['unit'] ?? $variantMeta[$vId]['unitSymbol'] ?? $productUnits[$pId] ?? 'pcs');

            $allEntries[] = [
                'movementId' => (string) $row->id,
                'createdAt' => $createdAtStr,
                'movementType' => $rawType,
                'referenceType' => $refType,
                'referenceId' => $refId,
                'referenceNumber' => $refNumber,
                'productId' => $pId,
                'variantId' => $vId,
                'productName' => $productNames[$pId] ?? ($variantMeta[$vId]['variantName'] ?? 'Product'),
                'variantName' => $variantMeta[$vId]['variantName'] ?? '',
                'unitSymbol' => $uSymbol,
                'locationType' => $locType,
                'locationId' => $locId,
                'locationName' => $locName,
                'rackId' => $rackId !== '' ? $rackId : null,
                'rackName' => $rackName,
                'fromLocationType' => $fromType,
                'fromLocationId' => $fromId,
                'fromLocationName' => $fromName,
                'toLocationType' => $toType,
                'toLocationId' => $toId,
                'toLocationName' => $toName,
                'beforeQtyUnits' => $beforeQty,
                'inQtyUnits' => $inQty,
                'outQtyUnits' => $outQty,
                'qtyChangeUnits' => round($qtyChangeUnits, 3),
                'balanceAfterUnits' => $afterQty,
                'note' => (string) ($row->note ?? $mf['reason'] ?? ''),
            ];
        }

        $totalIn = 0.0;
        $totalOut = 0.0;
        $totalPurchased = 0.0;
        $totalTransferIn = 0.0;
        $totalTransferOut = 0.0;
        $totalSold = 0.0;

        foreach ($allEntries as $e) {
            $totalIn += $e['inQtyUnits'];
            $totalOut += $e['outQtyUnits'];
            match ($e['movementType']) {
                'PURCHASE' => $totalPurchased += $e['inQtyUnits'],
                'TRANSFER_IN' => $totalTransferIn += $e['inQtyUnits'],
                'TRANSFER_OUT' => $totalTransferOut += $e['outQtyUnits'],
                'SALE' => $totalSold += $e['outQtyUnits'],
                default => null,
            };
        }

        $closingStockUnits = null;
        if ($locationIdFilter !== '' && ($locationTypeFilter === 'GODOWN' || $locationTypeFilter === 'OUTLET')) {
            $stockSvc = new InventoryStockService;
            $snap = $stockSvc->getConsolidatedStockSnapshot(
                $businessId,
                $locationTypeFilter === 'OUTLET' ? $locationIdFilter : null,
                $variantId !== '' ? $variantId : null,
                $locationTypeFilter,
                $locationIdFilter
            );
            $closingSum = 0.0;
            foreach ($snap['balances'] as $bal) {
                $bProd = (string) ($bal['productId'] ?? '');
                $bVar = (string) ($bal['variantId'] ?? '');
                if ($productId !== '' && $bProd !== $productId && $bVar !== $productId) {
                    continue;
                }
                if ($variantId !== '' && $bVar !== $variantId) {
                    continue;
                }
                $closingSum += (float) ($bal['quantityOnHandUnits'] ?? (((int) ($bal['quantityOnHand'] ?? 0)) / 1000.0));
            }
            $closingStockUnits = round($closingSum, 3);
        } elseif ($locationIdFilter !== '' && $locationTypeFilter === 'RACK' && Schema::hasTable('inventory_batches')) {
            $closingSum = 0.0;
            $bRows = DB::table('inventory_batches')
                ->where('business_id', $businessId)
                ->where('is_deleted', 0)
                ->where('remaining_quantity', '>', 0)
                ->whereIn(DB::raw('UPPER(COALESCE(status, ""))'), ['ACTIVE', 'APPROVED', 'AVAILABLE'])
                ->get();
            foreach ($bRows as $bRow) {
                $bp = json_decode((string) ($bRow->payload ?? ''), true) ?: [];
                $bf = is_array($bp['fields'] ?? null) ? $bp['fields'] : $bp;
                $bRack = trim((string) ($bRow->rack_id ?? $bf['rackId'] ?? ''));
                if ($bRack !== $locationIdFilter) {
                    continue;
                }
                $bProd = (string) ($bRow->product_id ?? $bf['productId'] ?? '');
                $bVar = (string) ($bRow->variant_id ?? $bf['variantId'] ?? '');
                if ($productId !== '' && $bProd !== $productId && $bVar !== $productId) {
                    continue;
                }
                if ($variantId !== '' && $bVar !== $variantId) {
                    continue;
                }
                $closingSum += (float) $bRow->remaining_quantity;
            }
            $closingStockUnits = round($closingSum, 3);
        }

        // Return newest-first for UI inspection
        $entriesDesc = array_reverse($allEntries);

        return ApiResponse::success([
            'entries' => $entriesDesc,
            'summary' => [
                'entryCount' => count($entriesDesc),
                'totalInUnits' => round($totalIn, 3),
                'totalOutUnits' => round($totalOut, 3),
                'totalPurchasedUnits' => round($totalPurchased, 3),
                'totalTransferInUnits' => round($totalTransferIn, 3),
                'totalTransferOutUnits' => round($totalTransferOut, 3),
                'totalSoldUnits' => round($totalSold, 3),
                'netChangeUnits' => round($totalIn - $totalOut, 3),
                'closingStockUnits' => $closingStockUnits,
            ],
        ], 'Stock ledger retrieved successfully.');
    }

    private function isValidActiveOutletForBusiness(string $outletId, string $businessId): bool
    {
        if (! Schema::hasTable('outlets')) {
            return false;
        }

        $query = DB::table('outlets')->where(function ($q) use ($outletId): void {
            if (Schema::hasColumn('outlets', 'id')) {
                $q->where('id', $outletId);
            }
            if (Schema::hasColumn('outlets', 'outlet_id')) {
                $q->orWhere('outlet_id', $outletId);
            }
        });

        foreach ($query->get() as $outlet) {
            $payload = json_decode((string) ($outlet->payload ?? ''), true) ?: [];
            $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : $payload;
            $rawBus = $outlet->business_id ?? ($fields['businessId'] ?? '');
            $oBus = (string) (is_array($rawBus) ? ($rawBus['stringValue'] ?? '') : $rawBus);
            if ($oBus !== $businessId) {
                continue;
            }
            $rawDel = $fields['isDeleted'] ?? false;
            $fieldDeleted = is_array($rawDel) ? (bool) ($rawDel['booleanValue'] ?? false) : (bool) $rawDel;
            $isDeleted = (isset($outlet->is_deleted) && (int) $outlet->is_deleted === 1) || $fieldDeleted;
            $rawStatus = $outlet->status ?? ($fields['status'] ?? 'ACTIVE');
            $status = strtoupper((string) (is_array($rawStatus) ? ($rawStatus['stringValue'] ?? 'ACTIVE') : $rawStatus));
            if (! $isDeleted && $status !== 'INACTIVE' && $status !== 'DELETED') {
                return true;
            }
        }

        return false;
    }
}
