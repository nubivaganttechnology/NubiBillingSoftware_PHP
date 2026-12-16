<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BusinessTypeController extends Controller
{
    /**
     * List all active business types.
     */
    public function types(): JsonResponse
    {
        $rows = DB::table('business_types')
            ->where('is_deleted', 0)
            ->where(function ($q) {
                $q->where('status', 'active')
                    ->orWhere('status', 'ACTIVE');
            })
            ->orderBy('display_order', 'asc')
            ->orderBy('name', 'asc')
            ->get();

        $types = [];
        foreach ($rows as $row) {
            $payload = json_decode($row->payload ?? '{}', true);
            $fields = $payload['fields'] ?? [];

            $id = $row->id ?: ($fields['id'] ?? $fields['businessTypeId'] ?? '');
            $name = $row->name ?: ($fields['name'] ?? $id);
            $slug = $row->slug ?: ($fields['slug'] ?? null);
            $description = $row->description ?: ($fields['description'] ?? null);
            $icon = $row->icon_url ?: ($fields['icon'] ?? $fields['iconUrl'] ?? null);
            $displayOrder = $row->display_order ?? ($fields['displayOrder'] ?? 0);

            $types[] = [
                'id' => (string) $id,
                'name' => (string) $name,
                'slug' => $slug,
                'isActive' => true,
                'displayOrder' => (int) $displayOrder,
                'description' => $description,
                'icon' => $icon,
                'iconUrl' => $icon,
            ];
        }

        return ApiResponse::success($types, 'Business types retrieved successfully.');
    }

    /**
     * List active business sub-types (outlet types), optionally filtered by business_type_id.
     * Supports both direct assignment and many-to-many business_type_outlet_type associations.
     */
    public function subTypes(Request $request): JsonResponse
    {
        $businessTypeId = $request->query('business_type_id') ?? $request->query('businessTypeId');

        $query = DB::table('business_sub_types')
            ->where('is_deleted', 0)
            ->where(function ($q) {
                $q->where('status', 'active')
                    ->orWhere('status', 'ACTIVE');
            });

        if ($businessTypeId) {
            // Find outlet types associated via pivot table or direct payload match
            $pivotOutletIds = DB::table('business_type_outlet_type')
                ->where('business_type_id', $businessTypeId)
                ->pluck('outlet_type_id')
                ->toArray();

            $query->where(function ($q) use ($businessTypeId, $pivotOutletIds) {
                if (! empty($pivotOutletIds)) {
                    $q->whereIn('id', $pivotOutletIds);
                }
                $q->orWhere('payload->fields->businessTypeId', $businessTypeId)
                    ->orWhereJsonContains('payload->fields->businessTypeIds', $businessTypeId);
            });
        }

        $rows = $query->orderBy('display_order', 'asc')->orderBy('name', 'asc')->get();

        $subTypes = [];
        foreach ($rows as $row) {
            $payload = json_decode($row->payload ?? '{}', true);
            $fields = $payload['fields'] ?? [];

            $id = $row->id ?: ($fields['id'] ?? $fields['businessSubTypeId'] ?? '');
            $name = $row->name ?: ($fields['name'] ?? $id);
            $slug = $row->slug ?: ($fields['slug'] ?? null);
            $description = $row->description ?: ($fields['description'] ?? null);
            $displayOrder = $row->display_order ?? ($fields['displayOrder'] ?? 0);

            // Fetch associated business type IDs
            $associatedBtIds = DB::table('business_type_outlet_type')
                ->where('outlet_type_id', $id)
                ->pluck('business_type_id')
                ->toArray();

            if (empty($associatedBtIds) && ! empty($fields['businessTypeId'])) {
                $associatedBtIds[] = $fields['businessTypeId'];
            }

            $primaryBtId = $associatedBtIds[0] ?? ($fields['businessTypeId'] ?? '');

            $subTypes[] = [
                'id' => (string) $id,
                'businessTypeId' => (string) $primaryBtId,
                'businessTypeIds' => $associatedBtIds,
                'name' => (string) $name,
                'slug' => $slug,
                'isActive' => true,
                'displayOrder' => (int) $displayOrder,
                'description' => $description,
            ];
        }

        return ApiResponse::success($subTypes, 'Business sub types retrieved successfully.');
    }
}
