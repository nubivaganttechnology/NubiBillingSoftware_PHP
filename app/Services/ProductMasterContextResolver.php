<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Responses\ApiResponse;
use App\Models\Business;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductMasterContextResolver
{
    public function __construct(private readonly BusinessCatalogueIdentifierCompatibility $identifiers) {}

    /**
     * @return array{businessId: string, businessTypeId: string, businessSubTypeId: ?string, outletId: ?string, outletTypeId: ?string}|JsonResponse
     */
    public function resolve(Request $request): array|JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401, null, 'UNAUTHORIZED');
        }

        $requestedBusinessId = trim((string) (
            $request->query('business_id')
            ?? $request->query('businessId')
            ?? $request->header('X-Business-Id')
            ?? $user->defaultBusinessId()
            ?? ''
        ));
        if ($requestedBusinessId === '') {
            return ApiResponse::error('A business context is required.', 422, [
                'business_id' => ['Select a business you are authorised to access.'],
            ], 'BUSINESS_CONTEXT_REQUIRED');
        }

        $businessRows = DB::table('businesses')
            ->where('is_deleted', 0)
            ->where(function ($query) use ($requestedBusinessId): void {
                $query->where('id', $requestedBusinessId)
                    ->orWhere('business_id', $requestedBusinessId);
            })
            ->limit(2)
            ->get();

        if ($businessRows->isEmpty()) {
            return ApiResponse::error('Business not found.', 404, null, 'BUSINESS_NOT_FOUND');
        }
        if ($businessRows->count() !== 1) {
            return ApiResponse::error('Business identifier is ambiguous.', 422, [
                'business_id' => ['The business identifier does not resolve to one business.'],
            ], 'BUSINESS_CONTEXT_AMBIGUOUS');
        }

        $businessRow = $businessRows->first();
        $businessId = (string) $businessRow->id;
        if (! $user->canAccessBusiness($businessId) && ! $user->canAccessBusiness($requestedBusinessId)) {
            return ApiResponse::error('You are not authorised to access this business.', 403, null, 'FORBIDDEN');
        }
        if (! Schema::hasTable('business_subtype_masters')) {
            return ApiResponse::error('Business subtype master data is unavailable.', 503, null, 'BUSINESS_SUBTYPE_MASTER_UNAVAILABLE');
        }

        $businessFields = $this->payloadFields($businessRow->payload ?? null);
        $businessTypeId = $this->fieldString($businessFields['businessTypeId'] ?? null);
        if ($businessTypeId === null || $businessTypeId === '') {
            return ApiResponse::error('The business has no configured business type.', 422, [
                'business_type_id' => ['The business type must be configured before product masters can be loaded.'],
            ], 'BUSINESS_TYPE_UNAVAILABLE');
        }

        $business = Business::query()
            ->with('businessSubtype')
            ->find($businessId);
        if (! $business) {
            return ApiResponse::error('Business not found.', 404, null, 'BUSINESS_NOT_FOUND');
        }

        $businessSubTypeId = $business->business_sub_type_id === null
            ? null
            : (string) $business->business_sub_type_id;
        if ($businessSubTypeId !== null) {
            $businessSubtype = $business->businessSubtype;
            if (
                ! $businessSubtype
                || (bool) $businessSubtype->is_deleted
                || strtoupper((string) $businessSubtype->status) !== 'ACTIVE'
                || ! $this->identifiers->businessTypesMatch((string) $businessSubtype->business_type_id, $businessTypeId)
            ) {
                return ApiResponse::error('The business subtype assignment is inconsistent.', 422, [
                    'business_sub_type_id' => ['The assigned subtype must be active and belong to the business type.'],
                ], 'BUSINESS_SUBTYPE_INVALID');
            }
        }

        if (! Schema::hasTable('outlets')) {
            return ApiResponse::error('Outlet master data is unavailable.', 503, null, 'OUTLET_CONTEXT_UNAVAILABLE');
        }

        $businessIdentifiers = array_values(array_unique(array_filter([
            $businessId,
            isset($businessRow->business_id) ? (string) $businessRow->business_id : null,
        ])));
        $outlets = DB::table('outlets')
            ->whereIn('business_id', $businessIdentifiers)
            ->where('is_deleted', 0)
            ->whereIn('status', ['active', 'ACTIVE'])
            ->get();

        $selectedOutletId = trim((string) (
            $request->query('outlet_id')
            ?? $request->query('outletId')
            ?? $request->header('X-Outlet-Id')
            ?? ''
        ));
        if ($selectedOutletId === '' && $outlets->count() > 1) {
            return ApiResponse::error('Select an outlet for this business.', 422, [
                'outlet_id' => ['An explicit outlet_id is required when the business has multiple active outlets.'],
            ], 'OUTLET_SELECTION_REQUIRED');
        }

        $outlet = null;
        if ($selectedOutletId !== '') {
            $outlet = $outlets->first(fn ($candidate): bool => (string) $candidate->id === $selectedOutletId);
            if (! $outlet) {
                return ApiResponse::error('The selected outlet does not belong to this business or is inactive.', 422, [
                    'outlet_id' => ['Select an active outlet belonging to the authorised business.'],
                ], 'OUTLET_CONTEXT_INVALID');
            }
        } elseif ($outlets->count() === 1) {
            $outlet = $outlets->first();
        }

        $outletFields = $this->payloadFields($outlet?->payload);
        $outletTypeId = $this->fieldString($outletFields['outletTypeId'] ?? null);

        return [
            'businessId' => $businessId,
            'businessTypeId' => $businessTypeId,
            'businessSubTypeId' => $businessSubTypeId,
            'outletId' => $outlet ? (string) $outlet->id : null,
            'outletTypeId' => $outletTypeId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadFields(mixed $payload): array
    {
        $decoded = is_array($payload) ? $payload : (json_decode((string) $payload, true) ?: []);
        $fields = $decoded['fields'] ?? $decoded;

        if (is_array($fields) && class_exists(SyncController::class)) {
            $fields = SyncController::decodeFields($fields);
        }

        return is_array($fields) ? $fields : [];
    }

    private function fieldString(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['stringValue'] ?? null;
        }

        return $value === null ? null : trim((string) $value);
    }
}
