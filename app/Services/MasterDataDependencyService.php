<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\SyncController;
use App\Models\Brand;
use App\Models\BusinessSubType;
use App\Models\BusinessType;
use App\Models\CategorySpecificationTemplate;
use App\Models\CentralProductMasterVerified;
use App\Models\CentralProductVariant;
use App\Models\Plan;
use App\Models\ProductCategory;
use App\Models\ProductFieldDefinition;
use App\Models\ProductSubcategory;
use App\Models\UnitConversion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MasterDataDependencyService
{
    /**
     * Check if a subscription plan can be safely deleted.
     */
    public function checkSubscriptionPlanDependencies(int $planId): ?array
    {
        $plan = Plan::withTrashed()->find($planId);
        if (! $plan) {
            return null;
        }

        $status = $plan->trashed()
            ? 'DELETED'
            : ($plan->is_active ? 'ACTIVE' : 'DISABLED');

        $counts = [];
        $reasons = [];

        if (Schema::hasTable('business_subscriptions')) {
            $subQuery = DB::table('business_subscriptions')->where(function ($q) use ($planId) {
                $q->where('plan_id', $planId);
                if (Schema::hasColumn('business_subscriptions', 'downgrade_to_plan_id')) {
                    $q->orWhere('downgrade_to_plan_id', $planId);
                }
            });
            $subCount = (int) $subQuery->count();
            if ($subCount > 0) {
                $counts['business_subscriptions'] = $subCount;
                $reasons[] = "Cannot delete: {$subCount} subscription(s) reference this plan.";
            }
        }

        if (Schema::hasTable('subscription_payments')) {
            $payCount = (int) DB::table('subscription_payments')
                ->where('plan_id', $planId)
                ->count();
            if ($payCount > 0) {
                $counts['subscription_payments'] = $payCount;
                $reasons[] = "Cannot delete: {$payCount} payment/invoice record(s) reference this plan.";
            }
        }

        if ($plan->trashed()) {
            $reasons[] = 'This plan is already deleted.';
        }

        return $this->formatResult(
            id: (string) $plan->id,
            name: (string) ($plan->name ?: $plan->plan_code ?: "Plan #{$plan->id}"),
            type: 'plan',
            status: $status,
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if a Product Field Builder definition can be safely deleted.
     */
    public function checkProductFieldDefinitionDependencies(string $id): ?array
    {
        $def = ProductFieldDefinition::query()->find($id);
        if (! $def) {
            return null;
        }

        $status = $def->is_enabled ? 'ACTIVE' : 'DISABLED';
        $counts = [];
        $reasons = [];

        $fieldKey = (string) $def->field_key;
        $entityType = strtoupper((string) $def->entity_type);
        $categoryId = (string) $def->category_id;
        $subcategoryId = $def->subcategory_id !== null && trim((string) $def->subcategory_id) !== ''
            ? trim((string) $def->subcategory_id)
            : null;
        $defBusinessId = $def->business_id !== null && trim((string) $def->business_id) !== ''
            ? trim((string) $def->business_id)
            : null;

        // Businesses that already define their own override for this exact scope
        // don't depend on the GLOBAL definition, though if no override exists or
        // historical values belong to this definition, deletion is blocked.
        $overridingBusinessIds = [];
        if ($defBusinessId === null && Schema::hasTable('product_field_definitions')) {
            $overridingBusinessIds = ProductFieldDefinition::query()
                ->whereNotNull('business_id')
                ->where('business_id', '!=', '')
                ->where('entity_type', $entityType)
                ->where('category_id', $categoryId)
                ->when(
                    $subcategoryId === null,
                    fn ($q) => $q->whereNull('subcategory_id'),
                    fn ($q) => $q->where('subcategory_id', $subcategoryId)
                )
                ->where('field_key', $fieldKey)
                ->pluck('business_id')
                ->map(fn ($v) => trim((string) $v))
                ->filter()
                ->values()
                ->all();
        }
        $overrideLookup = array_flip($overridingBusinessIds);

        // If checking a category-wide field, also identify subcategories that define
        // their own specific override for the same key within this scope.
        $overridingSubcategoryKeys = [];
        if ($subcategoryId === null && Schema::hasTable('product_field_definitions')) {
            $subOverrides = ProductFieldDefinition::query()
                ->where('entity_type', $entityType)
                ->where('category_id', $categoryId)
                ->whereNotNull('subcategory_id')
                ->where('field_key', $fieldKey)
                ->when(
                    $defBusinessId !== null,
                    fn ($q) => $q->where('business_id', $defBusinessId),
                    fn ($q) => $q->where(function ($globalQuery): void {
                        $globalQuery->whereNull('business_id')
                            ->orWhere('business_id', '')
                            ->orWhere('scope_key', ProductFieldDefinition::GLOBAL_SCOPE_KEY);
                    })
                )
                ->pluck('subcategory_id')
                ->map(fn ($v) => trim((string) $v))
                ->filter()
                ->all();
            $overridingSubcategoryKeys = array_flip($subOverrides);
        }

        $parentProductMeta = [];
        $activeProductValueCount = 0;
        $historicalDeletedProductValueCount = 0;
        $activeVariantValueCount = 0;
        $historicalDeletedVariantValueCount = 0;

        // Scan ALL products including historical soft-deleted rows (onlyNonDeleted: false)
        if (Schema::hasTable('products')) {
            foreach ($this->cursorDocumentRows('products', onlyNonDeleted: false) as $row) {
                $rowId = (string) ($row['id'] ?? '');
                $isRowDeleted = $this->isRowSoftDeleted($row);
                $rowBiz = trim((string) ($row['business_id'] ?? $row['fields']['businessId'] ?? $row['fields']['business_id'] ?? ''));
                $rowCat = trim((string) ($row['category_id'] ?? $row['fields']['categoryId'] ?? $row['fields']['category_id'] ?? ''));
                $rowSub = trim((string) ($row['subcategory_id'] ?? $row['fields']['subcategoryId'] ?? $row['fields']['subcategory_id'] ?? ''));

                if ($rowId !== '') {
                    $parentProductMeta[$rowId] = [
                        'business_id' => $rowBiz,
                        'category_id' => $rowCat,
                        'subcategory_id' => $rowSub,
                    ];
                }

                if ($entityType !== 'PRODUCT') {
                    $embeddedVariants = $row['fields']['variants'] ?? null;
                    if (is_array($embeddedVariants) && $this->matchesFieldScope(
                        rowBiz: $rowBiz,
                        rowCat: $rowCat,
                        rowSub: $rowSub,
                        defBiz: $defBusinessId,
                        defCat: $categoryId,
                        defSub: $subcategoryId,
                        overrideLookup: $overrideLookup,
                        overridingSubcategoryKeys: $overridingSubcategoryKeys,
                    )) {
                        foreach ($embeddedVariants as $ev) {
                            if (is_array($ev) && $this->payloadHasCustomFieldValue($ev, $fieldKey)) {
                                if ($isRowDeleted) {
                                    $historicalDeletedVariantValueCount++;
                                } else {
                                    $activeVariantValueCount++;
                                }
                            }
                        }
                    }
                    continue;
                }

                if (! $this->matchesFieldScope(
                    rowBiz: $rowBiz,
                    rowCat: $rowCat,
                    rowSub: $rowSub,
                    defBiz: $defBusinessId,
                    defCat: $categoryId,
                    defSub: $subcategoryId,
                    overrideLookup: $overrideLookup,
                    overridingSubcategoryKeys: $overridingSubcategoryKeys,
                )) {
                    continue;
                }

                if ($this->payloadHasCustomFieldValue($row['fields'], $fieldKey)) {
                    if ($isRowDeleted) {
                        $historicalDeletedProductValueCount++;
                    } else {
                        $activeProductValueCount++;
                    }
                }
            }
        }

        if ($entityType === 'PRODUCT' && Schema::hasTable('outlet_products')) {
            foreach ($this->cursorDocumentRows('outlet_products', onlyNonDeleted: false) as $row) {
                $fields = $row['fields'];
                $parentId = trim((string) ($row['product_id'] ?? $fields['productId'] ?? $fields['product_id'] ?? ''));
                $parent = $parentId !== '' ? ($parentProductMeta[$parentId] ?? null) : null;

                $rowBiz = trim((string) ($row['business_id'] ?? $fields['businessId'] ?? $fields['business_id'] ?? ($parent['business_id'] ?? '')));
                $rowCat = trim((string) ($row['category_id'] ?? $fields['categoryId'] ?? $fields['category_id'] ?? ($parent['category_id'] ?? '')));
                $rowSub = trim((string) ($row['subcategory_id'] ?? $fields['subcategoryId'] ?? $fields['subcategory_id'] ?? ($parent['subcategory_id'] ?? '')));

                if (! $this->matchesFieldScope(
                    rowBiz: $rowBiz,
                    rowCat: $rowCat,
                    rowSub: $rowSub,
                    defBiz: $defBusinessId,
                    defCat: $categoryId,
                    defSub: $subcategoryId,
                    overrideLookup: $overrideLookup,
                    overridingSubcategoryKeys: $overridingSubcategoryKeys,
                )) {
                    continue;
                }

                if ($this->payloadHasCustomFieldValue($fields, $fieldKey)) {
                    if ($this->isRowSoftDeleted($row)) {
                        $historicalDeletedProductValueCount++;
                    } else {
                        $activeProductValueCount++;
                    }
                }
            }
        }

        if ($entityType === 'VARIANT' && Schema::hasTable('product_variants')) {
            foreach ($this->cursorDocumentRows('product_variants', onlyNonDeleted: false) as $row) {
                $fields = $row['fields'];
                $parentId = trim((string) ($row['product_id'] ?? $fields['productId'] ?? $fields['product_id'] ?? ''));
                $parent = $parentId !== '' ? ($parentProductMeta[$parentId] ?? null) : null;

                $rowBiz = trim((string) ($row['business_id'] ?? $fields['businessId'] ?? $fields['business_id'] ?? ($parent['business_id'] ?? '')));
                $rowCat = trim((string) ($fields['categoryId'] ?? $fields['category_id'] ?? ($parent['category_id'] ?? '')));
                $rowSub = trim((string) ($fields['subcategoryId'] ?? $fields['subcategory_id'] ?? ($parent['subcategory_id'] ?? '')));

                if (! $this->matchesFieldScope(
                    rowBiz: $rowBiz,
                    rowCat: $rowCat,
                    rowSub: $rowSub,
                    defBiz: $defBusinessId,
                    defCat: $categoryId,
                    defSub: $subcategoryId,
                    overrideLookup: $overrideLookup,
                    overridingSubcategoryKeys: $overridingSubcategoryKeys,
                )) {
                    continue;
                }

                if ($this->payloadHasCustomFieldValue($fields, $fieldKey)) {
                    if ($this->isRowSoftDeleted($row)) {
                        $historicalDeletedVariantValueCount++;
                    } else {
                        $activeVariantValueCount++;
                    }
                }
            }
        }

        if ($entityType === 'VARIANT' && $defBusinessId === null && Schema::hasTable('central_product_variants')) {
            $centralProductsById = [];
            if (Schema::hasTable('central_product_master_verified')) {
                foreach ($this->cursorDocumentRows('central_product_master_verified', onlyNonDeleted: false) as $cpRow) {
                    $cpId = (string) ($cpRow['id'] ?? '');
                    if ($cpId !== '') {
                        $centralProductsById[$cpId] = [
                            'category_id' => trim((string) ($cpRow['fields']['categoryId'] ?? $cpRow['fields']['category_id'] ?? '')),
                            'subcategory_id' => trim((string) ($cpRow['fields']['subcategoryId'] ?? $cpRow['fields']['subcategory_id'] ?? '')),
                        ];
                    }
                }
            }

            foreach (DB::table('central_product_variants')->select(['id', 'central_product_id', 'attribute_values'])->cursor() as $cpv) {
                $cpMeta = $centralProductsById[(string) $cpv->central_product_id] ?? null;
                if (! $cpMeta || $cpMeta['category_id'] !== $categoryId) {
                    continue;
                }
                if ($subcategoryId !== null && $cpMeta['subcategory_id'] !== $subcategoryId) {
                    continue;
                }
                if ($subcategoryId === null && $cpMeta['subcategory_id'] !== '' && isset($overridingSubcategoryKeys[$cpMeta['subcategory_id']])) {
                    continue;
                }
                $attrs = is_string($cpv->attribute_values)
                    ? (json_decode($cpv->attribute_values, true) ?: [])
                    : (is_array($cpv->attribute_values) ? $cpv->attribute_values : []);
                if ($this->mapHasNonEmptyKey($attrs, $fieldKey) || $this->mapHasNonEmptyKey($attrs['customAttributes'] ?? [], $fieldKey)) {
                    $activeVariantValueCount++;
                }
            }
        }

        if ($activeProductValueCount > 0) {
            $counts['product_field_values'] = $activeProductValueCount;
            $reasons[] = "Cannot delete: {$activeProductValueCount} product field value(s) reference this field definition.";
        }
        if ($historicalDeletedProductValueCount > 0) {
            $counts['historical_product_field_values'] = $historicalDeletedProductValueCount;
            $reasons[] = "Cannot delete: {$historicalDeletedProductValueCount} historical (soft-deleted) product record(s) preserve values for this field definition.";
        }

        if ($activeVariantValueCount > 0) {
            $counts['variant_field_values'] = $activeVariantValueCount;
            $reasons[] = "Cannot delete: {$activeVariantValueCount} variant field value(s) reference this field definition.";
        }
        if ($historicalDeletedVariantValueCount > 0) {
            $counts['historical_variant_field_values'] = $historicalDeletedVariantValueCount;
            $reasons[] = "Cannot delete: {$historicalDeletedVariantValueCount} historical (soft-deleted) variant record(s) preserve values for this field definition.";
        }

        return $this->formatResult(
            id: (string) $def->id,
            name: (string) ($def->field_label ?: $def->field_key),
            type: 'product_field_definition',
            status: $status,
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if a business type can be safely deleted.
     */
    public function checkBusinessTypeDependencies(string $id): ?array
    {
        $type = BusinessType::find($id);
        if (! $type) {
            return null;
        }

        $counts = [];
        $reasons = [];
        $strippedId = str_replace('BT-', '', $id);

        if (Schema::hasTable('businesses')) {
            $businessCount = 0;
            $deletedBizCount = 0;
            foreach ($this->cursorDocumentRows('businesses', onlyNonDeleted: false) as $row) {
                $bt = trim((string) ($row['fields']['businessTypeId'] ?? $row['fields']['business_type_id'] ?? ($row['business_type_id'] ?? '')));
                if ($bt === $id || ($strippedId !== '' && $bt === $strippedId) || (string) ($row['business_id'] ?? '') === $id) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedBizCount++;
                    } else {
                        $businessCount++;
                    }
                }
            }
            if ($businessCount > 0) {
                $counts['businesses'] = $businessCount;
                $reasons[] = "Cannot delete: {$businessCount} business account(s) use this business type.";
            }
            if ($deletedBizCount > 0) {
                $counts['historical_businesses'] = $deletedBizCount;
                $reasons[] = "Cannot delete: {$deletedBizCount} historical (soft-deleted) business account(s) reference this business type.";
            }
        }

        if (Schema::hasTable('central_product_master_verified')) {
            $cpCount = 0;
            foreach ($this->cursorDocumentRows('central_product_master_verified', onlyNonDeleted: true) as $row) {
                $bt = trim((string) ($row['fields']['businessTypeId'] ?? $row['fields']['business_type_id'] ?? ($row['business_type_id'] ?? '')));
                if ($bt === $id || ($strippedId !== '' && $bt === $strippedId)) {
                    $cpCount++;
                }
            }
            if ($cpCount > 0) {
                $counts['central_products'] = $cpCount;
                $reasons[] = "Cannot delete: {$cpCount} central product(s) reference this business type.";
            }
        }

        if (Schema::hasTable('category_specification_templates')) {
            $specCount = (int) DB::table('category_specification_templates')
                ->where('business_type_id', $id)
                ->count();
            if ($specCount > 0) {
                $counts['specification_templates'] = $specCount;
                $reasons[] = "Cannot delete: {$specCount} specification template(s) reference this business type.";
            }
        }

        if (Schema::hasTable('unit_conversions')) {
            $ucCount = (int) DB::table('unit_conversions')
                ->where('business_type_id', $id)
                ->count();
            if ($ucCount > 0) {
                $counts['unit_conversions'] = $ucCount;
                $reasons[] = "Cannot delete: {$ucCount} unit conversion rule(s) reference this business type.";
            }
        }

        if (Schema::hasTable('business_type_outlet_type')) {
            $pivotOtCount = (int) DB::table('business_type_outlet_type')
                ->where('business_type_id', $id)
                ->count();
            if ($pivotOtCount > 0) {
                $counts['outlet_type_associations'] = $pivotOtCount;
                $reasons[] = "Cannot delete: {$pivotOtCount} outlet type association(s) are linked to this business type.";
            }
        }

        if (Schema::hasTable('business_type_category')) {
            $pivotCatCount = (int) DB::table('business_type_category')
                ->where('business_type_id', $id)
                ->count();
            if ($pivotCatCount > 0) {
                $counts['category_associations'] = $pivotCatCount;
                $reasons[] = "Cannot delete: {$pivotCatCount} category association(s) are linked to this business type.";
            }
        }

        if (Schema::hasTable('brand_business_type')) {
            $pivotBrandCount = (int) DB::table('brand_business_type')
                ->where('business_type_id', $id)
                ->count();
            if ($pivotBrandCount > 0) {
                $counts['brand_associations'] = $pivotBrandCount;
                $reasons[] = "Cannot delete: {$pivotBrandCount} brand association(s) are linked to this business type.";
            }
        }

        if ($type->is_deleted) {
            $reasons[] = 'This business type is already deleted.';
        }

        return $this->formatResult(
            id: (string) $type->id,
            name: (string) ($type->name ?: $id),
            type: 'business_type',
            status: $this->normalizeMasterStatus($type->status, (bool) $type->is_deleted),
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if an outlet type can be safely deleted.
     */
    public function checkOutletTypeDependencies(string $id): ?array
    {
        $outletType = BusinessSubType::find($id);
        if (! $outletType) {
            return null;
        }

        $counts = [];
        $reasons = [];
        $strippedId = str_replace('BST-', '', $id);

        if (Schema::hasTable('outlets')) {
            $outletCount = 0;
            $deletedOutletCount = 0;
            foreach ($this->cursorDocumentRows('outlets', onlyNonDeleted: false) as $row) {
                $ot = trim((string) ($row['fields']['outletTypeId'] ?? $row['fields']['businessSubTypeId'] ?? $row['fields']['outlet_type_id'] ?? ''));
                if ($ot === $id || ($strippedId !== '' && $ot === $strippedId)) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedOutletCount++;
                    } else {
                        $outletCount++;
                    }
                }
            }
            if ($outletCount > 0) {
                $counts['outlets'] = $outletCount;
                $reasons[] = "Cannot delete: {$outletCount} outlet(s) use this outlet type.";
            }
            if ($deletedOutletCount > 0) {
                $counts['historical_outlets'] = $deletedOutletCount;
                $reasons[] = "Cannot delete: {$deletedOutletCount} historical (soft-deleted) outlet(s) reference this outlet type.";
            }
        }

        if (Schema::hasTable('businesses')) {
            $bizCount = 0;
            $deletedBizCount = 0;
            foreach ($this->cursorDocumentRows('businesses', onlyNonDeleted: false) as $row) {
                $bst = trim((string) ($row['business_sub_type_id'] ?? $row['fields']['businessSubTypeId'] ?? $row['fields']['outletTypeId'] ?? ''));
                if ($bst === $id || ($strippedId !== '' && $bst === $strippedId)) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedBizCount++;
                    } else {
                        $bizCount++;
                    }
                }
            }
            if ($bizCount > 0) {
                $counts['businesses'] = $bizCount;
                $reasons[] = "Cannot delete: {$bizCount} business account(s) reference this outlet type.";
            }
            if ($deletedBizCount > 0) {
                $counts['historical_businesses'] = $deletedBizCount;
                $reasons[] = "Cannot delete: {$deletedBizCount} historical (soft-deleted) business account(s) reference this outlet type.";
            }
        }

        if (Schema::hasTable('central_product_master_verified')) {
            $cpCount = 0;
            foreach ($this->cursorDocumentRows('central_product_master_verified', onlyNonDeleted: true) as $row) {
                $bst = trim((string) ($row['fields']['businessSubTypeId'] ?? $row['fields']['outletTypeId'] ?? ''));
                if ($bst === $id || ($strippedId !== '' && $bst === $strippedId)) {
                    $cpCount++;
                }
            }
            if ($cpCount > 0) {
                $counts['central_products'] = $cpCount;
                $reasons[] = "Cannot delete: {$cpCount} central product(s) reference this outlet type.";
            }
        }

        if (Schema::hasTable('business_type_outlet_type')) {
            $btPivotCount = (int) DB::table('business_type_outlet_type')
                ->where('outlet_type_id', $id)
                ->count();
            if ($btPivotCount > 0) {
                $counts['business_type_associations'] = $btPivotCount;
                $reasons[] = "Cannot delete: {$btPivotCount} business type association(s) are linked to this outlet type.";
            }
        }

        if ($outletType->is_deleted) {
            $reasons[] = 'This outlet type is already deleted.';
        }

        return $this->formatResult(
            id: (string) $outletType->id,
            name: (string) ($outletType->name ?: $id),
            type: 'outlet_type',
            status: $this->normalizeMasterStatus($outletType->status, (bool) $outletType->is_deleted),
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if a product category can be safely deleted.
     */
    public function checkCategoryDependencies(string $id): ?array
    {
        $category = ProductCategory::find($id);
        if (! $category) {
            return null;
        }

        $counts = [];
        $reasons = [];

        if (Schema::hasTable('product_subcategories')) {
            $subCount = 0;
            foreach ($this->cursorDocumentRows('product_subcategories', onlyNonDeleted: true) as $row) {
                $catId = trim((string) ($row['category_id'] ?? $row['fields']['categoryId'] ?? $row['fields']['category_id'] ?? ''));
                if ($catId === $id) {
                    $subCount++;
                }
            }
            if ($subCount > 0) {
                $counts['subcategories'] = $subCount;
                $reasons[] = "Cannot delete: {$subCount} subcategory/subcategories depend on this category.";
            }
        }

        if (Schema::hasTable('products')) {
            $prodCount = 0;
            $deletedProdCount = 0;
            foreach ($this->cursorDocumentRows('products', onlyNonDeleted: false) as $row) {
                $catId = trim((string) ($row['category_id'] ?? $row['fields']['categoryId'] ?? $row['fields']['category_id'] ?? ''));
                if ($catId === $id) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedProdCount++;
                    } else {
                        $prodCount++;
                    }
                }
            }
            if ($prodCount > 0) {
                $counts['products'] = $prodCount;
                $reasons[] = "Cannot delete: {$prodCount} product(s) reference this category.";
            }
            if ($deletedProdCount > 0) {
                $counts['historical_products'] = $deletedProdCount;
                $reasons[] = "Cannot delete: {$deletedProdCount} historical (soft-deleted) product(s) reference this category.";
            }
        }

        if (Schema::hasTable('outlet_products')) {
            $opCount = 0;
            foreach ($this->cursorDocumentRows('outlet_products', onlyNonDeleted: false) as $row) {
                $catId = trim((string) ($row['category_id'] ?? $row['fields']['categoryId'] ?? $row['fields']['category_id'] ?? ''));
                if ($catId === $id) {
                    $opCount++;
                }
            }
            if ($opCount > 0) {
                $counts['outlet_products'] = $opCount;
                $reasons[] = "Cannot delete: {$opCount} outlet product record(s) reference this category.";
            }
        }

        if (Schema::hasTable('outlets')) {
            $enabledOutletCount = 0;
            foreach ($this->cursorDocumentRows('outlets', onlyNonDeleted: true) as $row) {
                $enabled = $row['fields']['enabledCategories'] ?? $row['fields']['enabled_categories'] ?? [];
                if (is_array($enabled) && in_array($id, array_map('strval', $enabled), true)) {
                    $enabledOutletCount++;
                }
            }
            if ($enabledOutletCount > 0) {
                $counts['outlet_enabled_categories'] = $enabledOutletCount;
                $reasons[] = "Cannot delete: {$enabledOutletCount} outlet(s) have this category in enabledCategories.";
            }
        }

        if (Schema::hasTable('central_product_master_verified')) {
            $cpCount = 0;
            foreach ($this->cursorDocumentRows('central_product_master_verified', onlyNonDeleted: true) as $row) {
                $catId = trim((string) ($row['category_id'] ?? $row['fields']['categoryId'] ?? $row['fields']['category_id'] ?? ''));
                if ($catId === $id) {
                    $cpCount++;
                }
            }
            if ($cpCount > 0) {
                $counts['central_products'] = $cpCount;
                $reasons[] = "Cannot delete: {$cpCount} verified central product(s) reference this category.";
            }
        }

        if (Schema::hasTable('product_field_definitions')) {
            $fieldCount = (int) ProductFieldDefinition::query()
                ->where('category_id', $id)
                ->count();
            if ($fieldCount > 0) {
                $counts['product_field_definitions'] = $fieldCount;
                $reasons[] = "Cannot delete: {$fieldCount} product field definition(s) depend on this category.";
            }
        }

        if (Schema::hasTable('category_specification_templates')) {
            $specCount = (int) DB::table('category_specification_templates')
                ->where('category_id', $id)
                ->count();
            if ($specCount > 0) {
                $counts['specification_templates'] = $specCount;
                $reasons[] = "Cannot delete: {$specCount} specification template(s) depend on this category.";
            }
        }

        if (Schema::hasTable('business_type_category')) {
            $btPivotCount = (int) DB::table('business_type_category')
                ->where('category_id', $id)
                ->count();
            if ($btPivotCount > 0) {
                $counts['business_type_associations'] = $btPivotCount;
                $reasons[] = "Cannot delete: {$btPivotCount} business type association(s) are linked to this category.";
            }
        }

        if (Schema::hasTable('brand_category')) {
            $brandPivotCount = (int) DB::table('brand_category')
                ->where('category_id', $id)
                ->count();
            if ($brandPivotCount > 0) {
                $counts['brand_associations'] = $brandPivotCount;
                $reasons[] = "Cannot delete: {$brandPivotCount} brand association(s) are linked to this category.";
            }
        }

        if ($category->is_deleted) {
            $reasons[] = 'This category is already deleted.';
        }

        return $this->formatResult(
            id: (string) $category->id,
            name: $this->resolveMasterRecordName($category->name, $category->payload, $id),
            type: 'category',
            status: $this->normalizeMasterStatus($category->status, (bool) $category->is_deleted),
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if a product subcategory can be safely deleted.
     */
    public function checkSubcategoryDependencies(string $id): ?array
    {
        $subcategory = ProductSubcategory::find($id);
        if (! $subcategory) {
            return null;
        }

        $counts = [];
        $reasons = [];

        if (Schema::hasTable('products')) {
            $prodCount = 0;
            $deletedProdCount = 0;
            foreach ($this->cursorDocumentRows('products', onlyNonDeleted: false) as $row) {
                $subId = trim((string) ($row['subcategory_id'] ?? $row['fields']['subcategoryId'] ?? $row['fields']['subcategory_id'] ?? ''));
                if ($subId === $id) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedProdCount++;
                    } else {
                        $prodCount++;
                    }
                }
            }
            if ($prodCount > 0) {
                $counts['products'] = $prodCount;
                $reasons[] = "Cannot delete: {$prodCount} product(s) are using this subcategory.";
            }
            if ($deletedProdCount > 0) {
                $counts['historical_products'] = $deletedProdCount;
                $reasons[] = "Cannot delete: {$deletedProdCount} historical (soft-deleted) product(s) reference this subcategory.";
            }
        }

        if (Schema::hasTable('outlet_products')) {
            $opCount = 0;
            foreach ($this->cursorDocumentRows('outlet_products', onlyNonDeleted: false) as $row) {
                $subId = trim((string) ($row['subcategory_id'] ?? $row['fields']['subcategoryId'] ?? $row['fields']['subcategory_id'] ?? ''));
                if ($subId === $id) {
                    $opCount++;
                }
            }
            if ($opCount > 0) {
                $counts['outlet_products'] = $opCount;
                $reasons[] = "Cannot delete: {$opCount} outlet product record(s) reference this subcategory.";
            }
        }

        if (Schema::hasTable('central_product_master_verified')) {
            $cpCount = 0;
            foreach ($this->cursorDocumentRows('central_product_master_verified', onlyNonDeleted: true) as $row) {
                $subId = trim((string) ($row['subcategory_id'] ?? $row['fields']['subcategoryId'] ?? $row['fields']['subcategory_id'] ?? ''));
                if ($subId === $id) {
                    $cpCount++;
                }
            }
            if ($cpCount > 0) {
                $counts['central_products'] = $cpCount;
                $reasons[] = "Cannot delete: {$cpCount} verified central product(s) depend on this subcategory.";
            }
        }

        if (Schema::hasTable('product_field_definitions')) {
            $fieldCount = (int) ProductFieldDefinition::query()
                ->where('subcategory_id', $id)
                ->count();
            if ($fieldCount > 0) {
                $counts['product_field_definitions'] = $fieldCount;
                $reasons[] = "Cannot delete: {$fieldCount} product field definition(s) depend on this subcategory.";
            }
        }

        if (Schema::hasTable('subcategory_attribute_templates')) {
            $attrCount = 0;
            foreach ($this->cursorDocumentRows('subcategory_attribute_templates', onlyNonDeleted: true) as $row) {
                $subId = trim((string) ($row['subcategory_id'] ?? $row['fields']['subcategoryId'] ?? $row['fields']['subcategory_id'] ?? ''));
                if ($subId === $id) {
                    $attrCount++;
                }
            }
            if ($attrCount > 0) {
                $counts['attribute_templates'] = $attrCount;
                $reasons[] = "Cannot delete: {$attrCount} attribute template(s) reference this subcategory.";
            }
        }

        if ($subcategory->is_deleted) {
            $reasons[] = 'This subcategory is already deleted.';
        }

        return $this->formatResult(
            id: (string) $subcategory->id,
            name: $this->resolveMasterRecordName($subcategory->name, $subcategory->payload, $id),
            type: 'subcategory',
            status: $this->normalizeMasterStatus($subcategory->status, (bool) $subcategory->is_deleted),
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if a brand can be safely deleted.
     */
    public function checkBrandDependencies(string $id): ?array
    {
        $brand = Brand::find($id);
        if (! $brand) {
            return null;
        }

        $counts = [];
        $reasons = [];

        if (Schema::hasTable('products')) {
            $prodCount = 0;
            $deletedProdCount = 0;
            foreach ($this->cursorDocumentRows('products', onlyNonDeleted: false) as $row) {
                $brandId = trim((string) ($row['brand_id'] ?? $row['fields']['brandId'] ?? $row['fields']['brand_id'] ?? ''));
                if ($brandId === $id) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedProdCount++;
                    } else {
                        $prodCount++;
                    }
                }
            }
            if ($prodCount > 0) {
                $counts['products'] = $prodCount;
                $reasons[] = "Cannot delete: {$prodCount} product(s) reference this brand.";
            }
            if ($deletedProdCount > 0) {
                $counts['historical_products'] = $deletedProdCount;
                $reasons[] = "Cannot delete: {$deletedProdCount} historical (soft-deleted) product(s) reference this brand.";
            }
        }

        if (Schema::hasTable('outlet_products')) {
            $opCount = 0;
            foreach ($this->cursorDocumentRows('outlet_products', onlyNonDeleted: false) as $row) {
                $brandId = trim((string) ($row['brand_id'] ?? $row['fields']['brandId'] ?? $row['fields']['brand_id'] ?? ''));
                if ($brandId === $id) {
                    $opCount++;
                }
            }
            if ($opCount > 0) {
                $counts['outlet_products'] = $opCount;
                $reasons[] = "Cannot delete: {$opCount} outlet product record(s) reference this brand.";
            }
        }

        if (Schema::hasTable('central_product_master_verified')) {
            $cpCount = 0;
            foreach ($this->cursorDocumentRows('central_product_master_verified', onlyNonDeleted: true) as $row) {
                $brandId = trim((string) ($row['brand_id'] ?? $row['fields']['brandId'] ?? $row['fields']['brand_id'] ?? ''));
                if ($brandId === $id) {
                    $cpCount++;
                }
            }
            if ($cpCount > 0) {
                $counts['central_products'] = $cpCount;
                $reasons[] = "Cannot delete: {$cpCount} verified central product(s) reference this brand.";
            }
        }

        if (Schema::hasTable('brand_category')) {
            $catPivotCount = (int) DB::table('brand_category')
                ->where('brand_id', $id)
                ->count();
            if ($catPivotCount > 0) {
                $counts['category_associations'] = $catPivotCount;
                $reasons[] = "Cannot delete: {$catPivotCount} category association(s) are linked to this brand.";
            }
        }

        if (Schema::hasTable('brand_business_type')) {
            $btPivotCount = (int) DB::table('brand_business_type')
                ->where('brand_id', $id)
                ->count();
            if ($btPivotCount > 0) {
                $counts['business_type_associations'] = $btPivotCount;
                $reasons[] = "Cannot delete: {$btPivotCount} business type association(s) are linked to this brand.";
            }
        }

        if ($brand->is_deleted) {
            $reasons[] = 'This brand is already deleted.';
        }

        return $this->formatResult(
            id: (string) $brand->id,
            name: $this->resolveMasterRecordName($brand->name, $brand->payload, $id),
            type: 'brand',
            status: $this->normalizeMasterStatus($brand->status, (bool) $brand->is_deleted),
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if a central product can be safely deleted.
     */
    public function checkCentralProductDependencies(string $id): ?array
    {
        $product = CentralProductMasterVerified::find($id);
        if (! $product) {
            return null;
        }

        $counts = [];
        $reasons = [];

        if (Schema::hasTable('products')) {
            $tenantCount = 0;
            $deletedTenantCount = 0;
            foreach ($this->cursorDocumentRows('products', onlyNonDeleted: false) as $row) {
                $masterId = trim((string) ($row['master_product_id'] ?? $row['fields']['masterProductId'] ?? ''));
                $prodId = trim((string) ($row['product_id'] ?? $row['fields']['productId'] ?? ''));
                if ((string) ($row['id'] ?? '') === $id || $masterId === $id || $prodId === $id) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedTenantCount++;
                    } else {
                        $tenantCount++;
                    }
                }
            }
            if ($tenantCount > 0) {
                $counts['products'] = $tenantCount;
                $reasons[] = "Cannot delete: {$tenantCount} tenant product catalog record(s) reference this central product.";
            }
            if ($deletedTenantCount > 0) {
                $counts['historical_products'] = $deletedTenantCount;
                $reasons[] = "Cannot delete: {$deletedTenantCount} historical (soft-deleted) product record(s) reference this central product.";
            }
        }

        if (Schema::hasTable('outlet_products')) {
            $opCount = 0;
            foreach ($this->cursorDocumentRows('outlet_products', onlyNonDeleted: false) as $row) {
                $masterId = trim((string) ($row['master_product_id'] ?? $row['fields']['masterProductId'] ?? ''));
                $prodId = trim((string) ($row['product_id'] ?? $row['fields']['productId'] ?? ''));
                if ($masterId === $id || $prodId === $id) {
                    $opCount++;
                }
            }
            if ($opCount > 0) {
                $counts['outlet_products'] = $opCount;
                $reasons[] = "Cannot delete: {$opCount} outlet product record(s) reference this central product.";
            }
        }

        if (Schema::hasTable('central_product_variants')) {
            $variantCount = (int) DB::table('central_product_variants')
                ->where('central_product_id', $id)
                ->count();
            if ($variantCount > 0) {
                $counts['central_product_variants'] = $variantCount;
                $reasons[] = "Cannot delete: {$variantCount} central product variant(s) depend on this product.";
            }
        }

        if (Schema::hasTable('unit_conversions')) {
            $ucCount = (int) DB::table('unit_conversions')
                ->where('product_id', $id)
                ->count();
            if ($ucCount > 0) {
                $counts['unit_conversions'] = $ucCount;
                $reasons[] = "Cannot delete: {$ucCount} product-specific unit conversion rule(s) reference this product.";
            }
        }

        $this->countProductRefTable($id, 'inventory_batches', 'inventory batch record(s)', $counts, $reasons);
        $this->countProductRefTable($id, 'purchase_bill_items', 'purchase bill item(s)', $counts, $reasons);
        $this->countProductRefTable($id, 'invoice_items', 'sales invoice item(s)', $counts, $reasons);
        $this->countProductRefTable($id, 'return_items', 'return item(s)', $counts, $reasons);
        $this->countProductRefTable($id, 'goods_receipt_items', 'goods receipt item(s)', $counts, $reasons);

        if ($product->is_deleted) {
            $reasons[] = 'This central product is already deleted.';
        }

        $decoded = $this->decodeRawPayload($product->payload);
        $name = (string) ($product->name ?: ($decoded['productName'] ?? $decoded['name'] ?? $id));

        return $this->formatResult(
            id: (string) $product->id,
            name: $name,
            type: 'central_product',
            status: $this->normalizeMasterStatus($product->status, (bool) $product->is_deleted),
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if a central product variant can be safely deleted.
     */
    public function checkCentralProductVariantDependencies(string $productId, string $variantId): ?array
    {
        if (! Schema::hasTable('central_product_variants')) {
            return null;
        }

        $variant = CentralProductVariant::where('central_product_id', $productId)
            ->where('id', $variantId)
            ->first();
        if (! $variant) {
            return null;
        }

        $counts = [];
        $reasons = [];

        if (Schema::hasTable('products')) {
            $prodCount = 0;
            $deletedProdCount = 0;
            foreach ($this->cursorDocumentRows('products', onlyNonDeleted: false) as $row) {
                $fields = $row['fields'];
                $masterVarId = trim((string) ($fields['masterVariantId'] ?? $fields['variantId'] ?? ''));
                $matched = ($masterVarId === $variantId);
                if (! $matched && is_array($fields['variants'] ?? null)) {
                    foreach ($fields['variants'] as $v) {
                        if (! is_array($v)) {
                            continue;
                        }
                        $vRef = trim((string) ($v['masterVariantId'] ?? $v['variantId'] ?? $v['id'] ?? ''));
                        if ($vRef === $variantId) {
                            $matched = true;
                            break;
                        }
                    }
                }
                if ($matched) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedProdCount++;
                    } else {
                        $prodCount++;
                    }
                }
            }
            if ($prodCount > 0) {
                $counts['products'] = $prodCount;
                $reasons[] = "Cannot delete: {$prodCount} tenant product(s) reference this central variant.";
            }
            if ($deletedProdCount > 0) {
                $counts['historical_products'] = $deletedProdCount;
                $reasons[] = "Cannot delete: {$deletedProdCount} historical (soft-deleted) product(s) reference this central variant.";
            }
        }

        if (Schema::hasTable('product_variants')) {
            $pvCount = 0;
            $deletedPvCount = 0;
            foreach ($this->cursorDocumentRows('product_variants', onlyNonDeleted: false) as $row) {
                $fields = $row['fields'];
                $vRef = trim((string) ($fields['masterVariantId'] ?? $fields['variantId'] ?? ''));
                if ((string) ($row['id'] ?? '') === $variantId || $vRef === $variantId) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedPvCount++;
                    } else {
                        $pvCount++;
                    }
                }
            }
            if ($pvCount > 0) {
                $counts['product_variants'] = $pvCount;
                $reasons[] = "Cannot delete: {$pvCount} tenant product variant(s) reference this central variant.";
            }
            if ($deletedPvCount > 0) {
                $counts['historical_variants'] = $deletedPvCount;
                $reasons[] = "Cannot delete: {$deletedPvCount} historical (soft-deleted) variant(s) reference this central variant.";
            }
        }

        $this->countVariantRefTable($variantId, 'outlet_products', 'outlet product record(s)', $counts, $reasons);
        $this->countVariantRefTable($variantId, 'inventory_batches', 'inventory batch record(s)', $counts, $reasons);
        $this->countVariantRefTable($variantId, 'purchase_bill_items', 'purchase bill item(s)', $counts, $reasons);
        $this->countVariantRefTable($variantId, 'invoice_items', 'sales invoice item(s)', $counts, $reasons);
        $this->countVariantRefTable($variantId, 'return_items', 'return item(s)', $counts, $reasons);
        $this->countVariantRefTable($variantId, 'goods_receipt_items', 'goods receipt item(s)', $counts, $reasons);

        return $this->formatResult(
            id: (string) $variant->id,
            name: (string) ($variant->variant_name ?: $variant->id),
            type: 'central_product_variant',
            status: $this->normalizeMasterStatus($variant->status, false),
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if a unit conversion rule can be safely deleted.
     */
    public function checkUnitConversionDependencies(string $id): ?array
    {
        if (! Schema::hasTable('unit_conversions')) {
            return null;
        }

        $conversion = UnitConversion::with(['fromUnit', 'toUnit'])->find($id);
        if (! $conversion) {
            return null;
        }

        $counts = [];
        $reasons = [];

        $fromUnit = trim((string) $conversion->from_unit_id);
        $toUnit = trim((string) $conversion->to_unit_id);
        $productId = $conversion->product_id !== null && trim((string) $conversion->product_id) !== ''
            ? trim((string) $conversion->product_id)
            : null;
        $businessTypeId = $conversion->business_type_id !== null && trim((string) $conversion->business_type_id) !== ''
            ? trim((string) $conversion->business_type_id)
            : null;

        // Businesses filtered if business_type_id scoped
        $matchingBusinessIds = null;
        if ($businessTypeId !== null && Schema::hasTable('businesses')) {
            $strippedBt = str_replace('BT-', '', $businessTypeId);
            $bizIds = [];
            foreach ($this->cursorDocumentRows('businesses', onlyNonDeleted: false) as $row) {
                $bt = trim((string) ($row['fields']['businessTypeId'] ?? $row['fields']['business_type_id'] ?? ($row['business_type_id'] ?? '')));
                if ($bt === $businessTypeId || ($strippedBt !== '' && $bt === $strippedBt)) {
                    $bId = (string) ($row['id'] ?? $row['business_id'] ?? '');
                    if ($bId !== '') {
                        $bizIds[$bId] = true;
                    }
                }
            }
            $matchingBusinessIds = $bizIds;
        }

        $productUnitMeta = [];

        if (Schema::hasTable('products')) {
            $prodCount = 0;
            foreach ($this->cursorDocumentRows('products', onlyNonDeleted: false) as $row) {
                $fields = $row['fields'];
                $rowId = (string) ($row['id'] ?? '');
                $baseUnit = $this->firstNonEmptyString([$row['base_unit_id'] ?? null, $fields['baseUnitId'] ?? null, $fields['base_unit_id'] ?? null]);
                if ($rowId !== '') {
                    $productUnitMeta[$rowId] = $baseUnit;
                }

                if ($matchingBusinessIds !== null) {
                    $rowBiz = $this->firstNonEmptyString([$row['business_id'] ?? null, $fields['businessId'] ?? null]);
                    if (! isset($matchingBusinessIds[$rowBiz])) {
                        continue;
                    }
                }

                if ($productId !== null) {
                    $masterId = $this->firstNonEmptyString([$row['master_product_id'] ?? null, $fields['masterProductId'] ?? null]);
                    $pId = $this->firstNonEmptyString([$row['product_id'] ?? null, $fields['productId'] ?? null]);
                    if ($rowId !== $productId && $masterId !== $productId && $pId !== $productId) {
                        continue;
                    }
                }

                $secondaryUnits = [
                    $this->firstNonEmptyString([$row['purchase_unit_id'] ?? null, $fields['purchaseUnitId'] ?? null, $fields['purchase_unit_id'] ?? null]),
                    $this->firstNonEmptyString([$row['default_sales_unit_id'] ?? null, $fields['defaultSalesUnitId'] ?? null, $fields['default_sales_unit_id'] ?? null]),
                    $this->firstNonEmptyString([$row['commercial_unit_id'] ?? null, $fields['commercialUnitId'] ?? null, $fields['commercial_unit_id'] ?? null]),
                    $this->firstNonEmptyString([$row['unit_id'] ?? null, $fields['unitId'] ?? null, $fields['unit_id'] ?? null]),
                ];
                if ($this->usesConversionUnitPair($fromUnit, $toUnit, $baseUnit, $secondaryUnits, $productId !== null)) {
                    $prodCount++;
                }
            }
            if ($prodCount > 0) {
                $counts['products'] = $prodCount;
                $reasons[] = "Cannot delete: {$prodCount} product(s) rely on this unit conversion pair.";
            }
        }

        if (Schema::hasTable('product_variants')) {
            $pvCount = 0;
            foreach ($this->cursorDocumentRows('product_variants', onlyNonDeleted: false) as $row) {
                $fields = $row['fields'];
                if ($matchingBusinessIds !== null) {
                    $rowBiz = $this->firstNonEmptyString([$row['business_id'] ?? null, $fields['businessId'] ?? null]);
                    if (! isset($matchingBusinessIds[$rowBiz])) {
                        continue;
                    }
                }
                $parentId = $this->firstNonEmptyString([$row['product_id'] ?? null, $fields['productId'] ?? null]);
                if ($productId !== null) {
                    $masterProd = $this->firstNonEmptyString([$fields['masterProductId'] ?? null]);
                    if ($parentId !== $productId && $masterProd !== $productId) {
                        continue;
                    }
                }
                $baseUnit = $this->firstNonEmptyString([$row['base_unit_id'] ?? null, $fields['baseUnitId'] ?? null, $fields['base_unit_id'] ?? null]);
                if ($baseUnit === '' && $parentId !== '' && isset($productUnitMeta[$parentId])) {
                    $baseUnit = $productUnitMeta[$parentId];
                }
                $secondaryUnits = [
                    $this->firstNonEmptyString([$row['purchase_unit_id'] ?? null, $fields['purchaseUnitId'] ?? null, $fields['purchase_unit_id'] ?? null]),
                    $this->firstNonEmptyString([$row['default_sales_unit_id'] ?? null, $fields['defaultSalesUnitId'] ?? null, $fields['default_sales_unit_id'] ?? null]),
                    $this->firstNonEmptyString([$row['commercial_unit_id'] ?? null, $fields['commercialUnitId'] ?? null, $fields['commercial_unit_id'] ?? null]),
                    $this->firstNonEmptyString([$row['unit_id'] ?? null, $fields['unitId'] ?? null, $fields['unit_id'] ?? null]),
                ];
                if ($this->usesConversionUnitPair($fromUnit, $toUnit, $baseUnit, $secondaryUnits, $productId !== null)) {
                    $pvCount++;
                }
            }
            if ($pvCount > 0) {
                $counts['product_variants'] = $pvCount;
                $reasons[] = "Cannot delete: {$pvCount} tenant variant(s) rely on this unit conversion pair.";
            }
        }

        if ($businessTypeId === null && Schema::hasTable('central_product_variants')) {
            $cpvCount = 0;
            $q = DB::table('central_product_variants')
                ->select(['id', 'central_product_id', 'base_unit_id', 'purchase_unit_id', 'default_sales_unit_id']);
            if ($productId !== null) {
                $q->where('central_product_id', $productId);
            }
            foreach ($q->cursor() as $cpv) {
                $base = trim((string) ($cpv->base_unit_id ?? ''));
                $pur = trim((string) ($cpv->purchase_unit_id ?? ''));
                $sales = trim((string) ($cpv->default_sales_unit_id ?? ''));
                if ($this->unitPairMatches($fromUnit, $toUnit, $base, $pur)
                    || $this->unitPairMatches($fromUnit, $toUnit, $base, $sales)
                    || ($productId !== null && ($base === $fromUnit || $base === $toUnit))) {
                    $cpvCount++;
                }
            }
            if ($cpvCount > 0) {
                $counts['central_product_variants'] = $cpvCount;
                $reasons[] = "Cannot delete: {$cpvCount} central product variant(s) rely on this unit conversion pair.";
            }
        }

        $this->countUnitConversionLineItems('invoice_items', 'sales invoice item(s)', $fromUnit, $toUnit, $productId, $matchingBusinessIds, $productUnitMeta, $counts, $reasons);
        $this->countUnitConversionLineItems('purchase_bill_items', 'purchase bill item(s)', $fromUnit, $toUnit, $productId, $matchingBusinessIds, $productUnitMeta, $counts, $reasons);
        $this->countUnitConversionLineItems('return_items', 'return item(s)', $fromUnit, $toUnit, $productId, $matchingBusinessIds, $productUnitMeta, $counts, $reasons);

        $fromLabel = $conversion->fromUnit?->name ?: $fromUnit;
        $toLabel = $conversion->toUnit?->name ?: $toUnit;
        $desc = trim((string) ($conversion->description ?? ''));
        $name = $desc !== '' ? $desc : "{$fromLabel} -> {$toLabel} ({$conversion->operator} {$conversion->conversion_factor})";

        return $this->formatResult(
            id: (string) $conversion->id,
            name: $name,
            type: 'unit_conversion',
            status: strtoupper((string) ($conversion->status ?? 'ACTIVE')) === 'ACTIVE' ? 'ACTIVE' : 'DISABLED',
            counts: $counts,
            reasons: $reasons,
        );
    }

    /**
     * Check if a category specification template can be safely deleted.
     */
    public function checkSpecificationTemplateDependencies(string $id): ?array
    {
        if (! Schema::hasTable('category_specification_templates')) {
            return null;
        }

        $template = CategorySpecificationTemplate::find($id);
        if (! $template) {
            return null;
        }

        $counts = [];
        $reasons = [];
        $fieldKey = (string) $template->field_key;
        $categoryId = (string) $template->category_id;

        if (Schema::hasTable('products')) {
            $prodValueCount = 0;
            $deletedProdValueCount = 0;
            foreach ($this->cursorDocumentRows('products', onlyNonDeleted: false) as $row) {
                $rowCat = trim((string) ($row['category_id'] ?? $row['fields']['categoryId'] ?? $row['fields']['category_id'] ?? ''));
                if ($rowCat !== $categoryId) {
                    continue;
                }
                $fields = $row['fields'];
                if ($this->payloadHasCustomFieldValue($fields, $fieldKey)
                    || $this->mapHasNonEmptyKey($fields['specifications'] ?? [], $fieldKey)
                    || $this->mapHasNonEmptyKey($fields['attributeValues'] ?? [], $fieldKey)) {
                    if ($this->isRowSoftDeleted($row)) {
                        $deletedProdValueCount++;
                    } else {
                        $prodValueCount++;
                    }
                }
            }
            if ($prodValueCount > 0) {
                $counts['product_values'] = $prodValueCount;
                $reasons[] = "Cannot delete: {$prodValueCount} product(s) store saved values for specification '{$template->field_label}'.";
            }
            if ($deletedProdValueCount > 0) {
                $counts['historical_product_values'] = $deletedProdValueCount;
                $reasons[] = "Cannot delete: {$deletedProdValueCount} historical (soft-deleted) product(s) preserve values for specification '{$template->field_label}'.";
            }
        }

        if (Schema::hasTable('central_product_variants') && Schema::hasTable('central_product_master_verified')) {
            $cpCategories = [];
            foreach ($this->cursorDocumentRows('central_product_master_verified', onlyNonDeleted: false) as $cpRow) {
                $cpCategories[(string) $cpRow['id']] = trim((string) ($cpRow['fields']['categoryId'] ?? $cpRow['fields']['category_id'] ?? ''));
            }
            $variantCount = 0;
            foreach (DB::table('central_product_variants')->select(['id', 'central_product_id', 'attribute_values'])->cursor() as $cpv) {
                if (($cpCategories[(string) $cpv->central_product_id] ?? '') !== $categoryId) {
                    continue;
                }
                $attrs = is_string($cpv->attribute_values)
                    ? (json_decode($cpv->attribute_values, true) ?: [])
                    : (is_array($cpv->attribute_values) ? $cpv->attribute_values : []);
                if ($this->mapHasNonEmptyKey($attrs, $fieldKey) || $this->mapHasNonEmptyKey($attrs['customAttributes'] ?? [], $fieldKey)) {
                    $variantCount++;
                }
            }
            if ($variantCount > 0) {
                $counts['central_variant_values'] = $variantCount;
                $reasons[] = "Cannot delete: {$variantCount} central variant(s) store values for specification '{$template->field_label}'.";
            }
        }

        return $this->formatResult(
            id: (string) $template->id,
            name: (string) ($template->field_label ?: $template->field_key ?: $id),
            type: 'specification_template',
            status: strtoupper((string) ($template->status ?? 'ACTIVE')) === 'ACTIVE' ? 'ACTIVE' : 'DISABLED',
            counts: $counts,
            reasons: $reasons,
        );
    }

    // =========================================================================
    // Backward-compatible throwing validators (delegating to structured checks)
    // =========================================================================

    public function validateBusinessTypeDeletion(string $id): void
    {
        $this->throwIfBlocked($this->checkBusinessTypeDependencies($id));
    }

    public function validateOutletTypeDeletion(string $id): void
    {
        $this->throwIfBlocked($this->checkOutletTypeDependencies($id));
    }

    public function validateCategoryDeletion(string $id): void
    {
        $this->throwIfBlocked($this->checkCategoryDependencies($id));
    }

    public function validateSubcategoryDeletion(string $id): void
    {
        $this->throwIfBlocked($this->checkSubcategoryDependencies($id));
    }

    public function validateBrandDeletion(string $id): void
    {
        $this->throwIfBlocked($this->checkBrandDependencies($id));
    }

    public function validateCentralProductDeletion(string $id): void
    {
        $this->throwIfBlocked($this->checkCentralProductDependencies($id));
    }

    public function validateSpecificationTemplateDeletion(string $id): void
    {
        $this->throwIfBlocked($this->checkSpecificationTemplateDependencies($id));
    }

    public function validateUnitConversionDeletion(string $id): void
    {
        $this->throwIfBlocked($this->checkUnitConversionDependencies($id));
    }

    public function validateCentralProductVariantDeletion(string $productId, string $variantId): void
    {
        $this->throwIfBlocked($this->checkCentralProductVariantDependencies($productId, $variantId));
    }

    private function throwIfBlocked(?array $result): void
    {
        if ($result !== null && ! ($result['can_delete'] ?? false)) {
            $messages = ! empty($result['block_reasons'])
                ? $result['block_reasons']
                : ['Cannot delete record because protected dependencies exist. You can disable it instead.'];
            throw ValidationException::withMessages([
                'deletion' => $messages,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formatResult(
        string $id,
        string $name,
        string $type,
        string $status,
        array $counts,
        array $reasons,
    ): array {
        return [
            'can_delete' => count($reasons) === 0,
            'status' => $status,
            'block_reasons' => array_values($reasons),
            'dependency_counts' => empty($counts) ? (object) [] : $counts,
            'record' => [
                'id' => $id,
                'name' => $name,
                'type' => $type,
                'status' => $status,
            ],
        ];
    }

    private function normalizeMasterStatus(?string $rawStatus, bool $isDeleted): string
    {
        if ($isDeleted) {
            return 'DELETED';
        }

        return strtoupper((string) ($rawStatus ?: 'ACTIVE')) === 'ACTIVE'
            ? 'ACTIVE'
            : 'DISABLED';
    }

    private function isRowSoftDeleted(array $row): bool
    {
        return ! empty($row['is_deleted'])
            || strtoupper((string) ($row['status'] ?? '')) === 'DELETED';
    }

    private function countProductRefTable(
        string $id,
        string $table,
        string $noun,
        array &$counts,
        array &$reasons,
    ): void {
        if (! Schema::hasTable($table)) {
            return;
        }
        $count = 0;
        foreach ($this->cursorDocumentRows($table, onlyNonDeleted: false) as $row) {
            $prodId = trim((string) ($row['product_id'] ?? $row['fields']['productId'] ?? $row['fields']['masterProductId'] ?? ''));
            $masterId = trim((string) ($row['master_product_id'] ?? $row['fields']['masterProductId'] ?? ''));
            if ($prodId === $id || $masterId === $id) {
                $count++;
            }
        }
        if ($count > 0) {
            $counts[$table] = $count;
            $reasons[] = "Cannot delete: {$count} {$noun} reference this central product.";
        }
    }

    private function countVariantRefTable(
        string $variantId,
        string $table,
        string $noun,
        array &$counts,
        array &$reasons,
    ): void {
        if (! Schema::hasTable($table)) {
            return;
        }
        $count = 0;
        foreach ($this->cursorDocumentRows($table, onlyNonDeleted: false) as $row) {
            $vId = trim((string) ($row['variant_id'] ?? $row['fields']['variantId'] ?? $row['fields']['masterVariantId'] ?? ''));
            if ($vId === $variantId) {
                $count++;
            }
        }
        if ($count > 0) {
            $counts[$table] = $count;
            $reasons[] = "Cannot delete: {$count} {$noun} reference this central variant.";
        }
    }

    private function countUnitConversionLineItems(
        string $table,
        string $noun,
        string $fromUnit,
        string $toUnit,
        ?string $productId,
        ?array $matchingBusinessIds,
        array $productUnitMeta,
        array &$counts,
        array &$reasons,
    ): void {
        if (! Schema::hasTable($table)) {
            return;
        }
        $candidateCols = [
            'id',
            'business_id',
            'product_id',
            'unit_id',
            'unit',
            'conversion_factor',
            'payload',
        ];
        $selectCols = array_values(array_filter($candidateCols, fn (string $c) => Schema::hasColumn($table, $c)));
        if (empty($selectCols)) {
            return;
        }

        $count = 0;
        foreach (DB::table($table)->select($selectCols)->cursor() as $row) {
            $arr = (array) $row;
            $fields = $this->decodeRawPayload($arr['payload'] ?? null);
            $rowProdId = trim((string) ($arr['product_id'] ?? $fields['productId'] ?? $fields['masterProductId'] ?? ''));
            if ($productId !== null && $rowProdId !== $productId) {
                continue;
            }
            if ($matchingBusinessIds !== null) {
                $rowBiz = trim((string) ($arr['business_id'] ?? $fields['businessId'] ?? ''));
                if ($rowBiz !== '' && ! isset($matchingBusinessIds[$rowBiz])) {
                    continue;
                }
            }

            $unitId = trim((string) ($arr['unit_id'] ?? $fields['unitId'] ?? ''));
            if ($unitId === '') {
                continue;
            }
            if ($productId !== null && ($unitId === $fromUnit || $unitId === $toUnit)) {
                $count++;
                continue;
            }

            $prodBase = $productUnitMeta[$rowProdId] ?? '';
            if ($this->unitPairMatches($fromUnit, $toUnit, $prodBase, $unitId)) {
                $count++;
            }
        }
        if ($count > 0) {
            $counts[$table] = $count;
            $reasons[] = "Cannot delete: {$count} {$noun} use units governed by this conversion rule.";
        }
    }

    /**
     * Resolve display name for a master record, preferring the SQL column and falling back safely to payload.fields.name.
     */
    private function resolveMasterRecordName(?string $sqlName, mixed $rawPayload, string $fallbackId): string
    {
        if ($sqlName !== null && trim($sqlName) !== '') {
            return $sqlName;
        }

        $decoded = $this->decodeRawPayload($rawPayload);
        $payloadName = $decoded['name'] ?? null;
        if (is_string($payloadName) && trim($payloadName) !== '') {
            return trim($payloadName);
        }

        return $fallbackId;
    }

    /**
     * Check whether a record's base unit paired with any secondary unit matches a conversion rule.
     *
     * @param  list<mixed>  $secondaryUnits
     */
    private function usesConversionUnitPair(
        string $fromUnit,
        string $toUnit,
        string $baseUnit,
        array $secondaryUnits,
        bool $allowProductScopedBaseMatch,
    ): bool {
        foreach ($secondaryUnits as $rawSecondary) {
            $secondary = trim((string) $rawSecondary);
            if ($secondary !== '' && $this->unitPairMatches($fromUnit, $toUnit, $baseUnit, $secondary)) {
                return true;
            }
        }

        return $allowProductScopedBaseMatch && ($baseUnit === $fromUnit || $baseUnit === $toUnit);
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function firstNonEmptyString(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if (! is_scalar($candidate)) {
                continue;
            }
            $trimmed = trim((string) $candidate);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return '';
    }

    private function unitPairMatches(string $fromUnit, string $toUnit, string $baseUnit, string $otherUnit): bool
    {
        if ($baseUnit === '' || $otherUnit === '' || $baseUnit === $otherUnit) {
            return false;
        }

        return ($baseUnit === $fromUnit && $otherUnit === $toUnit)
            || ($baseUnit === $toUnit && $otherUnit === $fromUnit);
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function cursorDocumentRows(string $table, bool $onlyNonDeleted = true): \Generator
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $candidateCols = [
            'id',
            'business_id',
            'product_id',
            'variant_id',
            'master_product_id',
            'category_id',
            'subcategory_id',
            'brand_id',
            'business_type_id',
            'business_sub_type_id',
            'base_unit_id',
            'purchase_unit_id',
            'default_sales_unit_id',
            'commercial_unit_id',
            'unit_id',
            'status',
            'is_deleted',
            'payload',
        ];
        $selectCols = array_values(array_filter($candidateCols, fn (string $col) => Schema::hasColumn($table, $col)));
        if (empty($selectCols)) {
            return;
        }

        $query = DB::table($table)->select($selectCols);
        if ($onlyNonDeleted && Schema::hasColumn($table, 'is_deleted')) {
            $query->where('is_deleted', 0);
        }

        foreach ($query->cursor() as $row) {
            $arr = (array) $row;
            $arr['fields'] = $this->decodeRawPayload($arr['payload'] ?? null);
            yield $arr;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeRawPayload(mixed $rawPayload): array
    {
        if (is_string($rawPayload)) {
            $decoded = json_decode($rawPayload, true);
            $rawPayload = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($rawPayload)) {
            return [];
        }

        $fields = $rawPayload['fields'] ?? $rawPayload;
        if (! is_array($fields)) {
            return [];
        }

        return SyncController::decodeFields($fields);
    }

    private function matchesFieldScope(
        string $rowBiz,
        string $rowCat,
        string $rowSub,
        ?string $defBiz,
        string $defCat,
        ?string $defSub,
        array $overrideLookup,
        array $overridingSubcategoryKeys = [],
    ): bool {
        if ($rowCat !== $defCat) {
            return false;
        }
        if ($defSub !== null && $rowSub !== $defSub) {
            return false;
        }
        if ($defSub === null && $rowSub !== '' && isset($overridingSubcategoryKeys[$rowSub])) {
            return false;
        }
        if ($defBiz !== null) {
            return $rowBiz === $defBiz;
        }
        if ($rowBiz !== '' && isset($overrideLookup[$rowBiz])) {
            return false;
        }

        return true;
    }

    private function payloadHasCustomFieldValue(array $fields, string $fieldKey): bool
    {
        $custom = $fields['customFields'] ?? $fields['custom_fields'] ?? null;
        if ($this->mapHasNonEmptyKey($custom, $fieldKey)) {
            return true;
        }

        $attrCustom = $fields['attributeValues']['customAttributes'] ?? $fields['attribute_values']['customAttributes'] ?? null;

        return $this->mapHasNonEmptyKey($attrCustom, $fieldKey);
    }

    private function mapHasNonEmptyKey(mixed $map, string $fieldKey): bool
    {
        if (! is_array($map) || ! array_key_exists($fieldKey, $map)) {
            return false;
        }

        $val = $map[$fieldKey];
        if ($val === null || $val === '') {
            return false;
        }
        if (is_array($val) && count($val) === 0) {
            return false;
        }

        return true;
    }
}
