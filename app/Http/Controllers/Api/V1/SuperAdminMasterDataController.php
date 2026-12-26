<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\StoreBrandRequest;
use App\Http\Requests\SuperAdmin\StoreBusinessTypeRequest;
use App\Http\Requests\SuperAdmin\StoreCategoryRequest;
use App\Http\Requests\SuperAdmin\StoreCentralProductRequest;
use App\Http\Requests\SuperAdmin\StoreOutletTypeRequest;
use App\Http\Requests\SuperAdmin\StoreSubcategoryRequest;
use App\Http\Requests\SuperAdmin\UpdateBrandRequest;
use App\Http\Requests\SuperAdmin\UpdateBusinessTypeRequest;
use App\Http\Requests\SuperAdmin\UpdateCategoryRequest;
use App\Http\Requests\SuperAdmin\UpdateCentralProductRequest;
use App\Http\Requests\SuperAdmin\UpdateOutletTypeRequest;
use App\Http\Requests\SuperAdmin\UpdateSubcategoryRequest;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\BusinessSubType;
use App\Models\BusinessType;
use App\Models\CategorySpecificationTemplate;
use App\Models\CentralProductMasterVerified;
use App\Models\CentralProductVariant;
use App\Models\ProductCategory;
use App\Models\ProductSubcategory;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Services\MasterDataAuditService;
use App\Services\MasterDataDependencyService;
use App\Services\UnitConversionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SuperAdminMasterDataController extends Controller
{
    public function __construct(
        protected MasterDataAuditService $auditService,
        protected MasterDataDependencyService $dependencyService,
        protected UnitConversionService $unitConversionService
    ) {}

    // =========================================================================
    // 1. OVERVIEW & METRICS
    // =========================================================================

    public function overview(): JsonResponse
    {
        $totalBusinessTypes = BusinessType::where('is_deleted', false)->count();
        $activeBusinessTypes = BusinessType::where('is_deleted', false)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('status', 'ACTIVE'))
            ->count();
        $inactiveBusinessTypes = $totalBusinessTypes - $activeBusinessTypes;

        $totalOutletTypes = BusinessSubType::where('is_deleted', false)->count();
        $activeOutletTypes = BusinessSubType::where('is_deleted', false)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('status', 'ACTIVE'))
            ->count();
        $inactiveOutletTypes = $totalOutletTypes - $activeOutletTypes;

        $totalCategories = ProductCategory::where('is_deleted', false)->count();
        $activeCategories = ProductCategory::where('is_deleted', false)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('status', 'ACTIVE'))
            ->count();
        $inactiveCategories = $totalCategories - $activeCategories;

        $totalSubcategories = ProductSubcategory::where('is_deleted', false)->count();
        $activeSubcategories = ProductSubcategory::where('is_deleted', false)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('status', 'ACTIVE'))
            ->count();
        $inactiveSubcategories = $totalSubcategories - $activeSubcategories;

        $totalBrands = Brand::where('is_deleted', false)->count();
        $activeBrands = Brand::where('is_deleted', false)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('status', 'ACTIVE'))
            ->count();
        $inactiveBrands = $totalBrands - $activeBrands;

        $totalProducts = CentralProductMasterVerified::where('is_deleted', false)->count();
        $activeProducts = CentralProductMasterVerified::where('is_deleted', false)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('status', 'ACTIVE'))
            ->count();
        $inactiveProducts = $totalProducts - $activeProducts;
        $archivedProducts = CentralProductMasterVerified::where('is_deleted', true)->count();

        $totalUnits = Unit::where('is_deleted', false)->count();
        $totalUnitConversions = Schema::hasTable('unit_conversions') ? DB::table('unit_conversions')->where('status', 'ACTIVE')->count() : 0;
        $totalTemplates = Schema::hasTable('category_specification_templates') ? DB::table('category_specification_templates')->where('status', 'ACTIVE')->count() : 0;
        $totalVariants = Schema::hasTable('central_product_variants') ? DB::table('central_product_variants')->where('status', 'ACTIVE')->count() : 0;

        // Recent audit logs
        $recentChanges = AuditLog::orderByDesc('created_at')->limit(15)->get();

        return ApiResponse::success([
            'counts' => [
                'businessTypes' => [
                    'total' => $totalBusinessTypes,
                    'active' => $activeBusinessTypes,
                    'inactive' => $inactiveBusinessTypes,
                ],
                'outletTypes' => [
                    'total' => $totalOutletTypes,
                    'active' => $activeOutletTypes,
                    'inactive' => $inactiveOutletTypes,
                ],
                'categories' => [
                    'total' => $totalCategories,
                    'active' => $activeCategories,
                    'inactive' => $inactiveCategories,
                ],
                'subcategories' => [
                    'total' => $totalSubcategories,
                    'active' => $activeSubcategories,
                    'inactive' => $inactiveSubcategories,
                ],
                'brands' => [
                    'total' => $totalBrands,
                    'active' => $activeBrands,
                    'inactive' => $inactiveBrands,
                ],
                'products' => [
                    'total' => $totalProducts,
                    'active' => $activeProducts,
                    'inactive' => $inactiveProducts,
                    'archived' => $archivedProducts,
                ],
                'units' => [
                    'total' => $totalUnits,
                    'active' => $totalUnits,
                    'inactive' => 0,
                ],
                'unitConversions' => [
                    'total' => $totalUnitConversions,
                    'active' => $totalUnitConversions,
                    'inactive' => 0,
                ],
                'specificationTemplates' => [
                    'total' => $totalTemplates,
                    'active' => $totalTemplates,
                    'inactive' => 0,
                ],
                'variants' => [
                    'total' => $totalVariants,
                    'active' => $totalVariants,
                    'inactive' => 0,
                ],
            ],
            'recentChanges' => $recentChanges,
        ], 'Master data overview retrieved successfully.');
    }

    // =========================================================================
    // 2. IMAGE UPLOAD
    // =========================================================================

    public function uploadImage(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ]);

        $file = $request->file('file');
        $extension = $file->getClientOriginalExtension();
        $filename = 'master_'.Str::random(20).'.'.$extension;
        $path = $file->storeAs('master_data', $filename, 'public');

        $url = asset('storage/'.$path);

        return ApiResponse::success([
            'url' => $url,
            'path' => $path,
            'filename' => $filename,
        ], 'Image uploaded successfully.');
    }

    // =========================================================================
    // 3. BUSINESS TYPES
    // =========================================================================

    public function businessTypes(Request $request): JsonResponse
    {
        $query = BusinessType::where('is_deleted', false);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $statusUpper = strtoupper($status);
            if ($statusUpper === 'ACTIVE') {
                $query->whereIn('status', ['active', 'ACTIVE']);
            } elseif ($statusUpper === 'INACTIVE') {
                $query->whereIn('status', ['inactive', 'INACTIVE']);
            }
        }

        $sort = $request->input('sort_by', 'display_order');
        $direction = strtolower($request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction)->orderBy('name', 'asc');

        $perPage = (int) $request->input('per_page', 50);
        $businessTypes = $query->paginate($perPage);

        return ApiResponse::success($businessTypes, 'Business types retrieved successfully.');
    }

    public function storeBusinessType(StoreBusinessTypeRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $name = trim($request->input('name'));
            $slug = $request->input('slug') ? Str::slug($request->input('slug')) : Str::slug($name);
            $id = 'BT-'.strtoupper(str_replace('-', '_', $slug));

            // Ensure unique ID
            if (BusinessType::where('id', $id)->exists()) {
                $id .= '-'.strtoupper(Str::random(4));
            }

            $status = strtoupper($request->input('status', 'ACTIVE'));
            $description = $request->input('description');
            $iconUrl = $request->input('icon_url');
            $displayOrder = (int) $request->input('display_order', 0);
            $now = now();

            $payload = [
                'fields' => [
                    'id' => $id,
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'icon' => $iconUrl,
                    'iconUrl' => $iconUrl,
                    'isActive' => in_array($status, ['ACTIVE', 'active'], true),
                    'status' => $status,
                    'displayOrder' => $displayOrder,
                    'createdAt' => $now->toIso8601String(),
                    'updatedAt' => $now->toIso8601String(),
                ],
                '_documentId' => $id,
                '_documentPath' => "business_types/$id",
                '_createTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
                '_updateTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
            ];

            $type = BusinessType::create([
                'id' => $id,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'icon_url' => $iconUrl,
                'display_order' => $displayOrder,
                'status' => $status,
                'is_deleted' => false,
                'payload' => $payload,
                'document_path' => "business_types/$id",
            ]);

            $this->auditService->log('business_types', $id, 'CREATE', null, $type->toArray());

            return ApiResponse::success($type, 'Business type created successfully.', 201);
        });
    }

    public function updateBusinessType(string $id, UpdateBusinessTypeRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($id, $request) {
            $type = BusinessType::findOrFail($id);
            $prev = $type->toArray();

            if ($request->has('name')) {
                $type->name = trim($request->input('name'));
            }
            if ($request->has('slug')) {
                $type->slug = Str::slug($request->input('slug'));
            } elseif ($request->has('name') && ! $type->slug) {
                $type->slug = Str::slug($type->name);
            }
            if ($request->has('description')) {
                $type->description = $request->input('description');
            }
            if ($request->has('icon_url')) {
                $type->icon_url = $request->input('icon_url');
            }
            if ($request->has('display_order')) {
                $type->display_order = (int) $request->input('display_order');
            }
            if ($request->has('status')) {
                $type->status = strtoupper($request->input('status'));
            }

            $isActive = in_array(strtoupper((string) $type->status), ['ACTIVE', 'active'], true);
            $now = now();

            $payload = $type->payload ?? [];
            $fields = $payload['fields'] ?? [];
            $fields['name'] = $type->name;
            $fields['slug'] = $type->slug;
            $fields['description'] = $type->description;
            $fields['icon'] = $type->icon_url;
            $fields['iconUrl'] = $type->icon_url;
            $fields['isActive'] = $isActive;
            $fields['status'] = $type->status;
            $fields['displayOrder'] = $type->display_order;
            $fields['updatedAt'] = $now->toIso8601String();

            $payload['fields'] = $fields;
            $payload['_updateTime'] = ['__type__' => 'timestamp', 'value' => $now->toIso8601String()];
            $type->payload = $payload;
            $type->save();

            $action = $request->has('status') && $request->only('status') === $request->all()
                ? ($isActive ? 'ACTIVATE' : 'DEACTIVATE')
                : 'UPDATE';

            $this->auditService->log('business_types', $id, $action, $prev, $type->toArray());

            return ApiResponse::success($type, 'Business type updated successfully.');
        });
    }

    public function checkBusinessTypeDependencies(string $id): JsonResponse
    {
        $check = $this->dependencyService->checkBusinessTypeDependencies($id);
        if (! $check) {
            return ApiResponse::error('Business type not found.', 404, null, 'BUSINESS_TYPE_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Business type dependency check completed.');
    }

    public function destroyBusinessType(string $id): JsonResponse
    {
        $outcome = DB::transaction(function () use ($id): array {
            $type = BusinessType::query()
                ->with(['outletTypes', 'categories', 'brands'])
                ->lockForUpdate()
                ->findOrFail($id);

            // Safe Deletion check inside locked transaction
            $check = $this->dependencyService->checkBusinessTypeDependencies($id);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return ['blocked' => true, 'check' => $check];
            }

            $prev = $type->toArray();
            $type->is_deleted = true;
            $type->status = 'INACTIVE';
            $type->save();

            // Do not detach M:M pivot associations; dependency checks block deletion when any exist.
            $this->auditService->log('business_types', $id, 'DELETE', $prev, null);

            return ['blocked' => false];
        }, 3);

        if ($outcome['blocked']) {
            return $this->dependencyBlockedResponse($outcome['check'], 'Cannot delete business type because protected dependencies exist.');
        }

        return ApiResponse::success(['deleted' => true, 'id' => $id, 'status' => 'DELETED'], 'Business type safely deleted.');
    }

    // =========================================================================
    // 4. OUTLET TYPES
    // =========================================================================

    public function outletTypes(Request $request): JsonResponse
    {
        $query = BusinessSubType::with('businessTypes')->where('is_deleted', false);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $statusUpper = strtoupper($status);
            if ($statusUpper === 'ACTIVE') {
                $query->whereIn('status', ['active', 'ACTIVE']);
            } elseif ($statusUpper === 'INACTIVE') {
                $query->whereIn('status', ['inactive', 'INACTIVE']);
            }
        }

        if ($btId = $request->input('business_type_id')) {
            $query->whereHas('businessTypes', function ($q) use ($btId) {
                $q->where('business_types.id', $btId);
            });
        }

        $sort = $request->input('sort_by', 'display_order');
        $direction = strtolower($request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction)->orderBy('name', 'asc');

        $perPage = (int) $request->input('per_page', 50);
        $outletTypes = $query->paginate($perPage);

        return ApiResponse::success($outletTypes, 'Outlet types retrieved successfully.');
    }

    public function storeOutletType(StoreOutletTypeRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $name = trim($request->input('name'));
            $slug = $request->input('slug') ? Str::slug($request->input('slug')) : Str::slug($name);
            $id = 'BST-'.strtoupper(str_replace('-', '_', $slug));

            if (BusinessSubType::where('id', $id)->exists()) {
                $id .= '-'.strtoupper(Str::random(4));
            }

            $status = strtoupper($request->input('status', 'ACTIVE'));
            $description = $request->input('description');
            $displayOrder = (int) $request->input('display_order', 0);
            $btIds = $request->input('business_type_ids', []);
            $now = now();

            $payload = [
                'fields' => [
                    'id' => $id,
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'businessTypeId' => $btIds[0] ?? null,
                    'businessTypeIds' => $btIds,
                    'isActive' => in_array($status, ['ACTIVE', 'active'], true),
                    'status' => $status,
                    'displayOrder' => $displayOrder,
                    'createdAt' => $now->toIso8601String(),
                    'updatedAt' => $now->toIso8601String(),
                ],
                '_documentId' => $id,
                '_documentPath' => "business_sub_types/$id",
                '_createTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
                '_updateTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
            ];

            $outletType = BusinessSubType::create([
                'id' => $id,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'display_order' => $displayOrder,
                'status' => $status,
                'is_deleted' => false,
                'payload' => $payload,
                'document_path' => "business_sub_types/$id",
            ]);

            $outletType->businessTypes()->sync($btIds);

            $this->auditService->log('outlet_types', $id, 'CREATE', null, $outletType->load('businessTypes')->toArray());

            return ApiResponse::success($outletType->load('businessTypes'), 'Outlet type created successfully.', 201);
        });
    }

    public function updateOutletType(string $id, UpdateOutletTypeRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($id, $request) {
            $outletType = BusinessSubType::with('businessTypes')->findOrFail($id);
            $prev = $outletType->toArray();

            if ($request->has('name')) {
                $outletType->name = trim($request->input('name'));
            }
            if ($request->has('slug')) {
                $outletType->slug = Str::slug($request->input('slug'));
            } elseif ($request->has('name') && ! $outletType->slug) {
                $outletType->slug = Str::slug($outletType->name);
            }
            if ($request->has('description')) {
                $outletType->description = $request->input('description');
            }
            if ($request->has('display_order')) {
                $outletType->display_order = (int) $request->input('display_order');
            }
            if ($request->has('status')) {
                $outletType->status = strtoupper($request->input('status'));
            }

            if ($request->has('business_type_ids')) {
                $btIds = $request->input('business_type_ids');
                $outletType->businessTypes()->sync($btIds);
            }

            $isActive = in_array(strtoupper((string) $outletType->status), ['ACTIVE', 'active'], true);
            $now = now();
            $associatedBtIds = $outletType->businessTypes()->pluck('business_types.id')->toArray();

            $payload = $outletType->payload ?? [];
            $fields = $payload['fields'] ?? [];
            $fields['name'] = $outletType->name;
            $fields['slug'] = $outletType->slug;
            $fields['description'] = $outletType->description;
            $fields['businessTypeId'] = $associatedBtIds[0] ?? null;
            $fields['businessTypeIds'] = $associatedBtIds;
            $fields['isActive'] = $isActive;
            $fields['status'] = $outletType->status;
            $fields['displayOrder'] = $outletType->display_order;
            $fields['updatedAt'] = $now->toIso8601String();

            $payload['fields'] = $fields;
            $payload['_updateTime'] = ['__type__' => 'timestamp', 'value' => $now->toIso8601String()];
            $outletType->payload = $payload;
            $outletType->save();

            $action = $request->has('status') && $request->only('status') === $request->all()
                ? ($isActive ? 'ACTIVATE' : 'DEACTIVATE')
                : 'UPDATE';

            $this->auditService->log('outlet_types', $id, $action, $prev, $outletType->load('businessTypes')->toArray());

            return ApiResponse::success($outletType->load('businessTypes'), 'Outlet type updated successfully.');
        });
    }

    public function checkOutletTypeDependencies(string $id): JsonResponse
    {
        $check = $this->dependencyService->checkOutletTypeDependencies($id);
        if (! $check) {
            return ApiResponse::error('Outlet type not found.', 404, null, 'OUTLET_TYPE_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Outlet type dependency check completed.');
    }

    public function destroyOutletType(string $id): JsonResponse
    {
        $outcome = DB::transaction(function () use ($id): array {
            $outletType = BusinessSubType::query()
                ->with('businessTypes')
                ->lockForUpdate()
                ->findOrFail($id);

            // Safe Deletion check inside locked transaction
            $check = $this->dependencyService->checkOutletTypeDependencies($id);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return ['blocked' => true, 'check' => $check];
            }

            $prev = $outletType->toArray();
            $outletType->is_deleted = true;
            $outletType->status = 'INACTIVE';
            $outletType->save();

            // Do not detach M:M pivot associations; dependency checks block deletion when any exist.
            $this->auditService->log('outlet_types', $id, 'DELETE', $prev, null);

            return ['blocked' => false];
        }, 3);

        if ($outcome['blocked']) {
            return $this->dependencyBlockedResponse($outcome['check'], 'Cannot delete outlet type because protected dependencies exist.');
        }

        return ApiResponse::success(['deleted' => true, 'id' => $id, 'status' => 'DELETED'], 'Outlet type safely deleted.');
    }

    // =========================================================================
    // 5. PRODUCT CATEGORIES
    // =========================================================================

    public function categories(Request $request): JsonResponse
    {
        $query = ProductCategory::with(['businessTypes', 'subcategories'])->where('is_deleted', false);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $statusUpper = strtoupper($status);
            if ($statusUpper === 'ACTIVE') {
                $query->whereIn('status', ['active', 'ACTIVE']);
            } elseif ($statusUpper === 'INACTIVE') {
                $query->whereIn('status', ['inactive', 'INACTIVE']);
            }
        }

        if ($btId = $request->input('business_type_id')) {
            $query->whereHas('businessTypes', function ($q) use ($btId) {
                $q->where('business_types.id', $btId);
            });
        }

        $sort = $request->input('sort_by', 'display_order');
        $direction = strtolower($request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction)->orderBy('name', 'asc');

        $perPage = (int) $request->input('per_page', 50);
        $categories = $query->paginate($perPage);

        return ApiResponse::success($categories, 'Categories retrieved successfully.');
    }

    public function storeCategory(StoreCategoryRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $name = trim($request->input('name'));
            $slug = $request->input('slug') ? Str::slug($request->input('slug')) : Str::slug($name);
            $id = 'SYS_CAT_'.strtoupper(str_replace('-', '_', $slug));

            if (ProductCategory::where('id', $id)->exists()) {
                $id .= '_'.strtoupper(Str::random(4));
            }

            $status = strtoupper($request->input('status', 'ACTIVE'));
            $description = $request->input('description');
            $iconUrl = $request->input('icon_url');
            $displayOrder = (int) $request->input('display_order', 0);
            $btIds = $request->input('business_type_ids', []);
            $now = now();

            $payload = [
                'fields' => [
                    'id' => $id,
                    'categoryId' => $id,
                    'name' => $name,
                    'categoryName' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'icon' => $iconUrl,
                    'imageUrl' => $iconUrl,
                    'businessTypeId' => $btIds[0] ?? null,
                    'businessTypeIds' => $btIds,
                    'isActive' => in_array($status, ['ACTIVE', 'active'], true),
                    'status' => $status,
                    'displayOrder' => $displayOrder,
                    'createdAt' => $now->toIso8601String(),
                    'updatedAt' => $now->toIso8601String(),
                ],
                '_documentId' => $id,
                '_documentPath' => "product_categories/$id",
                '_createTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
                '_updateTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
            ];

            $category = ProductCategory::create([
                'id' => $id,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'icon_url' => $iconUrl,
                'display_order' => $displayOrder,
                'status' => $status,
                'is_deleted' => false,
                'payload' => $payload,
                'document_path' => "product_categories/$id",
            ]);

            if (! empty($btIds)) {
                $category->businessTypes()->sync($btIds);
            }

            $this->auditService->log('categories', $id, 'CREATE', null, $category->load('businessTypes')->toArray());

            return ApiResponse::success($category->load('businessTypes'), 'Category created successfully.', 201);
        });
    }

    public function updateCategory(string $id, UpdateCategoryRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($id, $request) {
            $category = ProductCategory::with('businessTypes')->findOrFail($id);
            $prev = $category->toArray();

            if ($request->has('name')) {
                $category->name = trim($request->input('name'));
            }
            if ($request->has('slug')) {
                $category->slug = Str::slug($request->input('slug'));
            } elseif ($request->has('name') && ! $category->slug) {
                $category->slug = Str::slug($category->name);
            }
            if ($request->has('description')) {
                $category->description = $request->input('description');
            }
            if ($request->has('icon_url')) {
                $category->icon_url = $request->input('icon_url');
            }
            if ($request->has('display_order')) {
                $category->display_order = (int) $request->input('display_order');
            }
            if ($request->has('status')) {
                $category->status = strtoupper($request->input('status'));
            }

            if ($request->has('business_type_ids')) {
                $category->businessTypes()->sync($request->input('business_type_ids'));
            }

            $isActive = in_array(strtoupper((string) $category->status), ['ACTIVE', 'active'], true);
            $now = now();
            $associatedBtIds = $category->businessTypes()->pluck('business_types.id')->toArray();

            $payload = $category->payload ?? [];
            $fields = $payload['fields'] ?? [];
            $fields['name'] = $category->name;
            $fields['categoryName'] = $category->name;
            $fields['slug'] = $category->slug;
            $fields['description'] = $category->description;
            $fields['icon'] = $category->icon_url;
            $fields['imageUrl'] = $category->icon_url;
            $fields['businessTypeId'] = $associatedBtIds[0] ?? null;
            $fields['businessTypeIds'] = $associatedBtIds;
            $fields['isActive'] = $isActive;
            $fields['status'] = $category->status;
            $fields['displayOrder'] = $category->display_order;
            $fields['updatedAt'] = $now->toIso8601String();

            $payload['fields'] = $fields;
            $payload['_updateTime'] = ['__type__' => 'timestamp', 'value' => $now->toIso8601String()];
            $category->payload = $payload;
            $category->save();

            $action = $request->has('status') && $request->only('status') === $request->all()
                ? ($isActive ? 'ACTIVATE' : 'DEACTIVATE')
                : 'UPDATE';

            $this->auditService->log('categories', $id, $action, $prev, $category->load('businessTypes')->toArray());

            return ApiResponse::success($category->load('businessTypes'), 'Category updated successfully.');
        });
    }

    public function checkCategoryDependencies(string $id): JsonResponse
    {
        $check = $this->dependencyService->checkCategoryDependencies($id);
        if (! $check) {
            return ApiResponse::error('Category not found.', 404, null, 'CATEGORY_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Category dependency check completed.');
    }

    public function destroyCategory(string $id): JsonResponse
    {
        $outcome = DB::transaction(function () use ($id): array {
            $category = ProductCategory::query()
                ->with(['businessTypes', 'brands'])
                ->lockForUpdate()
                ->findOrFail($id);

            // Safe Deletion check inside locked transaction
            $check = $this->dependencyService->checkCategoryDependencies($id);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return ['blocked' => true, 'check' => $check];
            }

            $prev = $category->toArray();
            $category->is_deleted = true;
            $category->status = 'INACTIVE';
            $category->save();

            // Do not detach M:M pivot associations; dependency checks block deletion when any exist.
            $this->auditService->log('categories', $id, 'DELETE', $prev, null);

            return ['blocked' => false];
        }, 3);

        if ($outcome['blocked']) {
            return $this->dependencyBlockedResponse($outcome['check'], 'Cannot delete category because protected dependencies exist.');
        }

        return ApiResponse::success(['deleted' => true, 'id' => $id, 'status' => 'DELETED'], 'Category safely deleted.');
    }

    // =========================================================================
    // 6. PRODUCT SUBCATEGORIES
    // =========================================================================

    public function subcategories(Request $request): JsonResponse
    {
        $query = ProductSubcategory::with('category')->where('is_deleted', false);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $statusUpper = strtoupper($status);
            if ($statusUpper === 'ACTIVE') {
                $query->whereIn('status', ['active', 'ACTIVE']);
            } elseif ($statusUpper === 'INACTIVE') {
                $query->whereIn('status', ['inactive', 'INACTIVE']);
            }
        }

        if ($catId = $request->input('category_id')) {
            $query->where('category_id', $catId);
        }

        $sort = $request->input('sort_by', 'display_order');
        $direction = strtolower($request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction)->orderBy('name', 'asc');

        $perPage = (int) $request->input('per_page', 50);
        $subcategories = $query->paginate($perPage);

        return ApiResponse::success($subcategories, 'Subcategories retrieved successfully.');
    }

    public function storeSubcategory(StoreSubcategoryRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $name = trim($request->input('name'));
            $slug = $request->input('slug') ? Str::slug($request->input('slug')) : Str::slug($name);
            $catId = $request->input('category_id');
            $id = 'SYS_SUB_'.strtoupper(str_replace('-', '_', $slug));

            if (ProductSubcategory::where('id', $id)->exists()) {
                $id .= '_'.strtoupper(Str::random(4));
            }

            $status = strtoupper($request->input('status', 'ACTIVE'));
            $description = $request->input('description');
            $displayOrder = (int) $request->input('display_order', 0);
            $now = now();

            $payload = [
                'fields' => [
                    'id' => $id,
                    'subcategoryId' => $id,
                    'categoryId' => $catId,
                    'name' => $name,
                    'subcategoryName' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'isActive' => in_array($status, ['ACTIVE', 'active'], true),
                    'status' => $status,
                    'displayOrder' => $displayOrder,
                    'createdAt' => $now->toIso8601String(),
                    'updatedAt' => $now->toIso8601String(),
                ],
                '_documentId' => $id,
                '_documentPath' => "product_subcategories/$id",
                '_createTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
                '_updateTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
            ];

            $subcategory = ProductSubcategory::create([
                'id' => $id,
                'category_id' => $catId,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'display_order' => $displayOrder,
                'status' => $status,
                'is_deleted' => false,
                'payload' => $payload,
                'document_path' => "product_subcategories/$id",
            ]);

            $this->auditService->log('subcategories', $id, 'CREATE', null, $subcategory->load('category')->toArray());

            return ApiResponse::success($subcategory->load('category'), 'Subcategory created successfully.', 201);
        });
    }

    public function updateSubcategory(string $id, UpdateSubcategoryRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($id, $request) {
            $subcategory = ProductSubcategory::with('category')->findOrFail($id);
            $prev = $subcategory->toArray();

            if ($request->has('category_id')) {
                $subcategory->category_id = $request->input('category_id');
            }
            if ($request->has('name')) {
                $subcategory->name = trim($request->input('name'));
            }
            if ($request->has('slug')) {
                $subcategory->slug = Str::slug($request->input('slug'));
            } elseif ($request->has('name') && ! $subcategory->slug) {
                $subcategory->slug = Str::slug($subcategory->name);
            }
            if ($request->has('description')) {
                $subcategory->description = $request->input('description');
            }
            if ($request->has('display_order')) {
                $subcategory->display_order = (int) $request->input('display_order');
            }
            if ($request->has('status')) {
                $subcategory->status = strtoupper($request->input('status'));
            }

            $isActive = in_array(strtoupper((string) $subcategory->status), ['ACTIVE', 'active'], true);
            $now = now();

            $payload = $subcategory->payload ?? [];
            $fields = $payload['fields'] ?? [];
            $fields['name'] = $subcategory->name;
            $fields['subcategoryName'] = $subcategory->name;
            $fields['categoryId'] = $subcategory->category_id;
            $fields['slug'] = $subcategory->slug;
            $fields['description'] = $subcategory->description;
            $fields['isActive'] = $isActive;
            $fields['status'] = $subcategory->status;
            $fields['displayOrder'] = $subcategory->display_order;
            $fields['updatedAt'] = $now->toIso8601String();

            $payload['fields'] = $fields;
            $payload['_updateTime'] = ['__type__' => 'timestamp', 'value' => $now->toIso8601String()];
            $subcategory->payload = $payload;
            $subcategory->save();

            $action = $request->has('status') && $request->only('status') === $request->all()
                ? ($isActive ? 'ACTIVATE' : 'DEACTIVATE')
                : 'UPDATE';

            $this->auditService->log('subcategories', $id, $action, $prev, $subcategory->load('category')->toArray());

            return ApiResponse::success($subcategory->load('category'), 'Subcategory updated successfully.');
        });
    }

    public function checkSubcategoryDependencies(string $id): JsonResponse
    {
        $check = $this->dependencyService->checkSubcategoryDependencies($id);
        if (! $check) {
            return ApiResponse::error('Subcategory not found.', 404, null, 'SUBCATEGORY_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Subcategory dependency check completed.');
    }

    public function destroySubcategory(string $id): JsonResponse
    {
        $outcome = DB::transaction(function () use ($id): array {
            $subcategory = ProductSubcategory::query()->lockForUpdate()->findOrFail($id);

            // Safe Deletion check inside locked transaction
            $check = $this->dependencyService->checkSubcategoryDependencies($id);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return ['blocked' => true, 'check' => $check];
            }

            $prev = $subcategory->toArray();
            $subcategory->is_deleted = true;
            $subcategory->status = 'INACTIVE';
            $subcategory->save();

            $this->auditService->log('subcategories', $id, 'DELETE', $prev, null);

            return ['blocked' => false];
        }, 3);

        if ($outcome['blocked']) {
            return $this->dependencyBlockedResponse($outcome['check'], 'Cannot delete subcategory because protected dependencies exist.');
        }

        return ApiResponse::success(['deleted' => true, 'id' => $id, 'status' => 'DELETED'], 'Subcategory safely deleted.');
    }

    // =========================================================================
    // 7. BRANDS
    // =========================================================================

    public function brands(Request $request): JsonResponse
    {
        $query = Brand::with(['businessTypes', 'categories'])->where('is_deleted', false);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $statusUpper = strtoupper($status);
            if ($statusUpper === 'ACTIVE') {
                $query->whereIn('status', ['active', 'ACTIVE']);
            } elseif ($statusUpper === 'INACTIVE') {
                $query->whereIn('status', ['inactive', 'INACTIVE']);
            }
        }

        if ($btId = $request->input('business_type_id')) {
            $query->whereHas('businessTypes', function ($q) use ($btId) {
                $q->where('business_types.id', $btId);
            });
        }

        if ($catId = $request->input('category_id')) {
            $query->whereHas('categories', function ($q) use ($catId) {
                $q->where('product_categories.id', $catId);
            });
        }

        $sort = $request->input('sort_by', 'display_order');
        $direction = strtolower($request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction)->orderBy('name', 'asc');

        $perPage = (int) $request->input('per_page', 50);
        $brands = $query->paginate($perPage);

        return ApiResponse::success($brands, 'Brands retrieved successfully.');
    }

    public function storeBrand(StoreBrandRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $name = trim($request->input('name'));
            $slug = $request->input('slug') ? Str::slug($request->input('slug')) : Str::slug($name);
            $id = 'SYS_BRAND_'.strtoupper(str_replace('-', '_', $slug));

            if (Brand::where('id', $id)->exists()) {
                $id .= '_'.strtoupper(Str::random(4));
            }

            $status = strtoupper($request->input('status', 'ACTIVE'));
            $description = $request->input('description');
            $logoUrl = $request->input('logo_url');
            $displayOrder = (int) $request->input('display_order', 0);
            $btIds = $request->input('business_type_ids', []);
            $catIds = $request->input('category_ids', []);
            $now = now();

            $payload = [
                'fields' => [
                    'id' => $id,
                    'brandId' => $id,
                    'name' => $name,
                    'brandName' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'logo' => $logoUrl,
                    'logoUrl' => $logoUrl,
                    'businessTypeId' => $btIds[0] ?? null,
                    'businessTypeIds' => $btIds,
                    'categoryIds' => $catIds,
                    'isActive' => in_array($status, ['ACTIVE', 'active'], true),
                    'status' => $status,
                    'displayOrder' => $displayOrder,
                    'createdAt' => $now->toIso8601String(),
                    'updatedAt' => $now->toIso8601String(),
                ],
                '_documentId' => $id,
                '_documentPath' => "brands/$id",
                '_createTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
                '_updateTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
            ];

            $brand = Brand::create([
                'id' => $id,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'logo_url' => $logoUrl,
                'display_order' => $displayOrder,
                'status' => $status,
                'is_deleted' => false,
                'payload' => $payload,
                'document_path' => "brands/$id",
            ]);

            if (! empty($btIds)) {
                $brand->businessTypes()->sync($btIds);
            }
            if (! empty($catIds)) {
                $brand->categories()->sync($catIds);
            }

            $this->auditService->log('brands', $id, 'CREATE', null, $brand->load(['businessTypes', 'categories'])->toArray());

            return ApiResponse::success($brand->load(['businessTypes', 'categories']), 'Brand created successfully.', 201);
        });
    }

    public function updateBrand(string $id, UpdateBrandRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($id, $request) {
            $brand = Brand::with(['businessTypes', 'categories'])->findOrFail($id);
            $prev = $brand->toArray();

            if ($request->has('name')) {
                $brand->name = trim($request->input('name'));
            }
            if ($request->has('slug')) {
                $brand->slug = Str::slug($request->input('slug'));
            } elseif ($request->has('name') && ! $brand->slug) {
                $brand->slug = Str::slug($brand->name);
            }
            if ($request->has('description')) {
                $brand->description = $request->input('description');
            }
            if ($request->has('logo_url')) {
                $brand->logo_url = $request->input('logo_url');
            }
            if ($request->has('display_order')) {
                $brand->display_order = (int) $request->input('display_order');
            }
            if ($request->has('status')) {
                $brand->status = strtoupper($request->input('status'));
            }

            if ($request->has('business_type_ids')) {
                $brand->businessTypes()->sync($request->input('business_type_ids'));
            }
            if ($request->has('category_ids')) {
                $brand->categories()->sync($request->input('category_ids'));
            }

            $isActive = in_array(strtoupper((string) $brand->status), ['ACTIVE', 'active'], true);
            $now = now();
            $associatedBtIds = $brand->businessTypes()->pluck('business_types.id')->toArray();
            $associatedCatIds = $brand->categories()->pluck('product_categories.id')->toArray();

            $payload = $brand->payload ?? [];
            $fields = $payload['fields'] ?? [];
            $fields['name'] = $brand->name;
            $fields['brandName'] = $brand->name;
            $fields['slug'] = $brand->slug;
            $fields['description'] = $brand->description;
            $fields['logo'] = $brand->logo_url;
            $fields['logoUrl'] = $brand->logo_url;
            $fields['businessTypeId'] = $associatedBtIds[0] ?? null;
            $fields['businessTypeIds'] = $associatedBtIds;
            $fields['categoryIds'] = $associatedCatIds;
            $fields['isActive'] = $isActive;
            $fields['status'] = $brand->status;
            $fields['displayOrder'] = $brand->display_order;
            $fields['updatedAt'] = $now->toIso8601String();

            $payload['fields'] = $fields;
            $payload['_updateTime'] = ['__type__' => 'timestamp', 'value' => $now->toIso8601String()];
            $brand->payload = $payload;
            $brand->save();

            $action = $request->has('status') && $request->only('status') === $request->all()
                ? ($isActive ? 'ACTIVATE' : 'DEACTIVATE')
                : 'UPDATE';

            $this->auditService->log('brands', $id, $action, $prev, $brand->load(['businessTypes', 'categories'])->toArray());

            return ApiResponse::success($brand->load(['businessTypes', 'categories']), 'Brand updated successfully.');
        });
    }

    public function checkBrandDependencies(string $id): JsonResponse
    {
        $check = $this->dependencyService->checkBrandDependencies($id);
        if (! $check) {
            return ApiResponse::error('Brand not found.', 404, null, 'BRAND_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Brand dependency check completed.');
    }

    public function destroyBrand(string $id): JsonResponse
    {
        $outcome = DB::transaction(function () use ($id): array {
            $brand = Brand::query()
                ->with(['businessTypes', 'categories'])
                ->lockForUpdate()
                ->findOrFail($id);

            // Safe Deletion check inside locked transaction
            $check = $this->dependencyService->checkBrandDependencies($id);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return ['blocked' => true, 'check' => $check];
            }

            $prev = $brand->toArray();
            $brand->is_deleted = true;
            $brand->status = 'INACTIVE';
            $brand->save();

            // Do not detach M:M pivot associations; dependency checks block deletion when any exist.
            $this->auditService->log('brands', $id, 'DELETE', $prev, null);

            return ['blocked' => false];
        }, 3);

        if ($outcome['blocked']) {
            return $this->dependencyBlockedResponse($outcome['check'], 'Cannot delete brand because protected dependencies exist.');
        }

        return ApiResponse::success(['deleted' => true, 'id' => $id, 'status' => 'DELETED'], 'Brand safely deleted.');
    }

    // =========================================================================
    // 7. CENTRAL PRODUCT CATALOGUE MANAGEMENT (1,305+ PRODUCTS)
    // =========================================================================

    public function centralProducts(Request $request): JsonResponse
    {
        $query = CentralProductMasterVerified::query()->with(['brand', 'category', 'subcategory', 'businessType', 'businessSubType']);

        $filters = [
            'search' => $request->input('search'),
            'brand_id' => $request->input('brand_id'),
            'category_id' => $request->input('category_id'),
            'subcategory_id' => $request->input('subcategory_id'),
            'status' => $request->input('status'),
        ];

        $query->filter($filters);

        $sortBy = $request->input('sort_by', 'product_name');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSorts = ['product_name', 'brand_name', 'category_name', 'subcategory_name', 'created_at', 'updated_at', 'display_order'];
        if (in_array($sortBy, $allowedSorts, true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('product_name', 'asc');
        }

        $perPage = min((int) $request->input('per_page', 20), 100);
        $products = $query->paginate($perPage);

        return ApiResponse::success($products, 'Central products retrieved successfully.');
    }

    public function showCentralProduct(string $id): JsonResponse
    {
        $product = CentralProductMasterVerified::with([
            'brand',
            'category.specificationTemplates',
            'subcategory',
            'businessType',
            'businessSubType',
            'baseUnit',
            'variants.baseUnit',
            'variants.purchaseUnit',
            'variants.salesUnit',
        ])->findOrFail($id);

        return ApiResponse::success($product, 'Central product details retrieved successfully.');
    }

    public function storeCentralProduct(StoreCentralProductRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $name = trim($request->input('product_name'));
            $normalizedName = strtolower($name);
            $id = 'CPM-'.strtoupper(Str::random(16));
            while (CentralProductMasterVerified::where('id', $id)->exists()) {
                $id = 'CPM-'.strtoupper(Str::random(16));
            }

            $brand = Brand::find($request->input('brand_id'));
            $category = ProductCategory::find($request->input('category_id'));
            $subcategory = $request->input('subcategory_id') ? ProductSubcategory::find($request->input('subcategory_id')) : null;

            $brandName = $brand ? $brand->name : ($request->input('brand_name') ?? '');
            $categoryName = $category ? $category->name : ($request->input('category_name') ?? '');
            $subcategoryName = $subcategory ? $subcategory->name : ($request->input('subcategory_name') ?? '');

            $businessTypeId = $request->input('business_type_id') ?: ($category?->business_type_id ?: 'BT-HARDWARE');
            $businessSubTypeId = $request->input('business_sub_type_id') ?: 'BST-PAINTS';

            $status = strtoupper($request->input('status', 'ACTIVE'));
            $packSizes = $request->input('pack_sizes', []);
            $now = now();

            // Search tokens
            $tokens = array_values(array_unique(array_filter(array_merge(
                explode(' ', strtolower($name)),
                explode(' ', strtolower($brandName)),
                explode(' ', strtolower($categoryName)),
                explode(' ', strtolower($subcategoryName))
            ))));

            $payload = [
                'fields' => [
                    'id' => $id,
                    'masterProductId' => $id,
                    'productName' => $name,
                    'normalizedProductName' => $normalizedName,
                    'brandId' => $request->input('brand_id'),
                    'brandName' => $brandName,
                    'categoryId' => $request->input('category_id'),
                    'categoryName' => $categoryName,
                    'subcategoryId' => $request->input('subcategory_id'),
                    'subcategoryName' => $subcategoryName,
                    'businessTypeId' => $businessTypeId,
                    'businessSubTypeId' => $businessSubTypeId,
                    'seriesOrVariant' => $request->input('series_or_variant'),
                    'finish' => $request->input('finish'),
                    'colour' => $request->input('colour'),
                    'packSizes' => $packSizes,
                    'imageUrl' => $request->input('image_url'),
                    'description' => $request->input('description'),
                    'coverage' => $request->input('coverage'),
                    'warranty' => $request->input('warranty'),
                    'dryingRecoatTime' => $request->input('drying_recoat_time'),
                    'productUrl' => $request->input('product_url'),
                    'hsnCode' => $request->input('hsn_code'),
                    'gstRate' => $request->input('gst_rate'),
                    'baseUnitId' => $request->input('base_unit_id'),
                    'displayOrder' => (int) $request->input('display_order', 0),
                    'status' => $status,
                    'isActive' => in_array($status, ['ACTIVE', 'active'], true),
                    'mappingStatus' => 'READY',
                    'mappingConfidence' => 'HIGH',
                    'schemaVersion' => 2,
                    'rebuildVersion' => 'VERIFIED_V2',
                    'scopeType' => 'SYSTEM',
                    'searchTokens' => $tokens,
                    'createdAt' => $now->toIso8601String(),
                    'updatedAt' => $now->toIso8601String(),
                ],
                '_documentId' => $id,
                '_documentPath' => "central_product_master_verified/$id",
                '_createTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
                '_updateTime' => ['__type__' => 'timestamp', 'value' => $now->toIso8601String()],
            ];

            $product = CentralProductMasterVerified::create([
                'id' => $id,
                'document_path' => "central_product_master_verified/$id",
                'status' => $status,
                'is_deleted' => false,
                'product_name' => $name,
                'normalized_product_name' => $normalizedName,
                'brand_id' => $request->input('brand_id'),
                'brand_name' => $brandName,
                'category_id' => $request->input('category_id'),
                'category_name' => $categoryName,
                'subcategory_id' => $request->input('subcategory_id'),
                'subcategory_name' => $subcategoryName,
                'business_type_id' => $businessTypeId,
                'business_sub_type_id' => $businessSubTypeId,
                'series_or_variant' => $request->input('series_or_variant'),
                'finish' => $request->input('finish'),
                'colour' => $request->input('colour'),
                'pack_sizes' => $packSizes,
                'image_url' => $request->input('image_url'),
                'description' => $request->input('description'),
                'coverage' => $request->input('coverage'),
                'warranty' => $request->input('warranty'),
                'drying_recoat_time' => $request->input('drying_recoat_time'),
                'product_url' => $request->input('product_url'),
                'hsn_code' => $request->input('hsn_code'),
                'gst_rate' => $request->input('gst_rate'),
                'base_unit_id' => $request->input('base_unit_id'),
                'display_order' => (int) $request->input('display_order', 0),
                'payload' => $payload,
            ]);

            $this->auditService->log('central_products', $id, 'CREATE', null, $product->toArray());

            return ApiResponse::success(
                $product->load(['brand', 'category', 'subcategory', 'businessType', 'businessSubType']),
                'Central product created successfully.',
                201
            );
        });
    }

    public function updateCentralProduct(string $id, UpdateCentralProductRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($id, $request) {
            $product = CentralProductMasterVerified::findOrFail($id);
            $previous = $product->toArray();

            $updateData = [];
            $payloadFields = $product->payload['fields'] ?? [];

            if ($request->has('product_name')) {
                $name = trim($request->input('product_name'));
                $updateData['product_name'] = $name;
                $updateData['normalized_product_name'] = strtolower($name);
                $payloadFields['productName'] = $name;
                $payloadFields['normalizedProductName'] = strtolower($name);
            }

            if ($request->has('brand_id')) {
                $brandId = $request->input('brand_id');
                $brand = Brand::find($brandId);
                $updateData['brand_id'] = $brandId;
                $updateData['brand_name'] = $brand?->name ?? '';
                $payloadFields['brandId'] = $brandId;
                $payloadFields['brandName'] = $brand?->name ?? '';
            }

            if ($request->has('category_id')) {
                $catId = $request->input('category_id');
                $category = ProductCategory::find($catId);
                $updateData['category_id'] = $catId;
                $updateData['category_name'] = $category?->name ?? '';
                $payloadFields['categoryId'] = $catId;
                $payloadFields['categoryName'] = $category?->name ?? '';
            }

            if ($request->has('subcategory_id')) {
                $subId = $request->input('subcategory_id');
                $subcategory = $subId ? ProductSubcategory::find($subId) : null;
                $updateData['subcategory_id'] = $subId;
                $updateData['subcategory_name'] = $subcategory?->name ?? '';
                $payloadFields['subcategoryId'] = $subId;
                $payloadFields['subcategoryName'] = $subcategory?->name ?? '';
            }

            foreach ([
                'business_type_id' => 'businessTypeId',
                'business_sub_type_id' => 'businessSubTypeId',
                'series_or_variant' => 'seriesOrVariant',
                'finish' => 'finish',
                'colour' => 'colour',
                'image_url' => 'imageUrl',
                'description' => 'description',
                'coverage' => 'coverage',
                'warranty' => 'warranty',
                'drying_recoat_time' => 'dryingRecoatTime',
                'product_url' => 'productUrl',
                'hsn_code' => 'hsnCode',
                'gst_rate' => 'gstRate',
                'base_unit_id' => 'baseUnitId',
                'display_order' => 'displayOrder',
            ] as $col => $field) {
                if ($request->has($col)) {
                    $val = $request->input($col);
                    $updateData[$col] = $val;
                    $payloadFields[$field] = $val;
                }
            }

            if ($request->has('pack_sizes')) {
                $packSizes = $request->input('pack_sizes');
                $updateData['pack_sizes'] = $packSizes;
                $payloadFields['packSizes'] = $packSizes;
            }

            if ($request->has('status')) {
                $status = strtoupper($request->input('status'));
                $updateData['status'] = $status;
                $payloadFields['status'] = $status;
                $payloadFields['isActive'] = in_array($status, ['ACTIVE', 'active'], true);
            }

            if ($request->has('is_deleted')) {
                $isDeleted = (bool) $request->input('is_deleted');
                $updateData['is_deleted'] = $isDeleted;
            }

            $now = now();
            $payloadFields['updatedAt'] = $now->toIso8601String();

            $existingPayload = $product->payload ?: [];
            $existingPayload['fields'] = $payloadFields;
            $existingPayload['_updateTime'] = ['__type__' => 'timestamp', 'value' => $now->toIso8601String()];
            $updateData['payload'] = $existingPayload;

            $product->update($updateData);

            $this->auditService->log('central_products', $id, 'UPDATE', $previous, $product->toArray());

            return ApiResponse::success(
                $product->load(['brand', 'category', 'subcategory', 'businessType', 'businessSubType']),
                'Central product updated successfully.'
            );
        });
    }

    public function archiveCentralProduct(string $id): JsonResponse
    {
        return DB::transaction(function () use ($id) {
            $product = CentralProductMasterVerified::findOrFail($id);
            $previous = $product->toArray();

            $payload = $product->payload ?: [];
            $payload['fields']['status'] = 'INACTIVE';
            $payload['fields']['isActive'] = false;
            $payload['fields']['updatedAt'] = now()->toIso8601String();

            $product->update([
                'status' => 'INACTIVE',
                'is_deleted' => true,
                'payload' => $payload,
            ]);

            $this->auditService->log('central_products', $id, 'ARCHIVE', $previous, $product->toArray());

            return ApiResponse::success($product, 'Central product archived successfully.');
        });
    }

    public function restoreCentralProduct(string $id): JsonResponse
    {
        return DB::transaction(function () use ($id) {
            $product = CentralProductMasterVerified::findOrFail($id);
            $previous = $product->toArray();

            $payload = $product->payload ?: [];
            $payload['fields']['status'] = 'ACTIVE';
            $payload['fields']['isActive'] = true;
            $payload['fields']['updatedAt'] = now()->toIso8601String();

            $product->update([
                'status' => 'ACTIVE',
                'is_deleted' => false,
                'payload' => $payload,
            ]);

            $this->auditService->log('central_products', $id, 'RESTORE', $previous, $product->toArray());

            return ApiResponse::success($product, 'Central product restored successfully.');
        });
    }

    public function checkCentralProductDependencies(string $id): JsonResponse
    {
        $check = $this->dependencyService->checkCentralProductDependencies($id);
        if (! $check) {
            return ApiResponse::error('Central product not found.', 404, null, 'CENTRAL_PRODUCT_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Central product dependency check completed.');
    }

    public function destroyCentralProduct(string $id): JsonResponse
    {
        $outcome = DB::transaction(function () use ($id): array {
            $product = CentralProductMasterVerified::query()->lockForUpdate()->findOrFail($id);

            // Safe Deletion check inside locked transaction
            $check = $this->dependencyService->checkCentralProductDependencies($id);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return ['blocked' => true, 'check' => $check];
            }

            $previous = $product->toArray();

            $payload = $product->payload ?: [];
            $payload['fields']['status'] = 'INACTIVE';
            $payload['fields']['isActive'] = false;
            $payload['fields']['updatedAt'] = now()->toIso8601String();

            $product->update([
                'is_deleted' => true,
                'status' => 'INACTIVE',
                'payload' => $payload,
            ]);

            $this->auditService->log('central_products', $id, 'DELETE', $previous, null);

            return ['blocked' => false];
        }, 3);

        if ($outcome['blocked']) {
            return $this->dependencyBlockedResponse($outcome['check'], 'Cannot delete central product because protected dependencies exist.');
        }

        return ApiResponse::success(['deleted' => true, 'id' => $id, 'status' => 'DELETED'], 'Central product safely deleted.');
    }

    // =========================================================================
    // 8. AUDIT LOGS
    // =========================================================================

    public function auditLogs(Request $request): JsonResponse
    {
        $query = AuditLog::orderByDesc('created_at');

        if ($module = $request->input('module')) {
            $query->where('module', $module);
        }

        if ($action = $request->input('action')) {
            $query->where('action', strtoupper($action));
        }

        if ($recordId = $request->input('record_id')) {
            $query->where('record_id', $recordId);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('record_id', 'like', "%{$search}%")
                    ->orWhere('super_admin_id', 'like', "%{$search}%")
                    ->orWhere('action', 'like', "%{$search}%")
                    ->orWhere('module', 'like', "%{$search}%");
            });
        }

        $perPage = (int) $request->input('per_page', 50);
        $logs = $query->paginate($perPage);

        return ApiResponse::success($logs, 'Audit logs retrieved successfully.');
    }

    // =========================================================================
    // 8. UNITS & MEASUREMENT CONVERSIONS
    // =========================================================================

    public function units(Request $request): JsonResponse
    {
        $query = Unit::where('is_deleted', false);

        if ($dimension = $request->input('dimension')) {
            $query->where('measurement_dimension', strtoupper($dimension));
        }

        if ($search = $request->input('search')) {
            $term = strtolower(trim($search));
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('symbol', 'like', "%{$term}%")
                    ->orWhere('code', 'like', "%{$term}%")
                    ->orWhere('id', 'like', "%{$term}%");
            });
        }

        $units = $query->orderBy('measurement_dimension')->orderBy('name')->get();

        return ApiResponse::success($units, 'Units retrieved successfully.');
    }

    public function unitConversions(Request $request): JsonResponse
    {
        $query = UnitConversion::with(['fromUnit', 'toUnit', 'product', 'businessType']);

        if ($from = $request->input('from_unit_id')) {
            $query->where('from_unit_id', $from);
        }
        if ($to = $request->input('to_unit_id')) {
            $query->where('to_unit_id', $to);
        }
        if ($prodId = $request->input('product_id')) {
            $query->where('product_id', $prodId);
        }
        if ($btId = $request->input('business_type_id')) {
            $query->where('business_type_id', $btId);
        }

        $conversions = $query->orderBy('created_at', 'desc')->get();

        return ApiResponse::success($conversions, 'Unit conversions retrieved successfully.');
    }

    public function storeUnitConversion(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_unit_id' => 'required|string|exists:units,id',
            'to_unit_id' => 'required|string|exists:units,id',
            'operator' => 'required|in:MULTIPLY,DIVIDE',
            'conversion_factor' => 'required|numeric|min:0.000001',
            'product_id' => 'nullable|string|exists:central_product_master_verified,id',
            'business_type_id' => 'nullable|string|exists:business_types,id',
            'description' => 'nullable|string|max:255',
            'status' => 'nullable|in:ACTIVE,INACTIVE',
        ]);

        $id = 'UC_'.Str::upper(Str::random(12));
        $conversion = UnitConversion::create([
            'id' => $id,
            'from_unit_id' => $validated['from_unit_id'],
            'to_unit_id' => $validated['to_unit_id'],
            'operator' => $validated['operator'],
            'conversion_factor' => $validated['conversion_factor'],
            'product_id' => $validated['product_id'] ?? null,
            'business_type_id' => $validated['business_type_id'] ?? null,
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'ACTIVE',
        ]);

        $this->auditService->log(
            'unit_conversions',
            $id,
            'CREATE',
            null,
            $conversion->toArray()
        );

        return ApiResponse::success($conversion->load(['fromUnit', 'toUnit']), 'Unit conversion created successfully.', 201);
    }

    public function updateUnitConversion(string $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_unit_id' => 'sometimes|required|string|exists:units,id',
            'to_unit_id' => 'sometimes|required|string|exists:units,id',
            'operator' => 'sometimes|required|in:MULTIPLY,DIVIDE',
            'conversion_factor' => 'sometimes|required|numeric|min:0.000001',
            'product_id' => 'nullable|string|exists:central_product_master_verified,id',
            'business_type_id' => 'nullable|string|exists:business_types,id',
            'description' => 'nullable|string|max:255',
            'status' => 'nullable|in:ACTIVE,INACTIVE',
        ]);

        $updated = DB::transaction(function () use ($id, $validated) {
            $conversion = UnitConversion::query()->lockForUpdate()->findOrFail($id);
            $old = $conversion->toArray();

            $conversion->update($validated);
            $fresh = $conversion->fresh();

            $action = 'UPDATE';
            if (isset($validated['status']) && strtoupper((string) $validated['status']) !== strtoupper((string) ($old['status'] ?? ''))) {
                $action = strtoupper((string) $validated['status']) === 'ACTIVE' ? 'ACTIVATE' : 'DEACTIVATE';
            }

            $this->auditService->log(
                'unit_conversions',
                $id,
                $action,
                $old,
                $fresh?->toArray()
            );

            return $fresh->load(['fromUnit', 'toUnit']);
        }, 3);

        return ApiResponse::success($updated, 'Unit conversion updated successfully.');
    }

    public function checkUnitConversionDependencies(string $id): JsonResponse
    {
        $check = $this->dependencyService->checkUnitConversionDependencies($id);
        if (! $check) {
            return ApiResponse::error('Unit conversion not found.', 404, null, 'UNIT_CONVERSION_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Unit conversion dependency check completed.');
    }

    public function destroyUnitConversion(string $id): JsonResponse
    {
        $outcome = DB::transaction(function () use ($id): array {
            $conversion = UnitConversion::query()->lockForUpdate()->findOrFail($id);

            $check = $this->dependencyService->checkUnitConversionDependencies($id);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return ['blocked' => true, 'check' => $check];
            }

            $old = $conversion->toArray();
            $conversion->delete();

            $this->auditService->log(
                'unit_conversions',
                $id,
                'DELETE',
                $old,
                null
            );

            return ['blocked' => false];
        }, 3);

        if ($outcome['blocked']) {
            return $this->dependencyBlockedResponse($outcome['check'], 'Cannot delete unit conversion rule because protected dependencies exist.');
        }

        return ApiResponse::success(['deleted' => true, 'id' => $id, 'status' => 'DELETED'], 'Unit conversion deleted successfully.');
    }

    public function convertUnit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_unit_id' => 'required|string|exists:units,id',
            'to_unit_id' => 'required|string|exists:units,id',
            'quantity' => 'required|numeric',
            'product_id' => 'nullable|string',
            'variant_id' => 'nullable|string',
        ]);

        $result = $this->unitConversionService->convert(
            fromUnitId: $validated['from_unit_id'],
            toUnitId: $validated['to_unit_id'],
            quantity: (float) $validated['quantity'],
            productId: $validated['product_id'] ?? null,
            variantId: $validated['variant_id'] ?? null
        );

        if (! $result['success']) {
            return ApiResponse::error($result['error'] ?? 'Conversion failed.', 422);
        }

        return ApiResponse::success($result, 'Conversion calculated successfully.');
    }

    // =========================================================================
    // 9. SPECIFICATION TEMPLATES
    // =========================================================================

    public function specificationTemplates(Request $request): JsonResponse
    {
        $query = CategorySpecificationTemplate::with(['category', 'businessType']);

        if ($catId = $request->input('category_id')) {
            $query->where('category_id', $catId);
        }
        if ($btId = $request->input('business_type_id')) {
            $query->where('business_type_id', $btId);
        }
        if ($status = $request->input('status')) {
            $query->where('status', strtoupper($status));
        }

        $templates = $query->orderBy('category_id')->orderBy('display_order')->get();

        return ApiResponse::success($templates, 'Specification templates retrieved successfully.');
    }

    public function storeSpecificationTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => 'required|string|exists:product_categories,id',
            'business_type_id' => 'nullable|string|exists:business_types,id',
            'field_key' => 'required|string|max:64',
            'field_label' => 'required|string|max:128',
            'field_type' => 'required|in:TEXT,NUMBER,SELECT,MULTISELECT,DIMENSION,BOOLEAN',
            'options' => 'nullable|array',
            'unit_dimension' => 'nullable|string|max:32',
            'default_value' => 'nullable|string|max:255',
            'is_required' => 'nullable|boolean',
            'is_variant_defining' => 'nullable|boolean',
            'display_order' => 'nullable|integer',
            'status' => 'nullable|in:ACTIVE,INACTIVE',
        ]);

        $id = 'CST_'.Str::upper(Str::random(12));
        $template = CategorySpecificationTemplate::create([
            'id' => $id,
            'category_id' => $validated['category_id'],
            'business_type_id' => $validated['business_type_id'] ?? null,
            'field_key' => Str::snake(trim($validated['field_key'])),
            'field_label' => trim($validated['field_label']),
            'field_type' => $validated['field_type'],
            'options' => $validated['options'] ?? null,
            'unit_dimension' => $validated['unit_dimension'] ?? null,
            'default_value' => $validated['default_value'] ?? null,
            'is_required' => $validated['is_required'] ?? false,
            'is_variant_defining' => $validated['is_variant_defining'] ?? false,
            'display_order' => $validated['display_order'] ?? 0,
            'status' => $validated['status'] ?? 'ACTIVE',
        ]);

        $this->auditService->log(
            'specification_templates',
            $id,
            'CREATE',
            null,
            $template->toArray()
        );

        return ApiResponse::success($template->load(['category', 'businessType']), 'Specification template created successfully.', 201);
    }

    public function updateSpecificationTemplate(string $id, Request $request): JsonResponse
    {
        $template = CategorySpecificationTemplate::findOrFail($id);
        $old = $template->toArray();

        $validated = $request->validate([
            'category_id' => 'sometimes|required|string|exists:product_categories,id',
            'business_type_id' => 'nullable|string|exists:business_types,id',
            'field_key' => 'sometimes|required|string|max:64',
            'field_label' => 'sometimes|required|string|max:128',
            'field_type' => 'sometimes|required|in:TEXT,NUMBER,SELECT,MULTISELECT,DIMENSION,BOOLEAN',
            'options' => 'nullable|array',
            'unit_dimension' => 'nullable|string|max:32',
            'default_value' => 'nullable|string|max:255',
            'is_required' => 'nullable|boolean',
            'is_variant_defining' => 'nullable|boolean',
            'display_order' => 'nullable|integer',
            'status' => 'nullable|in:ACTIVE,INACTIVE',
        ]);

        if (isset($validated['field_key'])) {
            $validated['field_key'] = Str::snake(trim($validated['field_key']));
        }

        $template->update($validated);
        $updated = $template->fresh();

        $action = 'UPDATE';
        if (isset($validated['status']) && strtoupper((string) $validated['status']) !== strtoupper((string) ($old['status'] ?? ''))) {
            $action = strtoupper((string) $validated['status']) === 'ACTIVE' ? 'ACTIVATE' : 'DEACTIVATE';
        }

        $this->auditService->log(
            'specification_templates',
            $id,
            $action,
            $old,
            $updated?->toArray()
        );

        return ApiResponse::success($updated->load(['category', 'businessType']), 'Specification template updated successfully.');
    }

    public function checkSpecificationTemplateDependencies(string $id): JsonResponse
    {
        $check = $this->dependencyService->checkSpecificationTemplateDependencies($id);
        if (! $check) {
            return ApiResponse::error('Specification template not found.', 404, null, 'SPECIFICATION_TEMPLATE_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Specification template dependency check completed.');
    }

    public function destroySpecificationTemplate(string $id): JsonResponse
    {
        $outcome = DB::transaction(function () use ($id): array {
            $template = CategorySpecificationTemplate::query()->lockForUpdate()->findOrFail($id);
            $check = $this->dependencyService->checkSpecificationTemplateDependencies($id);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return ['blocked' => true, 'check' => $check];
            }

            $old = $template->toArray();
            $template->delete();

            $this->auditService->log(
                'specification_templates',
                $id,
                'DELETE',
                $old,
                null
            );

            return ['blocked' => false];
        }, 3);

        if ($outcome['blocked']) {
            return $this->dependencyBlockedResponse($outcome['check'], 'Cannot delete specification template because protected dependencies exist.');
        }

        return ApiResponse::success(['deleted' => true, 'id' => $id, 'status' => 'DELETED'], 'Specification template safely deleted.');
    }

    /**
     * @param  array<string, mixed>  $check
     */
    private function dependencyBlockedResponse(array $check, string $fallbackMessage): JsonResponse
    {
        $reasons = $check['block_reasons'] ?? [$fallbackMessage];

        return ApiResponse::error(
            $reasons[0] ?? $fallbackMessage,
            422,
            ['deletion' => $reasons],
            'DEPENDENCY_BLOCKED',
            $check
        );
    }

    // =========================================================================
    // 10. CENTRAL PRODUCT VARIANTS
    // =========================================================================

    public function productVariants(string $productId): JsonResponse
    {
        $product = CentralProductMasterVerified::findOrFail($productId);
        $variants = CentralProductVariant::where('central_product_id', $productId)
            ->with(['baseUnit', 'purchaseUnit', 'salesUnit'])
            ->orderBy('display_order', 'asc')
            ->get();

        return ApiResponse::success($variants, 'Variants retrieved successfully.');
    }

    public function storeProductVariant(string $productId, Request $request): JsonResponse
    {
        $product = CentralProductMasterVerified::findOrFail($productId);

        $validated = $request->validate([
            'variant_name' => 'required|string|max:255',
            'sku' => 'nullable|string|max:128',
            'barcode' => 'nullable|string|max:64',
            'pack_size' => 'nullable|string|max:64',
            'base_unit_id' => 'required|string|exists:units,id',
            'purchase_unit_id' => 'nullable|string|exists:units,id',
            'purchase_conversion_factor' => 'nullable|numeric|min:0.000001',
            'default_sales_unit_id' => 'nullable|string|exists:units,id',
            'sales_conversion_factor' => 'nullable|numeric|min:0.000001',
            'attribute_values' => 'nullable|array',
            'mrp_paise' => 'nullable|integer|min:0',
            'selling_price_paise' => 'nullable|integer|min:0',
            'purchase_rate_paise' => 'nullable|integer|min:0',
            'hsn_code' => 'nullable|string|max:32',
            'gst_rate' => 'nullable|numeric|min:0|max:100',
            'is_default' => 'nullable|boolean',
            'display_order' => 'nullable|integer',
            'status' => 'nullable|in:ACTIVE,INACTIVE,ARCHIVED',
        ]);

        $variantId = 'VAR_'.Str::upper(Str::random(12));

        $variant = DB::transaction(function () use ($productId, $variantId, $validated, $product, $request) {
            if (! empty($validated['is_default'])) {
                CentralProductVariant::where('central_product_id', $productId)->update(['is_default' => false]);
            }

            $created = CentralProductVariant::create([
                'id' => $variantId,
                'central_product_id' => $productId,
                'variant_name' => $validated['variant_name'],
                'sku' => $validated['sku'] ?? null,
                'barcode' => $validated['barcode'] ?? null,
                'pack_size' => $validated['pack_size'] ?? null,
                'base_unit_id' => $validated['base_unit_id'],
                'purchase_unit_id' => $validated['purchase_unit_id'] ?? $validated['base_unit_id'],
                'purchase_conversion_factor' => $validated['purchase_conversion_factor'] ?? 1.0,
                'default_sales_unit_id' => $validated['default_sales_unit_id'] ?? $validated['base_unit_id'],
                'sales_conversion_factor' => $validated['sales_conversion_factor'] ?? 1.0,
                'attribute_values' => $validated['attribute_values'] ?? null,
                'mrp_paise' => $validated['mrp_paise'] ?? null,
                'selling_price_paise' => $validated['selling_price_paise'] ?? null,
                'purchase_rate_paise' => $validated['purchase_rate_paise'] ?? null,
                'hsn_code' => $validated['hsn_code'] ?? $product->hsn_code,
                'gst_rate' => $validated['gst_rate'] ?? $product->gst_rate,
                'is_default' => $validated['is_default'] ?? false,
                'display_order' => $validated['display_order'] ?? 0,
                'status' => $validated['status'] ?? 'ACTIVE',
            ]);

            // Dual-write sync to parent payload->fields->variants
            $allVariants = CentralProductVariant::where('central_product_id', $productId)
                ->where('status', 'ACTIVE')
                ->orderBy('display_order')
                ->get()
                ->map(fn ($v) => [
                    'variantId' => $v->id,
                    'variantName' => $v->variant_name,
                    'packSize' => $v->pack_size,
                    'baseUnitId' => $v->base_unit_id,
                    'conversionFactor' => (float) $v->sales_conversion_factor,
                    'isDefault' => (bool) $v->is_default,
                    'attributes' => $v->attribute_values ?? [],
                ])->toArray();

            $payload = $product->payload ?: ['fields' => []];
            $payload['fields']['variants'] = $allVariants;
            if (! empty($validated['pack_size'])) {
                $sizes = $product->pack_sizes ?: [];
                if (! in_array($validated['pack_size'], $sizes)) {
                    $sizes[] = $validated['pack_size'];
                    $product->pack_sizes = $sizes;
                    $payload['fields']['packSizes'] = $sizes;
                }
            }
            $product->payload = $payload;
            $product->save();

            $this->auditService->log(
                'central_product_variants',
                $variantId,
                'CREATE',
                null,
                $created->toArray()
            );

            return $created;
        });

        return ApiResponse::success($variant->load(['baseUnit', 'purchaseUnit', 'salesUnit']), 'Variant created successfully.', 201);
    }

    public function updateProductVariant(string $productId, string $variantId, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'variant_name' => 'sometimes|required|string|max:255',
            'sku' => 'nullable|string|max:128',
            'barcode' => 'nullable|string|max:64',
            'pack_size' => 'nullable|string|max:64',
            'base_unit_id' => 'sometimes|required|string|exists:units,id',
            'purchase_unit_id' => 'nullable|string|exists:units,id',
            'purchase_conversion_factor' => 'nullable|numeric|min:0.000001',
            'default_sales_unit_id' => 'nullable|string|exists:units,id',
            'sales_conversion_factor' => 'nullable|numeric|min:0.000001',
            'attribute_values' => 'nullable|array',
            'mrp_paise' => 'nullable|integer|min:0',
            'selling_price_paise' => 'nullable|integer|min:0',
            'purchase_rate_paise' => 'nullable|integer|min:0',
            'hsn_code' => 'nullable|string|max:32',
            'gst_rate' => 'nullable|numeric|min:0|max:100',
            'is_default' => 'nullable|boolean',
            'display_order' => 'nullable|integer',
            'status' => 'nullable|in:ACTIVE,INACTIVE,ARCHIVED',
        ]);

        $updated = DB::transaction(function () use ($productId, $variantId, $validated) {
            $product = CentralProductMasterVerified::query()->lockForUpdate()->findOrFail($productId);
            $variant = CentralProductVariant::query()
                ->where('central_product_id', $productId)
                ->where('id', $variantId)
                ->lockForUpdate()
                ->firstOrFail();
            $old = $variant->toArray();

            if (! empty($validated['is_default'])) {
                CentralProductVariant::where('central_product_id', $productId)
                    ->where('id', '!=', $variant->id)
                    ->update(['is_default' => false]);
            }

            $variant->update($validated);
            $fresh = $variant->fresh();

            // Dual-write sync to parent payload (ACTIVE variants only; disabled variants stay in DB)
            $allVariants = CentralProductVariant::where('central_product_id', $productId)
                ->where('status', 'ACTIVE')
                ->orderBy('display_order')
                ->get()
                ->map(fn ($v) => [
                    'variantId' => $v->id,
                    'variantName' => $v->variant_name,
                    'packSize' => $v->pack_size,
                    'baseUnitId' => $v->base_unit_id,
                    'conversionFactor' => (float) $v->sales_conversion_factor,
                    'isDefault' => (bool) $v->is_default,
                    'attributes' => $v->attribute_values ?? [],
                ])->toArray();

            $payload = $product->payload ?: ['fields' => []];
            $payload['fields']['variants'] = $allVariants;
            $product->payload = $payload;
            $product->save();

            $action = 'UPDATE';
            if (isset($validated['status']) && strtoupper((string) $validated['status']) !== strtoupper((string) ($old['status'] ?? ''))) {
                $action = strtoupper((string) $validated['status']) === 'ACTIVE' ? 'ACTIVATE' : 'DEACTIVATE';
            }

            $this->auditService->log(
                'central_product_variants',
                $variant->id,
                $action,
                $old,
                $fresh?->toArray()
            );

            return $fresh;
        }, 3);

        return ApiResponse::success($updated->load(['baseUnit', 'purchaseUnit', 'salesUnit']), 'Variant updated successfully.');
    }

    public function checkProductVariantDependencies(string $productId, string $variantId): JsonResponse
    {
        CentralProductMasterVerified::findOrFail($productId);
        $check = $this->dependencyService->checkCentralProductVariantDependencies($productId, $variantId);
        if (! $check) {
            return ApiResponse::error('Central product variant not found.', 404, null, 'CENTRAL_VARIANT_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Central product variant dependency check completed.');
    }

    public function destroyProductVariant(string $productId, string $variantId): JsonResponse
    {
        $outcome = DB::transaction(function () use ($productId, $variantId): array {
            $product = CentralProductMasterVerified::query()->lockForUpdate()->findOrFail($productId);
            $variant = CentralProductVariant::query()
                ->where('central_product_id', $productId)
                ->where('id', $variantId)
                ->lockForUpdate()
                ->firstOrFail();

            $check = $this->dependencyService->checkCentralProductVariantDependencies($productId, $variantId);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return ['blocked' => true, 'check' => $check];
            }

            $old = $variant->toArray();
            $variant->delete();

            // Rebuild parent payload from remaining active variants without mutating unrelated fields
            $allVariants = CentralProductVariant::where('central_product_id', $product->id)
                ->where('status', 'ACTIVE')
                ->orderBy('display_order')
                ->get()
                ->map(fn ($v) => [
                    'variantId' => $v->id,
                    'variantName' => $v->variant_name,
                    'packSize' => $v->pack_size,
                    'baseUnitId' => $v->base_unit_id,
                    'conversionFactor' => (float) $v->sales_conversion_factor,
                    'isDefault' => (bool) $v->is_default,
                    'attributes' => $v->attribute_values ?? [],
                ])->toArray();

            $payload = $product->payload ?: ['fields' => []];
            $payload['fields']['variants'] = $allVariants;
            $product->payload = $payload;
            $product->save();

            $this->auditService->log(
                'central_product_variants',
                $variantId,
                'DELETE',
                $old,
                null
            );

            return ['blocked' => false];
        }, 3);

        if ($outcome['blocked']) {
            return $this->dependencyBlockedResponse($outcome['check'], 'Cannot delete central product variant because protected dependencies exist.');
        }

        return ApiResponse::success(['deleted' => true, 'id' => $variantId, 'status' => 'DELETED'], 'Variant safely deleted.');
    }
}
