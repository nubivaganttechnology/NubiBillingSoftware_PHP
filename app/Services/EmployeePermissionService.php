<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\SyncController;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EmployeePermissionService
{
    private const FALLBACK_PERMISSION_IDS = [
        'billing',
        'reports',
        'purchase',
        'suppliers',
        'supplier.payment',
        'expenses',
        'staff_salary',
        'staff.view', 'staff.manage',
        'expenses.view', 'expenses.create', 'expenses.edit', 'expenses.delete',
        'inventory.opening_stock',
        'SALARY_VIEW', 'SALARY_MANAGE', 'SALARY_APPROVE', 'SALARY_PAY', 'SALARY_REPORT',
        'ATTENDANCE_VIEW', 'ATTENDANCE_MANAGE', 'ATTENDANCE_APPROVE',
        'BIOMETRIC_ENROLL', 'BIOMETRIC_REVOKE', 'STAFF_KHATA_CHARGE',
    ];

    /**
     * Resolve grants from an employee's active roles and direct permissions.
     *
     * @return list<string>|null Null means the staff authorization record is invalid or inactive.
     */
    public function permissionsFor(User $user): ?array
    {
        if (strtoupper((string) $user->role) !== 'STAFF') {
            return ['*'];
        }

        if (! Schema::hasTable('employees')) {
            return null;
        }

        $employee = $this->employeeFor($user);
        if ($employee === null) {
            return null;
        }

        $permissions = $this->stringList($employee['fields']['permissionIds'] ?? []);
        $revokedPermissions = array_map(
            fn (string $permission): string => $this->normalize($permission),
            $this->stringList($employee['fields']['revoked_permission_ids'] ?? []),
        );
        $roleIds = $this->stringList(
            $employee['fields']['roleIds'] ?? (isset($employee['fields']['roleId']) ? [$employee['fields']['roleId']] : [])
        );
        if ($roleIds === [] || ! Schema::hasTable('roles')) {
            return null;
        }
        $roles = DB::table('roles')->where('is_deleted', 0)->get();
        $matchedRoleIds = [];
        $foundRoleIds = [];
        foreach ($roles as $row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $fields = $payload['fields'] ?? $payload;
            $roleId = (string) ($fields['roleId'] ?? $row->id);
            if (in_array($roleId, $roleIds, true)) {
                $foundRoleIds[] = $roleId;
            }
            $active = $fields['isActive'] ?? null;
            $status = strtolower((string) ($row->status ?? $fields['status'] ?? ''));
            if (($active === true || ($active === null && $status === 'active')) && in_array($roleId, $roleIds, true)) {
                $matchedRoleIds[] = $roleId;
                $permissions = [...$permissions, ...$this->stringList($fields['permissions'] ?? $fields['permissionIds'] ?? [])];
                $roleName = strtolower(str_replace([' ', '-'], '_', (string) ($fields['roleName'] ?? $fields['name'] ?? '')));
                if (in_array(strtolower($roleId), ['role_billing', 'billing', 'role_billing_staff'], true)
                    || in_array($roleName, ['billing', 'billing_staff', 'role_billing', 'role_billing_staff'], true)) {
                    $permissions[] = 'billing';
                }
            }
        }

        if (array_diff($roleIds, $foundRoleIds) !== []) {
            return null;
        }

        $activePermissionIds = [];
        $knownPermissionIds = [];
        if (Schema::hasTable('permissions')) {
            foreach (DB::table('permissions')->where('is_deleted', 0)->get() as $row) {
                $payload = json_decode((string) $row->payload, true) ?: [];
                $fields = $payload['fields'] ?? $payload;
                $permissionId = (string) ($fields['permissionId'] ?? $row->id);
                $knownPermissionIds[] = $this->normalize($permissionId);
                $status = strtolower((string) ($row->status ?? $fields['status'] ?? 'active'));
                if ($status === 'active') {
                    $activePermissionIds[] = $this->normalize($permissionId);
                }
            }
        }

        foreach (self::FALLBACK_PERMISSION_IDS as $permissionId) {
            $normalized = $this->normalize($permissionId);
            if (! in_array($normalized, $knownPermissionIds, true)) {
                $activePermissionIds[] = $normalized;
            }
        }

        if ($activePermissionIds === []) {
            return null;
        }

        return array_values(array_unique(array_filter(
            $permissions,
            fn (string $permission): bool => in_array($this->normalize($permission), $activePermissionIds, true)
                && ! in_array($this->normalize($permission), $revokedPermissions, true)
        )));
    }

    /** @param list<string> $requiredPermissions */
    public function isAuthorized(User $user, array $requiredPermissions): bool
    {
        if (strtoupper((string) $user->role) !== 'STAFF') {
            return true;
        }

        $permissions = $this->permissionsFor($user);
        if ($permissions === null) {
            return false;
        }

        foreach ($requiredPermissions as $required) {
            if ($this->allows((string) $required, $permissions)) {
                return true;
            }
        }

        return false;
    }

    public function hasRole(User $user, array $aliases): bool
    {
        if (strtoupper((string) $user->role) !== 'STAFF') {
            return false;
        }

        $employee = $this->employeeFor($user);
        if ($employee === null) {
            return false;
        }

        $roleIds = $this->stringList(
            $employee['fields']['roleIds'] ?? (isset($employee['fields']['roleId']) ? [$employee['fields']['roleId']] : [])
        );
        if ($roleIds === []) {
            return false;
        }
        $roleIdsLower = array_map('strtolower', $roleIds);
        $aliasesLower = array_map('strtolower', $aliases);

        foreach ($roleIdsLower as $id) {
            if (in_array($id, $aliasesLower, true)) {
                return true;
            }
        }

        if (! Schema::hasTable('roles')) {
            return false;
        }

        $roles = DB::table('roles')->where('is_deleted', 0)->get();
        foreach ($roles as $row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $fields = $payload['fields'] ?? $payload;
            $roleId = strtolower((string) ($fields['roleId'] ?? $row->id));
            $roleName = strtolower(str_replace([' ', '-'], '_', (string) ($fields['roleName'] ?? $fields['name'] ?? '')));
            if (in_array($roleId, $roleIdsLower, true)) {
                if (in_array($roleName, $aliasesLower, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function isManager(User $user): bool
    {
        return $this->hasRole($user, ['role_manager', 'manager']);
    }

    public function isSalesManager(User $user): bool
    {
        return $this->hasRole($user, ['role_sales_manager', 'sales_manager']);
    }

    public function isPurchaseManager(User $user): bool
    {
        return $this->hasRole($user, ['role_purchase_manager', 'purchase_manager']);
    }

    public function isInventoryStaff(User $user): bool
    {
        return $this->hasRole($user, ['role_inventory_staff', 'inventory_staff']);
    }

    public function isGodownManager(User $user): bool
    {
        return $this->hasRole($user, ['role_godown_manager', 'godown_manager']);
    }

    public function isSupplierManager(User $user): bool
    {
        return $this->hasRole($user, ['role_supplier_manager', 'supplier_manager']);
    }

    public function isReportsViewer(User $user): bool
    {
        return $this->hasRole($user, ['role_reports_viewer', 'reports_viewer']);
    }

    public function isBillingStaff(User $user): bool
    {
        return $this->hasRole($user, ['role_billing_staff', 'billing_staff', 'role_billing', 'billing']);
    }

    public function isAccountant(User $user): bool
    {
        return $this->hasRole($user, ['role_accountant', 'accountant']);
    }

    public function defaultOutletFor(User $user, ?string $businessId = null): ?string
    {
        $outlets = $this->assignedOutletIds($user, $businessId);

        return $outlets[0] ?? null;
    }

    /**
     * @return list<string>
     */
    public function assignedOutletIds(User $user, ?string $businessId = null): array
    {
        $employee = $this->employeeFor($user);
        if ($employee === null) {
            return [];
        }

        $empBusinessIds = $this->canonicalBusinessIds(
            $this->stringList($employee['fields']['businessIds'] ?? $employee['fields']['businessId'] ?? [])
        );
        if ($businessId !== null) {
            $canonicalBiz = $this->canonicalBusinessIds([$businessId])[0] ?? $businessId;
            if (! in_array($canonicalBiz, $empBusinessIds, true)) {
                return [];
            }
            $businessId = $canonicalBiz;
        }

        $outletIds = $this->canonicalOutletIds(
            $this->stringList($employee['fields']['outletIds'] ?? $employee['fields']['outletId'] ?? [])
        );
        if ($outletIds === []) {
            return [];
        }

        if (Schema::hasTable('outlets')) {
            $matchingOutlets = [];
            foreach (DB::table('outlets')->get() as $row) {
                $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
                $fields = $payload['fields'] ?? $payload;
                $isDeleted = (isset($row->is_deleted) && (int) $row->is_deleted === 1)
                    || (($fields['isDeleted'] ?? false) === true);
                $status = strtoupper((string) ($row->status ?? $fields['status'] ?? 'ACTIVE'));
                if ($isDeleted || $status === 'INACTIVE' || $status === 'DELETED') {
                    continue;
                }
                $oBus = (string) ($fields['businessId'] ?? $row->business_id ?? '');
                $oBus = $this->canonicalBusinessIds([$oBus])[0] ?? $oBus;
                $oKey = (string) ($fields['outletId'] ?? $row->outlet_id ?? $row->id);
                if ($businessId !== null) {
                    if ($oBus === $businessId && in_array($oKey, $outletIds, true)) {
                        $matchingOutlets[] = $oKey;
                    }
                } elseif ($oBus !== '' && in_array($oBus, $empBusinessIds, true) && in_array($oKey, $outletIds, true)) {
                    $matchingOutlets[] = $oKey;
                }
            }

            return array_values(array_unique($matchingOutlets));
        }

        return array_values(array_unique($outletIds));
    }

    public function isWithinAssignedScope(User $user, ?string $businessId, ?string $outletId, bool $resourceScoped = false): bool
    {
        if (strtoupper((string) $user->role) !== 'STAFF') {
            return true;
        }

        $employee = $this->employeeFor($user);
        if ($employee === null) {
            return false;
        }

        $businessIds = $this->canonicalBusinessIds(
            $this->stringList($employee['fields']['businessIds'] ?? $employee['fields']['businessId'] ?? [])
        );
        $outletIds = $this->canonicalOutletIds(
            $this->stringList($employee['fields']['outletIds'] ?? $employee['fields']['outletId'] ?? [])
        );
        $businessId = $businessId === null
            ? null
            : ($this->canonicalBusinessIds([$businessId])[0] ?? $businessId);
        $outletId = $outletId === null || strtoupper($outletId) === 'ALL'
            ? $outletId
            : ($this->canonicalOutletIds([$outletId])[0] ?? $outletId);
        if ($businessId !== null && ! in_array($businessId, $businessIds, true)) {
            return false;
        }
        if ($outletId !== null && strtoupper($outletId) !== 'ALL' && ! in_array($outletId, $outletIds, true)) {
            return false;
        }
        if ($businessId !== null && ! $resourceScoped && ($outletId === null || strtoupper($outletId) === 'ALL')) {
            $businessOutletIds = [];
            foreach (DB::table('outlets')->where('is_deleted', 0)->get() as $row) {
                $payload = json_decode((string) $row->payload, true) ?: [];
                $fields = $payload['fields'] ?? $payload;
                $outletBusinessId = (string) ($fields['businessId'] ?? $row->business_id ?? '');
                $outletBusinessId = $this->canonicalBusinessIds([$outletBusinessId])[0] ?? $outletBusinessId;
                if ($outletBusinessId === $businessId) {
                    $businessOutletIds[] = (string) ($fields['outletId'] ?? $row->outlet_id ?? $row->id);
                }
            }
            $businessOutletIds = $this->canonicalOutletIds($businessOutletIds);
            if ($businessOutletIds === [] || array_diff($businessOutletIds, $outletIds) !== []) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $permissions */
    private function allows(string $required, array $permissions): bool
    {
        $module = $this->canonicalAction($this->normalize($required));
        $baseModule = $this->baseModule($module);
        foreach ($permissions as $permission) {
            $grant = $this->canonicalAction($this->normalize($permission));
            if ($grant === '*' || $grant === 'all' || $grant === $module || $grant === "manage_{$baseModule}") {
                return true;
            }
            // A module grant permits its operations. An operation grant does
            // not imply permission to perform a different operation.
            if ($module === $baseModule && $grant === $baseModule) {
                return true;
            }
            if ($grant === $baseModule && $module !== $baseModule) {
                return true;
            }
            if (in_array($module, ["{$baseModule}_view", "{$baseModule}_read"], true) && $grant === "view_{$baseModule}") {
                return true;
            }
        }

        return false;
    }

    private function canonicalAction(string $permission): string
    {
        foreach (['_read' => '_view', '_list' => '_view'] as $alias => $canonical) {
            if (str_ends_with($permission, $alias)) {
                return substr($permission, 0, -strlen($alias)).$canonical;
            }
        }

        return $permission;
    }

    private function normalize(string $permission): string
    {
        $key = strtolower(str_replace(['-', '.'], '_', trim($permission)));
        foreach (['view_', 'manage_'] as $prefix) {
            if (str_starts_with($key, $prefix)) {
                $remainder = $this->normalizeModule(substr($key, strlen($prefix)));
                if ($remainder !== substr($key, strlen($prefix))) {
                    return $prefix.$remainder;
                }
            }
        }

        return $this->normalizeModule($key);
    }

    private function normalizeModule(string $key): string
    {
        foreach (['product' => 'products', 'customer' => 'customers', 'supplier' => 'suppliers'] as $alias => $canonical) {
            if ($key === $alias || str_starts_with($key, "{$alias}.") || str_starts_with($key, "{$alias}_")) {
                return $canonical.substr($key, strlen($alias));
            }
        }

        return $key;
    }

    private function baseModule(string $permission): string
    {
        foreach (['_view', '_read', '_create', '_edit', '_update', '_delete', '_manage', '_approve', '_pay', '_adjust', '_cancel', '_report', '_collect', '_enroll', '_revoke'] as $suffix) {
            if (str_ends_with($permission, $suffix)) {
                return substr($permission, 0, -strlen($suffix));
            }
        }

        return $permission;
    }

    /** @return array{fields: array<string, mixed>}|null */
    private function employeeFor(User $user): ?array
    {
        foreach (DB::table('employees')->where('is_deleted', 0)->get() as $row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $fields = $payload['fields'] ?? $payload;
            if (is_array($fields) && class_exists(SyncController::class)) {
                $fields = SyncController::decodeFields($fields);
            }
            $empUid = $fields['uid'] ?? '';
            if (is_array($empUid)) {
                $empUid = $empUid['stringValue'] ?? '';
            }
            if ((string) $empUid !== (string) $user->id) {
                continue;
            }

            $status = strtolower((string) ($row->status ?? $fields['status'] ?? ''));
            $businessIds = $this->stringList($fields['businessIds'] ?? []);
            $outletIds = $this->stringList($fields['outletIds'] ?? []);
            if ($businessIds === []) {
                $businessIds = $this->stringList($fields['businessId'] ?? $fields['business_id'] ?? []);
            }
            if ($outletIds === []) {
                $outletIds = $this->stringList($fields['outletId'] ?? $fields['outlet_id'] ?? []);
            }
            if ($status !== 'active' || empty($fields['ownerUid']) || $businessIds === [] || $outletIds === []) {
                return null;
            }

            $fields['businessIds'] = $businessIds;
            $fields['outletIds'] = $outletIds;

            return ['fields' => $fields];
        }

        return null;
    }

    public function isStaff(User $user): bool
    {
        return strtoupper((string) $user->role) === 'STAFF';
    }

    public function canReadAllBusinessEmployees(User $user): bool
    {
        if (! $this->isStaff($user)) {
            return true;
        }

        if ($this->isBillingStaff($user)) {
            return false;
        }

        return $this->isAuthorized($user, ['employee.read', 'staff.view', 'staff']);
    }

    public function isRoleRestrictedForSyncCollection(User $user, string $collection, string $operation): bool
    {
        if (! $this->isStaff($user)) {
            return false;
        }

        $isWrite = in_array(strtolower($operation), ['write', 'create', 'update', 'delete'], true);
        if ($this->isReportsViewer($user) && $isWrite) {
            return true;
        }

        $billingBlocked = [
            'purchases', 'purchase_bills', 'purchase_bill_items', 'purchase_orders', 'purchase_order_items',
            'purchase_returns', 'goods_receipts', 'suppliers', 'supplier_balances', 'supplier_businesses',
            'supplier_ledger_entries', 'supplier_payments', 'supplier_refunds', 'salary_profiles',
            'employee_salary_profiles', 'salary_periods', 'salaries', 'staff_khata_transactions',
            'employee_outlet_allocations', 'financial_transactions', 'ledger_entries', 'expenses',
            'storage_locations', 'godowns', 'godown_code_reservations', 'racks', 'shelves',
        ];
        if ($this->isBillingStaff($user)) {
            if (in_array($collection, $billingBlocked, true) || ($collection === 'employees' && $isWrite)) {
                return true;
            }
        }

        $accountantWriteBlocked = [
            'invoices', 'invoice_items', 'quotations',
            'storage_locations', 'godowns', 'godown_code_reservations', 'racks', 'shelves',
            'stock_balances', 'stock_movements', 'stock_transfers', 'inventory_transactions',
            'inventory_batches', 'inventory_batch_movements', 'inventory_settings', 'historical_stock_adjustments',
            'employees', 'roles', 'permissions', 'businesses', 'outlets', 'business_settings', 'business_name_reservations',
        ];
        if ($this->isAccountant($user) && $isWrite && in_array($collection, $accountantWriteBlocked, true)) {
            return true;
        }

        if ($this->isManager($user) && $isWrite && in_array($collection, ['business_settings', 'roles', 'permissions'], true)) {
            return true;
        }

        $salesManagerBlocked = [
            'purchases', 'purchase_bills', 'purchase_bill_items', 'purchase_orders', 'purchase_order_items',
            'purchase_returns', 'goods_receipts', 'suppliers', 'supplier_balances', 'supplier_businesses',
            'supplier_ledger_entries', 'supplier_payments', 'supplier_refunds', 'salary_profiles',
            'employee_salary_profiles', 'salary_periods', 'salaries', 'staff_khata_transactions',
            'employee_outlet_allocations',
        ];
        if ($this->isSalesManager($user) && in_array($collection, $salesManagerBlocked, true)) {
            return true;
        }

        if ($this->isPurchaseManager($user)) {
            if ($isWrite && in_array($collection, ['invoices', 'invoice_items', 'quotations'], true)) {
                return true;
            }
            if (in_array($collection, ['salary_profiles', 'employee_salary_profiles', 'salary_periods', 'salaries', 'staff_khata_transactions', 'employee_outlet_allocations'], true)) {
                return true;
            }
        }

        $inventoryStaffBlocked = [
            'invoices', 'invoice_items', 'quotations', 'returns', 'return_items',
            'customers', 'customer_balances', 'customer_ledger_entries',
            'purchases', 'purchase_bills', 'purchase_bill_items', 'purchase_orders', 'purchase_order_items',
            'purchase_returns', 'goods_receipts', 'suppliers', 'supplier_balances', 'supplier_businesses',
            'supplier_ledger_entries', 'supplier_payments', 'supplier_refunds', 'payments',
            'financial_transactions', 'ledger_entries', 'expenses', 'salary_profiles',
            'employee_salary_profiles', 'salary_periods', 'salaries', 'staff_khata_transactions',
            'employee_outlet_allocations',
        ];
        if ($this->isInventoryStaff($user) && in_array($collection, $inventoryStaffBlocked, true)) {
            return true;
        }

        $godownManagerBlocked = [
            'invoices', 'invoice_items', 'quotations', 'customers', 'customer_balances', 'customer_ledger_entries',
            'payments', 'financial_transactions', 'ledger_entries', 'expenses', 'salary_profiles',
            'employee_salary_profiles', 'salary_periods', 'salaries', 'staff_khata_transactions',
            'employee_outlet_allocations',
        ];
        if ($this->isGodownManager($user) && in_array($collection, $godownManagerBlocked, true)) {
            return true;
        }

        if ($this->isSupplierManager($user)) {
            if (in_array($collection, ['invoices', 'invoice_items', 'quotations'], true)) {
                return true;
            }
            if ($isWrite && in_array($collection, [
                'storage_locations', 'godowns', 'godown_code_reservations', 'racks', 'shelves',
                'stock_balances', 'stock_movements', 'stock_transfers', 'inventory_transactions',
                'inventory_batches', 'inventory_batch_movements',
            ], true)) {
                return true;
            }
        }

        return false;
    }

    public function isAuthorizedForSyncRead(User $user, string $collection): bool
    {
        if (! $this->isStaff($user)) {
            return true;
        }

        if ($this->isRoleRestrictedForSyncCollection($user, $collection, 'read')) {
            return false;
        }

        return match ($collection) {
            'system_error_analytics' => false,
            'salary_profiles', 'employee_salary_profiles', 'salary_periods', 'salaries', 'employee_outlet_allocations' => $this->isAuthorized($user, [
                'salary.view', 'salary.manage', 'salary.approve', 'salary.pay', 'salary.report',
                'SALARY_VIEW', 'SALARY_MANAGE', 'SALARY_APPROVE', 'SALARY_PAY', 'SALARY_REPORT', 'staff_salary',
            ]),
            'staff_khata_transactions' => $this->isAuthorized($user, [
                'salary.view', 'salary.manage', 'salary.approve', 'salary.pay', 'salary.report',
                'staff_khata_charge', 'SALARY_VIEW', 'SALARY_MANAGE', 'SALARY_APPROVE',
                'SALARY_PAY', 'SALARY_REPORT', 'STAFF_KHATA_CHARGE', 'staff_salary',
            ]),
            'employee_activities' => $this->isAuthorized($user, ['employee_activity']),
            default => true,
        };
    }

    public function isAuthorizedForSyncWrite(User $user, string $collection, string $action = 'update'): bool
    {
        if (! $this->isStaff($user)) {
            return true;
        }

        $normalizedAction = in_array(strtolower($action), ['create', 'update', 'delete'], true)
            ? strtolower($action)
            : 'update';

        if ($this->isRoleRestrictedForSyncCollection($user, $collection, $normalizedAction)) {
            return false;
        }

        $requiredPermissions = $this->syncWritePermissionsFor($collection, $normalizedAction);
        if ($requiredPermissions === []) {
            return false;
        }

        if ($requiredPermissions === ['*']) {
            return true;
        }

        return $this->isAuthorized($user, $requiredPermissions);
    }

    /** @return list<string> */
    private function syncWritePermissionsFor(string $collection, string $action): array
    {
        return match ($collection) {
            'users', 'user', 'system_error_analytics' => ['*'],
            'employees' => $action === 'update'
                ? ['employee.update', 'staff.manage', 'staff']
                : [],
            'employee_outlet_allocations' => ['salary.manage', 'SALARY_MANAGE', 'staff_salary.manage', 'employee.update', 'staff.manage', 'staff'],
            'employee_activities' => ['employee_activity'],
            'staff_attendance', 'staff_attendance_events' => ['attendance.manage', 'ATTENDANCE_MANAGE', 'attendance.approve', 'ATTENDANCE_APPROVE', 'attendance'],
            'staff_khata_transactions' => ['salary.manage', 'SALARY_MANAGE', 'staff_salary.manage', 'staff_khata_charge', 'STAFF_KHATA_CHARGE', 'staff_salary'],
            'salary_profiles', 'employee_salary_profiles', 'salary_periods', 'salaries' => [
                'salary.manage', 'SALARY_MANAGE', 'staff_salary.manage',
                'salary.approve', 'SALARY_APPROVE', 'staff_salary.approve',
                'salary.pay', 'SALARY_PAY', 'staff_salary.pay', 'staff_salary',
            ],
            'businesses' => match ($action) {
                'create' => ['businesses.create', 'businesses'],
                'delete' => ['businesses.delete', 'businesses'],
                default => ['businesses.update', 'businesses.edit', 'businesses'],
            },
            'outlets' => match ($action) {
                'create' => ['outlet.create', 'outlets.create', 'businesses'],
                'delete' => ['outlet.delete', 'outlets.delete', 'businesses'],
                default => ['outlet.update', 'outlets.update', 'settings.edit', 'businesses'],
            },
            'business_settings', 'business_name_reservations', 'inventory_settings' => ['settings.edit', 'settings.update', 'settings'],
            'document_sequences' => ['sales.create', 'sales', 'billing', 'purchase.create', 'purchase', 'inventory.adjust'],
            'invoices', 'invoice_items' => $action === 'delete'
                ? ['sales.delete', 'sales.cancel', 'sales']
                : ['sales.create', 'sales.update', 'sales.edit', 'sales', 'billing'],
            'quotations' => $action === 'delete'
                ? ['sales.delete', 'sales.cancel', 'sales', 'billing']
                : ['sales.create', 'sales.update', 'sales.edit', 'sales', 'billing'],
            'payments' => ['payment.create', 'DUE_COLLECT', 'billing', 'sales.create', 'sales'],
            'returns', 'return_items', 'return_reasons', 'return_audits' => ['sales.return', 'sales', 'purchase', 'inventory'],
            'customers', 'customer_balances', 'customer_ledger_entries' => match ($action) {
                'create' => ['customer.create', 'CUSTOMER_CREATE', 'customers.create', 'CUSTOMER_EDIT', 'customers'],
                'delete' => ['customer.delete', 'CUSTOMER_EDIT', 'customers'],
                default => $collection === 'customers'
                    ? ['customer.update', 'CUSTOMER_EDIT', 'customers']
                    : ['customer.update', 'CUSTOMER_EDIT', 'customers', 'payment.create', 'DUE_COLLECT', 'billing'],
            },
            'purchases', 'purchase_bills', 'purchase_bill_items', 'purchase_orders', 'purchase_order_items', 'purchase_returns', 'goods_receipts' => $action === 'delete'
                ? ['purchase.delete', 'purchase.approve', 'purchase']
                : ['purchase.create', 'purchase.update', 'purchase.approve', 'purchase'],
            'suppliers', 'supplier_businesses', 'supplier_balances' => match ($action) {
                'create' => ['supplier.create', 'suppliers.create', 'suppliers'],
                'delete' => ['supplier.delete', 'suppliers.delete', 'suppliers'],
                default => ['supplier.update', 'suppliers.update', 'suppliers.edit', 'suppliers'],
            },
            'supplier_ledger_entries', 'supplier_payments', 'supplier_refunds' => [
                'supplier.payment', 'suppliers', 'purchase.pay', 'purchase.create', 'purchase.approve', 'purchase.manage', 'purchase',
            ],
            'expenses' => match ($action) {
                'create' => ['expenses.create', 'expenses'],
                'delete' => ['expenses.delete', 'expenses'],
                default => ['expenses.edit', 'expenses.update', 'expenses'],
            },
            'financial_transactions', 'ledger_entries' => ['financial.create', 'expenses'],
            'products', 'product_variants', 'outlet_products', 'product_purchase_options',
            'service_recipes', 'service_recipe_items', 'brands', 'product_categories',
            'product_subcategories', 'product_attributes', 'product_attribute_options',
            'units', 'unit_conversions' => match ($action) {
                'create' => ['product.create', 'products.create'],
                'delete' => ['product.delete', 'products.delete'],
                default => ['product.update', 'products.update'],
            },
            'stock_balances', 'stock_movements', 'stock_transfers', 'inventory_transactions',
            'inventory_batches', 'inventory_batch_movements', 'historical_stock_adjustments' => [
                'inventory.adjust', 'inventory.transfer', 'inventory.update', 'stock_movement.create', 'inventory.opening_stock', 'godown.update',
            ],
            'storage_locations', 'godowns', 'godown_code_reservations', 'racks', 'shelves' => match ($action) {
                'create' => ['godown.create', 'rack.create', 'storage.create'],
                'delete' => ['godown.delete', 'rack.delete', 'godown.manage'],
                default => ['godown.update', 'rack.update', 'rack.manage', 'godown.edit', 'godown.manage', 'storage.edit'],
            },
            default => [],
        };
    }

    /** @return list<string> */
    private function stringList(mixed $values): array
    {
        if (! is_array($values)) {
            $values = [$values];
        }

        return array_values(array_filter($values, 'is_string'));
    }

    /** @param list<string> $ids @return list<string> */
    private function canonicalBusinessIds(array $ids): array
    {
        $canonical = [];
        foreach (DB::table('businesses')->where('is_deleted', 0)->get() as $row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $fields = $payload['fields'] ?? $payload;
            $businessKey = (string) ($fields['businessId'] ?? $row->business_id ?? $row->id);
            $aliases = array_filter([$businessKey, (string) ($row->business_id ?? ''), (string) $row->id]);
            if (array_intersect($ids, $aliases) !== []) {
                $canonical[] = $businessKey;
            }
        }

        return array_values(array_unique([...$canonical, ...array_diff($ids, $this->businessAliases($ids))]));
    }

    /** @param list<string> $ids @return list<string> */
    private function businessAliases(array $ids): array
    {
        $aliases = [];
        foreach (DB::table('businesses')->where('is_deleted', 0)->get() as $row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $fields = $payload['fields'] ?? $payload;
            $group = array_filter([
                (string) ($fields['businessId'] ?? ''),
                (string) ($row->business_id ?? ''),
                (string) $row->id,
            ]);
            if (array_intersect($ids, $group) !== []) {
                $aliases = [...$aliases, ...$group];
            }
        }

        return array_values(array_unique($aliases));
    }

    /** @param list<string> $ids @return list<string> */
    private function canonicalOutletIds(array $ids): array
    {
        $canonical = [];
        foreach (DB::table('outlets')->where('is_deleted', 0)->get() as $row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $fields = $payload['fields'] ?? $payload;
            $outletKey = (string) ($fields['outletId'] ?? $row->outlet_id ?? $row->id);
            $aliases = array_filter([$outletKey, (string) ($row->outlet_id ?? ''), (string) $row->id]);
            if (array_intersect($ids, $aliases) !== []) {
                $canonical[] = $outletKey;
            }
        }

        return array_values(array_unique([...$canonical, ...array_diff($ids, $this->outletAliases($ids))]));
    }

    /** @param list<string> $ids @return list<string> */
    private function outletAliases(array $ids): array
    {
        $aliases = [];
        foreach (DB::table('outlets')->where('is_deleted', 0)->get() as $row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $fields = $payload['fields'] ?? $payload;
            $group = array_filter([
                (string) ($fields['outletId'] ?? ''),
                (string) ($row->outlet_id ?? ''),
                (string) $row->id,
            ]);
            if (array_intersect($ids, $group) !== []) {
                $aliases = [...$aliases, ...$group];
            }
        }

        return array_values(array_unique($aliases));
    }
}
