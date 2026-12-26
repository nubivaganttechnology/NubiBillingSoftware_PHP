<?php

namespace App\Services;

use App\Models\ProductFieldConfigVersion;
use App\Models\ProductFieldDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductFieldConfigService
{
    public const PILOT_CATEGORY_ELECTRONICS = 'SYS_CATEGORY_ELECTRONICS';

    /**
     * Strict allowlist of declarative validation rule keys.
     * Any code, formula, SQL, or executable expression key is rejected.
     *
     * @var list<string>
     */
    private const ALLOWED_VALIDATION_RULE_KEYS = [
        'min_length',
        'max_length',
        'min',
        'max',
        'decimal_places',
        'min_date',
        'max_date',
        'min_selected',
        'max_selected',
        'placeholder',
        'help_text',
    ];

    /**
     * @var list<string>
     */
    private const RESERVED_FIELD_KEYS = [
        'id',
        'product_id',
        'business_id',
        'tenant_id',
        'outlet_id',
        '__proto__',
        'constructor',
        'prototype',
        'sql',
        'eval',
        'script',
    ];

    public function __construct(
        private readonly MasterDataAuditService $auditService,
        private readonly ?MasterDataDependencyService $dependencyService = null,
    ) {}

    /**
     * List field definitions for SuperUser management.
     *
     * @return array<string, mixed>
     */
    public function listForSuperUser(array $filters = []): array
    {
        if (! Schema::hasTable('product_field_definitions')) {
            return [
                'definitions' => [],
                'config_version' => 0,
                'supported_field_types' => ProductFieldDefinition::SUPPORTED_TYPES,
                'supported_entity_types' => ProductFieldDefinition::SUPPORTED_ENTITY_TYPES,
                'pilot_category_id' => self::PILOT_CATEGORY_ELECTRONICS,
            ];
        }

        $rawEntity = strtoupper(trim((string) ($filters['entity_type'] ?? ProductFieldDefinition::ENTITY_PRODUCT)));
        $entityType = $rawEntity === 'ALL'
            ? 'ALL'
            : $this->normalizeEntityType($rawEntity === '' ? ProductFieldDefinition::ENTITY_PRODUCT : $rawEntity);
        $categoryId = isset($filters['category_id']) ? trim((string) $filters['category_id']) : '';
        $rawSubcategory = isset($filters['subcategory_id']) ? trim((string) $filters['subcategory_id']) : '';
        $businessId = isset($filters['business_id']) ? trim((string) $filters['business_id']) : '';
        $includeGlobal = array_key_exists('include_global', $filters) ? (bool) $filters['include_global'] : true;
        $hasSubcatColumn = Schema::hasColumn('product_field_definitions', 'subcategory_scope_key');

        $query = ProductFieldDefinition::query();
        if ($entityType !== 'ALL') {
            $query->where('entity_type', $entityType);
        }

        if ($categoryId !== '' && strtoupper($categoryId) !== 'ALL') {
            $query->where('category_id', $categoryId);
        }

        $resolvedSubcatForVersion = null;
        if ($hasSubcatColumn && $rawSubcategory !== '' && strtoupper($rawSubcategory) !== 'ALL') {
            $subScopeFilter = in_array(strtoupper($rawSubcategory), ['NONE', 'CATEGORY_ONLY', ProductFieldDefinition::CATEGORY_SCOPE_KEY], true)
                ? ProductFieldDefinition::CATEGORY_SCOPE_KEY
                : $rawSubcategory;
            $query->where('subcategory_scope_key', $subScopeFilter);
            $resolvedSubcatForVersion = $subScopeFilter === ProductFieldDefinition::CATEGORY_SCOPE_KEY ? null : $subScopeFilter;
        }

        if ($businessId !== '') {
            if ($includeGlobal) {
                $query->where(function ($q) use ($businessId): void {
                    $q->whereNull('business_id')->orWhere('business_id', $businessId);
                });
            } else {
                $query->where('business_id', $businessId);
            }
        } elseif (! $includeGlobal) {
            $query->whereNotNull('business_id');
        }

        if (array_key_exists('is_enabled', $filters) && $filters['is_enabled'] !== null && $filters['is_enabled'] !== '') {
            $query->where('is_enabled', filter_var($filters['is_enabled'], FILTER_VALIDATE_BOOLEAN));
        }

        $query
            ->orderBy('entity_type')
            ->orderBy('category_id');
        if ($hasSubcatColumn) {
            $query->orderBy('subcategory_scope_key');
        }
        $rows = $query
            ->orderBy('display_order')
            ->orderBy('field_key')
            ->get();

        $configVersion = ($categoryId !== '' && strtoupper($categoryId) !== 'ALL')
            ? $this->getEffectiveConfigVersion(
                $businessId !== '' ? $businessId : null,
                $entityType === 'ALL' ? ProductFieldDefinition::ENTITY_PRODUCT : $entityType,
                $categoryId,
                $resolvedSubcatForVersion
            )
            : $this->getAggregateConfigVersion($entityType === 'ALL' ? null : $entityType);

        return [
            'definitions' => $rows->map(fn (ProductFieldDefinition $def): array => $def->toApiArray())->values()->all(),
            'config_version' => $configVersion,
            'supported_field_types' => ProductFieldDefinition::SUPPORTED_TYPES,
            'supported_entity_types' => ProductFieldDefinition::SUPPORTED_ENTITY_TYPES,
            'pilot_category_id' => self::PILOT_CATEGORY_ELECTRONICS,
        ];
    }

    /**
     * Resolve effective definitions for a specific business, entity type, category, and optional subcategory.
     * Strict tenant isolation: only global definitions or definitions owned by $businessId are eligible.
     * Specificity precedence (lowest -> highest):
     *   1. GLOBAL category
     *   2. BUSINESS category
     *   3. GLOBAL subcategory
     *   4. BUSINESS subcategory
     *
     * @return array{
     *     business_id: string,
     *     entity_type: string,
     *     category_id: string,
     *     subcategory_id: ?string,
     *     config_version: int,
     *     fields: list<array<string, mixed>>,
     *     disabled_keys: list<string>,
     * }
     */
    public function resolveForBusinessCategory(
        string $businessId,
        string $categoryId,
        bool $includeDisabled = false,
        string $entityType = ProductFieldDefinition::ENTITY_PRODUCT,
        ?string $subcategoryId = null,
    ): array {
        $normalizedBusiness = trim($businessId);
        $normalizedCategory = trim($categoryId);
        $normalizedSubcategory = ($subcategoryId !== null && trim($subcategoryId) !== '')
            ? trim($subcategoryId)
            : null;
        $normalizedEntity = $this->normalizeEntityType(
            trim($entityType) === '' ? ProductFieldDefinition::ENTITY_PRODUCT : $entityType
        );

        if ($normalizedCategory !== '' && $normalizedSubcategory !== null) {
            $this->assertSubcategoryMatchesCategoryIfPresent($normalizedSubcategory, $normalizedCategory);
        }

        if (! Schema::hasTable('product_field_definitions') || $normalizedBusiness === '' || $normalizedCategory === '') {
            return [
                'business_id' => $normalizedBusiness,
                'entity_type' => $normalizedEntity,
                'category_id' => $normalizedCategory,
                'subcategory_id' => $normalizedSubcategory,
                'config_version' => 0,
                'fields' => [],
                'disabled_keys' => [],
            ];
        }

        $hasSubcatColumn = Schema::hasColumn('product_field_definitions', 'subcategory_scope_key');
        $query = ProductFieldDefinition::query()
            ->where('entity_type', $normalizedEntity)
            ->where('category_id', $normalizedCategory)
            ->where(function ($q) use ($normalizedBusiness): void {
                $q->whereNull('business_id')->orWhere('business_id', $normalizedBusiness);
            });

        if ($hasSubcatColumn) {
            $subScopes = [ProductFieldDefinition::CATEGORY_SCOPE_KEY];
            if ($normalizedSubcategory !== null) {
                $subScopes[] = $normalizedSubcategory;
            }
            $query->whereIn('subcategory_scope_key', $subScopes);
        }

        $rows = $query
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        $resolvedByKey = [];
        $rankByKey = [];
        foreach ($rows as $row) {
            $key = (string) $row->field_key;
            $isBusinessScoped = $row->business_id !== null && $row->business_id !== '';
            $isSubcatScoped = $hasSubcatColumn && $row->subcategory_id !== null && trim((string) $row->subcategory_id) !== '';
            $rank = ($isSubcatScoped ? 2 : 0) + ($isBusinessScoped ? 1 : 0);

            if (! isset($resolvedByKey[$key]) || $rank >= $rankByKey[$key]) {
                $resolvedByKey[$key] = $row;
                $rankByKey[$key] = $rank;
            }
        }

        $effective = array_values($resolvedByKey);
        usort($effective, static function (ProductFieldDefinition $a, ProductFieldDefinition $b): int {
            $orderCmp = ((int) $a->display_order) <=> ((int) $b->display_order);

            return $orderCmp !== 0 ? $orderCmp : strcmp((string) $a->field_key, (string) $b->field_key);
        });

        $disabledKeys = [];
        $fields = [];
        foreach ($effective as $def) {
            if (! $def->is_enabled) {
                $disabledKeys[] = (string) $def->field_key;
                if (! $includeDisabled) {
                    continue;
                }
            }
            $fields[] = $def->toApiArray();
        }

        return [
            'business_id' => $normalizedBusiness,
            'entity_type' => $normalizedEntity,
            'category_id' => $normalizedCategory,
            'subcategory_id' => $normalizedSubcategory,
            'config_version' => $this->getEffectiveConfigVersion(
                $normalizedBusiness,
                $normalizedEntity,
                $normalizedCategory,
                $normalizedSubcategory
            ),
            'fields' => $fields,
            'disabled_keys' => $disabledKeys,
        ];
    }

    /**
     * Create a new persistent field definition.
     *
     * @param  array<string, mixed>  $input
     */
    public function createDefinition(array $input, ?string $actorId = null): ProductFieldDefinition
    {
        $entityType = $this->normalizeEntityType($input['entity_type'] ?? ProductFieldDefinition::ENTITY_PRODUCT);
        $categoryId = $this->assertValidCategoryId((string) ($input['category_id'] ?? ''));
        $subcategoryId = $this->normalizeAndValidateSubcategoryId($input['subcategory_id'] ?? null, $categoryId);
        $subcategoryScopeKey = ProductFieldDefinition::subcategoryScopeKeyFor($subcategoryId);
        $businessId = $this->normalizeAndValidateBusinessId($input['business_id'] ?? null);
        $scopeKey = ProductFieldDefinition::scopeKeyFor($businessId);
        $fieldKey = $this->normalizeFieldKey((string) ($input['field_key'] ?? ''));
        $fieldLabel = $this->normalizeFieldLabel((string) ($input['field_label'] ?? ''));
        $fieldType = $this->normalizeFieldType((string) ($input['field_type'] ?? ''));
        $options = $this->normalizeOptions($fieldType, $input['options'] ?? []);
        $validationRules = $this->normalizeValidationRules($fieldType, $input['validation_rules'] ?? []);
        $isRequired = (bool) ($input['is_required'] ?? false);
        $isEnabled = array_key_exists('is_enabled', $input) ? (bool) $input['is_enabled'] : true;
        $displayOrder = (int) ($input['display_order'] ?? 0);

        return DB::transaction(function () use (
            $businessId,
            $scopeKey,
            $entityType,
            $categoryId,
            $subcategoryId,
            $subcategoryScopeKey,
            $fieldKey,
            $fieldLabel,
            $fieldType,
            $options,
            $validationRules,
            $isRequired,
            $isEnabled,
            $displayOrder,
            $actorId
        ): ProductFieldDefinition {
            $duplicateQuery = ProductFieldDefinition::query()
                ->where('scope_key', $scopeKey)
                ->where('entity_type', $entityType)
                ->where('category_id', $categoryId)
                ->where('field_key', $fieldKey);
            if (Schema::hasColumn('product_field_definitions', 'subcategory_scope_key')) {
                $duplicateQuery->where('subcategory_scope_key', $subcategoryScopeKey);
            }
            $duplicate = $duplicateQuery->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'field_key' => ["Field key '{$fieldKey}' already exists for this category, subcategory, entity type, and scope."],
                ]);
            }

            $createPayload = [
                'id' => 'PFD_'.Str::upper(Str::random(16)),
                'business_id' => $businessId,
                'scope_key' => $scopeKey,
                'entity_type' => $entityType,
                'category_id' => $categoryId,
                'field_key' => $fieldKey,
                'field_label' => $fieldLabel,
                'field_type' => $fieldType,
                'is_required' => $isRequired,
                'is_enabled' => $isEnabled,
                'validation_rules' => $validationRules,
                'options' => $options,
                'display_order' => $displayOrder,
                'definition_version' => 1,
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ];
            if (Schema::hasColumn('product_field_definitions', 'subcategory_id')) {
                $createPayload['subcategory_id'] = $subcategoryId;
            }
            if (Schema::hasColumn('product_field_definitions', 'subcategory_scope_key')) {
                $createPayload['subcategory_scope_key'] = $subcategoryScopeKey;
            }

            $def = ProductFieldDefinition::query()->create($createPayload);

            $this->bumpConfigVersionLocked($scopeKey, $entityType, $categoryId, $subcategoryId);
            $this->auditService->log(
                'product_field_definitions',
                (string) $def->id,
                'CREATE',
                null,
                $def->toApiArray()
            );

            return $def->fresh();
        }, 3);
    }

    /**
     * Update an existing field definition while preserving field_key stability.
     *
     * @param  array<string, mixed>  $input
     */
    public function updateDefinition(string $id, array $input, ?string $actorId = null): ProductFieldDefinition
    {
        return DB::transaction(function () use ($id, $input, $actorId): ProductFieldDefinition {
            $def = ProductFieldDefinition::query()->where('id', $id)->lockForUpdate()->firstOrFail();
            $previous = $def->toApiArray();

            if (array_key_exists('field_key', $input)) {
                $requestedKey = $this->normalizeFieldKey((string) $input['field_key']);
                if ($requestedKey !== (string) $def->field_key) {
                    throw ValidationException::withMessages([
                        'field_key' => ['field_key is immutable after creation to preserve existing product records.'],
                    ]);
                }
            }

            if (array_key_exists('entity_type', $input)) {
                $requestedEntity = $this->normalizeEntityType((string) $input['entity_type']);
                if ($requestedEntity !== (string) $def->entity_type) {
                    throw ValidationException::withMessages([
                        'entity_type' => ['entity_type cannot be changed after creation.'],
                    ]);
                }
            }

            if (array_key_exists('category_id', $input)) {
                $requestedCat = $this->assertValidCategoryId((string) $input['category_id']);
                if ($requestedCat !== (string) $def->category_id) {
                    throw ValidationException::withMessages([
                        'category_id' => ['category_id cannot be changed after creation.'],
                    ]);
                }
            }

            if (array_key_exists('subcategory_id', $input)) {
                $requestedSub = $input['subcategory_id'] !== null && trim((string) $input['subcategory_id']) !== ''
                    ? trim((string) $input['subcategory_id'])
                    : null;
                $currentSub = $def->subcategory_id !== null && trim((string) $def->subcategory_id) !== ''
                    ? trim((string) $def->subcategory_id)
                    : null;
                if ($requestedSub !== $currentSub) {
                    throw ValidationException::withMessages([
                        'subcategory_id' => ['subcategory_id cannot be changed after creation.'],
                    ]);
                }
            }

            $fieldType = array_key_exists('field_type', $input)
                ? $this->normalizeFieldType((string) $input['field_type'])
                : (string) $def->field_type;
            $fieldLabel = array_key_exists('field_label', $input)
                ? $this->normalizeFieldLabel((string) $input['field_label'])
                : (string) $def->field_label;
            $rawOptions = array_key_exists('options', $input)
                ? $input['options']
                : ($def->options ?? []);
            $options = $this->normalizeOptions($fieldType, $rawOptions);
            $rawRules = array_key_exists('validation_rules', $input)
                ? ($input['validation_rules'] ?? [])
                : ($def->validation_rules ?? []);
            $validationRules = $this->normalizeValidationRules($fieldType, $rawRules);

            $def->field_label = $fieldLabel;
            $def->field_type = $fieldType;
            $def->options = $options;
            $def->validation_rules = $validationRules;
            if (array_key_exists('is_required', $input)) {
                $def->is_required = (bool) $input['is_required'];
            }
            if (array_key_exists('is_enabled', $input)) {
                $def->is_enabled = (bool) $input['is_enabled'];
            }
            if (array_key_exists('display_order', $input)) {
                $def->display_order = (int) $input['display_order'];
            }
            $def->definition_version = ((int) $def->definition_version) + 1;
            $def->updated_by = $actorId;
            $def->save();

            $this->bumpConfigVersionLocked(
                (string) $def->scope_key,
                (string) $def->entity_type,
                (string) $def->category_id,
                $def->subcategory_id
            );
            $fresh = $def->fresh();
            $this->auditService->log(
                'product_field_definitions',
                (string) $def->id,
                'UPDATE',
                $previous,
                $fresh->toApiArray()
            );

            return $fresh;
        }, 3);
    }

    /**
     * Enable or disable an existing definition without deleting historical product values.
     */
    public function toggleDefinition(string $id, bool $isEnabled, ?string $actorId = null): ProductFieldDefinition
    {
        return DB::transaction(function () use ($id, $isEnabled, $actorId): ProductFieldDefinition {
            /** @var ProductFieldDefinition $def */
            $def = ProductFieldDefinition::query()->where('id', $id)->lockForUpdate()->firstOrFail();
            $previous = $def->toApiArray();

            $def->is_enabled = $isEnabled;
            $def->definition_version = ((int) $def->definition_version) + 1;
            $def->updated_by = $actorId;
            $def->save();

            $this->bumpConfigVersionLocked(
                (string) $def->scope_key,
                (string) $def->entity_type,
                (string) $def->category_id,
                $def->subcategory_id
            );
            $fresh = $def->fresh();
            $this->auditService->log(
                'product_field_definitions',
                (string) $def->id,
                $isEnabled ? 'ACTIVATE' : 'DEACTIVATE',
                $previous,
                $fresh->toApiArray()
            );

            return $fresh;
        }, 3);
    }

    /**
     * Check safe deletion dependencies for a product or variant field definition.
     *
     * @return array<string, mixed>|null
     */
    public function checkDependencies(string $id): ?array
    {
        $deps = $this->dependencyService ?? app(MasterDataDependencyService::class);

        return $deps->checkProductFieldDefinitionDependencies($id);
    }

    /**
     * Safely delete an unused field definition inside a locked transaction.
     * Never cascades or deletes historical product/variant values.
     *
     * @return array<string, mixed>
     */
    public function deleteDefinition(string $id, ?string $actorId = null): array
    {
        $deps = $this->dependencyService ?? app(MasterDataDependencyService::class);

        return DB::transaction(function () use ($id, $actorId, $deps): array {
            /** @var ProductFieldDefinition|null $def */
            $def = ProductFieldDefinition::query()->where('id', $id)->lockForUpdate()->first();
            if (! $def) {
                return [
                    'found' => false,
                    'can_delete' => false,
                    'check' => null,
                ];
            }

            $check = $deps->checkProductFieldDefinitionDependencies($id);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return [
                    'found' => true,
                    'can_delete' => false,
                    'check' => $check,
                ];
            }

            $previous = $def->toApiArray();
            $scopeKey = (string) $def->scope_key;
            $entityType = (string) $def->entity_type;
            $categoryId = (string) $def->category_id;
            $subcategoryId = $def->subcategory_id;

            $def->delete();

            $configVersion = $this->bumpConfigVersionLocked(
                $scopeKey,
                $entityType,
                $categoryId,
                $subcategoryId
            );

            $this->auditService->log(
                'product_field_definitions',
                $id,
                'DELETE',
                $previous,
                [
                    'deleted' => true,
                    'deleted_by' => $actorId,
                    'config_version' => $configVersion,
                ]
            );

            return [
                'found' => true,
                'can_delete' => true,
                'config_version' => $configVersion,
                'id' => $id,
            ];
        }, 3);
    }

    /**
     * Reorder field definitions deterministically within one entity type, category, optional subcategory & scope.
     *
     * @param  list<string>  $orderedIds
     * @return list<array<string, mixed>>
     */
    public function reorderDefinitions(
        string $categoryId,
        ?string $businessId,
        array $orderedIds,
        ?string $actorId = null,
        string $entityType = ProductFieldDefinition::ENTITY_PRODUCT,
        ?string $subcategoryId = null,
    ): array {
        $normalizedEntity = $this->normalizeEntityType(
            trim($entityType) === '' ? ProductFieldDefinition::ENTITY_PRODUCT : $entityType
        );
        $normalizedCat = $this->assertValidCategoryId($categoryId);
        $normalizedSubcat = $this->normalizeAndValidateSubcategoryId($subcategoryId, $normalizedCat);
        $subScopeKey = ProductFieldDefinition::subcategoryScopeKeyFor($normalizedSubcat);
        $normalizedBiz = $this->normalizeAndValidateBusinessId($businessId);
        $scopeKey = ProductFieldDefinition::scopeKeyFor($normalizedBiz);
        $cleanIds = array_values(array_unique(array_filter(array_map(
            static fn ($id): string => trim((string) $id),
            $orderedIds
        ), static fn (string $id): bool => $id !== '')));

        if (empty($cleanIds)) {
            throw ValidationException::withMessages([
                'ordered_ids' => ['ordered_ids must contain at least one field definition ID.'],
            ]);
        }

        return DB::transaction(function () use (
            $normalizedEntity,
            $normalizedCat,
            $normalizedSubcat,
            $subScopeKey,
            $scopeKey,
            $cleanIds,
            $actorId
        ): array {
            $defsQuery = ProductFieldDefinition::query()
                ->whereIn('id', $cleanIds)
                ->where('entity_type', $normalizedEntity)
                ->where('category_id', $normalizedCat)
                ->where('scope_key', $scopeKey);
            if (Schema::hasColumn('product_field_definitions', 'subcategory_scope_key')) {
                $defsQuery->where('subcategory_scope_key', $subScopeKey);
            }
            $defs = $defsQuery
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($defs->count() !== count($cleanIds)) {
                throw ValidationException::withMessages([
                    'ordered_ids' => ['All reordered field IDs must belong to the target entity type, category, subcategory, and scope.'],
                ]);
            }

            $updated = [];
            foreach ($cleanIds as $idx => $defId) {
                /** @var ProductFieldDefinition $def */
                $def = $defs->get($defId);
                $def->display_order = ($idx + 1) * 10;
                $def->definition_version = ((int) $def->definition_version) + 1;
                $def->updated_by = $actorId;
                $def->save();
                $updated[] = $def->fresh()->toApiArray();
            }

            $this->bumpConfigVersionLocked($scopeKey, $normalizedEntity, $normalizedCat, $normalizedSubcat);
            $this->auditService->log(
                'product_field_definitions',
                "{$normalizedEntity}:{$normalizedCat}:{$subScopeKey}:{$scopeKey}",
                'REORDER',
                null,
                ['ordered_ids' => $cleanIds]
            );

            return $updated;
        }, 3);
    }

    /**
     * Backward-compatible wrapper validating PRODUCT entity custom fields.
     *
     * @param  array<string, mixed>  $submittedValues
     * @param  array<string, mixed>  $existingValues
     * @return array{values: array<string, mixed>, config_version: int, has_definitions: bool}
     */
    public function validateProductCustomFields(
        string $businessId,
        ?string $categoryId,
        array $submittedValues,
        array $existingValues = [],
        bool $isUpdate = false,
        ?string $subcategoryId = null,
    ): array {
        return $this->validateEntityCustomFields(
            businessId: $businessId,
            entityType: ProductFieldDefinition::ENTITY_PRODUCT,
            categoryId: $categoryId,
            subcategoryId: $subcategoryId,
            submittedValues: $submittedValues,
            existingValues: $existingValues,
            isUpdate: $isUpdate,
        );
    }

    /**
     * Validate and sanitize submitted custom field values for a PRODUCT or VARIANT against active definitions.
     *
     * @param  array<string, mixed>  $submittedValues
     * @param  array<string, mixed>  $existingValues
     * @return array{values: array<string, mixed>, config_version: int, has_definitions: bool}
     */
    public function validateEntityCustomFields(
        string $businessId,
        string $entityType,
        ?string $categoryId,
        ?string $subcategoryId,
        array $submittedValues,
        array $existingValues = [],
        bool $isUpdate = false,
    ): array {
        $normalizedEntity = $this->normalizeEntityType(
            trim($entityType) === '' ? ProductFieldDefinition::ENTITY_PRODUCT : $entityType
        );
        $normalizedCat = $categoryId !== null ? trim($categoryId) : '';
        $normalizedSubcat = ($subcategoryId !== null && trim($subcategoryId) !== '') ? trim($subcategoryId) : null;

        if ($normalizedCat === '' || ! Schema::hasTable('product_field_definitions')) {
            if (! empty($submittedValues) && ! $isUpdate) {
                $firstKey = (string) array_key_first($submittedValues);
                throw ValidationException::withMessages([
                    "custom_fields.{$firstKey}" => ['Custom fields require a valid configured category.'],
                ]);
            }

            return [
                'values' => $existingValues,
                'config_version' => 0,
                'has_definitions' => false,
            ];
        }

        $resolved = $this->resolveForBusinessCategory(
            businessId: $businessId,
            categoryId: $normalizedCat,
            includeDisabled: true,
            entityType: $normalizedEntity,
            subcategoryId: $normalizedSubcat,
        );
        $defsByKey = [];
        foreach ($resolved['fields'] as $def) {
            $defsByKey[(string) $def['field_key']] = $def;
        }

        if (empty($defsByKey) && empty($submittedValues) && empty($existingValues)) {
            return [
                'values' => [],
                'config_version' => (int) $resolved['config_version'],
                'has_definitions' => false,
            ];
        }

        $errors = [];
        $sanitized = [];

        // Preserve historical values for disabled or deleted (obsolete) fields on update unless explicitly removed.
        foreach ($existingValues as $existingKey => $existingVal) {
            $keyStr = (string) $existingKey;
            $def = $defsByKey[$keyStr] ?? null;
            if ($def === null || ! (bool) $def['is_enabled']) {
                $sanitized[$keyStr] = $existingVal;
            }
        }

        // Check submitted keys for unknown/cross-tenant or disabled tampering.
        foreach ($submittedValues as $rawKey => $rawValue) {
            $key = trim((string) $rawKey);
            $def = $defsByKey[$key] ?? null;

            if ($def === null) {
                if ($isUpdate && array_key_exists($key, $existingValues) && $existingValues[$key] === $rawValue) {
                    $sanitized[$key] = $rawValue;
                    continue;
                }
                $errors["custom_fields.{$key}"][] = "Unknown or unauthorized custom field '{$key}' for this business, entity type, category, and subcategory.";
                continue;
            }

            if (! (bool) $def['is_enabled']) {
                $unchangedHistorical = $isUpdate
                    && array_key_exists($key, $existingValues)
                    && $existingValues[$key] === $rawValue;
                if ($unchangedHistorical) {
                    $sanitized[$key] = $rawValue;
                    continue;
                }
                if ($rawValue !== null && $rawValue !== '' && $rawValue !== []) {
                    $errors["custom_fields.{$key}"][] = "Field '{$def['field_label']}' is currently disabled and cannot accept new values.";
                }
            }
        }

        // Validate every active enabled field definition.
        foreach ($defsByKey as $key => $def) {
            if (! (bool) $def['is_enabled']) {
                continue;
            }

            $hasSubmitted = array_key_exists($key, $submittedValues);
            if ($isUpdate && ! $hasSubmitted && array_key_exists($key, $existingValues)) {
                $rawVal = $existingValues[$key];
            } else {
                $rawVal = $hasSubmitted ? $submittedValues[$key] : null;
            }

            $isEmpty = $this->isEmptyForType((string) $def['field_type'], $rawVal);
            if ((bool) $def['is_required'] && $isEmpty) {
                $errors["custom_fields.{$key}"][] = "Field '{$def['field_label']}' is required.";
                continue;
            }

            if ($isEmpty) {
                continue;
            }

            $rules = is_array($def['validation_rules'] ?? null) ? $def['validation_rules'] : [];
            $options = is_array($def['options'] ?? null) ? $def['options'] : [];
            [$valid, $normalizedVal, $msg] = $this->validateSingleValue(
                (string) $def['field_label'],
                (string) $def['field_type'],
                $rawVal,
                $rules,
                $options
            );
            if (! $valid) {
                $errors["custom_fields.{$key}"][] = $msg;
                continue;
            }

            $sanitized[$key] = $normalizedVal;
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'values' => $sanitized,
            'config_version' => (int) $resolved['config_version'],
            'has_definitions' => true,
        ];
    }

    public function getEffectiveConfigVersion(
        ?string $businessId,
        string $entityType,
        string $categoryId,
        ?string $subcategoryId = null,
    ): int {
        if (! Schema::hasTable('product_field_config_versions')) {
            return 0;
        }

        $scopes = [ProductFieldDefinition::GLOBAL_SCOPE_KEY];
        if ($businessId !== null && trim($businessId) !== '') {
            $scopes[] = trim($businessId);
        }

        $query = ProductFieldConfigVersion::query()
            ->where('entity_type', $entityType)
            ->where('category_id', $categoryId)
            ->whereIn('scope_key', array_values(array_unique($scopes)));

        if (Schema::hasColumn('product_field_config_versions', 'subcategory_scope_key')) {
            $subScopes = [ProductFieldDefinition::CATEGORY_SCOPE_KEY];
            $cleanSub = $subcategoryId !== null ? trim($subcategoryId) : '';
            if ($cleanSub !== '') {
                $subScopes[] = $cleanSub;
            }
            $query->whereIn('subcategory_scope_key', array_values(array_unique($subScopes)));
        }

        return (int) $query->sum('config_version');
    }

    private function getAggregateConfigVersion(?string $entityType): int
    {
        if (! Schema::hasTable('product_field_config_versions')) {
            return 0;
        }

        $query = ProductFieldConfigVersion::query();
        if ($entityType !== null && $entityType !== '') {
            $query->where('entity_type', $entityType);
        }

        return (int) $query->sum('config_version');
    }

    private function bumpConfigVersionLocked(
        string $scopeKey,
        string $entityType,
        string $categoryId,
        ?string $subcategoryId = null,
    ): int {
        $normalizedSub = $subcategoryId !== null && trim($subcategoryId) !== '' ? trim($subcategoryId) : null;
        $subScopeKey = ProductFieldDefinition::subcategoryScopeKeyFor($normalizedSub);
        $hasSubcatColumn = Schema::hasColumn('product_field_config_versions', 'subcategory_scope_key');

        $query = ProductFieldConfigVersion::query()
            ->where('scope_key', $scopeKey)
            ->where('entity_type', $entityType)
            ->where('category_id', $categoryId);
        if ($hasSubcatColumn) {
            $query->where('subcategory_scope_key', $subScopeKey);
        }

        $row = $query->lockForUpdate()->first();

        if (! $row) {
            $createData = [
                'scope_key' => $scopeKey,
                'entity_type' => $entityType,
                'category_id' => $categoryId,
                'config_version' => 1,
            ];
            if ($hasSubcatColumn) {
                $createData['subcategory_scope_key'] = $subScopeKey;
            }
            if (Schema::hasColumn('product_field_config_versions', 'subcategory_id')) {
                $createData['subcategory_id'] = $normalizedSub;
            }
            ProductFieldConfigVersion::query()->create($createData);

            return 1;
        }

        $row->config_version = ((int) $row->config_version) + 1;
        $row->save();

        return (int) $row->config_version;
    }

    private function normalizeEntityType(mixed $raw): string
    {
        $upper = strtoupper(trim((string) $raw));
        if (! in_array($upper, ProductFieldDefinition::SUPPORTED_ENTITY_TYPES, true)) {
            throw ValidationException::withMessages([
                'entity_type' => ['Unsupported entity_type. Allowed: '.implode(', ', ProductFieldDefinition::SUPPORTED_ENTITY_TYPES).'.'],
            ]);
        }

        return $upper;
    }

    private function normalizeAndValidateSubcategoryId(mixed $raw, string $categoryId): ?string
    {
        $trimmed = $raw !== null ? trim((string) $raw) : '';
        if ($trimmed === '') {
            return null;
        }

        if (Schema::hasTable('product_subcategories')) {
            $subcat = DB::table('product_subcategories')
                ->where('id', $trimmed)
                ->where('is_deleted', 0)
                ->first(['id', 'category_id']);
            if (! $subcat) {
                throw ValidationException::withMessages([
                    'subcategory_id' => ["Subcategory '{$trimmed}' was not found."],
                ]);
            }
            if ((string) ($subcat->category_id ?? '') !== $categoryId) {
                throw ValidationException::withMessages([
                    'subcategory_id' => ["Subcategory '{$trimmed}' belongs to category '{$subcat->category_id}', not '{$categoryId}'."],
                ]);
            }
        }

        return $trimmed;
    }

    private function assertSubcategoryMatchesCategoryIfPresent(string $subcategoryId, string $categoryId): void
    {
        if (! Schema::hasTable('product_subcategories')) {
            return;
        }
        $subcat = DB::table('product_subcategories')
            ->where('id', $subcategoryId)
            ->where('is_deleted', 0)
            ->first(['id', 'category_id']);
        if ($subcat && (string) ($subcat->category_id ?? '') !== $categoryId) {
            throw ValidationException::withMessages([
                'subcategory_id' => ["Subcategory '{$subcategoryId}' belongs to category '{$subcat->category_id}', not '{$categoryId}'."],
            ]);
        }
    }

    private function assertValidCategoryId(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                'category_id' => ['category_id is required.'],
            ]);
        }

        if (Schema::hasTable('product_categories')) {
            $exists = DB::table('product_categories')
                ->where('id', $trimmed)
                ->where('is_deleted', 0)
                ->exists();
            if (! $exists) {
                throw ValidationException::withMessages([
                    'category_id' => ["Category '{$trimmed}' was not found."],
                ]);
            }
        }

        return $trimmed;
    }

    private function normalizeAndValidateBusinessId(mixed $raw): ?string
    {
        $trimmed = $raw !== null ? trim((string) $raw) : '';
        if ($trimmed === '') {
            return null;
        }

        if (Schema::hasTable('businesses')) {
            $exists = DB::table('businesses')
                ->where('id', $trimmed)
                ->where('is_deleted', 0)
                ->exists();
            if (! $exists) {
                throw ValidationException::withMessages([
                    'business_id' => ["Business '{$trimmed}' was not found."],
                ]);
            }
        }

        return $trimmed;
    }

    private function normalizeFieldKey(string $raw): string
    {
        $normalized = strtolower(trim($raw));
        if (! preg_match('/^[a-z][a-z0-9_]{1,63}$/', $normalized)) {
            throw ValidationException::withMessages([
                'field_key' => ['field_key must be lowercase snake_case (2-64 chars: a-z, 0-9, _ starting with a letter).'],
            ]);
        }
        if (in_array($normalized, self::RESERVED_FIELD_KEYS, true)) {
            throw ValidationException::withMessages([
                'field_key' => ["field_key '{$normalized}' is reserved and cannot be used."],
            ]);
        }

        return $normalized;
    }

    private function normalizeFieldLabel(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || mb_strlen($trimmed) > 120) {
            throw ValidationException::withMessages([
                'field_label' => ['field_label must be between 1 and 120 characters.'],
            ]);
        }

        return $trimmed;
    }

    private function normalizeFieldType(string $raw): string
    {
        $upper = strtoupper(trim($raw));
        if (! in_array($upper, ProductFieldDefinition::SUPPORTED_TYPES, true)) {
            throw ValidationException::withMessages([
                'field_type' => ['Unsupported field_type. Allowed: '.implode(', ', ProductFieldDefinition::SUPPORTED_TYPES)],
            ]);
        }

        return $upper;
    }

    /**
     * @return list<string>
     */
    private function normalizeOptions(string $fieldType, mixed $rawOptions): array
    {
        $isChoiceType = in_array($fieldType, [ProductFieldDefinition::TYPE_DROPDOWN, ProductFieldDefinition::TYPE_MULTI_SELECT], true);
        if (! $isChoiceType) {
            return [];
        }

        if (! is_array($rawOptions)) {
            throw ValidationException::withMessages([
                'options' => ["options must be a non-empty array for {$fieldType} fields."],
            ]);
        }

        $clean = [];
        $seen = [];
        foreach ($rawOptions as $opt) {
            if (is_array($opt)) {
                throw ValidationException::withMessages([
                    'options' => ['Each option must be a plain scalar string value.'],
                ]);
            }
            $val = trim((string) $opt);
            if ($val === '' || mb_strlen($val) > 120) {
                throw ValidationException::withMessages([
                    'options' => ['Options must be non-empty strings of at most 120 characters.'],
                ]);
            }
            $lower = mb_strtolower($val);
            if (isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $clean[] = $val;
        }

        if (empty($clean) || count($clean) > 100) {
            throw ValidationException::withMessages([
                'options' => ["{$fieldType} fields require between 1 and 100 unique options."],
            ]);
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeValidationRules(string $fieldType, mixed $rawRules): array
    {
        if ($rawRules === null || $rawRules === '') {
            return [];
        }
        if (! is_array($rawRules)) {
            throw ValidationException::withMessages([
                'validation_rules' => ['validation_rules must be an associative array of static constraints.'],
            ]);
        }

        $clean = [];
        foreach ($rawRules as $rawKey => $value) {
            $key = trim((string) $rawKey);
            if (! in_array($key, self::ALLOWED_VALIDATION_RULE_KEYS, true)) {
                throw ValidationException::withMessages([
                    'validation_rules' => ["Unsupported or unsafe validation rule '{$key}'. Dynamic code, SQL, or expressions are prohibited."],
                ]);
            }
            if ($value === null || $value === '') {
                continue;
            }

            switch ($key) {
                case 'min_length':
                case 'max_length':
                case 'min_selected':
                case 'max_selected':
                case 'decimal_places':
                    if (is_bool($value) || filter_var($value, FILTER_VALIDATE_INT) === false) {
                        throw ValidationException::withMessages([
                            "validation_rules.{$key}" => ["{$key} must be an integer."],
                        ]);
                    }
                    $intVal = (int) $value;
                    if ($key === 'decimal_places' && ($intVal < 0 || $intVal > 6)) {
                        throw ValidationException::withMessages([
                            'validation_rules.decimal_places' => ['decimal_places must be between 0 and 6.'],
                        ]);
                    }
                    if ($intVal < 0 || $intVal > 100000) {
                        throw ValidationException::withMessages([
                            "validation_rules.{$key}" => ["{$key} is out of allowed bounds (0-100000)."],
                        ]);
                    }
                    $clean[$key] = $intVal;
                    break;

                case 'min':
                case 'max':
                    if (is_bool($value) || ! is_numeric($value) || ! is_finite((float) $value)) {
                        throw ValidationException::withMessages([
                            "validation_rules.{$key}" => ["{$key} must be a finite numeric value."],
                        ]);
                    }
                    $clean[$key] = $fieldType === ProductFieldDefinition::TYPE_NUMBER ? (int) $value : (float) $value;
                    break;

                case 'min_date':
                case 'max_date':
                    $strDate = trim((string) $value);
                    if (! $this->isValidIsoDate($strDate)) {
                        throw ValidationException::withMessages([
                            "validation_rules.{$key}" => ["{$key} must be a valid YYYY-MM-DD date."],
                        ]);
                    }
                    $clean[$key] = $strDate;
                    break;

                case 'placeholder':
                case 'help_text':
                    if (is_array($value)) {
                        throw ValidationException::withMessages([
                            "validation_rules.{$key}" => ["{$key} must be plain text."],
                        ]);
                    }
                    $txt = trim((string) $value);
                    if (mb_strlen($txt) > 255) {
                        throw ValidationException::withMessages([
                            "validation_rules.{$key}" => ["{$key} must be at most 255 characters."],
                        ]);
                    }
                    $clean[$key] = $txt;
                    break;
            }
        }

        if (isset($clean['min_length'], $clean['max_length']) && $clean['min_length'] > $clean['max_length']) {
            throw ValidationException::withMessages([
                'validation_rules' => ['min_length cannot exceed max_length.'],
            ]);
        }
        if (isset($clean['min'], $clean['max']) && $clean['min'] > $clean['max']) {
            throw ValidationException::withMessages([
                'validation_rules' => ['min cannot exceed max.'],
            ]);
        }
        if (isset($clean['min_date'], $clean['max_date']) && strcmp($clean['min_date'], $clean['max_date']) > 0) {
            throw ValidationException::withMessages([
                'validation_rules' => ['min_date cannot be later than max_date.'],
            ]);
        }
        if (isset($clean['min_selected'], $clean['max_selected']) && $clean['min_selected'] > $clean['max_selected']) {
            throw ValidationException::withMessages([
                'validation_rules' => ['min_selected cannot exceed max_selected.'],
            ]);
        }

        return $clean;
    }

    private function isEmptyForType(string $fieldType, mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        if ($fieldType === ProductFieldDefinition::TYPE_BOOLEAN) {
            return is_string($value) && trim($value) === '';
        }
        if ($fieldType === ProductFieldDefinition::TYPE_MULTI_SELECT) {
            return is_array($value) ? count($value) === 0 : trim((string) $value) === '';
        }

        return is_string($value) && trim($value) === '';
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $options
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function validateSingleValue(
        string $label,
        string $fieldType,
        mixed $raw,
        array $rules,
        array $options,
    ): array {
        switch ($fieldType) {
            case ProductFieldDefinition::TYPE_TEXT:
                if (is_array($raw) || is_object($raw)) {
                    return [false, null, "{$label} must be a text value."];
                }
                $str = trim((string) $raw);
                $minLen = isset($rules['min_length']) ? (int) $rules['min_length'] : 0;
                $maxLen = isset($rules['max_length']) ? (int) $rules['max_length'] : 1000;
                $len = mb_strlen($str);
                if ($len < $minLen) {
                    return [false, null, "{$label} must be at least {$minLen} characters."];
                }
                if ($len > $maxLen) {
                    return [false, null, "{$label} must be at most {$maxLen} characters."];
                }

                return [true, $str, null];

            case ProductFieldDefinition::TYPE_NUMBER:
                if (is_bool($raw) || is_array($raw) || is_object($raw) || filter_var($raw, FILTER_VALIDATE_INT) === false) {
                    return [false, null, "{$label} must be a whole integer."];
                }
                $num = (int) $raw;
                if (isset($rules['min']) && $num < (int) $rules['min']) {
                    return [false, null, "{$label} must be at least {$rules['min']}."];
                }
                if (isset($rules['max']) && $num > (int) $rules['max']) {
                    return [false, null, "{$label} must be at most {$rules['max']}."];
                }

                return [true, $num, null];

            case ProductFieldDefinition::TYPE_DECIMAL:
                if (is_bool($raw) || is_array($raw) || is_object($raw) || ! is_numeric($raw) || ! is_finite((float) $raw)) {
                    return [false, null, "{$label} must be a valid decimal number."];
                }
                $dec = (float) $raw;
                if (isset($rules['min']) && $dec < (float) $rules['min']) {
                    return [false, null, "{$label} must be at least {$rules['min']}."];
                }
                if (isset($rules['max']) && $dec > (float) $rules['max']) {
                    return [false, null, "{$label} must be at most {$rules['max']}."];
                }
                $places = isset($rules['decimal_places']) ? (int) $rules['decimal_places'] : 2;
                if (preg_match('/^-?\d+(?:\.(\d+))?$/', trim((string) $raw), $m) === 1 && isset($m[1]) && strlen($m[1]) > $places) {
                    return [false, null, "{$label} allows at most {$places} decimal place(s)."];
                }

                return [true, round($dec, $places), null];

            case ProductFieldDefinition::TYPE_BOOLEAN:
                $parsed = $this->parseStrictBoolean($raw);
                if ($parsed === null) {
                    return [false, null, "{$label} must be true or false."];
                }

                return [true, $parsed, null];

            case ProductFieldDefinition::TYPE_DATE:
                if (is_array($raw) || is_object($raw)) {
                    return [false, null, "{$label} must be a valid YYYY-MM-DD date."];
                }
                $dateStr = trim((string) $raw);
                if (! $this->isValidIsoDate($dateStr)) {
                    return [false, null, "{$label} must be a valid YYYY-MM-DD date."];
                }
                if (isset($rules['min_date']) && strcmp($dateStr, (string) $rules['min_date']) < 0) {
                    return [false, null, "{$label} cannot be earlier than {$rules['min_date']}."];
                }
                if (isset($rules['max_date']) && strcmp($dateStr, (string) $rules['max_date']) > 0) {
                    return [false, null, "{$label} cannot be later than {$rules['max_date']}."];
                }

                return [true, $dateStr, null];

            case ProductFieldDefinition::TYPE_DROPDOWN:
                if (is_array($raw) || is_object($raw)) {
                    return [false, null, "{$label} must be a single option string."];
                }
                $selected = trim((string) $raw);
                if (! in_array($selected, $options, true)) {
                    return [false, null, "{$label} has an invalid option '{$selected}'."];
                }

                return [true, $selected, null];

            case ProductFieldDefinition::TYPE_MULTI_SELECT:
                if (! is_array($raw)) {
                    return [false, null, "{$label} must be an array of selected options."];
                }
                $selected = [];
                $seen = [];
                foreach ($raw as $item) {
                    if (is_array($item) || is_object($item)) {
                        return [false, null, "{$label} selections must be scalar option strings."];
                    }
                    $optStr = trim((string) $item);
                    if (! in_array($optStr, $options, true)) {
                        return [false, null, "{$label} contains invalid option '{$optStr}'."];
                    }
                    if (! isset($seen[$optStr])) {
                        $seen[$optStr] = true;
                        $selected[] = $optStr;
                    }
                }
                if (isset($rules['min_selected']) && count($selected) < (int) $rules['min_selected']) {
                    return [false, null, "{$label} requires at least {$rules['min_selected']} selection(s)."];
                }
                if (isset($rules['max_selected']) && count($selected) > (int) $rules['max_selected']) {
                    return [false, null, "{$label} allows at most {$rules['max_selected']} selection(s)."];
                }

                return [true, $selected, null];
        }

        return [false, null, "Unsupported field type for {$label}."];
    }

    private function parseStrictBoolean(mixed $raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if ($raw === 1 || $raw === '1') {
            return true;
        }
        if ($raw === 0 || $raw === '0') {
            return false;
        }
        if (is_string($raw)) {
            $lower = strtolower(trim($raw));
            if ($lower === 'true') {
                return true;
            }
            if ($lower === 'false') {
                return false;
            }
        }

        return null;
    }

    private function isValidIsoDate(string $value): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
