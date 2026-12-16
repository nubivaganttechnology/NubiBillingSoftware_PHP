<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\ServiceRecipe;
use App\Services\UnitConversionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ServiceRecipeController extends Controller
{
    public function __construct(
        private readonly UnitConversionService $unitService = new UnitConversionService
    ) {}

    /**
     * Validate that every referenced product and variant belongs to the authorized business.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function assertProductsBelongToBusiness(string $businessId, ?string $serviceProductId, ?string $serviceVariantId, array $items): void
    {
        $productIds = [];
        if ($serviceProductId !== null && $serviceProductId !== '') {
            $productIds[] = $serviceProductId;
        }
        foreach ($items as $item) {
            if (! empty($item['consumed_product_id'])) {
                $productIds[] = (string) $item['consumed_product_id'];
            }
        }
        $productIds = array_values(array_unique($productIds));

        if (! empty($productIds)) {
            $ownedCount = DB::table('products')
                ->where('business_id', $businessId)
                ->where('is_deleted', 0)
                ->whereIn('id', $productIds)
                ->count();

            if ($ownedCount !== count($productIds)) {
                throw ValidationException::withMessages([
                    'product_id' => ['One or more referenced products do not belong to the authorized business.'],
                ]);
            }
        }

        $variantIds = [];
        if ($serviceVariantId !== null && $serviceVariantId !== '') {
            $variantIds[] = $serviceVariantId;
        }
        foreach ($items as $item) {
            if (! empty($item['consumed_variant_id'])) {
                $variantIds[] = (string) $item['consumed_variant_id'];
            }
        }
        $variantIds = array_values(array_unique($variantIds));

        if (! empty($variantIds)) {
            $ownedVariants = DB::table('product_variants')
                ->where('business_id', $businessId)
                ->where('is_deleted', 0)
                ->whereIn('id', $variantIds)
                ->count();

            if ($ownedVariants !== count($variantIds)) {
                throw ValidationException::withMessages([
                    'variant_id' => ['One or more referenced variants do not belong to the authorized business.'],
                ]);
            }
        }
    }

    /**
     * List all service recipes for the authenticated business.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $businessId = $request->header('X-Business-Id') ?? $request->query('business_id');
        if (! $businessId) {
            $businessId = $user->defaultBusinessId();
        }

        if (! $businessId) {
            return ApiResponse::error('Business ID is required.', 400);
        }

        if (! $user->canAccessBusiness((string) $businessId)) {
            return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
        }

        $query = ServiceRecipe::with(['items', 'serviceProduct'])
            ->where('business_id', $businessId)
            ->where('is_deleted', false);

        if ($request->has('service_product_id')) {
            $query->where('service_product_id', $request->query('service_product_id'));
        }

        if ($request->has('status') && $request->query('status') !== 'ALL') {
            $query->where('status', $request->query('status'));
        }

        $recipes = $query->orderBy('name', 'asc')->get();

        return ApiResponse::success($recipes, 'Service recipes retrieved successfully.');
    }

    /**
     * Show a single service recipe by ID.
     */
    public function show(string $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $recipe = ServiceRecipe::with(['items', 'serviceProduct'])
            ->where('id', $id)
            ->where('is_deleted', false)
            ->first();

        if (! $recipe) {
            return ApiResponse::error('Service recipe not found.', 404);
        }

        if (! $user->canAccessBusiness((string) $recipe->business_id)) {
            return ApiResponse::error('Unauthorized access to this service recipe.', 403, null, 'FORBIDDEN');
        }

        $requestedBusinessId = $request->header('X-Business-Id') ?? $request->query('business_id');
        if ($requestedBusinessId && (string) $requestedBusinessId !== (string) $recipe->business_id) {
            return ApiResponse::error('Service recipe does not belong to the specified business.', 403, null, 'FORBIDDEN');
        }

        return ApiResponse::success($recipe, 'Service recipe details retrieved successfully.');
    }

    /**
     * Create a new service recipe and associated BOM ingredient items.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $validated = $request->validate([
            'business_id' => 'nullable|string|max:100',
            'name' => 'required|string|max:255',
            'service_product_id' => 'required|string|max:100',
            'service_variant_id' => 'nullable|string|max:100',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:ACTIVE,INACTIVE',
            'items' => 'required|array|min:1',
            'items.*.consumed_product_id' => 'required|string|max:100',
            'items.*.consumed_variant_id' => 'nullable|string|max:100',
            'items.*.consumed_quantity' => 'required|numeric|min:0.001',
            'items.*.unit_id' => 'required|string|max:64',
            'items.*.conversion_factor' => 'nullable|numeric|min:0.000001',
        ]);

        $businessId = trim((string) ($validated['business_id'] ?? $request->header('X-Business-Id') ?? $user->defaultBusinessId() ?? ''));
        if ($businessId === '') {
            return ApiResponse::error('Business ID is required.', 422);
        }

        if (! $user->canAccessBusiness($businessId)) {
            return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
        }

        $this->assertProductsBelongToBusiness(
            $businessId,
            $validated['service_product_id'],
            $validated['service_variant_id'] ?? null,
            $validated['items']
        );

        return DB::transaction(function () use ($validated, $businessId) {
            $recipeId = 'RECIPE-'.strtoupper(Str::random(18));
            $now = now();
            $dbNow = $now->toDateTimeString();
            $nowIso = $now->toIso8601String();

            $recipePayload = [
                'fields' => [
                    'id' => $recipeId,
                    'businessId' => $businessId,
                    'name' => $validated['name'],
                    'serviceProductId' => $validated['service_product_id'],
                    'serviceVariantId' => $validated['service_variant_id'] ?? null,
                    'description' => $validated['description'] ?? null,
                    'status' => $validated['status'] ?? 'ACTIVE',
                    'createdAt' => $nowIso,
                    'updatedAt' => $nowIso,
                ],
            ];

            DB::table('service_recipes')->insert([
                'id' => $recipeId,
                'business_id' => $businessId,
                'service_product_id' => $validated['service_product_id'],
                'service_variant_id' => $validated['service_variant_id'] ?? null,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'status' => $validated['status'] ?? 'ACTIVE',
                'is_deleted' => false,
                'payload' => json_encode($recipePayload),
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]);

            foreach ($validated['items'] as $itemData) {
                $itemId = 'RCI-'.strtoupper(Str::random(18));
                $consumedQty = (float) $itemData['consumed_quantity'];
                $convFactor = (float) ($itemData['conversion_factor'] ?? 1.0);
                $baseQty = round($consumedQty * $convFactor, 3);

                DB::table('service_recipe_items')->insert([
                    'id' => $itemId,
                    'recipe_id' => $recipeId,
                    'consumed_product_id' => $itemData['consumed_product_id'],
                    'consumed_variant_id' => $itemData['consumed_variant_id'] ?? null,
                    'consumed_quantity' => $consumedQty,
                    'unit_id' => $itemData['unit_id'],
                    'conversion_factor' => $convFactor,
                    'base_quantity' => $baseQty,
                    'status' => 'ACTIVE',
                    'is_deleted' => false,
                    'created_at' => $dbNow,
                    'updated_at' => $dbNow,
                ]);
            }

            $created = ServiceRecipe::with('items')->find($recipeId);

            return ApiResponse::success($created, 'Service recipe created successfully.', 201);
        });
    }

    /**
     * Update an existing service recipe and its BOM ingredient items.
     */
    public function update(string $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $recipe = ServiceRecipe::where('id', $id)->where('is_deleted', false)->first();
        if (! $recipe) {
            return ApiResponse::error('Service recipe not found.', 404);
        }

        if (! $user->canAccessBusiness((string) $recipe->business_id)) {
            return ApiResponse::error('Unauthorized access to this service recipe.', 403, null, 'FORBIDDEN');
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'service_product_id' => 'sometimes|string|max:100',
            'service_variant_id' => 'nullable|string|max:100',
            'description' => 'nullable|string',
            'status' => 'sometimes|string|in:ACTIVE,INACTIVE',
            'items' => 'sometimes|array|min:1',
            'items.*.consumed_product_id' => 'required_with:items|string|max:100',
            'items.*.consumed_variant_id' => 'nullable|string|max:100',
            'items.*.consumed_quantity' => 'required_with:items|numeric|min:0.001',
            'items.*.unit_id' => 'required_with:items|string|max:64',
            'items.*.conversion_factor' => 'nullable|numeric|min:0.000001',
        ]);

        $this->assertProductsBelongToBusiness(
            (string) $recipe->business_id,
            $validated['service_product_id'] ?? null,
            $validated['service_variant_id'] ?? null,
            $validated['items'] ?? []
        );

        return DB::transaction(function () use ($recipe, $validated) {
            $now = now();
            $dbNow = $now->toDateTimeString();
            $nowIso = $now->toIso8601String();

            $updateData = ['updated_at' => $dbNow];
            if (isset($validated['name'])) {
                $updateData['name'] = $validated['name'];
            }
            if (isset($validated['service_product_id'])) {
                $updateData['service_product_id'] = $validated['service_product_id'];
            }
            if (array_key_exists('service_variant_id', $validated)) {
                $updateData['service_variant_id'] = $validated['service_variant_id'];
            }
            if (array_key_exists('description', $validated)) {
                $updateData['description'] = $validated['description'];
            }
            if (isset($validated['status'])) {
                $updateData['status'] = $validated['status'];
            }

            $p = is_array($recipe->payload) ? $recipe->payload : (json_decode($recipe->payload ?? '{}', true) ?: []);
            $f = $p['fields'] ?? [];
            foreach ($updateData as $k => $v) {
                if ($k !== 'updated_at') {
                    $f[Str::camel($k)] = $v;
                }
            }
            $f['updatedAt'] = $nowIso;
            $p['fields'] = $f;
            $updateData['payload'] = json_encode($p);

            DB::table('service_recipes')->where('id', $recipe->id)->update($updateData);

            if (isset($validated['items'])) {
                DB::table('service_recipe_items')
                    ->where('recipe_id', $recipe->id)
                    ->update(['is_deleted' => true, 'updated_at' => $dbNow]);

                foreach ($validated['items'] as $itemData) {
                    $itemId = 'RCI-'.strtoupper(Str::random(18));
                    $consumedQty = (float) $itemData['consumed_quantity'];
                    $convFactor = (float) ($itemData['conversion_factor'] ?? 1.0);
                    $baseQty = round($consumedQty * $convFactor, 3);

                    DB::table('service_recipe_items')->insert([
                        'id' => $itemId,
                        'recipe_id' => $recipe->id,
                        'consumed_product_id' => $itemData['consumed_product_id'],
                        'consumed_variant_id' => $itemData['consumed_variant_id'] ?? null,
                        'consumed_quantity' => $consumedQty,
                        'unit_id' => $itemData['unit_id'],
                        'conversion_factor' => $convFactor,
                        'base_quantity' => $baseQty,
                        'status' => 'ACTIVE',
                        'is_deleted' => false,
                        'created_at' => $dbNow,
                        'updated_at' => $dbNow,
                    ]);
                }
            }

            $fresh = ServiceRecipe::with('items')->find($recipe->id);

            return ApiResponse::success($fresh, 'Service recipe updated successfully.');
        });
    }

    /**
     * Soft delete a service recipe.
     */
    public function destroy(string $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        $recipe = ServiceRecipe::where('id', $id)->where('is_deleted', false)->first();
        if (! $recipe) {
            return ApiResponse::error('Service recipe not found.', 404);
        }

        if (! $user->canAccessBusiness((string) $recipe->business_id)) {
            return ApiResponse::error('Unauthorized access to this service recipe.', 403, null, 'FORBIDDEN');
        }

        DB::transaction(function () use ($recipe) {
            $now = now()->toDateTimeString();
            DB::table('service_recipes')->where('id', $recipe->id)->update([
                'is_deleted' => true,
                'status' => 'INACTIVE',
                'updated_at' => $now,
            ]);
            DB::table('service_recipe_items')->where('recipe_id', $recipe->id)->update([
                'is_deleted' => true,
                'status' => 'INACTIVE',
                'updated_at' => $now,
            ]);
        });

        return ApiResponse::success(null, 'Service recipe deleted successfully.');
    }
}
