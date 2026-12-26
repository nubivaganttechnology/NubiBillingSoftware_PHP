<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SubscriptionException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\BusinessFeatureEntitlement;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessLimitOverride;
use App\Models\BusinessSubscription;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlanLimit;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Services\MasterDataDependencyService;
use App\Services\Subscription\Ed25519KeyManager;
use App\Services\Subscription\Gateway\GatewayRegistryService;
use App\Services\Subscription\Gateway\SubscriptionGatewayOrchestrator;
use App\Services\Subscription\SubscriptionEntitlementService;
use App\Services\Subscription\SubscriptionLedgerService;
use App\Services\Subscription\SubscriptionLicenseService;
use App\Services\Subscription\SubscriptionLifecycleService;
use App\Services\Subscription\SubscriptionNotificationService;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * SuperUser administrative APIs for plans, private business offers, payment verification,
 * refunds, feature/limit overrides, lifecycle suspension/cancellation, Ed25519 keys & licenses,
 * and payment gateway configuration.
 */
class SuperUserSubscriptionController extends Controller
{
    /** @var list<string> */
    private const SUPPORTED_LIMIT_PERIODS = [
        PlanLimit::PERIOD_TOTAL,
        PlanLimit::PERIOD_MONTHLY,
        'LIFETIME',
        'DAILY',
    ];

    public function __construct(
        private readonly SubscriptionLedgerService $ledger,
        private readonly SubscriptionPurchaseService $purchases,
        private readonly SubscriptionLifecycleService $lifecycle,
        private readonly SubscriptionEntitlementService $entitlements,
        private readonly SubscriptionLicenseService $licenseService,
        private readonly Ed25519KeyManager $keyManager,
        private readonly GatewayRegistryService $registry,
        private readonly SubscriptionGatewayOrchestrator $orchestrator,
        private readonly ?MasterDataDependencyService $dependencies = null,
    ) {}

    public function indexPlans(Request $request): JsonResponse
    {
        $query = $request->boolean('include_deleted')
            ? Plan::withTrashed()->with(['features', 'limits'])
            : Plan::query()->with(['features', 'limits']);

        if ($request->filled('visibility')) {
            $query->where('visibility', strtoupper((string) $request->query('visibility')));
        }
        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if ($request->filled('target_business_id')) {
            $query->where('target_business_id', (string) $request->query('target_business_id'));
        }

        $plans = $query->orderBy('sort_order')->orderBy('id')->get();

        return ApiResponse::success([
            'plans' => $plans->map(fn (Plan $plan): array => $this->serializePlan($plan))->values()->all(),
        ], 'Subscription plans retrieved.');
    }

    public function storePublicPlan(Request $request): JsonResponse
    {
        $adminId = (string) $request->user()->id;
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64', 'unique:plans,code'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price_paise' => ['required', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'duration_seconds' => ['required', 'integer', 'min:60'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'features' => ['required', 'array'],
            'limits' => ['nullable', 'array'],
        ]);

        ['features' => $normalizedFeatures, 'limits' => $normalizedLimits] = $this->validatePlanFeaturesAndLimits(
            request: $request,
            isUpdate: false,
        );

        $plan = DB::transaction(function () use ($validated, $normalizedFeatures, $normalizedLimits, $adminId): Plan {
            $plan = Plan::create([
                'code' => trim((string) $validated['code']),
                'name' => trim((string) $validated['name']),
                'description' => $validated['description'] ?? null,
                'visibility' => Plan::VISIBILITY_PUBLIC,
                'target_business_id' => null,
                'price_paise' => (int) $validated['price_paise'],
                'currency' => strtoupper((string) ($validated['currency'] ?? 'INR')),
                'duration_seconds' => (int) $validated['duration_seconds'],
                'plan_version' => 1,
                'requires_payment_verification' => true,
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'sort_order' => (int) ($validated['sort_order'] ?? 0),
                'created_by' => $adminId,
                'updated_by' => $adminId,
            ]);

            $this->syncPlanFeaturesAndLimits($plan, $normalizedFeatures, $normalizedLimits);
            $this->recordGlobalAudit($adminId, 'subscription_plans', (string) $plan->id, 'PUBLIC_PLAN_CREATED', null, [
                'code' => $plan->code,
                'plan_version' => $plan->plan_version,
                'price_paise' => $plan->price_paise,
            ]);

            return $plan->fresh(['features', 'limits']);
        }, 3);

        return ApiResponse::success($this->serializePlan($plan), 'Public subscription plan created.', 201);
    }

    public function updatePublicPlan(Request $request, int $planId): JsonResponse
    {
        $adminId = (string) $request->user()->id;
        $plan = Plan::query()->find($planId);
        if (! $plan) {
            return ApiResponse::error('Plan not found.', 404, null, 'PLAN_NOT_FOUND');
        }
        if ($plan->isPrivate()) {
            return ApiResponse::error('Private plans must be managed via private plan endpoints.', 422, null, 'NOT_A_PUBLIC_PLAN');
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price_paise' => ['sometimes', 'required', 'integer', 'min:0'],
            'currency' => ['sometimes', 'required', 'string', 'size:3'],
            'duration_seconds' => ['sometimes', 'required', 'integer', 'min:60'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'features' => ['sometimes', 'array'],
            'limits' => ['sometimes', 'nullable', 'array'],
        ]);

        ['features' => $normalizedFeatures, 'limits' => $normalizedLimits] = $this->validatePlanFeaturesAndLimits(
            request: $request,
            isUpdate: true,
        );

        $updated = DB::transaction(function () use ($plan, $validated, $normalizedFeatures, $normalizedLimits, $adminId): Plan {
            $previous = [
                'name' => $plan->name,
                'price_paise' => (int) $plan->price_paise,
                'duration_seconds' => (int) $plan->duration_seconds,
                'plan_version' => (int) $plan->plan_version,
                'is_active' => (bool) $plan->is_active,
            ];

            foreach (['name', 'description', 'price_paise', 'duration_seconds', 'is_active', 'sort_order'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $plan->{$field} = $validated[$field];
                }
            }
            if (array_key_exists('currency', $validated)) {
                $plan->currency = strtoupper((string) $validated['currency']);
            }
            $plan->plan_version = ((int) $plan->plan_version) + 1;
            $plan->updated_by = $adminId;
            $plan->save();

            if ($normalizedFeatures !== null || $normalizedLimits !== null) {
                $features = $normalizedFeatures ?? $plan->features()->pluck('is_enabled', 'feature_key')->all();
                $limits = $normalizedLimits ?? $plan->limits()->get()->mapWithKeys(
                    fn (PlanLimit $l): array => [$l->limit_key => ['value' => $l->limit_value, 'period' => $l->limit_period]]
                )->all();
                $this->syncPlanFeaturesAndLimits($plan, $features, $limits);
            }

            $this->recordGlobalAudit($adminId, 'subscription_plans', (string) $plan->id, 'PUBLIC_PLAN_UPDATED', $previous, [
                'name' => $plan->name,
                'price_paise' => (int) $plan->price_paise,
                'duration_seconds' => (int) $plan->duration_seconds,
                'plan_version' => (int) $plan->plan_version,
                'is_active' => (bool) $plan->is_active,
            ]);

            return $plan->fresh(['features', 'limits']);
        }, 3);

        return ApiResponse::success($this->serializePlan($updated), 'Public subscription plan updated; existing purchased snapshots preserved.');
    }

    public function togglePlanStatus(Request $request, int $planId): JsonResponse
    {
        $adminId = (string) $request->user()->id;
        $plan = Plan::query()->find($planId);
        if (! $plan) {
            return ApiResponse::error('Plan not found.', 404, null, 'PLAN_NOT_FOUND');
        }

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $previous = ['is_active' => (bool) $plan->is_active];
        $plan->is_active = (bool) $validated['is_active'];
        $plan->updated_by = $adminId;
        $plan->save();

        $this->recordGlobalAudit($adminId, 'subscription_plans', (string) $plan->id, 'PLAN_STATUS_UPDATED', $previous, [
            'is_active' => (bool) $plan->is_active,
            'reason' => $validated['reason'] ?? null,
        ]);

        return ApiResponse::success($this->serializePlan($plan->fresh(['features', 'limits'])), 'Plan activation status updated.');
    }

    public function checkPlanDependencies(int $planId): JsonResponse
    {
        $deps = $this->dependencies ?? app(MasterDataDependencyService::class);
        $check = $deps->checkSubscriptionPlanDependencies($planId);
        if (! $check) {
            return ApiResponse::error('Plan not found.', 404, null, 'PLAN_NOT_FOUND');
        }

        return ApiResponse::success($check, 'Subscription plan dependency check completed.');
    }

    public function destroyPlan(Request $request, int $planId): JsonResponse
    {
        $adminId = (string) $request->user()->id;
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $deps = $this->dependencies ?? app(MasterDataDependencyService::class);

        $outcome = DB::transaction(function () use ($adminId, $planId, $validated, $deps): array {
            $plan = Plan::withTrashed()->lockForUpdate()->find($planId);
            if (! $plan) {
                return ['state' => 'not_found'];
            }

            $check = $deps->checkSubscriptionPlanDependencies($planId);
            if ($check !== null && ! ($check['can_delete'] ?? false)) {
                return [
                    'state' => 'blocked',
                    'check' => $check,
                ];
            }

            $previous = $this->serializePlan($plan->load(['features', 'limits']));
            $plan->is_active = false;
            $plan->updated_by = $adminId;
            $plan->save();
            $plan->delete();

            $this->recordGlobalAudit(
                $adminId,
                'subscription_plans',
                (string) $plan->id,
                'PLAN_DELETED',
                $previous,
                [
                    'deleted_at' => $plan->deleted_at?->toIso8601String(),
                    'reason' => $validated['reason'] ?? null,
                ]
            );

            return [
                'state' => 'deleted',
                'id' => (string) $plan->id,
            ];
        }, 3);

        if ($outcome['state'] === 'not_found') {
            return ApiResponse::error('Plan not found.', 404, null, 'PLAN_NOT_FOUND');
        }

        if ($outcome['state'] === 'blocked') {
            $check = $outcome['check'];
            $reasons = $check['block_reasons'] ?? ['Cannot delete plan because protected references exist.'];

            return ApiResponse::error(
                $reasons[0] ?? 'Cannot delete plan because protected references exist.',
                422,
                ['deletion' => $reasons],
                'DEPENDENCY_BLOCKED',
                $check
            );
        }

        return ApiResponse::success([
            'deleted' => true,
            'id' => $outcome['id'],
            'status' => 'DELETED',
        ], 'Subscription plan safely deleted.');
    }

    public function storePrivatePlan(Request $request): JsonResponse
    {
        $adminId = (string) $request->user()->id;
        $validated = $request->validate([
            'target_business_id' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:64', 'unique:plans,code'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price_paise' => ['required', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'duration_seconds' => ['required', 'integer', 'min:60'],
            'features' => ['required', 'array'],
            'limits' => ['nullable', 'array'],
            'assign_immediately' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        ['features' => $normalizedFeatures, 'limits' => $normalizedLimits] = $this->validatePlanFeaturesAndLimits(
            request: $request,
            isUpdate: false,
        );

        $businessExists = Business::query()
            ->where('id', (string) $validated['target_business_id'])
            ->where('is_deleted', 0)
            ->exists();

        if (! $businessExists) {
            return ApiResponse::error('Target business not found.', 404, null, 'BUSINESS_NOT_FOUND');
        }

        $plan = DB::transaction(function () use ($validated, $normalizedFeatures, $normalizedLimits, $adminId): Plan {
            $plan = Plan::create([
                'code' => trim((string) $validated['code']),
                'name' => trim((string) $validated['name']),
                'description' => $validated['description'] ?? null,
                'visibility' => Plan::VISIBILITY_PRIVATE,
                'target_business_id' => (string) $validated['target_business_id'],
                'price_paise' => (int) $validated['price_paise'],
                'currency' => strtoupper((string) ($validated['currency'] ?? 'INR')),
                'duration_seconds' => (int) $validated['duration_seconds'],
                'plan_version' => 1,
                'requires_payment_verification' => true,
                'is_active' => true,
                'sort_order' => 100,
                'created_by' => $adminId,
                'updated_by' => $adminId,
            ]);

            $this->syncPlanFeaturesAndLimits($plan, $normalizedFeatures, $normalizedLimits);
            $this->recordGlobalAudit($adminId, 'subscription_plans', (string) $plan->id, 'PRIVATE_PLAN_CREATED', null, [
                'code' => $plan->code,
                'target_business_id' => $plan->target_business_id,
                'price_paise' => (int) $plan->price_paise,
            ]);

            return $plan->fresh(['features', 'limits']);
        }, 3);

        $assignment = null;
        if ((bool) ($validated['assign_immediately'] ?? false)) {
            $assignment = $this->purchases->assignPrivatePlan(
                businessId: (string) $validated['target_business_id'],
                planId: (int) $plan->id,
                adminActorId: $adminId,
                reason: $validated['reason'] ?? 'Private plan assigned upon creation',
                idempotencyKey: $validated['idempotency_key'] ?? null,
            );
        }

        return ApiResponse::success([
            'plan' => $this->serializePlan($plan),
            'assigned_subscription' => $assignment,
        ], 'Private business plan created.', 201);
    }

    public function storePerpetualPlan(Request $request): JsonResponse
    {
        $adminId = (string) $request->user()->id;
        $validated = $request->validate([
            'target_business_id' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:64', 'unique:plans,code'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price_paise' => ['required', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'features' => ['required', 'array'],
            'limits' => ['nullable', 'array'],
            'assign_immediately' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        ['features' => $normalizedFeatures, 'limits' => $normalizedLimits] = $this->validatePlanFeaturesAndLimits(
            request: $request,
            isUpdate: false,
        );

        $businessExists = Business::query()
            ->where('id', (string) $validated['target_business_id'])
            ->where('is_deleted', 0)
            ->exists();

        if (! $businessExists) {
            return ApiResponse::error('Target business not found.', 404, null, 'BUSINESS_NOT_FOUND');
        }

        $plan = DB::transaction(function () use ($validated, $normalizedFeatures, $normalizedLimits, $adminId): Plan {
            $attributes = [
                'code' => trim((string) $validated['code']),
                'name' => trim((string) $validated['name']),
                'description' => $validated['description'] ?? null,
                'visibility' => Plan::VISIBILITY_PRIVATE,
                'target_business_id' => (string) $validated['target_business_id'],
                'price_paise' => (int) $validated['price_paise'],
                'currency' => strtoupper((string) ($validated['currency'] ?? 'INR')),
                'duration_seconds' => 0,
                'plan_version' => 1,
                'requires_payment_verification' => true,
                'is_active' => true,
                'sort_order' => 100,
                'created_by' => $adminId,
                'updated_by' => $adminId,
            ];
            if (Schema::hasColumn('plans', 'entitlement_mode')) {
                $attributes['entitlement_mode'] = Plan::MODE_PERPETUAL;
            }

            $plan = Plan::create($attributes);

            $this->syncPlanFeaturesAndLimits($plan, $normalizedFeatures, $normalizedLimits);
            $this->recordGlobalAudit($adminId, 'subscription_plans', (string) $plan->id, 'PERPETUAL_PLAN_CREATED', null, [
                'code' => $plan->code,
                'entitlement_mode' => Plan::MODE_PERPETUAL,
                'target_business_id' => $plan->target_business_id,
                'price_paise' => (int) $plan->price_paise,
            ]);

            return $plan->fresh(['features', 'limits']);
        }, 3);

        $assignment = null;
        if ((bool) ($validated['assign_immediately'] ?? false)) {
            $assignment = $this->purchases->assignPerpetualPlan(
                businessId: (string) $validated['target_business_id'],
                planId: (int) $plan->id,
                adminActorId: $adminId,
                reason: $validated['reason'] ?? 'Enterprise perpetual licence assigned upon creation',
                idempotencyKey: $validated['idempotency_key'] ?? null,
            );
        }

        return ApiResponse::success([
            'plan' => $this->serializePlan($plan),
            'assigned_subscription' => $assignment,
        ], 'Enterprise perpetual licence plan created.', 201);
    }

    public function businessOverview(string $businessId): JsonResponse
    {
        $this->assertBusinessExists($businessId);

        $resolved = $this->entitlements->resolveForBusiness($businessId);
        $subscriptions = BusinessSubscription::query()
            ->forBusiness($businessId)
            ->orderByDesc('queue_sequence')
            ->with(['featureSnapshots', 'limitSnapshots', 'payments'])
            ->get();

        $featureOverrides = BusinessFeatureEntitlement::query()->where('business_id', $businessId)->get();
        $limitOverrides = BusinessLimitOverride::query()->where('business_id', $businessId)->get();

        return ApiResponse::success([
            'entitlements' => $resolved,
            'subscriptions' => $subscriptions,
            'feature_overrides' => $featureOverrides,
            'limit_overrides' => $limitOverrides,
        ], 'Business subscription overview retrieved.');
    }

    public function businessAudits(Request $request, string $businessId): JsonResponse
    {
        $this->assertBusinessExists($businessId);

        $limit = min(200, max(1, (int) $request->query('limit', 100)));
        $audits = SubscriptionAuditLog::query()
            ->where('business_id', $businessId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return ApiResponse::success(['audits' => $audits], 'Subscription audit history retrieved.');
    }

    public function assignPrivatePlan(Request $request, string $businessId): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $sub = $this->purchases->assignPrivatePlan(
            businessId: $businessId,
            planId: (int) $validated['plan_id'],
            adminActorId: (string) $request->user()->id,
            reason: $validated['reason'] ?? null,
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        return ApiResponse::success(['subscription' => $sub], 'Private plan assigned to business.', 201);
    }

    public function assignPerpetualLicense(Request $request, string $businessId): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $sub = $this->purchases->assignPerpetualPlan(
            businessId: $businessId,
            planId: (int) $validated['plan_id'],
            adminActorId: (string) $request->user()->id,
            reason: $validated['reason'] ?? null,
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        return ApiResponse::success(['subscription' => $sub], 'Enterprise perpetual licence assigned awaiting payment verification.', 201);
    }

    public function verifyPerpetualPayment(Request $request, string $businessId, string $subscriptionId): JsonResponse
    {
        $validated = $request->validate([
            'payment_reference' => ['required', 'string', 'max:150'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $sub = BusinessSubscription::query()
            ->where('id', $subscriptionId)
            ->where('business_id', $businessId)
            ->first();

        if (! $sub || ! $sub->isPerpetualSnapshot()) {
            return ApiResponse::error('Enterprise perpetual licence was not found for this business.', 404, null, 'PERPETUAL_LICENSE_NOT_FOUND');
        }

        $result = $this->purchases->verifyAndActivatePerpetualLicense(
            businessId: $businessId,
            planId: (int) $sub->plan_id,
            adminActorId: (string) $request->user()->id,
            paymentReference: (string) $validated['payment_reference'],
            perpetualSubscriptionId: $subscriptionId,
            reason: $validated['reason'] ?? null,
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        if (isset($result['subscription']) && $result['subscription'] instanceof BusinessSubscription) {
            try {
                app(SubscriptionNotificationService::class)->notifySubscriptionActivated(
                    $result['subscription'],
                    'Enterprise perpetual licence payment verified'
                );
            } catch (\Throwable) {
            }
        }

        return ApiResponse::success($result, 'Enterprise perpetual licence payment verified and entitlement processed.');
    }

    public function revokePerpetualLicense(Request $request, string $businessId, string $subscriptionId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $sub = $this->lifecycle->revokePerpetualLicense(
            businessId: $businessId,
            subscriptionId: $subscriptionId,
            adminActorId: (string) $request->user()->id,
            reason: (string) $validated['reason'],
        );

        return ApiResponse::success(['subscription' => $sub], 'Enterprise perpetual licence revoked; issued tokens invalidated.');
    }

    public function activatePrivateSubscription(Request $request, string $businessId, string $subscriptionId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $sub = $this->lifecycle->activatePrivateSubscription(
            businessId: $businessId,
            privateSubscriptionId: $subscriptionId,
            actorId: (string) $request->user()->id,
            reason: $validated['reason'] ?? null,
        );

        try {
            app(SubscriptionNotificationService::class)->notifySubscriptionActivated($sub, 'Private plan activated by SuperUser');
        } catch (\Throwable) {
        }

        return ApiResponse::success(['subscription' => $sub], 'Private subscription processed.');
    }

    public function cancelSubscription(Request $request, string $businessId, string $subscriptionId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $sub = $this->lifecycle->cancelSubscription(
            businessId: $businessId,
            subscriptionId: $subscriptionId,
            adminActorId: (string) $request->user()->id,
            reason: (string) $validated['reason'],
        );

        try {
            app(SubscriptionNotificationService::class)->notifySubscriptionStatusChanged(
                $sub,
                'subscription_cancelled',
                'Subscription Cancelled',
                "Your {$sub->plan_name_snapshot} subscription was cancelled. Reason: {$validated['reason']}"
            );
        } catch (\Throwable) {
        }

        return ApiResponse::success(['subscription' => $sub], 'Subscription cancelled; active licenses invalidated.');
    }

    public function suspendSubscription(Request $request, string $businessId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $sub = $this->lifecycle->suspendSubscription(
            businessId: $businessId,
            adminActorId: (string) $request->user()->id,
            reason: (string) $validated['reason'],
        );

        try {
            app(SubscriptionNotificationService::class)->notifySubscriptionStatusChanged(
                $sub,
                'subscription_suspended',
                'Subscription Suspended',
                "Access for {$sub->plan_name_snapshot} has been suspended: {$validated['reason']}"
            );
        } catch (\Throwable) {
        }

        return ApiResponse::success(['subscription' => $sub], 'Business subscription suspended and licenses invalidated.');
    }

    public function restoreSubscription(Request $request, string $businessId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $sub = $this->lifecycle->restoreSubscription(
            businessId: $businessId,
            adminActorId: (string) $request->user()->id,
            reason: (string) $validated['reason'],
        );

        try {
            app(SubscriptionNotificationService::class)->notifySubscriptionStatusChanged(
                $sub,
                'subscription_restored',
                'Subscription Restored',
                "Your {$sub->plan_name_snapshot} subscription has been restored."
            );
        } catch (\Throwable) {
        }

        return ApiResponse::success([
            'subscription' => $sub,
            'entitlements' => $this->entitlements->resolveForBusiness($businessId),
        ], 'Business subscription restoration processed.');
    }

    public function upsertFeatureOverrides(Request $request, string $businessId): JsonResponse
    {
        $adminId = (string) $request->user()->id;
        $validated = $request->validate([
            'overrides' => ['required', 'array', 'min:1'],
            'overrides.*.feature_key' => ['required', 'string', 'max:100'],
            'overrides.*.is_enabled' => ['required', 'boolean'],
            'overrides.*.reason' => ['required', 'string', 'max:255'],
            'overrides.*.expires_at' => ['nullable', 'date'],
        ]);

        $saved = $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use ($validated, $businessId, $adminId): array {
            $results = [];
            foreach ($validated['overrides'] as $item) {
                $key = trim((string) $item['feature_key']);
                $existing = BusinessFeatureEntitlement::query()
                    ->where('business_id', $businessId)
                    ->where('feature_key', $key)
                    ->lockForUpdate()
                    ->first();

                $prev = $existing ? ['is_enabled' => (bool) $existing->is_enabled] : null;
                $record = $existing ?? new BusinessFeatureEntitlement([
                    'business_id' => $businessId,
                    'feature_key' => $key,
                ]);

                $record->is_enabled = (bool) $item['is_enabled'];
                $record->override_reason = (string) $item['reason'];
                $record->expires_at = isset($item['expires_at']) ? CarbonImmutable::parse($item['expires_at'])->utc() : null;
                $record->updated_by = $adminId;
                $record->save();

                $this->ledger->recordAudit(
                    businessId: $businessId,
                    eventType: 'FEATURE_OVERRIDE_UPDATED',
                    actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                    actorId: $adminId,
                    reason: (string) $item['reason'],
                    previousState: $prev,
                    newState: ['feature_key' => $key, 'is_enabled' => (bool) $record->is_enabled],
                    occurredAtUtc: $nowUtc,
                );

                $results[] = $record->fresh();
            }

            return $results;
        });

        return ApiResponse::success(['feature_overrides' => $saved], 'Feature overrides saved.');
    }

    public function upsertLimitOverrides(Request $request, string $businessId): JsonResponse
    {
        $adminId = (string) $request->user()->id;
        $validated = $request->validate([
            'overrides' => ['required', 'array', 'min:1'],
            'overrides.*.limit_key' => ['required', 'string', 'max:100'],
            'overrides.*.limit_value' => ['nullable', 'integer', 'min:0'],
            'overrides.*.limit_period' => ['nullable', 'string', 'max:32'],
            'overrides.*.reason' => ['required', 'string', 'max:255'],
            'overrides.*.expires_at' => ['nullable', 'date'],
        ]);

        $saved = $this->ledger->withBusinessLock($businessId, function ($business, CarbonImmutable $nowUtc) use ($validated, $businessId, $adminId): array {
            $results = [];
            foreach ($validated['overrides'] as $item) {
                $key = trim((string) $item['limit_key']);
                $existing = BusinessLimitOverride::query()
                    ->where('business_id', $businessId)
                    ->where('limit_key', $key)
                    ->lockForUpdate()
                    ->first();

                $prev = $existing ? ['limit_value' => $existing->limit_value, 'limit_period' => $existing->limit_period] : null;
                $record = $existing ?? new BusinessLimitOverride([
                    'business_id' => $businessId,
                    'limit_key' => $key,
                ]);

                $record->limit_value = array_key_exists('limit_value', $item) && $item['limit_value'] !== null ? (int) $item['limit_value'] : null;
                $record->limit_period = isset($item['limit_period']) ? strtoupper((string) $item['limit_period']) : null;
                $record->override_reason = (string) $item['reason'];
                $record->expires_at = isset($item['expires_at']) ? CarbonImmutable::parse($item['expires_at'])->utc() : null;
                $record->updated_by = $adminId;
                $record->save();

                $this->ledger->recordAudit(
                    businessId: $businessId,
                    eventType: 'LIMIT_OVERRIDE_UPDATED',
                    actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
                    actorId: $adminId,
                    reason: (string) $item['reason'],
                    previousState: $prev,
                    newState: ['limit_key' => $key, 'limit_value' => $record->limit_value, 'limit_period' => $record->limit_period],
                    occurredAtUtc: $nowUtc,
                );

                $results[] = $record->fresh();
            }

            return $results;
        });

        return ApiResponse::success(['limit_overrides' => $saved], 'Resource limit overrides saved.');
    }

    public function indexPayments(Request $request): JsonResponse
    {
        $query = SubscriptionPayment::query()->with(['attempts', 'events']);

        if ($request->filled('business_id')) {
            $query->where('business_id', (string) $request->query('business_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', strtoupper((string) $request->query('status')));
        }
        if ($request->filled('gateway_provider')) {
            $query->where('gateway_provider', strtoupper((string) $request->query('gateway_provider')));
        }

        $payments = $query->orderByDesc('created_at')->limit(100)->get();

        return ApiResponse::success(['payments' => $payments], 'Subscription payments retrieved.');
    }

    public function showPayment(string $paymentId): JsonResponse
    {
        $payment = SubscriptionPayment::query()->with(['attempts', 'events', 'subscription'])->find($paymentId);
        if (! $payment) {
            return ApiResponse::error('Payment record not found.', 404, null, 'PAYMENT_NOT_FOUND');
        }

        return ApiResponse::success(['payment' => $payment], 'Payment details retrieved.');
    }

    public function verifyManualPayment(Request $request, string $paymentId): JsonResponse
    {
        $adminId = (string) $request->user()->id;
        $validated = $request->validate([
            'payment_reference' => ['required', 'string', 'max:150'],
            'reason' => ['nullable', 'string', 'max:255'],
            'manual_override' => ['nullable', 'boolean'],
        ]);

        $payment = SubscriptionPayment::query()->find($paymentId);
        if (! $payment) {
            return ApiResponse::error('Payment record not found.', 404, null, 'PAYMENT_NOT_FOUND');
        }

        if (in_array((string) $payment->payment_type, [
            SubscriptionPayment::TYPE_PRIVATE_MANUAL,
            SubscriptionPayment::TYPE_ENTERPRISE_PERPETUAL,
        ], true)
            || ($payment->subscription && ($payment->subscription->isPrivateSnapshot() || $payment->subscription->isPerpetualSnapshot()))) {
            $result = $this->purchases->verifyAndActivatePrivatePlan(
                businessId: (string) $payment->business_id,
                planId: (int) $payment->plan_id,
                adminActorId: $adminId,
                paymentReference: (string) $validated['payment_reference'],
                privateSubscriptionId: $payment->business_subscription_id,
                reason: $validated['reason'] ?? 'SuperUser manual private payment verification',
            );

            return ApiResponse::success($result, 'Private payment verified.');
        }

        // Online PUBLIC_PURCHASE rows must not be manually marked verified with an arbitrary
        // reference unless explicitly confirmed as an audited manual gateway override with reason.
        if (! (bool) ($validated['manual_override'] ?? false) || trim((string) ($validated['reason'] ?? '')) === '') {
            return ApiResponse::error(
                'Online public checkout payments must be verified via gateway webhook or reconcile endpoint unless an explicit audited manual_override=true with reason is provided.',
                422,
                null,
                'MANUAL_OVERRIDE_CONFIRMATION_REQUIRED'
            );
        }

        $reference = trim((string) $validated['payment_reference']);
        $duplicateRef = SubscriptionPayment::query()
            ->where('gateway_provider', $payment->gateway_provider)
            ->where('payment_reference', $reference)
            ->whereIn('status', SubscriptionPayment::VERIFIED_REFERENCE_ACTIVE_STATUSES)
            ->where('id', '!=', (string) $payment->id)
            ->exists();

        if ($duplicateRef) {
            return ApiResponse::error(
                'This payment reference is already bound to another verified payment.',
                409,
                null,
                'DUPLICATE_PAYMENT_REFERENCE'
            );
        }

        $this->ledger->recordAudit(
            businessId: (string) $payment->business_id,
            eventType: 'MANUAL_GATEWAY_OVERRIDE_VERIFICATION_INITIATED',
            actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
            actorId: $adminId,
            paymentId: (string) $payment->id,
            reason: trim((string) $validated['reason']),
            newState: [
                'gateway_provider' => $payment->gateway_provider,
                'payment_reference' => $reference,
            ],
        );

        $result = $this->purchases->verifyPaymentAndCreateEntitlement(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
            actorId: $adminId,
            paymentReference: $reference,
        );

        if (isset($result['subscription']) && $result['subscription'] instanceof BusinessSubscription) {
            try {
                app(SubscriptionNotificationService::class)->notifySubscriptionActivated(
                    $result['subscription'],
                    'Payment verified by SuperUser'
                );
            } catch (\Throwable) {
            }
        }

        return ApiResponse::success($result, 'Manual payment override verified with audit trail.');
    }

    public function verifyPrivatePlanPayment(Request $request, string $businessId, string $subscriptionId): JsonResponse
    {
        $validated = $request->validate([
            'payment_reference' => ['required', 'string', 'max:150'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $sub = BusinessSubscription::query()
            ->where('id', $subscriptionId)
            ->where('business_id', $businessId)
            ->first();

        if (! $sub || ! $sub->isPrivateSnapshot()) {
            return ApiResponse::error('Private subscription not found for this business.', 404, null, 'PRIVATE_SUBSCRIPTION_NOT_FOUND');
        }

        $result = $this->purchases->verifyAndActivatePrivatePlan(
            businessId: $businessId,
            planId: (int) $sub->plan_id,
            adminActorId: (string) $request->user()->id,
            paymentReference: (string) $validated['payment_reference'],
            privateSubscriptionId: $subscriptionId,
            reason: $validated['reason'] ?? null,
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        if (isset($result['subscription']) && $result['subscription'] instanceof BusinessSubscription) {
            try {
                app(SubscriptionNotificationService::class)->notifySubscriptionActivated(
                    $result['subscription'],
                    'Private plan payment verified'
                );
            } catch (\Throwable) {
            }
        }

        return ApiResponse::success($result, 'Private plan payment verified and activation processed.');
    }

    public function reconcilePayment(Request $request, string $paymentId): JsonResponse
    {
        $payment = SubscriptionPayment::query()->find($paymentId);
        if (! $payment) {
            return ApiResponse::error('Payment record not found.', 404, null, 'PAYMENT_NOT_FOUND');
        }

        $result = $this->orchestrator->reconcilePayment(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
            actorId: (string) $request->user()->id,
        );

        return ApiResponse::success($result, 'Payment reconciliation executed.');
    }

    public function requestRefund(Request $request, string $paymentId): JsonResponse
    {
        $payment = SubscriptionPayment::query()->find($paymentId);
        if (! $payment) {
            return ApiResponse::error('Payment record not found.', 404, null, 'PAYMENT_NOT_FOUND');
        }

        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $updated = $this->lifecycle->requestRefund(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            adminActorId: (string) $request->user()->id,
            reason: (string) $validated['reason'],
        );

        return ApiResponse::success(['payment' => $updated], 'Refund requested.');
    }

    public function markRefundProcessing(Request $request, string $paymentId): JsonResponse
    {
        $payment = SubscriptionPayment::query()->find($paymentId);
        if (! $payment) {
            return ApiResponse::error('Payment record not found.', 404, null, 'PAYMENT_NOT_FOUND');
        }

        $validated = $request->validate([
            'gateway_refund_reference' => ['nullable', 'string', 'max:150'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $this->lifecycle->markRefundProcessing(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
            actorId: (string) $request->user()->id,
            gatewayRefundReference: $validated['gateway_refund_reference'] ?? null,
            reason: $validated['reason'] ?? null,
        );

        return ApiResponse::success(['payment' => $updated], 'Refund marked as processing.');
    }

    public function confirmRefund(Request $request, string $paymentId): JsonResponse
    {
        $payment = SubscriptionPayment::query()->find($paymentId);
        if (! $payment) {
            return ApiResponse::error('Payment record not found.', 404, null, 'PAYMENT_NOT_FOUND');
        }

        $validated = $request->validate([
            'refund_reference' => ['required', 'string', 'max:150'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $this->lifecycle->confirmRefund(
            businessId: (string) $payment->business_id,
            paymentId: (string) $payment->id,
            actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
            actorId: (string) $request->user()->id,
            refundReference: (string) $validated['refund_reference'],
            reason: $validated['reason'] ?? null,
        );

        return ApiResponse::success(['payment' => $updated], 'Refund confirmed.');
    }

    public function indexSigningKeys(): JsonResponse
    {
        $keys = LicenseSigningKey::query()
            ->orderByDesc('activated_at')
            ->orderBy('key_id')
            ->get()
            ->map(fn (LicenseSigningKey $key): array => [
                'key_id' => $key->key_id,
                'algorithm' => $key->algorithm,
                'public_key_base64' => $key->public_key_base64,
                'status' => $key->status,
                'activated_at' => $key->activated_at?->toIso8601String(),
                'retired_at' => $key->retired_at?->toIso8601String(),
                'revoked_at' => $key->revoked_at?->toIso8601String(),
                'revocation_reason' => $key->revocation_reason,
            ])
            ->values()
            ->all();

        return ApiResponse::success(['signing_keys' => $keys], 'Signing public keys retrieved.');
    }

    public function registerSigningKey(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'key_id' => ['required', 'string', 'max:64'],
            'public_key_base64' => ['required', 'string'],
            'activate' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $key = $this->keyManager->registerPublicKey(
            keyId: (string) $validated['key_id'],
            publicKeyBase64: (string) $validated['public_key_base64'],
            activate: (bool) ($validated['activate'] ?? true),
            actorId: (string) $request->user()->id,
            reason: $validated['reason'] ?? null,
        );

        return ApiResponse::success(['signing_key' => [
            'key_id' => $key->key_id,
            'algorithm' => $key->algorithm,
            'public_key_base64' => $key->public_key_base64,
            'status' => $key->status,
        ]], 'Signing public key registered.', 201);
    }

    public function rotateSigningKey(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'new_key_id' => ['required', 'string', 'max:64'],
            'public_key_base64' => ['required', 'string'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $key = $this->keyManager->rotateActiveKey(
            newKeyId: (string) $validated['new_key_id'],
            newPublicKeyBase64: (string) $validated['public_key_base64'],
            actorId: (string) $request->user()->id,
            reason: $validated['reason'] ?? null,
        );

        return ApiResponse::success(['signing_key' => [
            'key_id' => $key->key_id,
            'algorithm' => $key->algorithm,
            'public_key_base64' => $key->public_key_base64,
            'status' => $key->status,
        ]], 'Active signing key rotated cleanly.');
    }

    public function revokeSigningKey(Request $request, string $keyId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $key = $this->keyManager->revokeKey(
            keyId: $keyId,
            reason: (string) $validated['reason'],
            actorId: (string) $request->user()->id,
        );

        return ApiResponse::success(['signing_key' => [
            'key_id' => $key->key_id,
            'status' => $key->status,
            'revoked_at' => $key->revoked_at?->toIso8601String(),
            'revocation_reason' => $key->revocation_reason,
        ]], 'Signing key revoked.');
    }

    public function businessLicenses(string $businessId): JsonResponse
    {
        $this->assertBusinessExists($businessId);

        $tokens = BusinessLicenseToken::query()
            ->where('business_id', $businessId)
            ->orderByDesc('token_version')
            ->get()
            ->map(fn (BusinessLicenseToken $token): array => $this->serializeLicenseToken($token, includeSignedPayload: false))
            ->values()
            ->all();

        return ApiResponse::success(['licenses' => $tokens], 'Business licenses retrieved.');
    }

    public function issueBusinessLicense(Request $request, string $businessId): JsonResponse
    {
        $this->assertBusinessExists($businessId);

        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $token = $this->licenseService->issueForBusiness(
            businessId: $businessId,
            actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
            actorId: (string) $request->user()->id,
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        $signingKey = LicenseSigningKey::query()->where('key_id', $token->key_id)->first();

        return ApiResponse::success([
            'license' => $this->serializeLicenseToken($token, includeSignedPayload: true),
            'verification_public_key' => $signingKey ? [
                'key_id' => $signingKey->key_id,
                'algorithm' => $signingKey->algorithm,
                'public_key_base64' => $signingKey->public_key_base64,
                'status' => $signingKey->status,
            ] : null,
        ], 'Business license issued.', 201);
    }

    public function revokeBusinessLicense(Request $request, string $businessId, string $licenseId): JsonResponse
    {
        $this->assertBusinessExists($businessId);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $token = $this->licenseService->revokeLicense(
            businessId: $businessId,
            licenseId: $licenseId,
            actorType: SubscriptionAuditLog::ACTOR_SUPERUSER,
            actorId: (string) $request->user()->id,
            reason: (string) $validated['reason'],
        );

        return ApiResponse::success([
            'license' => $this->serializeLicenseToken($token, includeSignedPayload: false),
        ], 'Business license revoked.');
    }

    public function indexGateways(): JsonResponse
    {
        return ApiResponse::success([
            'gateways' => $this->registry->listGateways(),
            'online_payment_available' => $this->registry->orderedEnabledProviders() !== [],
        ], 'Payment gateway configuration retrieved.');
    }

    public function updateGateway(Request $request, string $provider): JsonResponse
    {
        $validated = $request->validate([
            'is_enabled' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'mode' => ['sometimes', 'string', 'in:SANDBOX,PRODUCTION,sandbox,production'],
            'display_name' => ['sometimes', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $this->registry->updateGatewayConfig(
            provider: $provider,
            attributes: $validated,
            adminActorId: (string) $request->user()->id,
            reason: $validated['reason'] ?? null,
        );

        return ApiResponse::success([
            'gateway' => $updated,
            'online_payment_available' => $this->registry->orderedEnabledProviders() !== [],
        ], 'Payment gateway configuration updated.');
    }

    /**
     * Validate and normalize features and nested resource limits consistently for public/private plans.
     * Rejects non-map structures, unexpected keys, missing required nested keys, non-integer/negative values,
     * and unsupported limit periods with HTTP 422 ValidationException (never 500).
     *
     * @return array{
     *     features: ?array<string, bool>,
     *     limits: ?array<string, array{value: ?int, period: ?string}>
     * }
     */
    private function validatePlanFeaturesAndLimits(Request $request, bool $isUpdate): array
    {
        $errors = [];
        $normalizedFeatures = null;
        $normalizedLimits = null;

        if (! $isUpdate || $request->exists('features')) {
            $rawFeatures = $request->input('features');
            if (! is_array($rawFeatures) || ($rawFeatures !== [] && array_is_list($rawFeatures))) {
                $errors['features'][] = 'The features field must be an associative map of feature keys to booleans.';
            } else {
                $normalizedFeatures = [];
                foreach ($rawFeatures as $featureKey => $enabled) {
                    if (! is_string($featureKey) || trim($featureKey) === '' || strlen(trim($featureKey)) > 100) {
                        $errors['features'][] = 'Each feature key must be a non-empty string up to 100 characters.';

                        continue;
                    }
                    if (! is_bool($enabled)) {
                        $errors["features.{$featureKey}"][] = "The feature '{$featureKey}' value must be a boolean.";

                        continue;
                    }
                    $normalizedFeatures[trim($featureKey)] = $enabled;
                }
            }
        }

        if ($request->exists('limits')) {
            $rawLimits = $request->input('limits');
            if ($rawLimits === null) {
                $normalizedLimits = [];
            } elseif (! is_array($rawLimits) || ($rawLimits !== [] && array_is_list($rawLimits))) {
                $errors['limits'][] = 'The limits field must be an associative object map keyed by limit identifier.';
            } else {
                $normalizedLimits = [];
                foreach ($rawLimits as $limitKey => $entry) {
                    if (! is_string($limitKey) || trim($limitKey) === '' || strlen(trim($limitKey)) > 100) {
                        $errors['limits'][] = 'Each limit key must be a non-empty string up to 100 characters.';

                        continue;
                    }

                    $cleanKey = trim($limitKey);
                    if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                        $errors["limits.{$cleanKey}"][] = "Limit '{$cleanKey}' must be an object with 'value' and 'period' fields.";

                        continue;
                    }

                    $unknownKeys = array_diff(array_keys($entry), ['value', 'period']);
                    if ($unknownKeys !== []) {
                        $errors["limits.{$cleanKey}"][] = 'Unexpected nested field(s): '.implode(', ', $unknownKeys).". Only 'value' and 'period' are allowed.";
                    }

                    $validValue = null;
                    if (! array_key_exists('value', $entry)) {
                        $errors["limits.{$cleanKey}.value"][] = "The value field is required for limit '{$cleanKey}' (pass null for unlimited).";
                    } else {
                        $rawVal = $entry['value'];
                        if ($rawVal !== null) {
                            if (! is_int($rawVal) || $rawVal < 0 || $rawVal > 2147483647) {
                                $errors["limits.{$cleanKey}.value"][] = "Limit '{$cleanKey}' value must be null or a non-negative integer.";
                            } else {
                                $validValue = $rawVal;
                            }
                        }
                    }

                    $validPeriod = null;
                    if (! array_key_exists('period', $entry)) {
                        $errors["limits.{$cleanKey}.period"][] = "The period field is required for limit '{$cleanKey}' (supported: ".implode(', ', self::SUPPORTED_LIMIT_PERIODS).', or null when value is null).';
                    } else {
                        $rawPeriod = $entry['period'];
                        if ($rawPeriod === null) {
                            if ($validValue !== null && ! isset($errors["limits.{$cleanKey}.value"])) {
                                $errors["limits.{$cleanKey}.period"][] = "Limit '{$cleanKey}' requires a supported period (".implode(', ', self::SUPPORTED_LIMIT_PERIODS).') when a numeric value is set.';
                            }
                        } elseif (! is_string($rawPeriod) || trim($rawPeriod) === '') {
                            $errors["limits.{$cleanKey}.period"][] = "Limit '{$cleanKey}' period must be null (when unlimited) or one of: ".implode(', ', self::SUPPORTED_LIMIT_PERIODS).'.';
                        } else {
                            $upperPeriod = strtoupper(trim($rawPeriod));
                            if (! in_array($upperPeriod, self::SUPPORTED_LIMIT_PERIODS, true)) {
                                $errors["limits.{$cleanKey}.period"][] = "Unsupported period '{$rawPeriod}' for limit '{$cleanKey}'. Supported values: ".implode(', ', self::SUPPORTED_LIMIT_PERIODS).'.';
                            } else {
                                $validPeriod = $upperPeriod;
                            }
                        }
                    }

                    if (! isset($errors["limits.{$cleanKey}"])
                        && ! isset($errors["limits.{$cleanKey}.value"])
                        && ! isset($errors["limits.{$cleanKey}.period"])) {
                        $normalizedLimits[$cleanKey] = [
                            'value' => $validValue,
                            'period' => $validPeriod,
                        ];
                    }
                }
            }
        } elseif (! $isUpdate) {
            $normalizedLimits = [];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'features' => $normalizedFeatures,
            'limits' => $normalizedLimits,
        ];
    }

    /**
     * @param  array<string, bool>  $features
     * @param  array<string, array{value: ?int, period: ?string}>  $limits
     */
    private function syncPlanFeaturesAndLimits(Plan $plan, array $features, array $limits): void
    {
        PlanFeature::query()->where('plan_id', $plan->id)->delete();
        foreach ($features as $featureKey => $enabled) {
            PlanFeature::create([
                'plan_id' => $plan->id,
                'feature_key' => trim((string) $featureKey),
                'is_enabled' => (bool) $enabled,
            ]);
        }

        PlanLimit::query()->where('plan_id', $plan->id)->delete();
        foreach ($limits as $limitKey => $cfg) {
            PlanLimit::create([
                'plan_id' => $plan->id,
                'limit_key' => trim((string) $limitKey),
                'limit_value' => $cfg['value'],
                'limit_period' => $cfg['period'],
            ]);
        }
    }

    private function recordGlobalAudit(
        string $adminId,
        string $module,
        string $recordId,
        string $action,
        ?array $previous,
        array $updated,
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        AuditLog::create([
            'id' => (string) Str::uuid(),
            'super_admin_id' => $adminId,
            'module' => $module,
            'record_id' => $recordId,
            'action' => $action,
            'previous_values' => $previous,
            'updated_values' => $updated,
            'status' => 'active',
            'is_deleted' => false,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePlan(Plan $plan): array
    {
        return [
            'id' => (int) $plan->id,
            'code' => $plan->code,
            'name' => $plan->name,
            'description' => $plan->description,
            'visibility' => $plan->visibility,
            'entitlement_mode' => $plan->entitlementMode(),
            'is_perpetual' => $plan->isPerpetual(),
            'target_business_id' => $plan->target_business_id,
            'price_paise' => (int) $plan->price_paise,
            'currency' => $plan->currency,
            'duration_seconds' => (int) $plan->duration_seconds,
            'plan_version' => (int) $plan->plan_version,
            'requires_payment_verification' => (bool) $plan->requires_payment_verification,
            'is_active' => (bool) $plan->is_active,
            'sort_order' => (int) $plan->sort_order,
            'features' => $plan->features->mapWithKeys(fn ($f): array => [(string) $f->feature_key => (bool) $f->is_enabled])->all(),
            'limits' => $plan->limits->mapWithKeys(fn ($l): array => [(string) $l->limit_key => [
                'value' => $l->limit_value !== null ? (int) $l->limit_value : null,
                'period' => $l->limit_period,
            ]])->all(),
        ];
    }

    private function assertBusinessExists(string $businessId): void
    {
        $exists = Business::query()
            ->where('id', $businessId)
            ->where('is_deleted', 0)
            ->exists();

        if (! $exists) {
            throw new SubscriptionException("Business '{$businessId}' was not found.", 'BUSINESS_NOT_FOUND', 404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeLicenseToken(BusinessLicenseToken $token, bool $includeSignedPayload): array
    {
        $data = [
            'license_id' => (string) $token->id,
            'business_id' => (string) $token->business_id,
            'business_subscription_id' => (string) $token->business_subscription_id,
            'token_version' => (int) $token->token_version,
            'signing_key_id' => $token->key_id,
            'algorithm' => $token->algorithm,
            'payload_sha256' => $token->payload_sha256,
            'offline_verification_ttl_seconds' => (int) $token->verification_ttl_seconds,
            'issued_at' => $token->issued_at?->toIso8601String(),
            'expires_at' => $token->subscription_expires_at?->toIso8601String(),
            'is_perpetual' => $token->subscription_expires_at === null,
            'offline_valid_until' => $token->offline_valid_until?->toIso8601String(),
            'is_revoked' => $token->isRevoked(),
            'lifecycle_state' => $token->lifecycleState(),
            'revoked_at' => $token->revoked_at?->toIso8601String(),
            'revoked_by' => $token->revoked_by,
            'revocation_reason' => $token->revocation_reason,
        ];

        if ($includeSignedPayload) {
            $data['canonical_payload'] = $token->signed_payload;
            $data['signature_base64'] = $token->signature_base64;
        }

        return $data;
    }
}
