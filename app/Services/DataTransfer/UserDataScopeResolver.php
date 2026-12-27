<?php

namespace App\Services\DataTransfer;

use App\Http\Controllers\Api\V1\SyncController;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UserDataScopeResolver
{
    public const NEVER_EXPORT_TABLES = [
        'personal_access_tokens',
        'password_reset_tokens',
        'email_otps',
        'email_mailboxes',
        'email_messages',
        'email_recipients',
        'email_delivery_events',
        'email_imap_processed_messages',
        'email_audit_logs',
        'sessions',
        'license_signing_keys',
        'payment_gateway_configs',
        'gateway_webhook_events',
    ];

    public const SYSTEM_TABLES = [
        'migrations',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'sessions',
        'password_reset_tokens',
        'personal_access_tokens',
        'email_otps',
        'email_mailboxes',
        'email_messages',
        'email_recipients',
        'email_delivery_events',
        'email_imap_processed_messages',
        'email_audit_logs',
    ];

    public const GLOBAL_CATALOGUE_TABLES = [
        'app_config',
        'app_remote_feature_flags',
        'app_releases',
        'business_types',
        'business_sub_types',
        'business_subtype_masters',
        'brands',
        'product_categories',
        'product_subcategories',
        'product_attributes',
        'product_attribute_options',
        'subcategory_attribute_templates',
        'category_specification_templates',
        'central_product_master',
        'central_product_master_verified',
        'central_product_variants',
        'product_catalogue_releases',
        'units',
        'unit_conversions',
        'hsn_codes',
        'pack_sizes',
        'roles',
        'permissions',
        'terms_and_conditions',
        'master_data_audit_logs',
    ];

    public const REDACTED_COLUMNS = [
        'users' => ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'],
        'user_documents' => ['number_encrypted'],
        'business_license_tokens' => ['signature', 'token_payload', 'license_token'],
        'subscription_payments' => ['gateway_signature', 'raw_payload'],
        'license_signing_keys' => ['private_key', 'private_key_encrypted', 'signing_key'],
        'payment_gateway_configs' => ['key_secret', 'secret_key', 'webhook_secret', 'merchant_key', 'credentials_encrypted'],
    ];

    /**
     * Resolve all businesses, outlets, and employee IDs linked to a user.
     *
     * @return array{
     *     user: User,
     *     userId: string,
     *     isStaff: bool,
     *     includeBusinessData: bool,
     *     businessIds: list<string>,
     *     outletIds: list<string>,
     *     tenantIds: list<string>,
     *     employeeIds: list<string>
     * }
     */
    public function resolveUserScope(string $userId, bool $includeBusinessDataForStaff = false): array
    {
        $user = User::withTrashed()->findOrFail($userId);
        $roleUpper = strtoupper((string) ($user->role ?? 'USER'));
        $isStaff = $roleUpper === 'STAFF';

        $businessIds = [];
        $employeeIds = [];
        $tenantIds = [(string) $user->id];

        if (! empty($user->business_id) && (! $isStaff || $includeBusinessDataForStaff)) {
            $businessIds[] = (string) $user->business_id;
        }

        if (Schema::hasTable('employees')) {
            foreach (DB::table('employees')->get() as $empRow) {
                $fields = $this->decodeRowFields($empRow);
                $empUid = (string) ($fields['uid'] ?? $empRow->user_id ?? '');
                if ($empUid !== (string) $user->id) {
                    continue;
                }
                $employeeIds[] = (string) $empRow->id;
                if ($isStaff && ! $includeBusinessDataForStaff) {
                    continue;
                }
                $ownerUid = trim((string) ($fields['ownerUid'] ?? $empRow->tenant_id ?? ''));
                if ($ownerUid !== '') {
                    $tenantIds[] = $ownerUid;
                }
                if (! empty($empRow->business_id)) {
                    $businessIds[] = (string) $empRow->business_id;
                }
                $empBizIds = $fields['businessIds'] ?? [];
                if (is_array($empBizIds)) {
                    foreach ($empBizIds as $bId) {
                        if (is_string($bId) && $bId !== '') {
                            $businessIds[] = $bId;
                        }
                    }
                }
            }
        }

        if ((! $isStaff || $includeBusinessDataForStaff) && Schema::hasTable('businesses')) {
            foreach (DB::table('businesses')->get() as $bizRow) {
                $fields = $this->decodeRowFields($bizRow);
                $ownerUid = (string) ($fields['ownerUid'] ?? $bizRow->owner_uid ?? $bizRow->tenant_id ?? '');
                $bizId = (string) ($fields['businessId'] ?? $bizRow->business_id ?? $bizRow->id);

                if (in_array($ownerUid, $tenantIds, true) || in_array((string) $bizRow->id, $businessIds, true) || in_array($bizId, $businessIds, true)) {
                    $businessIds[] = (string) $bizRow->id;
                    if ($bizId !== '') {
                        $businessIds[] = $bizId;
                    }
                }
            }
        }

        $businessIds = array_values(array_unique(array_filter($businessIds)));
        $outletIds = [];
        if ($businessIds !== [] && Schema::hasTable('outlets')) {
            $outletIds = DB::table('outlets')
                ->whereIn('business_id', $businessIds)
                ->pluck('id')
                ->map(fn ($id): string => (string) $id)
                ->all();
        }

        return [
            'user' => $user,
            'userId' => (string) $user->id,
            'isStaff' => $isStaff,
            'includeBusinessData' => ! $isStaff || $includeBusinessDataForStaff,
            'businessIds' => $businessIds,
            'outletIds' => array_values(array_unique($outletIds)),
            'tenantIds' => array_values(array_unique($tenantIds)),
            'employeeIds' => array_values(array_unique($employeeIds)),
        ];
    }

    /**
     * Discover database tables and their column/PK metadata (MySQL & SQLite compatible).
     *
     * @return list<array{
     *     name: string,
     *     columns: list<string>,
     *     primary_key: ?string,
     *     is_system: bool,
     *     is_global: bool
     * }>
     */
    public function discoverTables(
        string $scope,
        bool $includeGlobal = false,
        bool $includeSystemTables = false,
    ): array {
        $rawTables = Schema::getTables();
        $result = [];

        foreach ($rawTables as $tableInfo) {
            $name = is_array($tableInfo) ? (string) ($tableInfo['name'] ?? '') : (string) ($tableInfo->name ?? '');
            if ($name === '' || str_starts_with($name, 'sqlite_') || in_array($name, self::NEVER_EXPORT_TABLES, true)) {
                continue;
            }

            $isSystem = in_array($name, self::SYSTEM_TABLES, true);
            $isGlobal = in_array($name, self::GLOBAL_CATALOGUE_TABLES, true);

            if ($scope === 'user') {
                if ($isSystem) {
                    continue;
                }
                if ($isGlobal && ! $includeGlobal) {
                    continue;
                }
            } else {
                if ($isSystem && ! $includeSystemTables) {
                    continue;
                }
            }

            $columns = array_map(
                fn ($col): string => is_array($col) ? (string) $col['name'] : (string) $col->name,
                Schema::getColumns($name)
            );
            if ($columns === []) {
                continue;
            }

            $primaryKey = $this->resolveSinglePrimaryKey($name, $columns);

            // In user scope, include only tables that have user/business/tenant/outlet relation (or global if opted in)
            if ($scope === 'user' && ! $isGlobal) {
                $hasUserLink = in_array($name, ['users', 'businesses', 'outlets', 'employees'], true)
                    || in_array('user_id', $columns, true)
                    || in_array('business_id', $columns, true)
                    || in_array('tenant_id', $columns, true)
                    || in_array('outlet_id', $columns, true);

                if (! $hasUserLink) {
                    continue;
                }
            }

            $result[] = [
                'name' => $name,
                'columns' => $columns,
                'primary_key' => $primaryKey,
                'is_system' => $isSystem,
                'is_global' => $isGlobal,
            ];
        }

        // Order tables with core identity tables first so SQL/JSON imports satisfy dependencies cleanly
        $priority = [
            'users' => 1,
            'user_documents' => 2,
            'businesses' => 3,
            'outlets' => 4,
            'employees' => 5,
            'business_settings' => 6,
        ];

        usort($result, function (array $a, array $b) use ($priority): int {
            $pa = $priority[$a['name']] ?? 100;
            $pb = $priority[$b['name']] ?? 100;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }

            return strcmp($a['name'], $b['name']);
        });

        return $result;
    }

    /**
     * Apply per-user isolation filters to a query builder.
     *
     * @param  array{name: string, columns: list<string>, primary_key: ?string, is_system: bool, is_global: bool}  $tableMeta
     * @param  array<string, mixed>  $userScope
     */
    public function applyUserScopeToQuery(Builder $query, array $tableMeta, array $userScope): void
    {
        $table = $tableMeta['name'];
        $columns = $tableMeta['columns'];
        $userId = $userScope['userId'];
        $businessIds = $userScope['businessIds'];
        $outletIds = $userScope['outletIds'];
        $tenantIds = $userScope['tenantIds'];
        $employeeIds = $userScope['employeeIds'];
        $includeBusiness = (bool) $userScope['includeBusinessData'];

        if ($tableMeta['is_global']) {
            if (in_array('scope_type', $columns, true) && in_array('business_id', $columns, true)) {
                $query->where(function (Builder $q) use ($businessIds): void {
                    $q->where('scope_type', 'SYSTEM')
                        ->orWhereNull('business_id');
                    if ($businessIds !== []) {
                        $q->orWhereIn('business_id', $businessIds);
                    }
                });
            }

            return;
        }

        if ($table === 'users') {
            $query->where('id', $userId);

            return;
        }

        if ($table === 'businesses') {
            if (! $includeBusiness || $businessIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('id', $businessIds);
            }

            return;
        }

        if ($table === 'outlets') {
            if (! $includeBusiness || $businessIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('business_id', $businessIds);
            }

            return;
        }

        if ($table === 'employees') {
            $query->where(function (Builder $q) use ($employeeIds, $businessIds, $tenantIds, $includeBusiness, $columns): void {
                $added = false;
                if ($employeeIds !== []) {
                    $q->whereIn('id', $employeeIds);
                    $added = true;
                }
                if ($includeBusiness && $businessIds !== [] && in_array('business_id', $columns, true)) {
                    $q->orWhereIn('business_id', $businessIds);
                    $added = true;
                }
                if ($includeBusiness && $tenantIds !== [] && in_array('tenant_id', $columns, true)) {
                    $q->orWhereIn('tenant_id', $tenantIds);
                    $added = true;
                }
                if (! $added) {
                    $q->whereRaw('1 = 0');
                }
            });

            return;
        }

        $hasUserId = in_array('user_id', $columns, true);
        $hasBusinessId = in_array('business_id', $columns, true);
        $hasTenantId = in_array('tenant_id', $columns, true);
        $hasOutletId = in_array('outlet_id', $columns, true);
        $hasEmployeeId = in_array('employee_id', $columns, true);

        $query->where(function (Builder $q) use (
            $userId,
            $businessIds,
            $outletIds,
            $tenantIds,
            $employeeIds,
            $includeBusiness,
            $hasUserId,
            $hasBusinessId,
            $hasTenantId,
            $hasOutletId,
            $hasEmployeeId,
        ): void {
            $matched = false;

            if ($hasUserId) {
                $q->orWhere('user_id', $userId);
                $matched = true;
            }
            if ($hasEmployeeId && $employeeIds !== []) {
                $q->orWhereIn('employee_id', $employeeIds);
                $matched = true;
            }
            if ($includeBusiness) {
                if ($hasBusinessId && $businessIds !== []) {
                    $q->orWhereIn('business_id', $businessIds);
                    $matched = true;
                }
                if ($hasTenantId && $tenantIds !== []) {
                    $q->orWhereIn('tenant_id', $tenantIds);
                    $matched = true;
                }
                if ($hasOutletId && $outletIds !== []) {
                    $q->orWhereIn('outlet_id', $outletIds);
                    $matched = true;
                }
            }

            if (! $matched) {
                $q->whereRaw('1 = 0');
            }
        });
    }

    /**
     * Check whether an imported row belongs to the target user scope (used during user-scoped upload).
     * Also learns newly restored business/outlet IDs belonging to the target user within the same session.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $userScope
     */
    public function isRowAllowedForUser(string $table, array $row, array &$userScope): bool
    {
        if (in_array($table, self::SYSTEM_TABLES, true)) {
            return false;
        }
        if (in_array($table, self::GLOBAL_CATALOGUE_TABLES, true)) {
            $bizId = (string) ($row['business_id'] ?? '');
            if ($bizId === '') {
                return true;
            }

            return in_array($bizId, $userScope['businessIds'], true);
        }

        $userId = $userScope['userId'];

        if ($table === 'users') {
            return (string) ($row['id'] ?? '') === $userId;
        }

        if ($table === 'businesses') {
            $id = (string) ($row['id'] ?? '');
            $tenantId = (string) ($row['tenant_id'] ?? '');
            $fields = $this->decodePayloadArray($row['payload'] ?? null);
            $ownerUid = (string) ($fields['ownerUid'] ?? $row['owner_uid'] ?? '');

            $allowed = in_array($id, $userScope['businessIds'], true)
                || in_array($tenantId, $userScope['tenantIds'], true)
                || ($ownerUid !== '' && in_array($ownerUid, $userScope['tenantIds'], true));

            if ($allowed && $id !== '' && ! in_array($id, $userScope['businessIds'], true)) {
                $userScope['businessIds'][] = $id;
            }

            return $allowed;
        }

        if ($table === 'outlets') {
            $id = (string) ($row['id'] ?? '');
            $bizId = (string) ($row['business_id'] ?? '');
            $allowed = $bizId !== '' && in_array($bizId, $userScope['businessIds'], true);
            if ($allowed && $id !== '' && ! in_array($id, $userScope['outletIds'], true)) {
                $userScope['outletIds'][] = $id;
            }

            return $allowed;
        }

        if (isset($row['user_id']) && (string) $row['user_id'] === $userId) {
            return true;
        }
        if (isset($row['employee_id']) && in_array((string) $row['employee_id'], $userScope['employeeIds'], true)) {
            return true;
        }
        if ($userScope['includeBusinessData']) {
            if (isset($row['business_id']) && in_array((string) $row['business_id'], $userScope['businessIds'], true)) {
                return true;
            }
            if (isset($row['tenant_id']) && in_array((string) $row['tenant_id'], $userScope['tenantIds'], true)) {
                return true;
            }
            if (isset($row['outlet_id']) && in_array((string) $row['outlet_id'], $userScope['outletIds'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $columns
     */
    private function resolveSinglePrimaryKey(string $table, array $columns): ?string
    {
        try {
            $indexes = Schema::getIndexes($table);
            foreach ($indexes as $idx) {
                $isPrimary = is_array($idx) ? (bool) ($idx['primary'] ?? false) : (bool) ($idx->primary ?? false);
                $idxCols = is_array($idx) ? ($idx['columns'] ?? []) : ($idx->columns ?? []);
                if ($isPrimary && is_array($idxCols) && count($idxCols) === 1) {
                    return (string) $idxCols[0];
                }
            }
        } catch (\Throwable) {
            // Fallback below
        }

        if (in_array('id', $columns, true)) {
            return 'id';
        }

        return null;
    }

    private function decodeRowFields(object $row): array
    {
        return $this->decodePayloadArray($row->payload ?? null);
    }

    private function decodePayloadArray(mixed $rawPayload): array
    {
        if (is_string($rawPayload)) {
            $decoded = json_decode($rawPayload, true);
        } elseif (is_array($rawPayload)) {
            $decoded = $rawPayload;
        } else {
            return [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        $rawFields = $decoded['fields'] ?? $decoded;
        if (! is_array($rawFields)) {
            return [];
        }

        return class_exists(SyncController::class)
            ? SyncController::decodeFields($rawFields)
            : $rawFields;
    }
}
