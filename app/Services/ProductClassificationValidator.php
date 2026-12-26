<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\SyncController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared authoritative validation for product category, subcategory, and brand
 * references across REST endpoints and offline sync writes.
 */
class ProductClassificationValidator
{
    public function __construct(
        private readonly BusinessCatalogueIdentifierCompatibility $identifiers,
    ) {}

    public function resolveBusinessTypeId(string $businessId): string
    {
        if ($businessId === '' || ! Schema::hasTable('businesses')) {
            return '';
        }

        $row = DB::table('businesses')
            ->where('is_deleted', 0)
            ->where(function ($query) use ($businessId): void {
                $query->where('id', $businessId)
                    ->orWhere('business_id', $businessId);
            })
            ->first(['payload']);

        if (! $row || empty($row->payload)) {
            return '';
        }

        $decoded = json_decode((string) $row->payload, true);
        if (! is_array($decoded)) {
            return '';
        }

        $fields = $decoded['fields'] ?? $decoded;
        if (is_array($fields) && class_exists(SyncController::class)) {
            $fields = SyncController::decodeFields($fields);
        }

        return is_array($fields) ? trim((string) ($fields['businessTypeId'] ?? '')) : '';
    }

    public function categoryHasActiveSubcategories(string $businessId, string $categoryId): bool
    {
        $cleanCategory = trim($categoryId);
        if ($cleanCategory === '' || ! Schema::hasTable('product_subcategories')) {
            return false;
        }

        $rows = DB::table('product_subcategories')
            ->where('category_id', $cleanCategory)
            ->where('is_deleted', 0)
            ->get(['business_id', 'status', 'payload']);

        foreach ($rows as $row) {
            $rowBiz = trim((string) ($row->business_id ?? ''));
            if ($rowBiz !== '' && $rowBiz !== $businessId) {
                continue;
            }
            if ($this->isActiveStatus($row->status ?? null, $row->payload ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{code: string, message: string, errors: array<string, array<int, string>>}|null
     */
    public function validate(
        string $businessId,
        ?string $categoryId,
        ?string $subcategoryId,
        ?string $brandId,
        bool $validateCategory = true,
        bool $validateSubcategory = true,
        bool $validateBrand = true,
        bool $requireSubcategoryIfAvailable = false,
    ): ?array {
        $cleanCat = trim((string) ($categoryId ?? ''));
        $cleanSub = trim((string) ($subcategoryId ?? ''));
        $cleanBrand = trim((string) ($brandId ?? ''));

        $businessTypeId = $this->resolveBusinessTypeId($businessId);
        $isConstructionCategory = $cleanCat !== ''
            && (str_starts_with($cleanCat, 'SYS_CAT_CONST_') || $cleanCat === 'SYS_CATEGORY_CEMENT');

        if ($validateCategory && $cleanCat !== '' && Schema::hasTable('product_categories')) {
            $catRow = DB::table('product_categories')->where('id', $cleanCat)->first();
            if ($catRow) {
                if ((int) ($catRow->is_deleted ?? 0) !== 0) {
                    return $this->error(
                        'CATEGORY_NOT_FOUND',
                        "Category {$cleanCat} was not found.",
                        'categoryId',
                        "Category '{$cleanCat}' was not found."
                    );
                }

                $catBusinessId = trim((string) ($catRow->business_id ?? ''));
                if ($catBusinessId !== '' && $catBusinessId !== $businessId) {
                    return $this->error(
                        'CATEGORY_SCOPE_MISMATCH',
                        "Category {$cleanCat} does not belong to this business.",
                        'categoryId',
                        'Selected category does not belong to this business.'
                    );
                }

                if (! $this->isActiveStatus($catRow->status ?? null, $catRow->payload ?? null)) {
                    return $this->error(
                        'CATEGORY_INACTIVE',
                        "Category {$cleanCat} is inactive.",
                        'categoryId',
                        'Selected category is inactive.'
                    );
                }

                if ($catBusinessId === '' && $businessTypeId !== '' && Schema::hasTable('business_type_category')) {
                    $mappedTypes = DB::table('business_type_category')
                        ->where('category_id', $cleanCat)
                        ->pluck('business_type_id')
                        ->map(fn ($v): string => (string) $v)
                        ->all();

                    if (! empty($mappedTypes)) {
                        $compatibleTypes = $this->identifiers->businessTypeIds($businessTypeId);
                        $matchesBusinessType = count(array_intersect($mappedTypes, $compatibleTypes)) > 0
                            || ($isConstructionCategory && $this->identifiers->businessTypesMatch($businessTypeId, 'BT-HARDWARE'));

                        if (! $matchesBusinessType) {
                            return $this->error(
                                'CATEGORY_BUSINESS_TYPE_MISMATCH',
                                "Category {$cleanCat} does not belong to business type {$businessTypeId}.",
                                'categoryId',
                                "Selected category is not valid for business type {$businessTypeId}."
                            );
                        }
                    }
                }
            } elseif ($isConstructionCategory) {
                if ($businessTypeId !== '' && ! $this->identifiers->businessTypesMatch($businessTypeId, 'BT-HARDWARE')) {
                    return $this->error(
                        'CATEGORY_BUSINESS_TYPE_MISMATCH',
                        "Category {$cleanCat} does not belong to business type {$businessTypeId}.",
                        'categoryId',
                        "Selected category is not valid for business type {$businessTypeId}."
                    );
                }
            } else {
                $hasSystemCategories = DB::table('product_categories')
                    ->where('is_deleted', 0)
                    ->where(function ($query): void {
                        $query->whereNull('business_id')->orWhere('business_id', '');
                    })
                    ->exists();
                if ($hasSystemCategories) {
                    return $this->error(
                        'CATEGORY_NOT_FOUND',
                        "Category {$cleanCat} was not found.",
                        'categoryId',
                        "Category '{$cleanCat}' was not found."
                    );
                }
            }
        }

        if ($validateSubcategory && $cleanSub !== '' && Schema::hasTable('product_subcategories')) {
            $subcatRow = DB::table('product_subcategories')->where('id', $cleanSub)->first();
            if ($subcatRow) {
                if ((int) ($subcatRow->is_deleted ?? 0) !== 0) {
                    return $this->error(
                        'SUBCATEGORY_NOT_FOUND',
                        "Subcategory {$cleanSub} was not found.",
                        'subcategoryId',
                        "Subcategory '{$cleanSub}' was not found."
                    );
                }

                $subcatBusinessId = trim((string) ($subcatRow->business_id ?? ''));
                if ($subcatBusinessId !== '' && $subcatBusinessId !== $businessId) {
                    return $this->error(
                        'SUBCATEGORY_SCOPE_MISMATCH',
                        "Subcategory {$cleanSub} does not belong to this business.",
                        'subcategoryId',
                        'Selected subcategory does not belong to this business.'
                    );
                }

                if (! $this->isActiveStatus($subcatRow->status ?? null, $subcatRow->payload ?? null)) {
                    return $this->error(
                        'SUBCATEGORY_INACTIVE',
                        "Subcategory {$cleanSub} is inactive.",
                        'subcategoryId',
                        'Selected subcategory is inactive.'
                    );
                }

                $parentCatId = trim((string) ($subcatRow->category_id ?? ''));
                if ($cleanCat !== '' && $parentCatId !== '' && $parentCatId !== $cleanCat) {
                    return $this->error(
                        'CATEGORY_SUBCATEGORY_MISMATCH',
                        "Subcategory {$cleanSub} belongs to category {$parentCatId}, not {$cleanCat}.",
                        'subcategoryId',
                        "Subcategory belongs to category {$parentCatId}."
                    );
                }
            } elseif (! $isConstructionCategory) {
                $hasSubcategories = DB::table('product_subcategories')
                    ->where('is_deleted', 0)
                    ->exists();
                if ($hasSubcategories) {
                    return $this->error(
                        'SUBCATEGORY_NOT_FOUND',
                        "Subcategory {$cleanSub} was not found.",
                        'subcategoryId',
                        "Subcategory '{$cleanSub}' was not found."
                    );
                }
            }
        }

        if (
            $requireSubcategoryIfAvailable
            && $cleanCat !== ''
            && $cleanSub === ''
            && ! $isConstructionCategory
            && $this->categoryHasActiveSubcategories($businessId, $cleanCat)
        ) {
            return $this->error(
                'SUBCATEGORY_REQUIRED',
                "Select an active subcategory for category {$cleanCat}.",
                'subcategoryId',
                'Select an active subcategory for this category.'
            );
        }

        if (
            $validateBrand
            && $cleanBrand !== ''
            && strtoupper($cleanBrand) !== 'GENERIC'
            && ! ($isConstructionCategory && str_starts_with($cleanBrand, 'BRAND_CONST_'))
            && Schema::hasTable('brands')
        ) {
            $brandRow = DB::table('brands')->where('id', $cleanBrand)->first();
            if ($brandRow) {
                if ((int) ($brandRow->is_deleted ?? 0) !== 0) {
                    return $this->error(
                        'BRAND_NOT_FOUND',
                        "Brand {$cleanBrand} was not found.",
                        'brandId',
                        "Brand '{$cleanBrand}' was not found."
                    );
                }

                $brandBusinessId = trim((string) ($brandRow->business_id ?? ''));
                if ($brandBusinessId !== '' && $brandBusinessId !== $businessId) {
                    return $this->error(
                        'BRAND_SCOPE_MISMATCH',
                        "Brand {$cleanBrand} does not belong to this business.",
                        'brandId',
                        'Selected brand does not belong to this business.'
                    );
                }

                if (! $this->isActiveStatus($brandRow->status ?? null, $brandRow->payload ?? null)) {
                    return $this->error(
                        'BRAND_INACTIVE',
                        "Brand {$cleanBrand} is inactive.",
                        'brandId',
                        'Selected brand is inactive.'
                    );
                }

                if ($brandBusinessId === '' && $businessTypeId !== '') {
                    $mappedTypes = Schema::hasTable('brand_business_type')
                        ? DB::table('brand_business_type')
                            ->where('brand_id', $cleanBrand)
                            ->pluck('business_type_id')
                            ->map(fn ($v): string => (string) $v)
                            ->all()
                        : [];
                    $mappedCategories = Schema::hasTable('brand_category')
                        ? DB::table('brand_category')
                            ->where('brand_id', $cleanBrand)
                            ->pluck('category_id')
                            ->map(fn ($v): string => (string) $v)
                            ->all()
                        : [];

                    if (! empty($mappedTypes) || ! empty($mappedCategories)) {
                        $compatibleTypes = $this->identifiers->businessTypeIds($businessTypeId);
                        $matchesType = count(array_intersect($mappedTypes, $compatibleTypes)) > 0;
                        $matchesCategory = $cleanCat !== '' && in_array($cleanCat, $mappedCategories, true);
                        if (! $matchesType && ! $matchesCategory) {
                            return $this->error(
                                'BRAND_SCOPE_MISMATCH',
                                "Brand {$cleanBrand} is not available for business type {$businessTypeId}.",
                                'brandId',
                                "Selected brand is not available for business type {$businessTypeId}."
                            );
                        }
                    }
                }
            } else {
                $hasBrands = DB::table('brands')
                    ->where('is_deleted', 0)
                    ->exists();
                if ($hasBrands) {
                    return $this->error(
                        'BRAND_NOT_FOUND',
                        "Brand {$cleanBrand} was not found.",
                        'brandId',
                        "Brand '{$cleanBrand}' was not found."
                    );
                }
            }
        }

        return null;
    }

    private function isActiveStatus(mixed $rowStatus, mixed $payload): bool
    {
        $topStatus = strtoupper(trim((string) ($rowStatus ?? 'ACTIVE')));
        if ($topStatus !== '' && $topStatus !== 'ACTIVE') {
            return false;
        }

        if (! empty($payload)) {
            $decoded = is_array($payload) ? $payload : json_decode((string) $payload, true);
            if (is_array($decoded)) {
                $fields = $decoded['fields'] ?? $decoded;
                if (is_array($fields) && isset($fields['status'])) {
                    $fieldStatus = $fields['status'];
                    if (is_array($fieldStatus)) {
                        $fieldStatus = $fieldStatus['stringValue'] ?? null;
                    }
                    if ($fieldStatus !== null && strtoupper(trim((string) $fieldStatus)) !== 'ACTIVE') {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * @return array{code: string, message: string, errors: array<string, array<int, string>>}
     */
    private function error(string $code, string $message, string $field, string $fieldMessage): array
    {
        return [
            'code' => $code,
            'message' => $message,
            'errors' => [$field => [$fieldMessage]],
        ];
    }
}
