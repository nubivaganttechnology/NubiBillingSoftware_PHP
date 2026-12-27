<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SubscriptionException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\EmployeePermissionService;
use App\Services\InvoiceCreationService;
use App\Services\ProductFieldConfigService;
use App\Services\Subscription\SubscriptionLimitEnforcer;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class SyncController extends Controller
{
    /** Catalogue collections whose relational sync columns are authoritative. */
    private const CATALOGUE_SYNC_COLLECTIONS = [
        'product_catalogue_releases',
        'product_categories',
        'product_subcategories',
        'brands',
        'product_attributes',
        'product_attribute_options',
        'subcategory_attribute_templates',
        'units',
        'hsn_codes',
        'pack_sizes',
    ];

    /** Collections whose records are global when the schema has no scope columns. */
    private const GLOBAL_SYNC_COLLECTIONS = [
        'app_config',
        'business_types',
        'business_sub_types',
        'business_subtype_masters',
        'category_specification_templates',
        'central_product_variants',
        'permissions',
        'roles',
    ];

    /** Internal security/subscription/auth tables that must never be readable or writable via Sync APIs. */
    private const PROTECTED_NON_SYNC_COLLECTIONS = [
        'plans',
        'plan_features',
        'plan_limits',
        'business_subscriptions',
        'business_subscription_features',
        'business_subscription_limits',
        'business_feature_entitlements',
        'business_limit_overrides',
        'subscription_payments',
        'subscription_payment_events',
        'subscription_payment_attempts',
        'subscription_audit_logs',
        'business_license_tokens',
        'license_signing_keys',
        'payment_gateway_configs',
        'gateway_webhook_events',
        'audit_logs',
        'master_data_audit_logs',
        'personal_access_tokens',
        'password_reset_tokens',
        'sessions',
        'email_otps',
        'email_mailboxes',
        'email_messages',
        'email_recipients',
        'email_delivery_events',
        'email_imap_processed_messages',
        'email_audit_logs',
        'app_remote_feature_flags',
        'app_user_feature_overrides',
        'app_user_sessions',
        'app_screen_traces',
        'app_releases',
        'sync_dead_letter_queue',
        'user_documents',
        'user_device_tokens',
        'user_complaints',
        'product_field_definitions',
        'product_field_config_versions',
        'terms_and_conditions',
        'migrations',
        'migration_batches',
        'migration_errors',
        'migration_files',
        'migration_logs',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
    ];

    /** Explicit allow-list of syncable collection names mapped to canonical MySQL table names. */
    private const SYNCABLE_COLLECTIONS = [
        'users' => 'users',
        'user' => 'users',
        'businesses' => 'businesses',
        'outlets' => 'outlets',
        'business_settings' => 'business_settings',
        'business_name_reservations' => 'business_name_reservations',
        'document_sequences' => 'document_sequences',
        'employees' => 'employees',
        'employee_outlet_allocations' => 'employee_outlet_allocations',
        'employee_activities' => 'employee_activities',
        'staff_attendance' => 'staff_attendance',
        'staff_attendance_events' => 'staff_attendance_events',
        'staff_khata_transactions' => 'staff_khata_transactions',
        'salary_profiles' => 'salary_profiles',
        'employee_salary_profiles' => 'salary_profiles',
        'salary_periods' => 'salary_periods',
        'salaries' => 'salaries',
        'products' => 'products',
        'product_variants' => 'product_variants',
        'outlet_products' => 'outlet_products',
        'product_purchase_options' => 'product_purchase_options',
        'stock_balances' => 'stock_balances',
        'stock_movements' => 'stock_movements',
        'stock_transfers' => 'stock_transfers',
        'inventory_transactions' => 'inventory_transactions',
        'inventory_batches' => 'inventory_batches',
        'inventory_batch_movements' => 'inventory_batch_movements',
        'inventory_settings' => 'inventory_settings',
        'historical_stock_adjustments' => 'historical_stock_adjustments',
        'service_recipes' => 'service_recipes',
        'service_recipe_items' => 'service_recipe_items',
        'storage_locations' => 'storage_locations',
        'godowns' => 'godowns',
        'godown_code_reservations' => 'godown_code_reservations',
        'racks' => 'racks',
        'shelves' => 'shelves',
        'customers' => 'customers',
        'customer_balances' => 'customer_balances',
        'customer_ledger_entries' => 'customer_ledger_entries',
        'invoices' => 'invoices',
        'invoice_items' => 'invoice_items',
        'payments' => 'payments',
        'quotations' => 'quotations',
        'returns' => 'returns',
        'return_items' => 'return_items',
        'return_reasons' => 'return_reasons',
        'return_audits' => 'return_audits',
        'purchases' => 'purchases',
        'purchase_bills' => 'purchase_bills',
        'purchase_bill_items' => 'purchase_bill_items',
        'purchase_orders' => 'purchase_orders',
        'purchase_order_items' => 'purchase_order_items',
        'purchase_returns' => 'purchase_returns',
        'goods_receipts' => 'goods_receipts',
        'suppliers' => 'suppliers',
        'supplier_balances' => 'supplier_balances',
        'supplier_businesses' => 'supplier_businesses',
        'supplier_ledger_entries' => 'supplier_ledger_entries',
        'supplier_payments' => 'supplier_payments',
        'supplier_refunds' => 'supplier_refunds',
        'financial_transactions' => 'financial_transactions',
        'ledger_entries' => 'ledger_entries',
        'expenses' => 'expenses',
        'product_catalogue_releases' => 'product_catalogue_releases',
        'product_categories' => 'product_categories',
        'product_subcategories' => 'product_subcategories',
        'brands' => 'brands',
        'product_attributes' => 'product_attributes',
        'product_attribute_options' => 'product_attribute_options',
        'subcategory_attribute_templates' => 'subcategory_attribute_templates',
        'units' => 'units',
        'unit_conversions' => 'unit_conversions',
        'hsn_codes' => 'hsn_codes',
        'pack_sizes' => 'pack_sizes',
        'app_config' => 'app_config',
        'business_types' => 'business_types',
        'business_sub_types' => 'business_sub_types',
        'business_subtype_masters' => 'business_subtype_masters',
        'category_specification_templates' => 'category_specification_templates',
        'central_product_master' => 'central_product_master',
        'central_product_master_verified' => 'central_product_master_verified',
        'central_product_variants' => 'central_product_variants',
        'roles' => 'roles',
        'permissions' => 'permissions',
        'system_error_analytics' => 'system_error_analytics',
    ];

    /** Normalized keys that staff accounts may never set on employee sync payloads. */
    private const EMPLOYEE_FORBIDDEN_SYNC_KEYS = [
        'permissionids',
        'revokedpermissionids',
        'permissions',
        'roleids',
        'roleid',
        'roles',
        'role',
        'outletids',
        'outletid',
        'businessids',
        'owneruid',
        'uid',
        'status',
        'isactive',
        'isdeleted',
        'assignedstoragelocationids',
        'storagelocationids',
        'creatorrole',
        'createdby',
        'salaryprofileid',
        'basesalary',
        'salary',
        'ctc',
    ];

    /** Normalized keys that non-admin users may never set on user sync payloads. */
    private const USER_FORBIDDEN_SYNC_KEYS = [
        'role',
        'status',
        'isdeleted',
        'isactive',
        'businessids',
        'outletids',
        'roleid',
        'roleids',
        'permissionids',
        'revokedpermissionids',
        'permissions',
        'password',
        'remembertoken',
    ];

    private static function parseAppTimestamp(string $value): Carbon
    {
        return Carbon::parse($value)->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /**
     * Decode Firestore typed field values into native PHP values.
     */
    public static function decodeValue($value)
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_key_exists('stringValue', $value)) {
            return (string) $value['stringValue'];
        }
        if (array_key_exists('booleanValue', $value)) {
            return (bool) $value['booleanValue'];
        }
        if (array_key_exists('integerValue', $value)) {
            return (int) $value['integerValue'];
        }
        if (array_key_exists('doubleValue', $value)) {
            return (float) $value['doubleValue'];
        }
        if (array_key_exists('timestampValue', $value)) {
            return $value['timestampValue'];
        }
        if (array_key_exists('nullValue', $value)) {
            return null;
        }
        if (isset($value['arrayValue']['values']) && is_array($value['arrayValue']['values'])) {
            return array_map([self::class, 'decodeValue'], $value['arrayValue']['values']);
        }
        if (isset($value['mapValue']['fields']) && is_array($value['mapValue']['fields'])) {
            return self::decodeFields($value['mapValue']['fields']);
        }

        return $value;
    }

    public static function decodeFields(array $fields): array
    {
        $decoded = [];
        foreach ($fields as $k => $v) {
            $decoded[$k] = self::decodeValue($v);
        }

        return $decoded;
    }

    /**
     * Encode native PHP values into Firestore typed representation.
     */
    public static function encodeValue($value)
    {
        if ($value === null) {
            return ['nullValue' => null];
        }
        if (is_bool($value)) {
            return ['booleanValue' => $value];
        }
        if (is_int($value)) {
            return ['integerValue' => (string) $value];
        }
        if (is_float($value)) {
            return ['doubleValue' => $value];
        }
        if ($value instanceof \DateTimeInterface) {
            return ['timestampValue' => $value->format('Y-m-d\TH:i:s.u\Z')];
        }
        if (is_array($value)) {
            // Check if associative
            if (array_keys($value) !== range(0, count($value) - 1)) {
                return ['mapValue' => ['fields' => self::encodeFields($value)]];
            }

            return [
                'arrayValue' => [
                    'values' => array_map([self::class, 'encodeValue'], $value),
                ],
            ];
        }

        return ['stringValue' => (string) $value];
    }

    public static function encodeFields(array $fields): array
    {
        $encoded = [];
        foreach ($fields as $k => $v) {
            $encoded[$k] = self::encodeValue($v);
        }

        return $encoded;
    }

    /**
     * Format/normalize fields array to strict Firestore REST wire format.
     */
    public static function formatFirestoreFields(array $fields): array
    {
        $formatted = [];
        foreach ($fields as $k => $v) {
            if (is_array($v) && (
                array_key_exists('stringValue', $v) ||
                array_key_exists('booleanValue', $v) ||
                array_key_exists('integerValue', $v) ||
                array_key_exists('doubleValue', $v) ||
                array_key_exists('timestampValue', $v) ||
                array_key_exists('nullValue', $v) ||
                array_key_exists('mapValue', $v) ||
                array_key_exists('arrayValue', $v)
            )) {
                $formatted[$k] = $v;
            } elseif (is_array($v) && isset($v['__type__']) && $v['__type__'] === 'timestamp') {
                $formatted[$k] = ['timestampValue' => Carbon::parse($v['value'])->toIso8601String()];
            } else {
                $formatted[$k] = self::encodeValue($v);
            }
        }

        return $formatted;
    }

    /**
     * Commit atomic writes from SQLite SyncEngine into MySQL.
     */
    public function commit(Request $request): JsonResponse
    {
        $writes = $request->input('writes', []);
        $now = now();
        $isoNow = $now->toIso8601String();
        $writeResults = [];
        $batchProductContext = $this->extractBatchProductContext($writes);

        DB::beginTransaction();
        try {
            foreach ($writes as $write) {
                if (isset($write['delete'])) {
                    $target = (string) $write['delete'];
                    $parsed = $this->parsePath($target);
                    $collection = $parsed['collection'];
                    $id = $parsed['id'];

                    if ($collection && in_array($collection, self::PROTECTED_NON_SYNC_COLLECTIONS, true)) {
                        throw new AuthorizationException("Collection '{$collection}' cannot be modified via sync.");
                    }

                    $table = $collection ? $this->resolveSyncableTable($collection) : null;
                    if (! $collection || ! $id || ! $table) {
                        throw ValidationException::withMessages([
                            'writes' => "Unsupported sync collection '{$collection}'.",
                        ]);
                    }

                    $tableAvailable = $this->tableExists($table);
                    $existing = $tableAvailable ? DB::table($table)->where('id', $id)->first() : null;
                    $scopeFields = $this->extractRequestScopeFields($request);
                    $this->authorizeSyncWrite($request, $table, $id, $scopeFields, $existing, 'delete', $collection);

                    if (! $tableAvailable || ! $existing) {
                        throw new NotFoundHttpException("Document {$id} not found in {$collection}.");
                    }

                    $this->enforceSyncSubscription($table, $existing, null, true, $request->user());
                    $deleteUpdate = [
                        'updated_at' => $now,
                    ];
                    if (Schema::hasColumn($table, 'is_deleted')) {
                        $deleteUpdate['is_deleted'] = 1;
                    }
                    if (Schema::hasColumn($table, 'status')) {
                        $deleteUpdate['status'] = 'DELETED';
                    }
                    DB::table($table)->where('id', $id)->update($deleteUpdate);
                    $writeResults[] = ['updateTime' => $isoNow];
                } elseif (isset($write['update'])) {
                    $doc = $write['update'];
                    $target = (string) ($doc['name'] ?? '');
                    $parsed = $this->parsePath($target);
                    $collection = $parsed['collection'];
                    $id = $parsed['id'];
                    $rawFields = $doc['fields'] ?? [];
                    $decoded = self::decodeFields($rawFields);

                    if ($collection && in_array($collection, self::PROTECTED_NON_SYNC_COLLECTIONS, true)) {
                        throw new AuthorizationException("Collection '{$collection}' cannot be modified via sync.");
                    }

                    $table = $collection ? $this->resolveSyncableTable($collection) : null;
                    if (! $collection || ! $id || ! $table) {
                        throw ValidationException::withMessages([
                            'writes' => "Unsupported sync collection '{$collection}'.",
                        ]);
                    }

                    $tableAvailable = $this->tableExists($table);
                    $existing = $tableAvailable ? DB::table($table)->where('id', $id)->first() : null;
                    $action = $existing ? 'update' : 'create';
                    $this->authorizeSyncWrite($request, $table, $id, $decoded, $existing, $action, $collection, is_array($rawFields) ? $rawFields : []);

                    if (! $tableAvailable) {
                        throw new NotFoundHttpException("Collection {$collection} not found.");
                    }

                    $businessId = $decoded['businessId'] ?? null;
                    $outletId = $decoded['outletId'] ?? null;
                    $tenantId = $decoded['tenantId'] ?? null;
                    $status = strtoupper((string) ($decoded['status'] ?? 'ACTIVE'));
                    $isDeleted = (! empty($decoded['isDeleted']) || $status === 'DELETED') ? 1 : 0;
                    $docPath = "$collection/$id";

                    $this->enforceSyncSubscription($table, $existing, $decoded, false, $request->user());
                    $existingPayload = $existing ? (json_decode($existing->payload, true) ?: []) : [];
                    $existingDecoded = self::decodeFields($existingPayload['fields'] ?? []);
                    $mergedFields = array_merge($existingDecoded, $decoded);

                    if ($table === 'products') {
                        $prevCat = trim((string) ($existingDecoded['categoryId'] ?? $existingDecoded['category_id'] ?? ''));
                        $prevSub = trim((string) ($existingDecoded['subcategoryId'] ?? $existingDecoded['subcategory_id'] ?? ''));
                        $this->enforceSyncedProductCustomFields(
                            $mergedFields,
                            $existingDecoded,
                            $decoded,
                            $existing,
                            $isDeleted === 1,
                        );
                        $nextCat = trim((string) ($mergedFields['categoryId'] ?? $mergedFields['category_id'] ?? ''));
                        $nextSub = trim((string) ($mergedFields['subcategoryId'] ?? $mergedFields['subcategory_id'] ?? ''));
                        $batchProductContext[$id] = [
                            'categoryId' => $nextCat,
                            'subcategoryId' => $nextSub,
                            'classificationChanged' => $existing !== null && ($nextCat !== $prevCat || $nextSub !== $prevSub),
                        ];
                    } elseif ($table === 'product_variants') {
                        $this->enforceSyncedVariantCustomFields(
                            $mergedFields,
                            $existingDecoded,
                            $decoded,
                            $existing,
                            $isDeleted === 1,
                            $batchProductContext,
                        );
                    }

                    $payload = [
                        '_documentId' => $id,
                        '_documentPath' => $docPath,
                        'fields' => $mergedFields,
                    ];

                    if (
                        $table === 'invoices'
                        && $isDeleted === 0
                        && $status !== 'CANCELLED'
                        && ! empty($mergedFields['items'])
                        && is_array($mergedFields['items'])
                    ) {
                        $this->enforceSyncedInvoicePurchaseFloor(
                            (string) ($businessId ?? $existingDecoded['businessId'] ?? ''),
                            $mergedFields['items']
                        );
                    }

                    $row = $this->mapRowColumns($table, $id, $docPath, $decoded, $payload, $existing, $now);

                    if ($existing) {
                        DB::table($table)->where('id', $id)->update($row);
                    } else {
                        $row['created_at'] = isset($decoded['createdAt']) ? self::parseAppTimestamp((string) $decoded['createdAt']) : $now;
                        DB::table($table)->insert($row);
                    }
                    $writeResults[] = ['updateTime' => $isoNow];
                }
            }

            DB::commit();

            return response()->json([
                'commitTime' => $isoNow,
                'writeResults' => $writeResults,
            ]);
        } catch (SubscriptionException $e) {
            DB::rollBack();

            return $e->render($request);
        } catch (NotFoundHttpException $e) {
            DB::rollBack();

            return response()->json([
                'error' => [
                    'code' => 404,
                    'message' => $e->getMessage() ?: 'Sync document not found.',
                    'status' => 'NOT_FOUND',
                ],
            ], 404);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'error' => [
                    'code' => 422,
                    'message' => collect($e->errors())->flatten()->first() ?: 'Validation failed.',
                    'status' => 'INVALID_ARGUMENT',
                    'details' => $e->errors(),
                ],
            ], 422);
        } catch (AuthorizationException $e) {
            DB::rollBack();

            return response()->json([
                'error' => [
                    'code' => 403,
                    'message' => 'This sync write is not authorized for the requested scope.',
                    'status' => 'PERMISSION_DENIED',
                ],
            ], 403);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'error' => [
                    'code' => 500,
                    'message' => 'Sync commit to MySQL failed: '.$e->getMessage(),
                    'status' => 'INTERNAL',
                ],
            ], 500);
        }
    }

    private function enforceSyncSubscription(string $collection, ?object $existing, ?array $decoded, bool $isDelete, ?User $actor = null): void
    {
        if (! Schema::hasTable('business_subscriptions')) {
            return;
        }

        if ($collection === 'businesses' && ! $existing && ! $isDelete) {
            return;
        }

        if (in_array($collection, ['users', 'system_error_analytics'], true)
            || in_array($collection, self::GLOBAL_SYNC_COLLECTIONS, true)) {
            return;
        }

        $businessId = (string) (
            ($decoded['businessId'] ?? $decoded['business_id'] ?? null)
            ?? ($existing->business_id ?? null)
            ?? ($collection === 'businesses' ? ($existing->id ?? '') : '')
        );

        if ($businessId === '') {
            if ($actor && $actor->isAdmin()) {
                return;
            }

            throw new SubscriptionException(
                'A valid business_id scope is required for operational sync writes.',
                'BUSINESS_CONTEXT_REQUIRED',
                422
            );
        }

        $enforcer = app(SubscriptionLimitEnforcer::class);
        $featureMap = [
            'storage_locations' => ['inventory.godowns'],
            'inventory_batches' => ['inventory.batches'],
            'inventory_batch_movements' => ['inventory.batches'],
            'staff_attendance_events' => ['hr.attendance_face'],
        ];

        $requiredFeatures = $featureMap[$collection] ?? [];
        if ($collection === 'invoices' && ! $isDelete && $existing === null) {
            $status = strtoupper((string) ($decoded['status'] ?? 'ACTIVE'));
            if ($status !== 'CANCELLED') {
                $requiredFeatures = ['pos.basic'];
            }
        }

        if ($requiredFeatures !== []) {
            $enforcer->ensureAnyFeatureEnabled($businessId, $requiredFeatures);
        } else {
            $enforcer->ensureActiveSubscription($businessId);
        }

        if ($isDelete || $existing !== null) {
            return;
        }

        $status = strtoupper((string) ($decoded['status'] ?? 'ACTIVE'));
        $isDeleted = ! empty($decoded['isDeleted']) || $status === 'DELETED';
        if ($isDeleted) {
            return;
        }

        match ($collection) {
            'outlets' => $enforcer->enforceResourceLimit($businessId, 'max_outlets'),
            'employees' => $enforcer->enforceResourceLimit($businessId, 'max_staff_users'),
            'products' => $enforcer->enforceResourceLimit($businessId, 'max_products'),
            'invoices' => $status !== 'CANCELLED' ? $enforcer->enforceResourceLimit($businessId, 'max_monthly_bills') : null,
            default => null,
        };
    }

    /**
     * Normalize snake_case and camelCase classification fields so incoming values override stale aliases.
     *
     * @param  array<string, mixed>  $mergedFields
     * @param  array<string, mixed>  $existingDecoded
     * @param  array<string, mixed>  $decoded
     * @return array{
     *     categoryId: string,
     *     previousCategoryId: string,
     *     subcategoryId: string,
     *     previousSubcategoryId: string,
     *     brandId: string,
     *     hasCatInput: bool,
     *     hasSubInput: bool,
     *     hasBrandInput: bool,
     * }
     */
    private function normalizeProductClassificationFields(
        array &$mergedFields,
        array $existingDecoded,
        array $decoded,
    ): array {
        $extractAlias = static function (array $source, string $camel, string $snake): ?string {
            if (array_key_exists($camel, $source)) {
                $camelRaw = $source[$camel];
                $camelTrim = is_string($camelRaw) || is_numeric($camelRaw) ? trim((string) $camelRaw) : '';
                if ($camelTrim !== '' || ! array_key_exists($snake, $source)) {
                    return $camelTrim !== '' ? $camelTrim : null;
                }
            }
            if (array_key_exists($snake, $source)) {
                $snakeRaw = $source[$snake];
                $snakeTrim = is_string($snakeRaw) || is_numeric($snakeRaw) ? trim((string) $snakeRaw) : '';

                return $snakeTrim !== '' ? $snakeTrim : null;
            }

            return null;
        };

        $hasCatInput = array_key_exists('categoryId', $decoded) || array_key_exists('category_id', $decoded);
        $hasSubInput = array_key_exists('subcategoryId', $decoded) || array_key_exists('subcategory_id', $decoded);
        $hasBrandInput = array_key_exists('brandId', $decoded) || array_key_exists('brand_id', $decoded);

        $previousCategoryId = $extractAlias($existingDecoded, 'categoryId', 'category_id') ?? '';
        $previousSubcategoryId = $extractAlias($existingDecoded, 'subcategoryId', 'subcategory_id') ?? '';
        $previousBrandId = $extractAlias($existingDecoded, 'brandId', 'brand_id') ?? '';

        $categoryId = $hasCatInput
            ? ($extractAlias($decoded, 'categoryId', 'category_id') ?? '')
            : $previousCategoryId;
        $subcategoryId = $hasSubInput
            ? ($extractAlias($decoded, 'subcategoryId', 'subcategory_id') ?? '')
            : $previousSubcategoryId;
        $brandId = $hasBrandInput
            ? ($extractAlias($decoded, 'brandId', 'brand_id') ?? '')
            : $previousBrandId;

        if ($hasCatInput || array_key_exists('categoryId', $mergedFields) || array_key_exists('category_id', $mergedFields)) {
            $mergedFields['categoryId'] = $categoryId !== '' ? $categoryId : null;
            unset($mergedFields['category_id']);
        }
        if ($hasSubInput || array_key_exists('subcategoryId', $mergedFields) || array_key_exists('subcategory_id', $mergedFields)) {
            $mergedFields['subcategoryId'] = $subcategoryId !== '' ? $subcategoryId : null;
            unset($mergedFields['subcategory_id']);
            if ($hasSubInput && $subcategoryId === ''
                && (! array_key_exists('subcategory', $decoded) || trim((string) ($decoded['subcategory'] ?? '')) === '')) {
                $mergedFields['subcategory'] = null;
            }
        }
        if ($hasBrandInput || array_key_exists('brandId', $mergedFields) || array_key_exists('brand_id', $mergedFields)) {
            $mergedFields['brandId'] = $brandId !== '' ? $brandId : null;
            unset($mergedFields['brand_id']);
            if ($hasBrandInput && $brandId === ''
                && (! array_key_exists('brand', $decoded) || trim((string) ($decoded['brand'] ?? '')) === '')) {
                $mergedFields['brand'] = null;
            }
        }

        return [
            'categoryId' => $categoryId,
            'previousCategoryId' => $previousCategoryId,
            'subcategoryId' => $subcategoryId,
            'previousSubcategoryId' => $previousSubcategoryId,
            'brandId' => $brandId,
            'hasCatInput' => $hasCatInput,
            'hasSubInput' => $hasSubInput,
            'hasBrandInput' => $hasBrandInput,
        ];
    }

    /**
     * Validate product custom fields via the canonical ProductFieldConfigService.
     *
     * @param  array<string, mixed>  $mergedFields
     * @param  array<string, mixed>  $existingDecoded
     * @param  array<string, mixed>  $decoded
     */
    private function enforceSyncedProductCustomFields(
        array &$mergedFields,
        array $existingDecoded,
        array $decoded,
        ?object $existing,
        bool $isDeleted,
    ): void {
        if ($isDeleted) {
            return;
        }

        $businessId = trim((string) (
            $mergedFields['businessId']
            ?? $mergedFields['business_id']
            ?? ($existing->business_id ?? '')
        ));

        $norm = $this->normalizeProductClassificationFields($mergedFields, $existingDecoded, $decoded);
        $previousCategoryId = $norm['previousCategoryId'];
        $previousSubcategoryId = $norm['previousSubcategoryId'];
        $previousBrandId = trim((string) ($existingDecoded['brandId'] ?? $existingDecoded['brand_id'] ?? ''));
        $hasCatInput = $norm['hasCatInput'];
        $hasSubInput = $norm['hasSubInput'];
        $hasBrandInput = $norm['hasBrandInput'];
        $categoryId = $norm['categoryId'];
        $subcategoryId = $norm['subcategoryId'];
        $brandId = $norm['brandId'];

        $categoryChanged = $existing !== null && $hasCatInput && $categoryId !== $previousCategoryId;
        $subcategoryChanged = $existing !== null && $hasSubInput && $subcategoryId !== $previousSubcategoryId;
        $brandChanged = $existing !== null && $hasBrandInput && $brandId !== $previousBrandId;

        $classificationValidator = app(\App\Services\ProductClassificationValidator::class);
        if (
            $categoryChanged
            && ! $hasSubInput
            && $businessId !== ''
            && ! $classificationValidator->categoryHasActiveSubcategories($businessId, $categoryId)
        ) {
            $mergedFields['subcategoryId'] = null;
            $mergedFields['subcategory'] = null;
            unset($mergedFields['subcategory_id']);
            $subcategoryId = '';
            $subcategoryChanged = $previousSubcategoryId !== '';
        }

        $explicitNullSubcat = $existing !== null && $hasSubInput && $subcategoryId === '';
        if (
            $businessId !== ''
            && ($existing === null || $categoryChanged || $subcategoryChanged || $brandChanged || $explicitNullSubcat)
        ) {
            $classificationError = $classificationValidator->validate(
                businessId: $businessId,
                categoryId: $categoryId !== '' ? $categoryId : null,
                subcategoryId: $subcategoryId !== '' ? $subcategoryId : null,
                brandId: $brandId !== '' ? $brandId : null,
                validateCategory: $existing === null || $categoryChanged,
                validateSubcategory: $existing === null || $categoryChanged || $subcategoryChanged,
                validateBrand: $existing === null || $brandChanged,
                requireSubcategoryIfAvailable: ($existing === null && $categoryId !== '') || $categoryChanged || $explicitNullSubcat,
            );
            if ($classificationError !== null) {
                throw ValidationException::withMessages($classificationError['errors']);
            }
        }
        $hasClassInput = $hasCatInput || $hasSubInput;

        $this->enforceSyncedEntityCustomFields(
            entityType: 'PRODUCT',
            categoryId: $categoryId,
            subcategoryId: $subcategoryId !== '' ? $subcategoryId : null,
            hasClassificationInput: $hasClassInput,
            mergedFields: $mergedFields,
            existingDecoded: $existingDecoded,
            decoded: $decoded,
            existing: $existing,
            classificationChanged: $categoryChanged || $subcategoryChanged,
        );
    }

    /**
     * Validate variant custom fields via the canonical ProductFieldConfigService using parent product category/subcategory.
     *
     * @param  array<string, mixed>  $mergedFields
     * @param  array<string, mixed>  $existingDecoded
     * @param  array<string, mixed>  $decoded
     * @param  array<string, array{categoryId: string, subcategoryId: string}>  $batchProductContext
     */
    private function enforceSyncedVariantCustomFields(
        array &$mergedFields,
        array $existingDecoded,
        array $decoded,
        ?object $existing,
        bool $isDeleted,
        array $batchProductContext = [],
    ): void {
        if ($isDeleted) {
            return;
        }

        $productId = trim((string) ($mergedFields['productId'] ?? $mergedFields['product_id'] ?? ''));
        $categoryId = '';
        $subcategoryId = '';

        $parentClassificationChanged = false;
        if ($productId !== '' && isset($batchProductContext[$productId])) {
            $categoryId = $batchProductContext[$productId]['categoryId'];
            $subcategoryId = $batchProductContext[$productId]['subcategoryId'];
            $parentClassificationChanged = ! empty($batchProductContext[$productId]['classificationChanged']);
        } elseif ($productId !== '' && $this->tableExists('products')) {
            $prodRow = DB::table('products')->where('id', $productId)->first(['payload']);
            if ($prodRow && ! empty($prodRow->payload)) {
                $pPayload = json_decode((string) $prodRow->payload, true) ?: [];
                $pFields = self::decodeFields($pPayload['fields'] ?? []);
                $categoryId = trim((string) ($pFields['categoryId'] ?? $pFields['category_id'] ?? ''));
                $subcategoryId = trim((string) ($pFields['subcategoryId'] ?? $pFields['subcategory_id'] ?? ''));
            }
        }

        if ($categoryId === '') {
            $categoryId = trim((string) ($mergedFields['categoryId'] ?? $mergedFields['category_id'] ?? ''));
        }
        if ($subcategoryId === '') {
            $subcategoryId = trim((string) ($mergedFields['subcategoryId'] ?? $mergedFields['subcategory_id'] ?? ''));
        }

        $this->enforceSyncedEntityCustomFields(
            entityType: 'VARIANT',
            categoryId: $categoryId,
            subcategoryId: $subcategoryId !== '' ? $subcategoryId : null,
            hasClassificationInput: $parentClassificationChanged,
            mergedFields: $mergedFields,
            existingDecoded: $existingDecoded,
            decoded: $decoded,
            existing: $existing,
            classificationChanged: $parentClassificationChanged,
        );
    }

    /**
     * Shared custom-field enforcement for synced PRODUCT and VARIANT documents.
     *
     * @param  array<string, mixed>  $mergedFields
     * @param  array<string, mixed>  $existingDecoded
     * @param  array<string, mixed>  $decoded
     */
    private function enforceSyncedEntityCustomFields(
        string $entityType,
        string $categoryId,
        ?string $subcategoryId,
        bool $hasClassificationInput,
        array &$mergedFields,
        array $existingDecoded,
        array $decoded,
        ?object $existing,
        bool $classificationChanged = false,
    ): void {
        $businessId = trim((string) (
            $mergedFields['businessId']
            ?? $mergedFields['business_id']
            ?? ($existing->business_id ?? '')
        ));
        if ($businessId === '') {
            return;
        }

        $existingCustom = is_array($existingDecoded['customFields'] ?? null)
            ? $existingDecoded['customFields']
            : (is_array($existingDecoded['custom_fields'] ?? null)
                ? $existingDecoded['custom_fields']
                : (is_array(($existingDecoded['attributeValues']['customAttributes'] ?? null))
                    ? $existingDecoded['attributeValues']['customAttributes']
                    : []));

        $hasCustomKey = array_key_exists('customFields', $decoded)
            || array_key_exists('custom_fields', $decoded);
        $hasAttrCustom = is_array($decoded['attributeValues'] ?? null)
            && array_key_exists('customAttributes', $decoded['attributeValues']);

        $isUpdate = $existing !== null;
        if ($isUpdate && ! $hasCustomKey && ! $hasAttrCustom && ! $hasClassificationInput) {
            return;
        }

        $fieldService = app(ProductFieldConfigService::class);
        if ($hasCustomKey) {
            $submittedCustom = is_array($decoded['customFields'] ?? null)
                ? $decoded['customFields']
                : (is_array($decoded['custom_fields'] ?? null) ? $decoded['custom_fields'] : []);
        } elseif ($hasAttrCustom) {
            $incomingAttrCustom = is_array($decoded['attributeValues']['customAttributes'])
                ? $decoded['attributeValues']['customAttributes']
                : [];
            $hasDefs = $categoryId !== ''
                && ! empty($fieldService->resolveForBusinessCategory($businessId, $categoryId, true, $entityType, $subcategoryId)['fields']);
            if (! $hasDefs && empty($existingCustom)) {
                // Preserve legacy non-dynamic customAttributes when no definitions exist.
                return;
            }
            $submittedCustom = $incomingAttrCustom;
        } elseif ($classificationChanged) {
            $targetDefs = $categoryId !== ''
                ? $fieldService->resolveForBusinessCategory($businessId, $categoryId, false, $entityType, $subcategoryId)['fields']
                : [];
            $targetKeys = array_flip(array_map(static fn (array $d): string => (string) $d['field_key'], $targetDefs));
            $submittedCustom = array_intersect_key($existingCustom, $targetKeys);
        } else {
            $submittedCustom = $existingCustom;
        }

        $validatedCustom = $fieldService->validateEntityCustomFields(
            businessId: $businessId,
            entityType: $entityType,
            categoryId: $categoryId !== '' ? $categoryId : null,
            subcategoryId: $subcategoryId,
            submittedValues: $submittedCustom,
            existingValues: $classificationChanged ? [] : $existingCustom,
            isUpdate: $isUpdate,
        );

        if ($validatedCustom['has_definitions'] || $hasCustomKey || ! empty($validatedCustom['values']) || $classificationChanged) {
            $mergedFields['customFields'] = $validatedCustom['values'];
            $mergedFields['customFieldConfigVersion'] = $validatedCustom['config_version'];
            $attrMap = is_array($mergedFields['attributeValues'] ?? null)
                ? $mergedFields['attributeValues']
                : [];
            if ($validatedCustom['has_definitions']) {
                $attrMap['customAttributes'] = $validatedCustom['values'];
                $mergedFields['attributeValues'] = $attrMap;
            } elseif (array_key_exists('customAttributes', $attrMap)) {
                unset($attrMap['customAttributes']);
                $mergedFields['attributeValues'] = $attrMap;
            }
        }
    }

    /**
     * @param  mixed  $writes
     * @return array<string, array{categoryId: string, subcategoryId: string}>
     */
    private function extractBatchProductContext(mixed $writes): array
    {
        if (! is_array($writes)) {
            return [];
        }
        $context = [];
        foreach ($writes as $write) {
            if (! is_array($write) || ! isset($write['update']) || ! is_array($write['update'])) {
                continue;
            }
            $doc = $write['update'];
            $parsed = $this->parsePath((string) ($doc['name'] ?? ''));
            if ($parsed['collection'] !== 'products' || ! $parsed['id']) {
                continue;
            }
            $decoded = self::decodeFields($doc['fields'] ?? []);
            $context[$parsed['id']] = [
                'categoryId' => trim((string) ($decoded['categoryId'] ?? $decoded['category_id'] ?? '')),
                'subcategoryId' => trim((string) ($decoded['subcategoryId'] ?? $decoded['subcategory_id'] ?? '')),
            ];
        }

        return $context;
    }

    private function enforceSyncedInvoicePurchaseFloor(string $businessId, array $items): void
    {
        if ($businessId === '') {
            return;
        }
        $normalized = [];
        foreach ($items as $it) {
            if (! is_array($it)) {
                continue;
            }
            $qty = (float) ($it['quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $normalized[] = [
                'product_id' => $it['productId'] ?? $it['product_id'] ?? null,
                'variant_id' => $it['variantId'] ?? $it['variant_id'] ?? '',
                'product_name' => $it['name'] ?? $it['productName'] ?? $it['product_name'] ?? 'Product',
                'variant_name' => $it['variantName'] ?? $it['variant_name'] ?? null,
                'quantity' => $qty,
                'unit_price_paise' => (int) ($it['unitPricePaise'] ?? $it['unit_price_paise'] ?? 0),
                'discount_paise' => (int) ($it['discountPaise'] ?? $it['discount_paise'] ?? 0),
                'gst_rate_bps' => (int) ($it['gstRateBps'] ?? $it['gst_rate_bps'] ?? 0),
                'price_includes_tax' => (bool) ($it['priceIncludesTax'] ?? $it['price_includes_tax'] ?? false),
                'unit_id' => $it['unit'] ?? $it['unitId'] ?? $it['unit_id'] ?? null,
                'unit_symbol' => $it['unitSymbol'] ?? $it['unit_symbol'] ?? null,
                'sales_unit_conversion_factor' => $it['conversionFactor'] ?? $it['salesConversionFactor'] ?? null,
            ];
        }
        if (! empty($normalized)) {
            app(InvoiceCreationService::class)->calculateLinesAndTotals(
                $businessId,
                'SYNC_VALIDATE',
                $normalized
            );
        }
    }

    /**
     * Map Firestore document fields to MySQL table columns dynamically.
     */
    private function mapRowColumns(string $table, string $id, string $docPath, array $decoded, array $payload, ?object $existing, Carbon $now): array
    {
        $status = strtoupper((string) ($decoded['status'] ?? 'ACTIVE'));
        $isDeleted = (! empty($decoded['isDeleted']) || $status === 'DELETED') ? 1 : 0;

        $row = [
            'id' => $id,
            'payload' => json_encode($payload),
            'updated_at' => $now,
        ];
        if (Schema::hasColumn($table, 'document_path')) {
            $row['document_path'] = $docPath;
        }

        // Specific mapping for stock_movements
        if ($table === 'stock_movements') {
            $row['product_id'] = $decoded['productId'] ?? $decoded['product_id'] ?? ($existing->product_id ?? '');
            $row['variant_id'] = $decoded['variantId'] ?? $decoded['variant_id'] ?? ($existing->variant_id ?? null);
            $row['type'] = strtolower((string) ($decoded['type'] ?? $decoded['transactionType'] ?? ($existing->type ?? 'adjustment')));

            if (isset($decoded['qtyChangeUnits']) && is_numeric($decoded['qtyChangeUnits'])) {
                $row['qty_change'] = (float) $decoded['qtyChangeUnits'];
            } else {
                $qtyChange = $decoded['changedQuantity'] ?? $decoded['qtyChange'] ?? $decoded['qtyBase'] ?? null;
                if ($qtyChange !== null && is_numeric($qtyChange)) {
                    $isMilli = (($decoded['stockScale'] ?? null) === 'MILLI') || abs((float) $qtyChange) >= 1000;
                    $row['qty_change'] = $isMilli ? ((float) $qtyChange / 1000.0) : (float) $qtyChange;
                } elseif ($existing && isset($existing->qty_change)) {
                    $row['qty_change'] = $existing->qty_change;
                } else {
                    $row['qty_change'] = 0.0;
                }
            }

            if (isset($decoded['balanceAfterUnits']) && is_numeric($decoded['balanceAfterUnits'])) {
                $row['balance_after'] = (float) $decoded['balanceAfterUnits'];
            } else {
                $balAfter = $decoded['balanceAfter'] ?? $decoded['newQuantity'] ?? null;
                if ($balAfter !== null && is_numeric($balAfter)) {
                    $balScale = strtoupper((string) ($decoded['stockScale'] ?? ''));
                    $isMilliBal = $balScale === 'MILLI' || ($balScale !== 'UNIT' && abs((float) $balAfter) >= 1000);
                    $row['balance_after'] = $isMilliBal ? ((float) $balAfter / 1000.0) : (float) $balAfter;
                } elseif ($existing && isset($existing->balance_after)) {
                    $row['balance_after'] = $existing->balance_after;
                } else {
                    $row['balance_after'] = null;
                }
            }

            $row['reference_type'] = strtolower((string) ($decoded['referenceType'] ?? $decoded['transactionType'] ?? ($existing->reference_type ?? 'adjustment')));
            $row['reference_id'] = $decoded['referenceId'] ?? $decoded['sourceDocumentId'] ?? ($existing->reference_id ?? $id);
            $row['condition'] = $decoded['condition'] ?? ($existing->condition ?? 'resalable');
            $row['note'] = $decoded['note'] ?? $decoded['reason'] ?? ($existing->note ?? null);
            $row['created_by'] = $decoded['performedBy'] ?? $decoded['userId'] ?? $decoded['approvedBy'] ?? ($existing->created_by ?? null);
            $row['entry_source'] = $decoded['entrySource'] ?? ($existing->entry_source ?? 'new');
            $row['is_historical'] = ! empty($decoded['isHistorical']) ? 1 : ($existing->is_historical ?? 0);
        } elseif ($table === 'stock_balances' && Schema::hasColumn($table, 'quantity_on_hand')) {
            if (isset($decoded['quantityOnHandUnits']) && is_numeric($decoded['quantityOnHandUnits'])) {
                $row['quantity_on_hand'] = round((float) $decoded['quantityOnHandUnits'], 3);
            } else {
                $rawQoh = $decoded['quantityOnHand'] ?? $decoded['currentStock'] ?? null;
                if ($rawQoh !== null && is_numeric($rawQoh)) {
                    $scale = strtoupper((string) ($decoded['stockScale'] ?? ''));
                    $isMilli = $scale === 'MILLI' || ($scale !== 'UNIT' && abs((float) $rawQoh) >= 1000);
                    $row['quantity_on_hand'] = $isMilli ? round(((float) $rawQoh) / 1000.0, 3) : round((float) $rawQoh, 3);
                }
            }
        } elseif ($table === 'inventory_batches') {
            if (Schema::hasColumn($table, 'batch_number')) {
                $row['batch_number'] = $decoded['batchNumber']
                    ?? $decoded['batch_number']
                    ?? $decoded['internalBatchNo']
                    ?? ($existing->batch_number ?? null);
            }
            if (Schema::hasColumn($table, 'cost_per_base_unit')) {
                $rawCost = $decoded['costPerBaseUnit']
                    ?? $decoded['cost_per_base_unit']
                    ?? $decoded['unitCost']
                    ?? null;
                $row['cost_per_base_unit'] = $rawCost !== null
                    ? (int) $rawCost
                    : ($existing->cost_per_base_unit ?? null);
            }
            if (Schema::hasColumn($table, 'initial_quantity')) {
                $rawInitial = $decoded['initialQuantity']
                    ?? $decoded['initialQty']
                    ?? $decoded['receivedQty']
                    ?? $decoded['quantity']
                    ?? null;
                $row['initial_quantity'] = $rawInitial !== null
                    ? (float) $rawInitial
                    : (float) ($existing->initial_quantity ?? 0.0);
            }
            if (Schema::hasColumn($table, 'remaining_quantity')) {
                $rawRemaining = $decoded['remainingQuantity']
                    ?? $decoded['remainingQty']
                    ?? $decoded['availableQty']
                    ?? null;
                $row['remaining_quantity'] = $rawRemaining !== null
                    ? (float) $rawRemaining
                    : (float) ($row['initial_quantity'] ?? ($existing->remaining_quantity ?? 0.0));
            }
            if (Schema::hasColumn($table, 'mfg_date')) {
                $rawMfg = $decoded['mfgDate'] ?? $decoded['manufacturingDate'] ?? null;
                $row['mfg_date'] = ! empty($rawMfg) ? date('Y-m-d', strtotime((string) $rawMfg)) : ($existing->mfg_date ?? null);
            }
            if (Schema::hasColumn($table, 'exp_date')) {
                $rawExp = $decoded['expDate'] ?? $decoded['expiryDate'] ?? null;
                $row['exp_date'] = ! empty($rawExp) ? date('Y-m-d', strtotime((string) $rawExp)) : ($existing->exp_date ?? null);
            }
        } elseif ($table === 'service_recipes') {
            if (Schema::hasColumn($table, 'name')) {
                $row['name'] = $decoded['name'] ?? ($existing->name ?? '');
            }
            if (Schema::hasColumn($table, 'service_product_id')) {
                $row['service_product_id'] = $decoded['serviceProductId'] ?? $decoded['service_product_id'] ?? ($existing->service_product_id ?? '');
            }
            if (Schema::hasColumn($table, 'service_variant_id')) {
                $row['service_variant_id'] = $decoded['serviceVariantId'] ?? $decoded['service_variant_id'] ?? ($existing->service_variant_id ?? null);
            }
            if (Schema::hasColumn($table, 'description')) {
                $row['description'] = $decoded['description'] ?? ($existing->description ?? null);
            }
        } elseif ($table === 'invoice_items') {
            if (Schema::hasColumn($table, 'invoice_id')) {
                $row['invoice_id'] = $decoded['invoiceId'] ?? ($existing->invoice_id ?? null);
            }
            if (Schema::hasColumn($table, 'quantity') && isset($decoded['quantity'])) {
                $row['quantity'] = (float) $decoded['quantity'];
            }
            if (Schema::hasColumn($table, 'unit_id') && isset($decoded['unitId'])) {
                $row['unit_id'] = $decoded['unitId'];
            }
            if (Schema::hasColumn($table, 'unit_symbol') && isset($decoded['unit'])) {
                $row['unit_symbol'] = $decoded['unitSymbol'] ?? $decoded['unit'];
            }
            if (Schema::hasColumn($table, 'conversion_factor') && isset($decoded['conversionFactor'])) {
                $row['conversion_factor'] = (float) $decoded['conversionFactor'];
            }
            if (Schema::hasColumn($table, 'base_quantity') && isset($decoded['quantityBase'])) {
                $row['base_quantity'] = (float) $decoded['quantityBase'];
            }
        } elseif ($table === 'product_purchase_options') {
            $row['option_name'] = $decoded['optionName'] ?? ($existing->option_name ?? '');
            $row['option_type'] = strtoupper((string) ($decoded['optionType'] ?? ($existing->option_type ?? 'PURCHASE')));
            $row['conversion_factor'] = isset($decoded['conversionFactor']) ? (float) $decoded['conversionFactor'] : ($existing->conversion_factor ?? 1.0);
            $row['conversion_unit_id'] = $decoded['conversionUnitId'] ?? ($existing->conversion_unit_id ?? null);
            $row['purchase_price'] = isset($decoded['purchasePrice']) ? (int) $decoded['purchasePrice'] : ($existing->purchase_price ?? 0);
            $row['default_selling_price'] = array_key_exists('defaultSellingPrice', $decoded) ? ($decoded['defaultSellingPrice'] !== null ? (int) $decoded['defaultSellingPrice'] : null) : ($existing->default_selling_price ?? null);
            $row['diameter_mm'] = array_key_exists('diameterMm', $decoded) && is_numeric($decoded['diameterMm']) ? (float) $decoded['diameterMm'] : ($existing->diameter_mm ?? null);
            $row['length_metre'] = array_key_exists('lengthMetre', $decoded) && is_numeric($decoded['lengthMetre']) ? (float) $decoded['lengthMetre'] : ($existing->length_metre ?? null);
            $row['weight_per_piece_kg'] = array_key_exists('weightPerPieceKg', $decoded) && is_numeric($decoded['weightPerPieceKg']) ? (float) $decoded['weightPerPieceKg'] : ($existing->weight_per_piece_kg ?? null);
            $row['barcode'] = $decoded['barcode'] ?? ($existing->barcode ?? null);
            $row['is_active'] = array_key_exists('isActive', $decoded) ? (! empty($decoded['isActive']) ? 1 : 0) : ($existing->is_active ?? 1);
        } elseif ($table === 'products' && Schema::hasColumn($table, 'inventory_behaviour')) {
            if (isset($decoded['inventoryBehaviour'])) {
                $row['inventory_behaviour'] = strtoupper((string) $decoded['inventoryBehaviour']);
            }
            if (array_key_exists('defaultPurchaseOptionId', $decoded)) {
                $row['default_purchase_option_id'] = $decoded['defaultPurchaseOptionId'];
            }
            if (array_key_exists('allowMultiplePurchaseOptions', $decoded)) {
                $row['allow_multiple_purchase_options'] = ! empty($decoded['allowMultiplePurchaseOptions']) ? 1 : 0;
            }
            if (array_key_exists('allowMultipleSalesOptions', $decoded)) {
                $row['allow_multiple_sales_options'] = ! empty($decoded['allowMultipleSalesOptions']) ? 1 : 0;
            }
            if (array_key_exists('trackStock', $decoded)) {
                $row['track_stock'] = ! empty($decoded['trackStock']) ? 1 : 0;
            }
        }
        if (in_array($table, ['stock_balances', 'stock_movements'], true) && Schema::hasColumn($table, 'inventory_behaviour') && isset($decoded['inventoryBehaviour'])) {
            $row['inventory_behaviour'] = strtoupper((string) $decoded['inventoryBehaviour']);
        }

        // Standard column checks across any table
        if (Schema::hasColumn($table, 'scope_type')) {
            $row['scope_type'] = strtoupper((string) ($decoded['scopeType'] ?? ($existing->scope_type ?? 'SYSTEM')));
        }
        if (Schema::hasColumn($table, 'business_id')) {
            $row['business_id'] = $decoded['businessId'] ?? ($existing->business_id ?? null);
        }
        if (Schema::hasColumn($table, 'outlet_id')) {
            $resolvedOutletId = $decoded['outletId'] ?? ($existing->outlet_id ?? null);
            if ($table === 'stock_balances'
                && strtoupper((string) ($decoded['locationType'] ?? '')) === 'GODOWN'
                && ! empty($decoded['locationId'])
                && ($resolvedOutletId === null || $resolvedOutletId === '')
                && Schema::hasTable('storage_locations')) {
                $godownQuery = DB::table('storage_locations')
                    ->where('id', (string) $decoded['locationId'])
                    ->where('is_deleted', 0);
                $rowBusinessId = $row['business_id'] ?? ($decoded['businessId'] ?? ($existing->business_id ?? null));
                if (is_string($rowBusinessId) && $rowBusinessId !== '' && Schema::hasColumn('storage_locations', 'business_id')) {
                    $godownQuery->where('business_id', $rowBusinessId);
                }
                $godownRow = $godownQuery->first();
                if ($godownRow) {
                    $gFields = $this->payloadFields($godownRow);
                    $gStatus = strtoupper((string) ($godownRow->status ?? $gFields['status'] ?? 'ACTIVE'));
                    $gOutlet = $godownRow->outlet_id ?? ($gFields['outletId'] ?? null);
                    $gScope = strtoupper((string) ($gFields['godownScope'] ?? ($gOutlet ? 'OUTLET' : 'CENTRAL')));
                    if ($gStatus !== 'INACTIVE' && $gStatus !== 'DELETED' && $gScope === 'OUTLET' && is_string($gOutlet) && $gOutlet !== '') {
                        $resolvedOutletId = $gOutlet;
                    }
                }
            }
            $row['outlet_id'] = $resolvedOutletId;
        }
        if (Schema::hasColumn($table, 'tenant_id')) {
            $row['tenant_id'] = $decoded['tenantId'] ?? ($existing->tenant_id ?? null);
        }
        if (Schema::hasColumn($table, 'status')) {
            $row['status'] = $status;
        }
        if (Schema::hasColumn($table, 'is_deleted')) {
            $row['is_deleted'] = $isDeleted;
        }
        if (Schema::hasColumn($table, 'product_id') && ! isset($row['product_id'])) {
            $row['product_id'] = $decoded['productId'] ?? ($existing->product_id ?? null);
        }
        if (Schema::hasColumn($table, 'variant_id') && ! isset($row['variant_id'])) {
            $row['variant_id'] = $decoded['variantId'] ?? ($existing->variant_id ?? null);
        }

        return $row;
    }

    /**
     * In-memory / cached mapping of all tables and columns in the active database.
     * Prevents repetitive information_schema round-trips over remote database connections.
     */
    private function getTableColumnsMap(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        try {
            $cached = Cache::remember('sync_table_columns_map_v2', 86400, function () {
                $rows = DB::select('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.columns WHERE TABLE_SCHEMA = DATABASE()');
                $map = [];
                foreach ($rows as $r) {
                    $t = $r->TABLE_NAME ?? $r->table_name ?? null;
                    $c = $r->COLUMN_NAME ?? $r->column_name ?? null;
                    if ($t && $c) {
                        $map[$t][$c] = true;
                    }
                }

                return $map;
            });
        } catch (\Throwable $e) {
            $cached = [];
        }

        return $cached ?? [];
    }

    private function tableExists(string $table): bool
    {
        $map = $this->getTableColumnsMap();

        return ! empty($map) ? isset($map[$table]) : Schema::hasTable($table);
    }

    private function columnExists(string $table, string $column): bool
    {
        $map = $this->getTableColumnsMap();

        return ! empty($map) ? isset($map[$table][$column]) : Schema::hasColumn($table, $column);
    }

    /**
     * Resolve an explicitly allow-listed Firestore collection name to its canonical MySQL table name.
     */
    private function resolveSyncableTable(string $collection): ?string
    {
        if (in_array($collection, self::PROTECTED_NON_SYNC_COLLECTIONS, true)) {
            return null;
        }

        if (! array_key_exists($collection, self::SYNCABLE_COLLECTIONS)) {
            return null;
        }

        $table = self::SYNCABLE_COLLECTIONS[$collection];
        if ($collection === 'employee_salary_profiles' && $this->tableExists('employee_salary_profiles')) {
            return 'employee_salary_profiles';
        }

        return $table;
    }

    /**
     * Resolve allow-listed collection name to an existing MySQL table.
     */
    private function resolveTable(string $collection): ?string
    {
        $table = $this->resolveSyncableTable($collection);
        if ($table === null) {
            return null;
        }

        return $this->tableExists($table) ? $table : null;
    }

    /**
     * Synthesize Firestore-compatible profile fields from a MySQL user record.
     */
    private function synthesizeUserFields(object $row): array
    {
        $role = strtoupper((string) ($row->role ?? 'USER'));
        $accountType = ($role === 'EMPLOYEE') ? 'employee' : 'owner';
        $status = strtoupper((string) ($row->status ?? 'ACTIVE'));
        $isActive = ($status !== 'INACTIVE') && empty($row->is_deleted);

        return [
            'uid' => ['stringValue' => (string) $row->id],
            'name' => ['stringValue' => (string) ($row->name ?? 'User')],
            'email' => ['stringValue' => (string) ($row->email ?? '')],
            'phone' => ['stringValue' => (string) ($row->phone ?? '')],
            'accountType' => ['stringValue' => $accountType],
            'isActive' => ['booleanValue' => $isActive],
            'status' => ['stringValue' => $status],
            'role' => ['stringValue' => $role],
        ];
    }

    /**
     * Fetch a single document by collection and ID from MySQL in Firestore wire format.
     */
    public function getDocument(Request $request, string $collection, string $id): JsonResponse
    {
        $id = urldecode($id);
        if (in_array($collection, self::PROTECTED_NON_SYNC_COLLECTIONS, true)) {
            return response()->json([
                'error' => [
                    'code' => 403,
                    'message' => "Collection '{$collection}' cannot be accessed via sync.",
                    'status' => 'PERMISSION_DENIED',
                ],
            ], 403);
        }

        $syncableTable = $this->resolveSyncableTable($collection);
        if (! $syncableTable) {
            return response()->json([
                'error' => [
                    'code' => 404,
                    'message' => "Collection $collection not found.",
                    'status' => 'NOT_FOUND',
                ],
            ], 404);
        }

        $this->authorizeSyncCollectionRead($request, $syncableTable, $collection);

        $table = $this->resolveTable($collection);
        if (! $table) {
            return response()->json([
                'error' => [
                    'code' => 404,
                    'message' => "Collection $collection not found.",
                    'status' => 'NOT_FOUND',
                ],
            ], 404);
        }

        $row = DB::table($table)->where('id', $id)->first();
        if (! $row && Schema::hasColumn($table, 'email')) {
            $row = DB::table($table)->where('email', $id)->first();
        }

        if (! $row) {
            return response()->json([
                'error' => [
                    'code' => 404,
                    'message' => "Document $id not found in $collection.",
                    'status' => 'NOT_FOUND',
                ],
            ], 404);
        }

        $this->authorizeSyncRead($request, $table, $collection, $row);

        $payload = json_decode($row->payload ?? '', true) ?: [];
        $rawFields = $payload['fields'] ?? [];

        if (empty($rawFields)) {
            if ($table === 'users') {
                $rawFields = $this->synthesizeUserFields($row);
            } else {
                $rawFields = self::encodeFields((array) $row);
            }
        } else {
            $rawFields = self::formatFirestoreFields($rawFields);
        }
        if (in_array($collection, self::CATALOGUE_SYNC_COLLECTIONS, true)) {
            $rawFields = $this->mergeCatalogueRelationalFields($table, $row, $rawFields);
        }
        $rawFields = $this->sanitizeSyncDocumentFields($table, $this->authenticatedUser($request), $rawFields);

        $createTime = $row->created_at ? Carbon::parse($row->created_at)->toIso8601String() : now()->toIso8601String();
        $updateTime = $row->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : now()->toIso8601String();

        return response()->json([
            'name' => "projects/nubibilling-local/databases/(default)/documents/{$collection}/{$row->id}",
            'fields' => $rawFields,
            'createTime' => $createTime,
            'updateTime' => $updateTime,
        ]);
    }

    /**
     * Create or upsert a single document into MySQL in Firestore wire format.
     */
    public function createDocument(Request $request, string $collection, ?string $id = null): JsonResponse
    {
        if (in_array($collection, self::PROTECTED_NON_SYNC_COLLECTIONS, true)) {
            return response()->json([
                'error' => [
                    'code' => 403,
                    'message' => "Collection '{$collection}' cannot be modified via sync.",
                    'status' => 'PERMISSION_DENIED',
                ],
            ], 403);
        }

        $syncableTable = $this->resolveSyncableTable($collection);
        if (! $syncableTable) {
            return response()->json([
                'error' => [
                    'code' => 404,
                    'message' => "Collection $collection not found.",
                    'status' => 'NOT_FOUND',
                ],
            ], 404);
        }

        $id = $id ?: ($request->query('documentId') ?: $request->input('id'));
        $rawFields = $request->input('fields', []);
        $decoded = self::decodeFields(is_array($rawFields) ? $rawFields : []);
        $table = $this->resolveTable($collection);

        if (! $table && $syncableTable === 'system_error_analytics') {
            $this->authorizeSyncWrite(
                $request,
                $syncableTable,
                (string) ($id ?? $decoded['id'] ?? ''),
                $decoded,
                null,
                'create',
                $collection,
                is_array($rawFields) ? $rawFields : []
            );
            try {
                if (! Schema::hasTable('system_error_analytics')) {
                    Schema::create('system_error_analytics', function ($tableBlueprint) {
                        $tableBlueprint->string('id', 255)->primary();
                        $tableBlueprint->string('document_path', 500)->nullable();
                        $tableBlueprint->string('business_id', 255)->nullable()->index();
                        $tableBlueprint->string('outlet_id', 255)->nullable()->index();
                        $tableBlueprint->string('tenant_id', 255)->nullable()->index();
                        $tableBlueprint->string('status', 100)->default('ACTIVE')->index();
                        $tableBlueprint->tinyInteger('is_deleted')->default(0)->index();
                        $tableBlueprint->json('payload')->nullable();
                        $tableBlueprint->timestamps();
                    });
                }
                $table = 'system_error_analytics';
            } catch (\Throwable $e) {
                // Return success representation so error analytics never disrupts client flow
                $id = $id ?: ($decoded['id'] ?? (string) Str::uuid());
                $isoNow = now()->toIso8601String();

                return response()->json([
                    'name' => "projects/nubibilling-local/databases/(default)/documents/{$collection}/{$id}",
                    'fields' => self::formatFirestoreFields($rawFields),
                    'createTime' => $isoNow,
                    'updateTime' => $isoNow,
                ], 201);
            }
        }

        if (! $table) {
            return response()->json([
                'error' => [
                    'code' => 404,
                    'message' => "Collection $collection not found.",
                    'status' => 'NOT_FOUND',
                ],
            ], 404);
        }

        $id = $id ?: ($decoded['id'] ?? (string) Str::uuid());
        $now = now();
        $isoNow = $now->toIso8601String();
        $docPath = "$collection/$id";

        $payload = [
            '_documentId' => $id,
            '_documentPath' => $docPath,
            'fields' => $rawFields,
        ];

        try {
            $row = DB::transaction(function () use ($request, $table, $collection, $id, $docPath, $decoded, $payload, $now, &$rawFields): array {
                $existing = DB::table($table)->where('id', $id)->lockForUpdate()->first();
                $action = $existing ? 'update' : 'create';
                $this->authorizeSyncWrite(
                    $request,
                    $table,
                    $id,
                    $decoded,
                    $existing,
                    $action,
                    $collection,
                    is_array($rawFields) ? $rawFields : []
                );
                $this->enforceSyncSubscription($table, $existing, $decoded, false, $request->user());

                if ($table === 'products' || $table === 'product_variants') {
                    $existingPayload = $existing ? (json_decode($existing->payload, true) ?: []) : [];
                    $existingDecoded = self::decodeFields($existingPayload['fields'] ?? []);
                    $mergedFields = array_merge($existingDecoded, $decoded);
                    $status = strtoupper((string) ($mergedFields['status'] ?? 'ACTIVE'));
                    $isDeleted = ! empty($mergedFields['isDeleted']) || $status === 'DELETED';
                    if ($table === 'products') {
                        $this->enforceSyncedProductCustomFields(
                            $mergedFields,
                            $existingDecoded,
                            $decoded,
                            $existing,
                            $isDeleted,
                        );
                    } else {
                        $this->enforceSyncedVariantCustomFields(
                            $mergedFields,
                            $existingDecoded,
                            $decoded,
                            $existing,
                            $isDeleted,
                        );
                    }
                    $payload['fields'] = self::formatFirestoreFields($mergedFields);
                    $rawFields = $payload['fields'];
                }

                $row = $this->mapRowColumns($table, $id, $docPath, $decoded, $payload, $existing, $now);

                if ($existing) {
                    DB::table($table)->where('id', $id)->update($row);
                } else {
                    $row['created_at'] = isset($decoded['createdAt']) ? self::parseAppTimestamp((string) $decoded['createdAt']) : $now;
                    DB::table($table)->insert($row);
                }

                return $row;
            });
        } catch (SubscriptionException $e) {
            return $e->render($request);
        } catch (ValidationException $e) {
            return response()->json([
                'error' => [
                    'code' => 422,
                    'message' => collect($e->errors())->flatten()->first() ?: 'Validation failed.',
                    'status' => 'INVALID_ARGUMENT',
                    'details' => $e->errors(),
                ],
            ], 422);
        } catch (AuthorizationException $e) {
            return response()->json([
                'error' => [
                    'code' => 403,
                    'message' => 'This sync write is not authorized for the requested scope.',
                    'status' => 'PERMISSION_DENIED',
                ],
            ], 403);
        }

        return response()->json([
            'name' => "projects/nubibilling-local/databases/(default)/documents/{$collection}/{$id}",
            'fields' => self::formatFirestoreFields($rawFields),
            'createTime' => isset($row['created_at']) && $row['created_at'] instanceof \DateTimeInterface
                ? $row['created_at']->format('Y-m-d\TH:i:s.u\Z')
                : $isoNow,
            'updateTime' => $isoNow,
        ], 201);
    }

    /**
     * Run a structured query against MySQL tables in Firestore format.
     */
    public function runQuery(Request $request): JsonResponse
    {
        $structured = $request->input('structuredQuery', []);
        $from = $structured['from'][0]['collectionId'] ?? null;
        $requestedReadTime = $request->input('readTime');
        $now = is_string($requestedReadTime) && $requestedReadTime !== ''
            ? $requestedReadTime
            : now()->toIso8601String();

        if (! is_string($from) || $from === '') {
            return response()->json([
                ['readTime' => $now],
            ]);
        }

        if (in_array($from, self::PROTECTED_NON_SYNC_COLLECTIONS, true)) {
            throw new AuthorizationException("Collection '{$from}' cannot be accessed via sync.");
        }

        $syncableTable = $this->resolveSyncableTable($from);
        if (! $syncableTable) {
            return response()->json([
                'error' => [
                    'code' => 404,
                    'message' => "Collection $from not found.",
                    'status' => 'NOT_FOUND',
                ],
            ], 404);
        }

        $this->authorizeSyncCollectionRead($request, $syncableTable, $from);

        $table = $this->resolveTable($from);
        if (! $table) {
            return response()->json([
                ['readTime' => $now],
            ]);
        }

        $query = DB::table($table);
        $catalogueSync = in_array($from, self::CATALOGUE_SYNC_COLLECTIONS, true);
        if (Schema::hasColumn($table, 'is_deleted') && ! $catalogueSync) {
            $query->where('is_deleted', 0);
        }
        $this->applyBusinessQueryScope($request, $query, $table, (string) $from, $structured);

        // Keep every page in a sync read pinned to the caller's server read
        // time. Changes after this boundary are picked up by the next cursor.
        if (is_string($requestedReadTime) && $requestedReadTime !== '' && Schema::hasColumn($table, 'updated_at')) {
            try {
                $query->where('updated_at', '<=', self::parseAppTimestamp($requestedReadTime));
            } catch (\Throwable) {
                // Older clients may send a non-ISO readTime; retain their
                // existing query behavior rather than rejecting the request.
            }
        }

        // Apply filters
        $where = $structured['where'] ?? null;
        if ($where) {
            $filters = [];
            if (isset($where['fieldFilter'])) {
                $filters[] = $where['fieldFilter'];
            } elseif (isset($where['compositeFilter']['filters'])) {
                foreach ($where['compositeFilter']['filters'] as $f) {
                    if (isset($f['fieldFilter'])) {
                        $filters[] = $f['fieldFilter'];
                    }
                }
            }

            foreach ($filters as $filter) {
                $fieldPath = $filter['field']['fieldPath'] ?? '';
                if (! is_string($fieldPath) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*$/', $fieldPath)) {
                    throw ValidationException::withMessages([
                        'structuredQuery.where' => 'The requested field path is invalid.',
                    ]);
                }
                $op = $filter['op'] ?? 'EQUAL';
                $val = self::decodeValue($filter['value'] ?? null);
                if (in_array($fieldPath, ['updatedAt', 'createdAt'], true) && is_string($val)) {
                    try {
                        $val = self::parseAppTimestamp($val);
                    } catch (\Throwable) {
                        // Leave malformed legacy values unchanged.
                    }
                }

                // Map field to column
                $col = null;
                if ($fieldPath === '__name__' || $fieldPath === 'id') {
                    $col = 'id';
                } elseif ($fieldPath === 'scopeType' && Schema::hasColumn($table, 'scope_type')) {
                    $col = 'scope_type';
                } elseif ($fieldPath === 'businessId' && Schema::hasColumn($table, 'business_id')) {
                    $col = 'business_id';
                } elseif ($fieldPath === 'outletId' && Schema::hasColumn($table, 'outlet_id')) {
                    $col = 'outlet_id';
                } elseif ($fieldPath === 'tenantId' && Schema::hasColumn($table, 'tenant_id')) {
                    $col = 'tenant_id';
                } elseif ($fieldPath === 'status' && Schema::hasColumn($table, 'status')) {
                    $col = 'status';
                } elseif ($fieldPath === 'updatedAt' && Schema::hasColumn($table, 'updated_at')) {
                    $col = 'updated_at';
                } elseif ($fieldPath === 'createdAt' && Schema::hasColumn($table, 'created_at')) {
                    $col = 'created_at';
                } elseif (Schema::hasColumn($table, $fieldPath)) {
                    $col = $fieldPath;
                }

                if ($col) {
                    switch ($op) {
                        case 'EQUAL':
                            if (Schema::hasColumn($table, 'payload') && is_string($val)) {
                                $query->where(function ($sub) use ($col, $val, $fieldPath) {
                                    $sub->where($col, '=', $val)
                                        ->orWhere(function ($fallback) use ($col, $val, $fieldPath) {
                                            $fallback->whereNull($col)
                                                ->whereRaw(
                                                    "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.{$fieldPath}.stringValue')), JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.{$fieldPath}'))) = ?",
                                                    [$val]
                                                );
                                        });
                                });
                            } else {
                                $query->where($col, '=', $val);
                            }
                            break;
                        case 'NOT_EQUAL':
                            $query->where($col, '!=', $val);
                            break;
                        case 'GREATER_THAN':
                            $query->where($col, '>', $val);
                            break;
                        case 'GREATER_THAN_OR_EQUAL':
                            $query->where($col, '>=', $val);
                            break;
                        case 'LESS_THAN':
                            $query->where($col, '<', $val);
                            break;
                        case 'LESS_THAN_OR_EQUAL':
                            $query->where($col, '<=', $val);
                            break;
                        case 'IN':
                            if (is_array($val)) {
                                $query->whereIn($col, $val);
                            }
                            break;
                        case 'NOT_IN':
                            if (is_array($val)) {
                                $query->whereNotIn($col, $val);
                            }
                            break;
                        default:
                            $query->where($col, '=', $val);
                    }
                } elseif (Schema::hasColumn($table, 'payload') && is_string($val)) {
                    // Filter in payload JSON
                    $query->whereRaw(
                        "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.{$fieldPath}.stringValue')), JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.{$fieldPath}'))) = ?",
                        [$val]
                    );
                }
            }
        }

        $orderBy = $structured['orderBy'] ?? [];

        // Apply Firestore startAt cursor semantics. Sync pages are ordered by
        // updatedAt + document name for incremental reads, or document name
        // alone for initial snapshots. Ignoring this cursor repeats page one.
        $cursorValues = $structured['startAt']['values'] ?? null;
        if (is_array($cursorValues) && ! empty($cursorValues) && is_array($orderBy)) {
            $cursorId = null;
            $cursorUpdatedAt = null;

            foreach ($orderBy as $index => $order) {
                $fieldPath = $order['field']['fieldPath'] ?? '';
                $value = $cursorValues[$index] ?? null;

                if (($fieldPath === '__name__' || $fieldPath === 'id') && is_array($value)) {
                    $reference = $value['referenceValue'] ?? null;
                    if (is_string($reference) && $reference !== '') {
                        $cursorId = $this->parsePath($reference)['id'] ?: null;
                    }
                }
                if ($fieldPath === 'updatedAt' && is_array($value)) {
                    $timestamp = $value['timestampValue'] ?? null;
                    if (is_string($timestamp) && $timestamp !== '') {
                        $cursorUpdatedAt = self::parseAppTimestamp($timestamp);
                    }
                }
            }

            $before = (bool) ($structured['startAt']['before'] ?? false);
            $operator = $before ? '<' : '>';
            if ($cursorUpdatedAt !== null && Schema::hasColumn($table, 'updated_at')) {
                $query->where(function ($nested) use (
                    $cursorUpdatedAt,
                    $cursorId,
                    $operator,
                ) {
                    $nested->where('updated_at', $operator, $cursorUpdatedAt);
                    if ($cursorId !== null) {
                        $nested->orWhere(function ($tie) use (
                            $cursorUpdatedAt,
                            $cursorId,
                            $operator,
                        ) {
                            $tie->where('updated_at', '=', $cursorUpdatedAt)
                                ->where('id', $operator, $cursorId);
                        });
                    }
                });
            } elseif ($cursorId !== null) {
                $query->where('id', $operator, $cursorId);
            }
        }

        // Apply orderBy
        if (! empty($orderBy)) {
            foreach ($orderBy as $order) {
                $fieldPath = $order['field']['fieldPath'] ?? '';
                $dir = strtoupper($order['direction'] ?? 'ASCENDING') === 'DESCENDING' ? 'desc' : 'asc';
                $col = null;
                if ($fieldPath === '__name__' || $fieldPath === 'id') {
                    $col = 'id';
                } elseif ($fieldPath === 'updatedAt' && Schema::hasColumn($table, 'updated_at')) {
                    $col = 'updated_at';
                } elseif ($fieldPath === 'createdAt' && Schema::hasColumn($table, 'created_at')) {
                    $col = 'created_at';
                } elseif (Schema::hasColumn($table, $fieldPath)) {
                    $col = $fieldPath;
                }
                if ($col) {
                    $query->orderBy($col, $dir);
                }
            }
        }

        $limit = isset($structured['limit']) ? min((int) $structured['limit'], 1000) : 500;
        $rows = $query->limit($limit)->get();

        if ($rows->isEmpty()) {
            return response()->json([
                ['readTime' => $now],
            ]);
        }

        $results = [];
        foreach ($rows as $row) {
            $payload = json_decode($row->payload ?? '', true) ?: [];
            $rawFields = $payload['fields'] ?? [];
            if (empty($rawFields)) {
                if ($table === 'users') {
                    $rawFields = $this->synthesizeUserFields($row);
                } else {
                    $rawFields = self::encodeFields((array) $row);
                }
            } else {
                $rawFields = self::formatFirestoreFields($rawFields);
            }
            if ($catalogueSync) {
                $rawFields = $this->mergeCatalogueRelationalFields($table, $row, $rawFields);
            }
            $rawFields = $this->sanitizeSyncDocumentFields($table, $this->authenticatedUser($request), $rawFields);
            $updateTime = $row->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : $now;
            $createTime = $row->created_at ? Carbon::parse($row->created_at)->toIso8601String() : $now;

            $results[] = [
                'document' => [
                    'name' => "projects/nubibilling-local/databases/(default)/documents/{$from}/{$row->id}",
                    'fields' => $rawFields,
                    'createTime' => $createTime,
                    'updateTime' => $updateTime,
                ],
                'readTime' => $now,
            ];
        }

        return response()->json($results);
    }

    /**
     * Unified Delta Synchronization endpoint.
     * Returns all changed documents and deletions across all operational collections
     * in a single round-trip.
     */
    public function delta(Request $request): JsonResponse
    {
        $since = $request->input('since');
        $businessId = $request->input('business_id') ?: $request->input('businessId');
        $outletId = $request->input('outlet_id') ?: $request->input('outletId');
        $tenantId = $request->input('tenant_id') ?: $request->input('tenantId');
        $user = $this->authenticatedUser($request);
        if (! $user->isAdmin() && (! is_string($businessId) || $businessId === '')) {
            throw ValidationException::withMessages([
                'business_id' => 'Select an authorized business before synchronizing business data.',
            ]);
        }
        if ($businessId) {
            $this->assertBusinessAccess($user, (string) $businessId);
        }
        if ($outletId) {
            $this->assertOutletAccess($user, (string) $outletId, $businessId ? (string) $businessId : null);
        }
        $now = now()->toIso8601String();

        $operationalCollections = [
            'businesses',
            'outlets',
            'roles',
            'permissions',
            'app_config',
            'business_settings',
            'products',
            'product_variants',
            'outlet_products',
            'product_purchase_options',
            'stock_balances',
            'stock_movements',
            'stock_transfers',
            'inventory_transactions',
            'inventory_batches',
            'inventory_batch_movements',
            'inventory_settings',
            'service_recipes',
            'service_recipe_items',
            'purchases',
            'purchase_bills',
            'purchase_bill_items',
            'purchase_orders',
            'purchase_order_items',
            'purchase_returns',
            'suppliers',
            'supplier_balances',
            'supplier_businesses',
            'supplier_ledger_entries',
            'supplier_payments',
            'supplier_refunds',
            'financial_transactions',
            'customers',
            'customer_balances',
            'customer_ledger_entries',
            'invoices',
            'invoice_items',
            'payments',
            'quotations',
            'returns',
            'return_items',
            'return_reasons',
            'expenses',
            'godowns',
            'godown_code_reservations',
            'racks',
            'shelves',
            'storage_locations',
            'employees',
            'employee_outlet_allocations',
            'employee_activities',
            'staff_attendance',
            'staff_attendance_events',
            'staff_khata_transactions',
            'salary_periods',
            'salary_profiles',
            'employee_salary_profiles',
            'units',
            'unit_conversions',
            'product_categories',
            'product_subcategories',
            'category_specification_templates',
            'brands',
            'product_attributes',
            'product_attribute_options',
            'subcategory_attribute_templates',
            'central_product_variants',
        ];

        $changes = [];
        $deleted = [];
        $tombstones = [];
        $permissions = new EmployeePermissionService;
        $seenTables = [];

        foreach ($operationalCollections as $collection) {
            if (! $permissions->isAuthorizedForSyncRead($user, $collection)) {
                continue;
            }

            $table = $this->resolveTable($collection);
            if (! $table) {
                continue;
            }

            // Avoid emitting duplicate rows when a legacy alias maps to an already-synced table.
            if ($collection === 'employee_salary_profiles' && isset($seenTables[$table])) {
                continue;
            }
            $seenTables[$table] = true;

            $query = DB::table($table);
            $this->applyBusinessQueryScope(
                $request,
                $query,
                $table,
                $collection,
                [],
                $businessId ? (string) $businessId : null,
            );
            $isStaffStrictLocation = strtoupper((string) $user->role) === 'STAFF'
                && in_array($table, ['stock_balances', 'storage_locations'], true);
            if ($outletId && $isStaffStrictLocation) {
                $this->applyStaffOutletLocationScope(
                    $user,
                    $query,
                    $table,
                    $businessId ? [(string) $businessId] : $user->authorizedBusinessIds(),
                    (string) $outletId,
                );
            } elseif ($outletId && $this->columnExists($table, 'outlet_id')) {
                $query->where(function (Builder $outletScope) use ($outletId): void {
                    $outletScope->whereNull('outlet_id')->orWhere('outlet_id', $outletId);
                });
            }

            if ($since) {
                // Incremental delta: get records updated since given timestamp
                try {
                    $sinceCarbon = self::parseAppTimestamp($since)->subSeconds(2);
                    if ($this->columnExists($table, 'updated_at')) {
                        $query->where('updated_at', '>=', $sinceCarbon);
                    }
                } catch (\Exception $e) {
                    // If timestamp unparseable, skip updated_at filter
                }
            } else {
                // Initial pull: get active non-deleted records
                if ($this->columnExists($table, 'is_deleted')) {
                    $query->where('is_deleted', 0);
                }
                if ($this->columnExists($table, 'status')) {
                    $query->where('status', '!=', 'DELETED');
                }
            }

            $rows = $query->limit(1000)->get();
            if ($rows->isEmpty()) {
                continue;
            }

            foreach ($rows as $row) {
                $id = (string) $row->id;
                $isDeleted = false;
                if (isset($row->is_deleted) && (int) $row->is_deleted === 1) {
                    $isDeleted = true;
                }
                if (isset($row->status) && strtoupper((string) $row->status) === 'DELETED') {
                    $isDeleted = true;
                }

                if ($isDeleted) {
                    $deleted[$collection][] = $id;
                    $payload = json_decode($row->payload ?? '', true) ?: [];
                    $fields = self::decodeFields($payload['fields'] ?? []);
                    $tombstones[$collection][] = [
                        'collection' => $collection,
                        'id' => $id,
                        'businessId' => Schema::hasColumn($table, 'business_id')
                            ? $row->business_id
                            : ($fields['businessId'] ?? null),
                        'outletId' => Schema::hasColumn($table, 'outlet_id')
                            ? $row->outlet_id
                            : ($fields['outletId'] ?? null),
                        'scopeType' => Schema::hasColumn($table, 'scope_type')
                            ? $row->scope_type
                            : ($fields['scopeType'] ?? null),
                        'catalogueId' => $fields['catalogueId'] ?? null,
                        'deletedAt' => isset($row->updated_at)
                            ? Carbon::parse($row->updated_at)->toIso8601String()
                            : $now,
                    ];

                    continue;
                }

                $payload = json_decode($row->payload ?? '', true) ?: [];
                $rawFields = $payload['fields'] ?? [];
                if (empty($rawFields)) {
                    if ($table === 'users') {
                        $rawFields = $this->synthesizeUserFields($row);
                    } else {
                        $rawFields = self::encodeFields((array) $row);
                    }
                } else {
                    $rawFields = self::formatFirestoreFields($rawFields);
                }
                if (in_array($collection, self::CATALOGUE_SYNC_COLLECTIONS, true)) {
                    $rawFields = $this->mergeCatalogueRelationalFields($table, $row, $rawFields);
                }
                $rawFields = $this->sanitizeSyncDocumentFields($table, $user, $rawFields);

                $updateTime = isset($row->updated_at) ? Carbon::parse($row->updated_at)->toIso8601String() : $now;
                $createTime = isset($row->created_at) ? Carbon::parse($row->created_at)->toIso8601String() : $now;

                $changes[$collection][] = [
                    'name' => "projects/nubibilling-local/databases/(default)/documents/{$collection}/{$id}",
                    'fields' => $rawFields,
                    'createTime' => $createTime,
                    'updateTime' => $updateTime,
                ];
            }
        }

        return response()->json([
            'serverTime' => $now,
            'changes' => (object) $changes,
            'deleted' => (object) $deleted,
            'tombstones' => (object) $tombstones,
        ]);
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthorizationException('Authentication is required for sync.');
        }

        return $user;
    }

    private function assertBusinessAccess(User $user, string $businessId): void
    {
        if ($businessId === '' || ! $user->canAccessBusiness($businessId) || ! Schema::hasTable('businesses')) {
            throw new AuthorizationException('The requested business is not accessible.');
        }
        if (! Schema::hasColumn('businesses', 'id') && ! Schema::hasColumn('businesses', 'business_id')) {
            throw new AuthorizationException('Business identity cannot be verified.');
        }

        $business = DB::table('businesses')->where(function (Builder $query) use ($businessId): void {
            if (Schema::hasColumn('businesses', 'id')) {
                $query->where('id', $businessId);
            }
            if (Schema::hasColumn('businesses', 'business_id')) {
                $query->orWhere('business_id', $businessId);
            }
        });
        if (Schema::hasColumn('businesses', 'is_deleted')) {
            $business->where('is_deleted', 0);
        }

        if (! $business->exists()) {
            throw new AuthorizationException('The requested business does not exist or is inactive.');
        }
    }

    private function assertOutletAccess(User $user, string $outletId, ?string $businessId): void
    {
        if (! Schema::hasTable('outlets')) {
            throw new AuthorizationException('Outlet scope cannot be verified.');
        }

        if (! Schema::hasColumn('outlets', 'id') && ! Schema::hasColumn('outlets', 'outlet_id')) {
            throw new AuthorizationException('Outlet identity cannot be verified.');
        }

        $outletQuery = DB::table('outlets')->where(function (Builder $query) use ($outletId): void {
            if (Schema::hasColumn('outlets', 'id')) {
                $query->where('id', $outletId);
            }
            if (Schema::hasColumn('outlets', 'outlet_id')) {
                $query->orWhere('outlet_id', $outletId);
            }
        });
        if (Schema::hasColumn('outlets', 'is_deleted')) {
            $outletQuery->where('is_deleted', 0);
        }
        $outlet = $outletQuery->first();
        if (! $outlet) {
            throw new AuthorizationException('The requested outlet does not exist.');
        }

        $payloadFields = $this->payloadFields($outlet);
        $outletBusinessId = $outlet->business_id ?? $payloadFields['businessId'] ?? null;
        if (! is_string($outletBusinessId) || $outletBusinessId === '') {
            throw new AuthorizationException('Outlet business scope cannot be verified.');
        }
        $this->assertBusinessAccess($user, $outletBusinessId);

        if ($businessId !== null && $outletBusinessId !== $businessId) {
            throw new AuthorizationException('The requested outlet is not part of the requested business.');
        }

        if (strtoupper((string) $user->role) === 'STAFF' && Schema::hasTable('employees')) {
            $perms = new EmployeePermissionService;
            if (! $perms->isWithinAssignedScope($user, $outletBusinessId, $outletId)) {
                throw new AuthorizationException('The requested outlet is not assigned to this employee.');
            }
        }
    }

    private function authorizeSyncCollectionRead(Request $request, string $table, string $collection): void
    {
        $user = $this->authenticatedUser($request);
        if (in_array($collection, self::PROTECTED_NON_SYNC_COLLECTIONS, true)
            || in_array($table, self::PROTECTED_NON_SYNC_COLLECTIONS, true)) {
            throw new AuthorizationException("Collection '{$collection}' cannot be accessed via sync.");
        }

        if ($table === 'system_error_analytics' && ! $user->isAdmin()) {
            throw new AuthorizationException('System telemetry is restricted to platform administrators.');
        }

        $perms = new EmployeePermissionService;
        if (! $perms->isAuthorizedForSyncRead($user, $collection)) {
            throw new AuthorizationException('You do not have permission to read this sync collection.');
        }
    }

    private function authorizeSyncRead(Request $request, string $table, string $collection, object $row): void
    {
        $this->authorizeSyncCollectionRead($request, $table, $collection);
        $user = $this->authenticatedUser($request);
        if ($table === 'users') {
            if (! $user->isAdmin() && (string) $row->id !== (string) $user->id) {
                throw new AuthorizationException('Users may only sync their own user record.');
            }

            return;
        }

        $fields = $this->payloadFields($row);
        $businessId = $table === 'businesses'
            ? (string) $row->id
            : (string) ($row->business_id ?? $fields['businessId'] ?? '');
        if ($businessId !== '') {
            $this->assertBusinessAccess($user, $businessId);
            if ($table === 'employees') {
                $perms = new EmployeePermissionService;
                if ($perms->isStaff($user)
                    && ! $perms->canReadAllBusinessEmployees($user)
                    && ! $this->employeeRowBelongsToUser($row, $user)) {
                    throw new AuthorizationException('Staff users may only sync their own employee record.');
                }
            }
            if (in_array($table, ['stock_balances', 'storage_locations'], true)
                && strtoupper((string) $user->role) === 'STAFF') {
                $this->assertStaffStockOrLocationAccess($user, $table, $businessId, $fields, $row);
            }

            return;
        }

        $scopeType = strtoupper((string) ($row->scope_type ?? $fields['scopeType'] ?? ''));
        if ($scopeType === 'SYSTEM' || in_array($collection, self::GLOBAL_SYNC_COLLECTIONS, true)) {
            return;
        }

        if ($user->isAdmin()) {
            return;
        }

        throw new AuthorizationException('The sync record has no verifiable business or system scope.');
    }

    /** @param array<string, mixed> $incomingFields @param array<string, mixed> $rawFields */
    private function authorizeSyncWrite(
        Request $request,
        string $table,
        string $id,
        array $incomingFields,
        ?object $existing,
        string $action = 'update',
        ?string $collection = null,
        array $rawFields = [],
    ): void {
        $collectionName = $collection ?? $table;
        if (in_array($collectionName, self::PROTECTED_NON_SYNC_COLLECTIONS, true)
            || in_array($table, self::PROTECTED_NON_SYNC_COLLECTIONS, true)) {
            throw new AuthorizationException("Collection '{$collectionName}' cannot be modified via sync.");
        }

        $user = $this->authenticatedUser($request);
        $perms = new EmployeePermissionService;

        if ($table === 'users') {
            if ($perms->isRoleRestrictedForSyncCollection($user, 'users', $action)) {
                throw new AuthorizationException('Your role does not permit modifying user records via sync.');
            }
            $targetUserId = (string) ($incomingFields['uid'] ?? $id);
            if (! $user->isAdmin() && ($targetUserId !== (string) $user->id || $id !== (string) $user->id)) {
                throw new AuthorizationException('Users may only sync their own user record.');
            }
            if (! $user->isAdmin()) {
                $this->assertNoForbiddenKeysRecursively(
                    $incomingFields,
                    self::USER_FORBIDDEN_SYNC_KEYS,
                    'User sync cannot change account access fields.'
                );
                if ($rawFields !== []) {
                    $this->assertNoForbiddenKeysRecursively(
                        $rawFields,
                        self::USER_FORBIDDEN_SYNC_KEYS,
                        'User sync cannot change account access fields.'
                    );
                }
                $incomingBusinessId = $incomingFields['businessId'] ?? $incomingFields['business_id'] ?? null;
                if ($incomingBusinessId !== null && (string) $incomingBusinessId !== (string) ($user->business_id ?? '')) {
                    throw new AuthorizationException('User sync cannot change the authorized business.');
                }
            }

            return;
        }

        if (in_array($table, self::GLOBAL_SYNC_COLLECTIONS, true) && ! $user->isAdmin()) {
            throw new AuthorizationException('System-wide sync data is read-only for business users.');
        }

        if ($table === 'employees') {
            if ($perms->isStaff($user)) {
                if ($action !== 'update') {
                    throw new AuthorizationException('Staff accounts cannot create or delete employee records via sync.');
                }
                if (! $perms->isAuthorizedForSyncWrite($user, 'employees', 'update')) {
                    throw new AuthorizationException('You do not have permission to modify employee records via sync.');
                }
                if ($this->targetsSelfEmployee($user, $id, $incomingFields, $existing)) {
                    throw new AuthorizationException('Staff accounts cannot modify their own employee record via sync.');
                }
                $this->assertNoForbiddenKeysRecursively(
                    $incomingFields,
                    self::EMPLOYEE_FORBIDDEN_SYNC_KEYS,
                    'Staff accounts cannot modify employee authorization, role, or assignment fields via sync.'
                );
                if ($rawFields !== []) {
                    $this->assertNoForbiddenKeysRecursively(
                        $rawFields,
                        self::EMPLOYEE_FORBIDDEN_SYNC_KEYS,
                        'Staff accounts cannot modify employee authorization, role, or assignment fields via sync.'
                    );
                }
            } elseif (! $user->isAdmin()) {
                $incomingRole = strtoupper((string) ($incomingFields['role'] ?? ''));
                if ($incomingRole !== '' && in_array($incomingRole, ['ADMIN', 'SUPER_ADMIN', 'DEVELOPER', 'SUPER_USER'], true)) {
                    throw new AuthorizationException('Platform roles cannot be assigned via sync.');
                }
            }
        } elseif ($perms->isStaff($user)) {
            if (! $perms->isAuthorizedForSyncWrite($user, $collectionName, $action)) {
                throw new AuthorizationException('You do not have permission to write to this sync collection.');
            }
        }

        $existingFields = $existing ? $this->payloadFields($existing) : [];
        $existingBusinessId = $table === 'businesses'
            ? (string) ($existing->id ?? '')
            : (string) ($existing->business_id ?? $existingFields['businessId'] ?? '');
        $incomingBusinessId = (string) ($incomingFields['businessId'] ?? $incomingFields['business_id'] ?? '');
        if ($existingBusinessId !== '' && $incomingBusinessId !== '' && $existingBusinessId !== $incomingBusinessId) {
            throw new AuthorizationException('A sync write cannot transfer a record between businesses.');
        }

        $businessId = $incomingBusinessId !== '' ? $incomingBusinessId : $existingBusinessId;
        $incomingScope = strtoupper((string) ($incomingFields['scopeType'] ?? ''));
        $existingScope = strtoupper((string) ($existing->scope_type ?? $existingFields['scopeType'] ?? ''));

        if ($existingBusinessId !== '' && $incomingScope === 'SYSTEM' && ! $user->isAdmin()) {
            throw new AuthorizationException('Business records cannot be moved to system scope.');
        }
        if ($businessId !== '' && $existingBusinessId === '' && $existingScope === 'SYSTEM' && ! $user->isAdmin()) {
            throw new AuthorizationException('System catalogue records cannot be moved into business scope.');
        }
        if ($businessId !== '' && $incomingScope === 'SYSTEM' && ! $user->isAdmin()) {
            throw new AuthorizationException('Business users cannot write system-scoped records.');
        }
        if ($businessId !== '') {
            $this->assertBusinessAccess($user, $businessId);
            if (in_array($table, ['stock_balances', 'storage_locations'], true)
                && strtoupper((string) $user->role) === 'STAFF') {
                $this->assertStaffStockOrLocationAccess($user, $table, $businessId, $incomingFields, $existing);

                return;
            }
            $outletId = $incomingFields['outletId'] ?? $incomingFields['outlet_id'] ?? $existingFields['outletId'] ?? $existing->outlet_id ?? null;
            if (is_string($outletId) && $outletId !== '') {
                $this->assertOutletAccess($user, $outletId, $businessId);
            }

            return;
        }

        if ($incomingScope === 'SYSTEM' || $existingScope === 'SYSTEM' || in_array($table, self::GLOBAL_SYNC_COLLECTIONS, true)) {
            if (! $user->isAdmin()) {
                throw new AuthorizationException('System-wide sync data is read-only for business users.');
            }

            return;
        }

        if ($action === 'delete' && $existing === null) {
            $outletId = $incomingFields['outletId'] ?? $incomingFields['outlet_id'] ?? null;
            $authorizedBusinessIds = $user->accessibleBusinessIds();
            if ($user->isAdmin() || $authorizedBusinessIds !== []) {
                if (is_string($outletId) && $outletId !== '' && ! $user->isAdmin()) {
                    $this->assertOutletAccess($user, $outletId, null);
                }

                return;
            }
        }

        if (! $user->isAdmin()) {
            throw new AuthorizationException('Business scope is required for this sync write.');
        }
    }

    /** @param array<string, mixed> $structured */
    private function applyBusinessQueryScope(
        Request $request,
        Builder $query,
        string $table,
        string $collection,
        array $structured,
        ?string $businessId = null,
    ): void {
        $user = $this->authenticatedUser($request);
        $requestedBusinessIds = $businessId !== null
            ? [$businessId]
            : $this->requestedBusinessIds($structured);
        foreach ($requestedBusinessIds as $requestedBusinessId) {
            $this->assertBusinessAccess($user, $requestedBusinessId);
        }

        if ($table === 'users') {
            if (! $user->isAdmin()) {
                $query->where('id', $user->id);
            }

            return;
        }
        if ($table === 'businesses') {
            if (! $user->isAdmin()) {
                $query->whereIn('id', $requestedBusinessIds ?: $user->accessibleBusinessIds());
            }

            return;
        }
        if ($user->isAdmin()) {
            return;
        }

        $allowedBusinessIds = $requestedBusinessIds ?: $user->accessibleBusinessIds();
        $hasBusinessId = Schema::hasColumn($table, 'business_id');
        $hasScopeType = Schema::hasColumn($table, 'scope_type');
        $hasPayload = Schema::hasColumn($table, 'payload');
        if (! $hasBusinessId && ! $hasScopeType && ! $hasPayload) {
            if (in_array($collection, self::GLOBAL_SYNC_COLLECTIONS, true)) {
                return;
            }

            throw new AuthorizationException('The sync collection has no verifiable scope.');
        }

        $businessJson = $hasPayload ? $this->payloadValueExpression('businessId') : null;
        $scopeJson = $hasPayload ? $this->payloadValueExpression('scopeType') : null;
        $query->where(function (Builder $scope) use (
            $hasBusinessId,
            $hasScopeType,
            $hasPayload,
            $businessJson,
            $scopeJson,
            $allowedBusinessIds,
            $collection,
        ): void {
            $hasClause = false;
            if ($hasBusinessId && $allowedBusinessIds !== []) {
                $scope->whereIn('business_id', $allowedBusinessIds);
                $hasClause = true;
                if ($hasPayload) {
                    $scope->orWhere(function (Builder $payloadBusiness) use ($businessJson, $allowedBusinessIds): void {
                        $payloadBusiness->whereNull('business_id')
                            ->whereRaw("{$businessJson} IN (".implode(',', array_fill(0, count($allowedBusinessIds), '?')).')', $allowedBusinessIds);
                    });
                }
            }
            if (! $hasBusinessId && $hasPayload && $allowedBusinessIds !== []) {
                $scope->orWhereRaw("{$businessJson} IN (".implode(',', array_fill(0, count($allowedBusinessIds), '?')).')', $allowedBusinessIds);
                $hasClause = true;
            }
            if ($hasScopeType) {
                $scope->orWhere(function (Builder $system) use ($hasBusinessId, $hasPayload, $businessJson): void {
                    $system->where('scope_type', 'SYSTEM');
                    if ($hasBusinessId) {
                        $system->whereNull('business_id');
                    }
                    if ($hasPayload) {
                        $system->where(function (Builder $payloadScope) use ($businessJson): void {
                            $payloadScope->whereRaw("{$businessJson} IS NULL")
                                ->orWhereRaw("{$businessJson} = ''");
                        });
                    }
                });
                $hasClause = true;
            } elseif ($hasPayload && $scopeJson !== null) {
                $scope->orWhere(function (Builder $system) use ($scopeJson, $businessJson): void {
                    $system->whereRaw("{$scopeJson} = ?", ['SYSTEM'])
                        ->where(function (Builder $payloadScope) use ($businessJson): void {
                            $payloadScope->whereRaw("{$businessJson} IS NULL")
                                ->orWhereRaw("{$businessJson} = ''");
                        });
                });
                $hasClause = true;
            }
            if ($hasBusinessId && ! $hasScopeType && in_array($collection, self::GLOBAL_SYNC_COLLECTIONS, true)) {
                $scope->orWhere(function (Builder $global) use ($hasPayload, $businessJson): void {
                    $global->whereNull('business_id');
                    if ($hasPayload) {
                        $global->where(function (Builder $payloadScope) use ($businessJson): void {
                            $payloadScope->whereRaw("{$businessJson} IS NULL")
                                ->orWhereRaw("{$businessJson} = ''");
                        });
                    }
                });
                $hasClause = true;
            }
            if (! $hasClause && in_array($collection, self::GLOBAL_SYNC_COLLECTIONS, true)) {
                if ($hasBusinessId) {
                    $scope->whereNull('business_id');
                } elseif (! $hasPayload && ! $hasScopeType) {
                    $scope->whereRaw('1 = 1');
                }
            } elseif (! $hasClause) {
                $scope->whereRaw('1 = 0');
            }
        });

        if (in_array($table, ['stock_balances', 'storage_locations'], true)
            && strtoupper((string) $user->role) === 'STAFF') {
            $this->applyStaffOutletLocationScope($user, $query, $table, $allowedBusinessIds);
        }

        if ($table === 'employees') {
            $perms = new EmployeePermissionService;
            if ($perms->isStaff($user) && ! $perms->canReadAllBusinessEmployees($user)) {
                $this->scopeEmployeeQueryToSelf($query, $user, $hasPayload);
            }
        }
    }

    /** @return array<string, string> */
    private function extractRequestScopeFields(Request $request): array
    {
        $fields = [];
        $businessId = $request->input('business_id') ?? $request->input('businessId');
        if (is_string($businessId) && $businessId !== '') {
            $fields['businessId'] = $businessId;
        }
        $outletId = $request->input('outlet_id') ?? $request->input('outletId');
        if (is_string($outletId) && $outletId !== '') {
            $fields['outletId'] = $outletId;
        }

        return $fields;
    }

    /**
     * @param  list<string>  $forbiddenNormalizedKeys
     */
    private function assertNoForbiddenKeysRecursively(mixed $data, array $forbiddenNormalizedKeys, string $message): void
    {
        if (! is_array($data)) {
            return;
        }

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $normalizedKey = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key));
                if ($normalizedKey !== '' && in_array($normalizedKey, $forbiddenNormalizedKeys, true)) {
                    throw new AuthorizationException($message);
                }
            }
            if (is_array($value)) {
                $this->assertNoForbiddenKeysRecursively($value, $forbiddenNormalizedKeys, $message);
            }
        }
    }

    /** @param array<string, mixed> $incomingFields */
    private function targetsSelfEmployee(User $user, string $id, array $incomingFields, ?object $existing): bool
    {
        if ((string) $id === (string) $user->id) {
            return true;
        }

        if ($existing !== null && $this->employeeRowBelongsToUser($existing, $user)) {
            return true;
        }

        $incomingUid = $incomingFields['uid'] ?? null;

        return is_string($incomingUid) && $incomingUid !== '' && $incomingUid === (string) $user->id;
    }

    private function employeeRowBelongsToUser(object $row, User $user): bool
    {
        $fields = $this->payloadFields($row);
        $empUid = (string) ($fields['uid'] ?? '');

        return $empUid !== '' && $empUid === (string) $user->id;
    }

    private function scopeEmployeeQueryToSelf(Builder $query, User $user, bool $hasPayload): void
    {
        if (! $hasPayload) {
            $query->whereRaw('1 = 0');

            return;
        }

        $uidJson = $this->payloadValueExpression('uid');
        $query->whereRaw("{$uidJson} = ?", [(string) $user->id]);
    }

    /**
     * @param  array<string, mixed>  $rawFields
     * @return array<string, mixed>
     */
    private function sanitizeSyncDocumentFields(string $table, User $user, array $rawFields): array
    {
        if (! in_array($table, ['users', 'employees'], true)) {
            return $rawFields;
        }

        foreach (['password', 'pin', 'pinHash', 'rememberToken', 'remember_token'] as $secretKey) {
            unset($rawFields[$secretKey]);
        }

        if ($table === 'employees') {
            $perms = new EmployeePermissionService;
            if ($perms->isStaff($user)
                && ! $perms->isAuthorized($user, [
                    'salary.view', 'salary.manage', 'SALARY_VIEW', 'SALARY_MANAGE',
                    'staff_salary', 'staff.manage',
                ])) {
                foreach ([
                    'bankAccount', 'bankAccountNumber', 'ifscCode',
                    'panNumber', 'aadhaarNumber', 'salary', 'baseSalary', 'ctc',
                ] as $sensitiveKey) {
                    unset($rawFields[$sensitiveKey]);
                }
            }
        }

        return $rawFields;
    }

    /**
     * @param  list<string>  $businessIds
     * @return list<string>
     */
    private function staffAuthorizedOutlets(User $user, array $businessIds, ?string $requestedOutletId = null): array
    {
        if (! Schema::hasTable('employees')) {
            return [];
        }

        $perms = new EmployeePermissionService;
        $assignedOutlets = [];
        foreach ($businessIds as $bId) {
            foreach ($perms->assignedOutletIds($user, (string) $bId) as $oId) {
                $assignedOutlets[] = $oId;
            }
        }
        $assignedOutlets = array_values(array_unique($assignedOutlets));

        if ($requestedOutletId !== null && $requestedOutletId !== '') {
            return in_array($requestedOutletId, $assignedOutlets, true) ? [$requestedOutletId] : [];
        }

        return $assignedOutlets;
    }

    /**
     * Active, non-deleted storage locations explicitly assigned to any outlet in $outletIds
     * (excluding CENTRAL Godowns, INACTIVE/DELETED locations, and unassigned/foreign outlets).
     *
     * @param  list<string>  $businessIds
     * @param  list<string>  $outletIds
     * @return list<string>
     */
    private function staffAuthorizedStorageLocationIds(array $businessIds, array $outletIds, bool $godownsOnly = false): array
    {
        if ($businessIds === [] || $outletIds === [] || ! Schema::hasTable('storage_locations')) {
            return [];
        }

        $query = DB::table('storage_locations');
        if ($this->columnExists('storage_locations', 'business_id')) {
            $query->whereIn('business_id', $businessIds);
        }
        if ($this->columnExists('storage_locations', 'is_deleted')) {
            $query->where('is_deleted', 0);
        }

        $allowed = [];
        foreach ($query->get() as $gRow) {
            $gFields = $this->payloadFields($gRow);
            $gBus = (string) ($gRow->business_id ?? $gFields['businessId'] ?? '');
            if (! in_array($gBus, $businessIds, true)) {
                continue;
            }
            $gDeleted = (isset($gRow->is_deleted) && (int) $gRow->is_deleted === 1)
                || (($gFields['isDeleted'] ?? false) === true);
            $gStatus = strtoupper((string) ($gRow->status ?? $gFields['status'] ?? 'ACTIVE'));
            if ($gDeleted || $gStatus === 'INACTIVE' || $gStatus === 'DELETED') {
                continue;
            }
            $gType = strtoupper((string) ($gFields['type'] ?? 'GODOWN'));
            if ($godownsOnly && $gType !== 'GODOWN') {
                continue;
            }
            $gOutlet = (string) ($gRow->outlet_id ?? $gFields['outletId'] ?? '');
            $gScope = strtoupper((string) ($gFields['godownScope'] ?? ($gOutlet !== '' ? 'OUTLET' : 'CENTRAL')));
            if (($gType === 'GODOWN' && $gScope === 'CENTRAL') || $gOutlet === '' || ! in_array($gOutlet, $outletIds, true)) {
                continue;
            }
            $allowed[] = (string) ($gRow->id ?? $gFields['storageLocationId'] ?? '');
        }

        return array_values(array_filter(array_unique($allowed), fn (string $id): bool => $id !== ''));
    }

    /**
     * Strict fail-closed STAFF scope for stock_balances and storage_locations:
     * never treats NULL outlet_id as authorized on its own.
     *
     * @param  list<string>  $businessIds
     */
    private function applyStaffOutletLocationScope(
        User $user,
        Builder $query,
        string $table,
        array $businessIds,
        ?string $requestedOutletId = null,
    ): void {
        $allowedOutlets = $this->staffAuthorizedOutlets($user, $businessIds, $requestedOutletId);
        if ($allowedOutlets === [] || ! $this->columnExists($table, 'outlet_id')) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($table === 'storage_locations') {
            $allowedLocations = $this->staffAuthorizedStorageLocationIds($businessIds, $allowedOutlets);
            if ($allowedLocations === []) {
                $query->whereRaw('1 = 0');

                return;
            }
            $query->whereIn('id', $allowedLocations);

            return;
        }

        // stock_balances: allow counter balances strictly in $allowedOutlets, OR
        // GODOWN balances explicitly backed by an active OUTLET-scoped Godown in $allowedOutlets.
        $allowedGodownIds = $this->staffAuthorizedStorageLocationIds($businessIds, $allowedOutlets, true);
        $hasLocType = $this->columnExists($table, 'location_type');
        $hasLocId = $this->columnExists($table, 'location_id');
        if ($this->columnExists($table, 'status')) {
            $query->where('status', '!=', 'INACTIVE')->where('status', '!=', 'DELETED');
        }
        $query->where(function (Builder $staffScope) use ($allowedOutlets, $allowedGodownIds, $hasLocType, $hasLocId): void {
            $staffScope->where(function (Builder $direct) use ($allowedOutlets, $hasLocType): void {
                $direct->whereIn('outlet_id', $allowedOutlets);
                if ($hasLocType) {
                    $direct->where(function (Builder $lt): void {
                        $lt->whereNull('location_type')->orWhere('location_type', '!=', 'GODOWN');
                    });
                }
            });
            if ($hasLocType && $hasLocId && $allowedGodownIds !== []) {
                $staffScope->orWhere(function (Builder $gdn) use ($allowedOutlets, $allowedGodownIds): void {
                    $gdn->where('location_type', 'GODOWN')
                        ->whereIn('location_id', $allowedGodownIds)
                        ->where(function (Builder $gdnOutlet) use ($allowedOutlets): void {
                            $gdnOutlet->whereNull('outlet_id')->orWhereIn('outlet_id', $allowedOutlets);
                        });
                });
            }
        });
    }

    private function assertStaffStockOrLocationAccess(
        User $user,
        string $table,
        string $businessId,
        array $fields,
        ?object $existing = null,
    ): void {
        $existingFields = $existing ? $this->payloadFields($existing) : [];
        $allowedOutlets = $this->staffAuthorizedOutlets($user, [$businessId]);
        if ($allowedOutlets === []) {
            throw new AuthorizationException('No active outlet assignment authorizes this operation.');
        }

        $status = strtoupper((string) ($fields['status'] ?? ($existing->status ?? ($existingFields['status'] ?? 'ACTIVE'))));
        if ($status === 'INACTIVE' || $status === 'DELETED') {
            throw new AuthorizationException('Inactive or deleted inventory records cannot be synced by staff.');
        }

        $outletId = trim((string) ($fields['outletId'] ?? ($existing->outlet_id ?? ($existingFields['outletId'] ?? ''))));

        if ($table === 'storage_locations') {
            $type = strtoupper((string) ($fields['type'] ?? ($existingFields['type'] ?? 'GODOWN')));
            $scope = strtoupper((string) ($fields['godownScope'] ?? ($existingFields['godownScope'] ?? ($outletId !== '' ? 'OUTLET' : 'CENTRAL'))));
            if ($type === 'GODOWN' && $scope === 'CENTRAL') {
                throw new AuthorizationException('Central Godowns are not accessible to staff.');
            }
            if ($outletId === '' || ! in_array($outletId, $allowedOutlets, true)) {
                throw new AuthorizationException('The storage location outlet is not assigned to this employee.');
            }
            $this->assertOutletAccess($user, $outletId, $businessId);

            return;
        }

        // stock_balances
        $locationType = strtoupper((string) ($fields['locationType'] ?? ($existing->location_type ?? ($existingFields['locationType'] ?? ''))));
        $locationId = trim((string) ($fields['locationId'] ?? ($existing->location_id ?? ($existingFields['locationId'] ?? ''))));

        if ($locationType === 'GODOWN') {
            if ($locationId === '') {
                throw new AuthorizationException('Malformed Godown stock balance cannot be accessed by staff.');
            }
            $allowedGodownIds = $this->staffAuthorizedStorageLocationIds([$businessId], $allowedOutlets, true);
            if (! in_array($locationId, $allowedGodownIds, true)) {
                throw new AuthorizationException('The requested Godown balance is not assigned to this employee.');
            }
            if ($outletId !== '' && ! in_array($outletId, $allowedOutlets, true)) {
                throw new AuthorizationException('The stock balance outlet does not match the employee scope.');
            }

            return;
        }

        if ($outletId === '' || ! in_array($outletId, $allowedOutlets, true)) {
            throw new AuthorizationException('Stock balance without an assigned outlet cannot be accessed by staff.');
        }
        $this->assertOutletAccess($user, $outletId, $businessId);
    }

    /** @param array<string, mixed> $structured
     * @return list<string>
     */
    private function requestedBusinessIds(array $structured): array
    {
        $where = $structured['where'] ?? [];
        $filters = [];
        if (isset($where['fieldFilter'])) {
            $filters[] = $where['fieldFilter'];
        } elseif (isset($where['compositeFilter']['filters'])) {
            foreach ($where['compositeFilter']['filters'] as $filter) {
                if (isset($filter['fieldFilter'])) {
                    $filters[] = $filter['fieldFilter'];
                }
            }
        }

        $ids = [];
        foreach ($filters as $filter) {
            $field = $filter['field']['fieldPath'] ?? '';
            if (! in_array($field, ['businessId', 'business_id'], true)) {
                continue;
            }
            $operator = strtoupper((string) ($filter['op'] ?? 'EQUAL'));
            $value = self::decodeValue($filter['value'] ?? null);
            if ($operator === 'EQUAL' && is_string($value) && $value !== '') {
                $ids[] = $value;
            } elseif ($operator === 'IN' && is_array($value)) {
                foreach ($value as $candidate) {
                    if (! is_string($candidate) || $candidate === '') {
                        throw ValidationException::withMessages(['businessId' => 'Business filters must contain valid IDs.']);
                    }
                    $ids[] = $candidate;
                }
            } else {
                throw ValidationException::withMessages(['businessId' => 'Business filters must use EQUAL or IN.']);
            }
        }

        return array_values(array_unique($ids));
    }

    private function payloadFields(object $row): array
    {
        $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];

        return self::decodeFields($payload['fields'] ?? []);
    }

    private function mergeCatalogueRelationalFields(string $table, object $row, array $fields): array
    {
        foreach ([
            'business_id' => 'businessId',
            'outlet_id' => 'outletId',
            'tenant_id' => 'tenantId',
            'scope_type' => 'scopeType',
            'category_id' => 'categoryId',
            'business_type_id' => 'businessTypeId',
            'business_sub_type_id' => 'businessSubTypeId',
        ] as $column => $field) {
            if (Schema::hasColumn($table, $column)) {
                $val = $row->{$column} === '' ? null : $row->{$column};
                if ($val !== null || array_key_exists($field, $fields)) {
                    $fields[$field] = self::encodeValue($val);
                }
            }
        }
        if (isset($row->status)) {
            $status = strtoupper((string) $row->status);
            $isDeleted = (isset($row->is_deleted) && (bool) $row->is_deleted) || $status === 'DELETED';
            $fields['status'] = self::encodeValue($status);
            if (array_key_exists('isActive', $fields)) {
                $fields['isActive'] = self::encodeValue($status === 'ACTIVE' && ! $isDeleted);
            }
        }
        if (isset($row->is_deleted)) {
            $isDeleted = (bool) $row->is_deleted || strtoupper((string) ($row->status ?? '')) === 'DELETED';
            if ($isDeleted || array_key_exists('isDeleted', $fields)) {
                $fields['isDeleted'] = self::encodeValue($isDeleted);
            }
            if ($isDeleted && isset($row->updated_at)) {
                $fields['deletedAt'] = [
                    'timestampValue' => Carbon::parse($row->updated_at)->toIso8601String(),
                ];
            }
        }
        if (isset($row->updated_at)) {
            $fields['updatedAt'] = [
                'timestampValue' => Carbon::parse($row->updated_at)->toIso8601String(),
            ];
        }
        if (isset($row->created_at)) {
            $fields['createdAt'] = [
                'timestampValue' => Carbon::parse($row->created_at)->toIso8601String(),
            ];
        }

        return $fields;
    }

    private function payloadValueExpression(string $field): string
    {
        return "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.{$field}.stringValue')), JSON_UNQUOTE(JSON_EXTRACT(payload, '$.fields.{$field}')))";
    }

    /**
     * Helper to parse collection and document id from a resource path.
     */
    private function parsePath(string $target): array
    {
        $target = trim($target);
        if (str_contains($target, '/documents/')) {
            $parts = explode('/documents/', $target, 2);
            $target = $parts[1] ?? '';
        }
        $segments = explode('/', $target);
        $collection = $segments[0] ?? '';
        $id = count($segments) > 1 ? urldecode(implode('/', array_slice($segments, 1))) : '';

        return [
            'collection' => $collection,
            'id' => $id,
        ];
    }
}
