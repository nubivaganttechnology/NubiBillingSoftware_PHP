<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SubscriptionException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Business;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessSubscription;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Subscription\Gateway\GatewayRegistryService;
use App\Services\Subscription\Gateway\SubscriptionGatewayOrchestrator;
use App\Services\Subscription\SubscriptionEntitlementService;
use App\Services\Subscription\SubscriptionLicenseService;
use App\Services\Subscription\SubscriptionLicenseVerifier;
use App\Services\Subscription\SubscriptionLifecycleService;
use App\Services\Subscription\SubscriptionNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

class CustomerSubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionEntitlementService $entitlements,
        private readonly SubscriptionLifecycleService $lifecycle,
        private readonly SubscriptionGatewayOrchestrator $orchestrator,
        private readonly GatewayRegistryService $registry,
        private readonly SubscriptionLicenseService $licenseService,
        private readonly SubscriptionLicenseVerifier $verifier,
    ) {}

    /**
     * List currently active public subscription plans with features and resource limits.
     */
    public function plans(): JsonResponse
    {
        $plans = Plan::publicActive()
            ->with(['features', 'limits'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (Plan $plan): array => $this->serializePublicPlan($plan))
            ->values()
            ->all();

        return ApiResponse::success([
            'plans' => $plans,
            'online_payment_available' => $this->registry->orderedEnabledProviders() !== [],
        ], 'Public subscription plans retrieved.');
    }

    /**
     * View a single active public subscription plan. Private or inactive plans are never exposed.
     */
    public function showPlan(int $planId): JsonResponse
    {
        $plan = Plan::publicActive()
            ->with(['features', 'limits'])
            ->find($planId);

        if (! $plan) {
            return ApiResponse::error('Public subscription plan not found.', 404, null, 'PLAN_NOT_FOUND');
        }

        return ApiResponse::success($this->serializePublicPlan($plan), 'Plan details retrieved.');
    }

    /**
     * View current authoritative subscription status, features, limits, and queue summary.
     */
    public function current(Request $request): JsonResponse
    {
        $businessId = $this->resolveAuthorizedBusinessId($request);
        $resolved = $this->entitlements->resolveForBusiness($businessId);

        return ApiResponse::success(array_merge($resolved, [
            'online_payment_available' => $this->registry->orderedEnabledProviders() !== [],
        ]), 'Current subscription status retrieved.');
    }

    /**
     * View purchased entitlements and immutable queue ordering for the business.
     */
    public function queue(Request $request): JsonResponse
    {
        $businessId = $this->resolveAuthorizedBusinessId($request);
        $resolved = $this->entitlements->resolveForBusiness($businessId);

        $items = BusinessSubscription::query()
            ->forBusiness($businessId)
            ->whereIn('status', [
                BusinessSubscription::STATUS_ACTIVE,
                BusinessSubscription::STATUS_SUSPENDED,
                BusinessSubscription::STATUS_SCHEDULED,
                BusinessSubscription::STATUS_UNUSED,
                BusinessSubscription::STATUS_PAUSED,
            ])
            ->orderedQueue()
            ->with(['featureSnapshots', 'limitSnapshots'])
            ->get()
            ->map(fn (BusinessSubscription $sub): array => $this->serializeSubscription($sub))
            ->values()
            ->all();

        return ApiResponse::success([
            'business_id' => $businessId,
            'effective_status' => $resolved['status'],
            'queue' => $items,
        ], 'Subscription queue retrieved.');
    }

    /**
     * View complete historical and current subscription records for the business.
     */
    public function history(Request $request): JsonResponse
    {
        $businessId = $this->resolveAuthorizedBusinessId($request);
        $this->entitlements->resolveForBusiness($businessId);

        $limit = min(100, max(1, (int) $request->query('limit', 50)));

        $items = BusinessSubscription::query()
            ->forBusiness($businessId)
            ->orderByDesc('queue_sequence')
            ->limit($limit)
            ->with(['featureSnapshots', 'limitSnapshots'])
            ->get()
            ->map(fn (BusinessSubscription $sub): array => $this->serializeSubscription($sub))
            ->values()
            ->all();

        return ApiResponse::success([
            'business_id' => $businessId,
            'history' => $items,
        ], 'Subscription history retrieved.');
    }

    /**
     * Initiate a server-verified online purchase for an active public plan.
     */
    public function initiatePurchase(Request $request): JsonResponse
    {
        $businessId = $this->resolveAuthorizedBusinessId($request, requireManagementAuthority: true);

        if ($request->boolean('offline') || $request->has('offline_purchase')) {
            return ApiResponse::error(
                'Offline subscription purchases are prohibited by policy.',
                403,
                null,
                'OFFLINE_PURCHASE_PROHIBITED'
            );
        }

        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $plan = Plan::query()->find((int) $validated['plan_id']);
        if (! $plan || ! $plan->is_active) {
            return ApiResponse::error('Selected subscription plan is not available.', 404, null, 'PLAN_NOT_FOUND');
        }
        if ($plan->isPrivate()) {
            return ApiResponse::error(
                'Private plans cannot be purchased through public self-service.',
                403,
                null,
                'PRIVATE_PLAN_SELF_SERVICE_PROHIBITED'
            );
        }

        $user = $request->user();
        $result = $this->orchestrator->initiateCheckout(
            businessId: $businessId,
            planId: (int) $validated['plan_id'],
            actorId: (string) $user->id,
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        /** @var SubscriptionPayment $payment */
        $payment = $result['payment'];
        $checkout = $result['checkout'] ?? null;

        if (is_array($checkout)
            && strtoupper((string) ($checkout['gateway'] ?? '')) === 'RAZORPAY'
            && trim((string) ($checkout['order_id'] ?? '')) !== '') {
            $checkout['checkout_url'] = URL::temporarySignedRoute(
                'subscription.checkout.show',
                now()->addHours(2),
                ['paymentId' => (string) $payment->id]
            );
        }

        return ApiResponse::success([
            'payment' => $this->serializePayment($payment),
            'checkout' => $checkout,
            'fallback_used' => (bool) ($result['fallback_used'] ?? false),
            'idempotent_replay' => (bool) ($result['idempotent_replay'] ?? false),
            'subscription' => isset($result['subscription']) && $result['subscription'] instanceof BusinessSubscription
                ? $this->serializeSubscription($result['subscription'])
                : null,
        ], 'Subscription purchase initiated.', ($result['idempotent_replay'] ?? false) ? 200 : 201);
    }

    /**
     * Check payment status (and optionally trigger gateway reconciliation).
     */
    public function paymentStatus(Request $request, string $paymentId): JsonResponse
    {
        $businessId = $this->resolveAuthorizedBusinessId($request);

        $payment = SubscriptionPayment::query()
            ->where('id', $paymentId)
            ->where('business_id', $businessId)
            ->with(['attempts', 'events', 'subscription'])
            ->first();

        if (! $payment) {
            return ApiResponse::error('Subscription payment not found for this business.', 404, null, 'PAYMENT_NOT_FOUND');
        }

        if ($request->boolean('reconcile') && strtoupper((string) $payment->status) === SubscriptionPayment::STATUS_INITIATED) {
            $actorType = strtoupper((string) $request->user()->role) === 'STAFF'
                ? SubscriptionAuditLog::ACTOR_STAFF
                : SubscriptionAuditLog::ACTOR_OWNER;
            $reconcileResult = $this->orchestrator->reconcilePayment(
                businessId: $businessId,
                paymentId: $paymentId,
                actorType: $actorType,
                actorId: (string) $request->user()->id,
            );
            $payment = $reconcileResult['payment'];
            if (! ($reconcileResult['idempotent_replay'] ?? false) && $payment->subscription) {
                try {
                    app(SubscriptionNotificationService::class)->notifySubscriptionActivated(
                        $payment->subscription,
                        'Online payment verified'
                    );
                } catch (\Throwable) {
                }
            }
        }

        return ApiResponse::success([
            'payment' => $this->serializePayment($payment),
            'subscription' => $payment->subscription ? $this->serializeSubscription($payment->subscription) : null,
        ], 'Payment status retrieved.');
    }

    /**
     * Immediately switch to an eligible unused public entitlement, permanently terminating
     * the currently active public subscription without refund or carry-forward.
     */
    public function switchNow(Request $request): JsonResponse
    {
        $businessId = $this->resolveAuthorizedBusinessId($request, requireManagementAuthority: true);

        if ($request->boolean('offline')) {
            return ApiResponse::error('Offline subscription switching is prohibited.', 403, null, 'OFFLINE_SWITCH_PROHIBITED');
        }

        $validated = $request->validate([
            'target_subscription_id' => ['required', 'uuid'],
            'confirm' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validated['confirm'] !== true) {
            return ApiResponse::error(
                'Explicit confirmation (confirm=true) is required because switching permanently forfeits remaining validity on the active plan.',
                422,
                null,
                'SWITCH_CONFIRMATION_REQUIRED'
            );
        }

        $user = $request->user();
        $actorType = strtoupper((string) $user->role) === 'STAFF'
            ? SubscriptionAuditLog::ACTOR_STAFF
            : SubscriptionAuditLog::ACTOR_OWNER;
        $activated = $this->lifecycle->switchNow(
            businessId: $businessId,
            targetSubscriptionId: (string) $validated['target_subscription_id'],
            actorType: $actorType,
            actorId: (string) $user->id,
            reason: $validated['reason'] ?? 'Customer Switch Now',
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        try {
            app(SubscriptionNotificationService::class)->notifySubscriptionActivated(
                $activated,
                'Switched to queued plan'
            );
        } catch (\Throwable) {
        }

        return ApiResponse::success([
            'active_subscription' => $this->serializeSubscription($activated),
            'resolved_entitlements' => $this->entitlements->resolveForBusiness($businessId),
        ], 'Subscription switched successfully.');
    }

    /**
     * View current signed offline license metadata for the business (public metadata only).
     */
    public function licenseStatus(Request $request): JsonResponse
    {
        $businessId = $this->resolveAuthorizedBusinessId($request);
        $resolved = $this->entitlements->resolveForBusiness($businessId);

        $latestToken = BusinessLicenseToken::query()
            ->where('business_id', $businessId)
            ->orderByDesc('token_version')
            ->first();

        $publicKey = $latestToken
            ? LicenseSigningKey::query()->where('key_id', $latestToken->key_id)->first()
            : LicenseSigningKey::query()->where('status', LicenseSigningKey::STATUS_ACTIVE)->first();

        return ApiResponse::success([
            'business_id' => $businessId,
            'subscription_status' => $resolved['status'],
            'has_active_subscription' => $resolved['has_active_subscription'],
            'license' => $latestToken ? $this->serializeLicenseToken($latestToken, includeSignedPayload: false) : null,
            'verification_public_key' => $publicKey ? [
                'key_id' => $publicKey->key_id,
                'algorithm' => $publicKey->algorithm,
                'public_key_base64' => $publicKey->public_key_base64,
                'status' => $publicKey->status,
            ] : null,
        ], 'License status retrieved.');
    }

    /**
     * Perform online verification and issue/refresh the authoritative Ed25519 offline license.
     */
    public function verifyAndRenewLicense(Request $request): JsonResponse
    {
        $businessId = $this->resolveAuthorizedBusinessId($request);

        $validated = $request->validate([
            'canonical_payload' => ['nullable', 'string'],
            'signature_base64' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        if (! empty($validated['canonical_payload']) || ! empty($validated['signature_base64'])) {
            if (empty($validated['canonical_payload']) || empty($validated['signature_base64'])) {
                return ApiResponse::error(
                    'Both canonical_payload and signature_base64 are required when submitting a client license for verification.',
                    422,
                    null,
                    'INCOMPLETE_LICENSE_PROOF'
                );
            }
        }

        $user = $request->user();
        $actorType = strtoupper((string) $user->role) === 'STAFF'
            ? SubscriptionAuditLog::ACTOR_STAFF
            : SubscriptionAuditLog::ACTOR_OWNER;
        $token = $this->licenseService->verifyAndRefreshForBusiness(
            businessId: $businessId,
            actorType: $actorType,
            actorId: (string) $user->id,
            canonicalPayload: $validated['canonical_payload'] ?? null,
            signatureBase64: $validated['signature_base64'] ?? null,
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
        ], 'License verified and renewed successfully.');
    }

    private function resolveAuthorizedBusinessId(Request $request, bool $requireManagementAuthority = false): string
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            throw new SubscriptionException('Unauthenticated.', 'UNAUTHORIZED', 401);
        }

        $requestedBusinessId = $request->input('business_id')
            ?? $request->input('businessId')
            ?? $request->query('business_id')
            ?? $request->query('businessId')
            ?? $request->header('X-Business-Id');

        $businessId = is_string($requestedBusinessId) && trim($requestedBusinessId) !== ''
            ? trim($requestedBusinessId)
            : (string) ($user->defaultBusinessId() ?? '');

        if ($businessId === '') {
            throw new SubscriptionException('A valid business context is required.', 'BUSINESS_CONTEXT_REQUIRED', 422);
        }

        $businessExists = Business::query()
            ->where('id', $businessId)
            ->where('is_deleted', 0)
            ->exists();

        if (! $businessExists) {
            throw new SubscriptionException('Business not found.', 'BUSINESS_NOT_FOUND', 404);
        }

        if (! $user->canAccessBusiness($businessId)) {
            throw new SubscriptionException('Unauthorized access to this business.', 'FORBIDDEN', 403);
        }

        if ($requireManagementAuthority && ! $user->isAdmin()) {
            if (strtoupper((string) $user->role) === 'STAFF' && ! $this->staffHasSubscriptionAuthority($user)) {
                throw new SubscriptionException(
                    'Only the business owner or an authorized administrator may manage subscription purchases or switches.',
                    'FORBIDDEN',
                    403
                );
            }
        }

        return $businessId;
    }

    private function staffHasSubscriptionAuthority(User $user): bool
    {
        if (! Schema::hasTable('employees')) {
            return false;
        }

        $employees = DB::table('employees')->where('is_deleted', 0)->get(['payload']);
        foreach ($employees as $row) {
            $payload = json_decode((string) ($row->payload ?? ''), true);
            $fields = is_array($payload) ? ($payload['fields'] ?? $payload) : [];
            if ((string) ($fields['uid'] ?? '') !== (string) $user->id) {
                continue;
            }

            $perms = array_map('strtolower', (array) ($fields['permissionIds'] ?? []));

            return count(array_intersect($perms, ['subscription.manage', 'billing.manage', 'settings.edit'])) > 0;
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePublicPlan(Plan $plan): array
    {
        return [
            'id' => (int) $plan->id,
            'code' => $plan->code,
            'name' => $plan->name,
            'description' => $plan->description,
            'visibility' => $plan->visibility,
            'price_paise' => (int) $plan->price_paise,
            'currency' => $plan->currency,
            'duration_seconds' => (int) $plan->duration_seconds,
            'plan_version' => (int) $plan->plan_version,
            'is_active' => (bool) $plan->is_active,
            'features' => $plan->features->mapWithKeys(
                fn ($f): array => [(string) $f->feature_key => (bool) $f->is_enabled]
            )->all(),
            'limits' => $plan->limits->mapWithKeys(
                fn ($l): array => [(string) $l->limit_key => [
                    'value' => $l->limit_value !== null ? (int) $l->limit_value : null,
                    'period' => $l->limit_period,
                ]]
            )->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSubscription(BusinessSubscription $sub): array
    {
        return [
            'id' => (string) $sub->id,
            'business_id' => (string) $sub->business_id,
            'plan_id' => $sub->plan_id,
            'plan_code' => $sub->plan_code_snapshot,
            'plan_name' => $sub->plan_name_snapshot,
            'visibility' => $sub->plan_visibility_snapshot,
            'entitlement_mode' => $sub->entitlementMode(),
            'is_perpetual' => $sub->isPerpetualSnapshot(),
            'plan_version' => (int) $sub->plan_version_snapshot,
            'price_paise' => (int) $sub->price_paise_snapshot,
            'currency' => $sub->currency_snapshot,
            'duration_seconds' => (int) $sub->duration_seconds_snapshot,
            'status' => $sub->status,
            'queue_sequence' => (int) $sub->queue_sequence,
            'eligible_for_customer_switch' => $sub->isPublicSnapshot()
                && ! $sub->isPerpetualSnapshot()
                && strtoupper((string) $sub->status) === BusinessSubscription::STATUS_UNUSED,
            'purchased_at' => $sub->purchased_at?->toIso8601String(),
            'activated_at' => $sub->activated_at?->toIso8601String(),
            'starts_at' => $sub->starts_at?->toIso8601String(),
            'expires_at' => $sub->expires_at?->toIso8601String(),
            'terminated_at' => $sub->terminated_at?->toIso8601String(),
            'expired_at' => $sub->expired_at?->toIso8601String(),
            'paused_at' => $sub->paused_at?->toIso8601String(),
            'resumed_at' => $sub->resumed_at?->toIso8601String(),
            'cancelled_at' => $sub->cancelled_at?->toIso8601String(),
            'features' => $sub->relationLoaded('featureSnapshots')
                ? $sub->featureSnapshots->mapWithKeys(fn ($f): array => [(string) $f->feature_key => (bool) $f->is_enabled])->all()
                : [],
            'limits' => $sub->relationLoaded('limitSnapshots')
                ? $sub->limitSnapshots->mapWithKeys(fn ($l): array => [(string) $l->limit_key => [
                    'value' => $l->limit_value !== null ? (int) $l->limit_value : null,
                    'period' => $l->limit_period,
                ]])->all()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePayment(SubscriptionPayment $payment): array
    {
        return [
            'id' => (string) $payment->id,
            'business_id' => (string) $payment->business_id,
            'plan_id' => (int) $payment->plan_id,
            'business_subscription_id' => $payment->business_subscription_id,
            'payment_type' => $payment->payment_type,
            'amount_paise' => (int) $payment->amount_paise,
            'currency' => $payment->currency,
            'gateway_provider' => $payment->gateway_provider,
            'payment_reference' => $payment->payment_reference,
            'status' => $payment->status,
            'failure_reason' => $payment->failure_reason,
            'verified_at' => $payment->verified_at?->toIso8601String(),
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'refunded_at' => $payment->refunded_at?->toIso8601String(),
            'attempts' => $payment->relationLoaded('attempts')
                ? $payment->attempts->map(fn ($attempt): array => [
                    'id' => (string) $attempt->id,
                    'attempt_number' => (int) $attempt->attempt_number,
                    'gateway_provider' => $attempt->gateway_provider,
                    'attempt_status' => $attempt->attempt_status,
                    'external_order_id' => $attempt->external_order_id,
                    'failure_classification' => $attempt->failure_classification,
                    'error_code' => $attempt->error_code,
                    'error_message' => $attempt->error_message,
                    'is_ambiguous' => (bool) $attempt->is_ambiguous,
                    'reconciled_at' => $attempt->reconciled_at?->toIso8601String(),
                ])->values()->all()
                : [],
        ];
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
