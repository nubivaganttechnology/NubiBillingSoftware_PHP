<?php

namespace App\Http\Middleware;

use App\Exceptions\SubscriptionException;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Subscription\SubscriptionLimitEnforcer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Centralized server-side subscription & feature-entitlement enforcement middleware.
 * Resolves actual resource business ownership before checking active subscription
 * and zero-grace-period access rules.
 */
class EnsureSubscriptionEntitlement
{
    /**
     * Narrowly scoped allowlist mapping resource-ID route URIs to their owning table.
     *
     * @var array<string, string>
     */
    private const RESOURCE_ROUTE_TABLES = [
        'api/v1/products/{id}' => 'products',
        'api/v1/customers/{id}' => 'customers',
        'api/v1/suppliers/{id}' => 'suppliers',
        'api/v1/purchases/{id}' => 'purchase_bills',
        'api/v1/invoices/{id}' => 'invoices',
        'api/v1/bills/{id}/returnable' => 'invoices',
        'api/v1/quotations/{id}' => 'quotations',
        'api/v1/storage/locations/{id}' => 'storage_locations',
        'api/v1/inventory/transfers/{id}' => 'stock_transfers',
        'api/v1/service-recipes/{id}' => 'service_recipes',
        'api/v1/employees/{id}' => 'employees',
        'api/v1/attendance/{id}' => 'staff_attendance_events',
        'api/v1/expenses/{id}' => 'expenses',
        'api/v1/returns/{id}' => 'returns',
        'api/v1/historical/batches/{id}' => 'migration_batches',
    ];

    public function __construct(
        private readonly SubscriptionLimitEnforcer $enforcer,
    ) {}

    public function handle(Request $request, Closure $next, string ...$features): Response
    {
        if (! Schema::hasTable('business_subscriptions')) {
            return $next($request);
        }

        $user = $request->user();
        if (! $user instanceof User) {
            return ApiResponse::error('Unauthenticated.', 401, null, 'UNAUTHORIZED');
        }

        try {
            $targetBusinessIds = $this->resolveTargetBusinessIds($request, $user);
        } catch (SubscriptionException $e) {
            return $e->render($request);
        }

        if ($targetBusinessIds === []) {
            return ApiResponse::error(
                'An active business subscription is required before accessing ERP operations.',
                403,
                null,
                'SUBSCRIPTION_REQUIRED'
            );
        }

        foreach ($targetBusinessIds as $businessId) {
            if (! $user->canAccessBusiness($businessId)) {
                return ApiResponse::error('Unauthorized access to this business.', 403, null, 'FORBIDDEN');
            }
        }

        try {
            $requiredFeatures = [];
            foreach ($features as $featureGroup) {
                foreach (explode(',', $featureGroup) as $token) {
                    $trimmed = trim($token);
                    if ($trimmed !== '') {
                        $requiredFeatures[] = $trimmed;
                    }
                }
            }

            foreach ($targetBusinessIds as $businessId) {
                if ($requiredFeatures !== []) {
                    $this->enforcer->ensureAnyFeatureEnabled($businessId, $requiredFeatures);
                } else {
                    $this->enforcer->ensureActiveSubscription($businessId);
                }
            }
        } catch (SubscriptionException $e) {
            if (! $request->isMethodSafe()) {
                Log::warning('subscription.enforcement.blocked', [
                    'user_id' => (string) $user->id,
                    'business_ids' => $targetBusinessIds,
                    'method' => $request->method(),
                    'path' => $request->path(),
                    'error_code' => $e->errorCode,
                ]);
            }

            return $e->render($request);
        }

        $request->attributes->set('resolved_business_id', $targetBusinessIds[0]);
        $request->attributes->set('resolved_business_ids', $targetBusinessIds);

        return $next($request);
    }

    /**
     * Resolve authoritative business IDs from explicit parameters, outlet bindings,
     * allowlisted resource-ID rows, or an unambiguous single-business fallback.
     *
     * @return list<string>
     */
    private function resolveTargetBusinessIds(Request $request, User $user): array
    {
        $explicitBusinessIds = $this->extractExplicitBusinessIds($request);
        $route = $request->route();

        if ($route) {
            $paramBusinessId = $route->parameter('businessId') ?? $route->parameter('business_id');
            if (is_string($paramBusinessId) && trim($paramBusinessId) !== '') {
                return [trim($paramBusinessId)];
            }

            $uri = $route->uri();
            if (str_contains($uri, 'businesses/{id}') && is_string($route->parameter('id'))) {
                return [trim((string) $route->parameter('id'))];
            }

            if (str_contains($uri, 'outlets/{outletId}') && is_string($route->parameter('outletId'))) {
                $outletId = trim((string) $route->parameter('outletId'));
                if (! Schema::hasTable('outlets')) {
                    throw new SubscriptionException('Outlet context cannot be resolved safely.', 'OUTLET_UNAVAILABLE', 403);
                }
                $outlet = DB::table('outlets')->where('id', $outletId)->first(['business_id']);
                if (! $outlet || empty($outlet->business_id)) {
                    throw new SubscriptionException('Outlet not found.', 'NOT_FOUND', 404);
                }

                return [(string) $outlet->business_id];
            }

            $resourceBusinessIds = $this->resolveFromAllowlistedResourceRoute($uri, $route);
            if ($resourceBusinessIds !== null) {
                if ($explicitBusinessIds !== []) {
                    foreach ($explicitBusinessIds as $explicitId) {
                        if (! in_array($explicitId, $resourceBusinessIds, true)) {
                            throw new SubscriptionException(
                                'Resource does not belong to the requested business.',
                                'FORBIDDEN',
                                403
                            );
                        }
                    }
                }

                return $resourceBusinessIds;
            }
        }

        if ($explicitBusinessIds !== []) {
            return $explicitBusinessIds;
        }

        $accessibleIds = $user->accessibleBusinessIds();
        if (count($accessibleIds) === 1) {
            return [(string) $accessibleIds[0]];
        }

        if (count($accessibleIds) > 1) {
            throw new SubscriptionException(
                'Multiple businesses are accessible for your account; specify business_id explicitly.',
                'BUSINESS_CONTEXT_REQUIRED',
                422
            );
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function extractExplicitBusinessIds(Request $request): array
    {
        $ids = [];
        $arrayInput = $request->input('businessIds');
        if (is_array($arrayInput)) {
            foreach ($arrayInput as $val) {
                if (is_string($val) && trim($val) !== '') {
                    $ids[] = trim($val);
                }
            }
        }

        foreach ([
            $request->input('business_id'),
            $request->input('businessId'),
            $request->query('business_id'),
            $request->query('businessId'),
            $request->header('X-Business-Id'),
        ] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $ids[] = trim($candidate);
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>|null Returns null only when route is not a resource-{id} route.
     */
    private function resolveFromAllowlistedResourceRoute(string $uri, Route $route): ?array
    {
        if (str_starts_with($uri, 'api/v1/employees/by-uid/{uid}')) {
            $uid = trim((string) $route->parameter('uid'));

            return $this->resolveEmployeeBusinessIdsByColumn('uid', $uid);
        }

        foreach (self::RESOURCE_ROUTE_TABLES as $prefix => $table) {
            if (str_starts_with($uri, $prefix)) {
                $resourceId = trim((string) $route->parameter('id'));
                if ($resourceId === '') {
                    throw new SubscriptionException('Resource identifier is missing.', 'INVALID_RESOURCE', 422);
                }

                if ($table === 'employees') {
                    return $this->resolveEmployeeBusinessIdsByColumn('id', $resourceId);
                }

                if (! Schema::hasTable($table)) {
                    throw new SubscriptionException('Target resource table is unavailable.', 'RESOURCE_UNAVAILABLE', 403);
                }

                $row = DB::table($table)->where('id', $resourceId)->first();
                if (! $row) {
                    throw new SubscriptionException('Target resource was not found.', 'NOT_FOUND', 404);
                }

                $resolvedBusinessId = isset($row->business_id) ? (string) $row->business_id : '';
                if ($resolvedBusinessId === '' && isset($row->payload)) {
                    $payload = json_decode((string) $row->payload, true);
                    $fields = is_array($payload) ? ($payload['fields'] ?? $payload) : [];
                    $resolvedBusinessId = (string) ($fields['businessId'] ?? $fields['business_id'] ?? '');
                }

                if ($resolvedBusinessId === '') {
                    throw new SubscriptionException('Target resource has no resolvable business ownership.', 'FORBIDDEN', 403);
                }

                return [$resolvedBusinessId];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function resolveEmployeeBusinessIdsByColumn(string $column, string $value): array
    {
        if (! Schema::hasTable('employees')) {
            throw new SubscriptionException('Employee directory table is unavailable.', 'RESOURCE_UNAVAILABLE', 403);
        }

        $targetRow = null;
        if ($column === 'id') {
            $targetRow = DB::table('employees')->where('id', $value)->first();
        } else {
            $rows = DB::table('employees')->where('is_deleted', 0)->get();
            foreach ($rows as $row) {
                $payload = json_decode((string) ($row->payload ?? ''), true);
                $fields = is_array($payload) ? ($payload['fields'] ?? $payload) : [];
                $uidVal = $fields['uid'] ?? '';
                if (is_array($uidVal)) {
                    $uidVal = $uidVal['stringValue'] ?? '';
                }
                if ((string) $uidVal === $value) {
                    $targetRow = $row;
                    break;
                }
            }
        }

        if (! $targetRow) {
            throw new SubscriptionException('Employee record not found.', 'NOT_FOUND', 404);
        }

        $ids = [];
        if (! empty($targetRow->business_id)) {
            $ids[] = (string) $targetRow->business_id;
        }

        $payload = json_decode((string) ($targetRow->payload ?? ''), true);
        $fields = is_array($payload) ? ($payload['fields'] ?? $payload) : [];
        if (is_array($fields)) {
            $bIds = $fields['businessIds'] ?? ($fields['businessId'] ?? ($fields['business_id'] ?? []));
            if (! is_array($bIds)) {
                $bIds = [$bIds];
            }
            foreach ($bIds as $v) {
                $idStr = is_array($v) ? (string) ($v['stringValue'] ?? '') : (string) $v;
                if (trim($idStr) !== '') {
                    $ids[] = trim($idStr);
                }
            }
        }

        $unique = array_values(array_unique($ids));
        if ($unique === []) {
            throw new SubscriptionException('Employee has no resolvable business membership.', 'FORBIDDEN', 403);
        }

        return $unique;
    }
}
