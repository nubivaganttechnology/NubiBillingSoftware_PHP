<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\ProductCategory;
use App\Models\ProductFieldDefinition;
use App\Services\ProductFieldConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductFieldDefinitionController extends Controller
{
    public function __construct(
        private readonly ProductFieldConfigService $fieldService,
    ) {}

    public function indexSuperUser(Request $request): JsonResponse
    {
        $filters = [
            'entity_type' => $request->query('entity_type', ProductFieldDefinition::ENTITY_PRODUCT),
            'category_id' => $request->query('category_id'),
            'subcategory_id' => $request->query('subcategory_id'),
            'business_id' => $request->query('business_id'),
            'include_global' => $request->has('include_global')
                ? filter_var($request->query('include_global'), FILTER_VALIDATE_BOOLEAN)
                : true,
        ];
        if ($request->has('is_enabled') && $request->query('is_enabled') !== '' && $request->query('is_enabled') !== 'ALL') {
            $filters['is_enabled'] = $request->query('is_enabled');
        }

        $result = $this->fieldService->listForSuperUser($filters);
        $categories = Schema::hasTable('product_categories')
            ? ProductCategory::query()
                ->where('is_deleted', 0)
                ->orderBy('display_order')
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'status'])
                ->toArray()
            : [];
        $subcategories = Schema::hasTable('product_subcategories')
            ? DB::table('product_subcategories')
                ->where('is_deleted', 0)
                ->orderBy('display_order')
                ->orderBy('name')
                ->get(['id', 'category_id', 'name', 'slug', 'status'])
                ->map(static fn (object $row): array => [
                    'id' => (string) $row->id,
                    'category_id' => (string) $row->category_id,
                    'name' => (string) $row->name,
                    'slug' => $row->slug !== null ? (string) $row->slug : null,
                    'status' => (string) ($row->status ?? 'ACTIVE'),
                ])
                ->all()
            : [];

        return ApiResponse::success(array_merge($result, [
            'categories' => $categories,
            'subcategories' => $subcategories,
        ]), 'Product field definitions retrieved.');
    }

    public function storeSuperUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business_id' => ['nullable', 'string', 'max:100'],
            'entity_type' => ['nullable', 'string', 'max:32'],
            'category_id' => ['required', 'string', 'max:100'],
            'subcategory_id' => ['nullable', 'string', 'max:100'],
            'field_key' => ['required', 'string', 'max:64'],
            'field_label' => ['required', 'string', 'max:120'],
            'field_type' => ['required', 'string', 'max:24'],
            'is_required' => ['nullable', 'boolean'],
            'is_enabled' => ['nullable', 'boolean'],
            'validation_rules' => ['nullable', 'array'],
            'options' => ['nullable', 'array'],
            'display_order' => ['nullable', 'integer'],
        ]);

        $def = $this->fieldService->createDefinition($validated, (string) $request->user()?->id);
        $version = $this->fieldService->getEffectiveConfigVersion(
            $def->business_id,
            (string) $def->entity_type,
            (string) $def->category_id,
            $def->subcategory_id
        );

        return ApiResponse::success([
            'definition' => $def->toApiArray(),
            'config_version' => $version,
        ], 'Product field definition created.', 201);
    }

    public function updateSuperUser(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'entity_type' => ['sometimes', 'string', 'max:32'],
            'category_id' => ['sometimes', 'string', 'max:100'],
            'subcategory_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'field_key' => ['sometimes', 'string', 'max:64'],
            'field_label' => ['sometimes', 'required', 'string', 'max:120'],
            'field_type' => ['sometimes', 'required', 'string', 'max:24'],
            'is_required' => ['sometimes', 'boolean'],
            'is_enabled' => ['sometimes', 'boolean'],
            'validation_rules' => ['sometimes', 'nullable', 'array'],
            'options' => ['sometimes', 'nullable', 'array'],
            'display_order' => ['sometimes', 'integer'],
        ]);

        $def = $this->fieldService->updateDefinition($id, $validated, (string) $request->user()?->id);
        $version = $this->fieldService->getEffectiveConfigVersion(
            $def->business_id,
            (string) $def->entity_type,
            (string) $def->category_id,
            $def->subcategory_id
        );

        return ApiResponse::success([
            'definition' => $def->toApiArray(),
            'config_version' => $version,
        ], 'Product field definition updated.');
    }

    public function toggleSuperUser(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'is_enabled' => ['required', 'boolean'],
        ]);

        $def = $this->fieldService->toggleDefinition($id, (bool) $validated['is_enabled'], (string) $request->user()?->id);
        $version = $this->fieldService->getEffectiveConfigVersion(
            $def->business_id,
            (string) $def->entity_type,
            (string) $def->category_id,
            $def->subcategory_id
        );

        return ApiResponse::success([
            'definition' => $def->toApiArray(),
            'config_version' => $version,
        ], 'Product field definition status updated.');
    }

    public function dependenciesSuperUser(string $id): JsonResponse
    {
        $check = $this->fieldService->checkDependencies($id);
        if (! $check) {
            return ApiResponse::error('Product field definition not found.', 404, null, 'FIELD_DEFINITION_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Product field definition dependency check completed.');
    }

    public function destroySuperUser(Request $request, string $id): JsonResponse
    {
        $result = $this->fieldService->deleteDefinition($id, (string) $request->user()?->id);

        if (! ($result['found'] ?? false)) {
            return ApiResponse::error('Product field definition not found.', 404, null, 'FIELD_DEFINITION_NOT_FOUND');
        }

        if (! ($result['can_delete'] ?? false)) {
            $check = $result['check'] ?? [];
            $reasons = $check['block_reasons'] ?? ['Cannot delete field definition because protected references exist.'];

            return ApiResponse::error(
                $reasons[0] ?? 'Cannot delete field definition because protected references exist.',
                422,
                ['deletion' => $reasons],
                'DEPENDENCY_BLOCKED',
                $check
            );
        }

        return ApiResponse::success([
            'deleted' => true,
            'id' => $id,
            'status' => 'DELETED',
            'config_version' => $result['config_version'] ?? null,
        ], 'Product field definition safely deleted.');
    }

    public function reorderSuperUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entity_type' => ['nullable', 'string', 'max:32'],
            'category_id' => ['required', 'string', 'max:100'],
            'subcategory_id' => ['nullable', 'string', 'max:100'],
            'business_id' => ['nullable', 'string', 'max:100'],
            'ordered_ids' => ['required', 'array', 'min:1'],
            'ordered_ids.*' => ['required', 'string', 'max:64'],
        ]);

        $entityType = (string) ($validated['entity_type'] ?? ProductFieldDefinition::ENTITY_PRODUCT);
        $subcategoryId = isset($validated['subcategory_id']) && trim((string) $validated['subcategory_id']) !== ''
            ? trim((string) $validated['subcategory_id'])
            : null;

        $updated = $this->fieldService->reorderDefinitions(
            categoryId: (string) $validated['category_id'],
            businessId: $validated['business_id'] ?? null,
            orderedIds: $validated['ordered_ids'],
            actorId: (string) $request->user()?->id,
            entityType: $entityType,
            subcategoryId: $subcategoryId,
        );
        $version = $this->fieldService->getEffectiveConfigVersion(
            $validated['business_id'] ?? null,
            strtoupper(trim($entityType)) ?: ProductFieldDefinition::ENTITY_PRODUCT,
            (string) $validated['category_id'],
            $subcategoryId,
        );

        return ApiResponse::success([
            'definitions' => $updated,
            'config_version' => $version,
        ], 'Product field definitions reordered.');
    }

    /**
     * Business-scoped customer endpoint returning active enabled field definitions and config version.
     */
    public function indexForBusiness(Request $request): JsonResponse
    {
        $user = $request->user();
        $businessId = trim((string) (
            $request->query('business_id')
            ?? $request->query('businessId')
            ?? $request->header('X-Business-Id')
            ?? $user?->defaultBusinessId()
            ?? ''
        ));

        if ($businessId === '' || ! $user || ! $user->canAccessBusiness($businessId)) {
            return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
        }

        $categoryId = trim((string) ($request->query('category_id') ?? $request->query('categoryId') ?? ''));
        if ($categoryId === '') {
            return ApiResponse::error('category_id is required.', 422, null, 'CATEGORY_REQUIRED');
        }

        $entityType = trim((string) (
            $request->query('entity_type')
            ?? $request->query('entityType')
            ?? ProductFieldDefinition::ENTITY_PRODUCT
        ));
        if ($entityType === '') {
            $entityType = ProductFieldDefinition::ENTITY_PRODUCT;
        }
        $rawSubcat = $request->query('subcategory_id') ?? $request->query('subcategoryId');
        $subcategoryId = $rawSubcat !== null && trim((string) $rawSubcat) !== ''
            ? trim((string) $rawSubcat)
            : null;

        $resolved = $this->fieldService->resolveForBusinessCategory(
            businessId: $businessId,
            categoryId: $categoryId,
            includeDisabled: false,
            entityType: $entityType,
            subcategoryId: $subcategoryId,
        );

        return ApiResponse::success([
            'business_id' => $resolved['business_id'],
            'entity_type' => $resolved['entity_type'],
            'category_id' => $resolved['category_id'],
            'subcategory_id' => $resolved['subcategory_id'],
            'config_version' => $resolved['config_version'],
            'fields' => $resolved['fields'],
            'disabled_keys' => $resolved['disabled_keys'],
        ], 'Product field configuration loaded.');
    }
}
