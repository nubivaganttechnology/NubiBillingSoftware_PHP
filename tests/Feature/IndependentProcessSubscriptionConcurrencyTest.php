<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessLicenseToken;
use App\Models\BusinessSubscription;
use App\Models\LicenseSigningKey;
use App\Models\Plan;
use App\Models\SubscriptionAuditLog;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentEvent;
use App\Exceptions\SubscriptionException;
use App\Services\Subscription\Ed25519KeyManager;
use App\Services\Subscription\SubscriptionLifecycleService;
use App\Services\Subscription\SubscriptionLicenseService;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SubscriptionConcurrencyCoordinator;
use Tests\TestCase;

class IndependentProcessSubscriptionConcurrencyTest extends TestCase
{
    private const ALLOWLISTED_DATABASE = 'nubibill_phase62_isolated_testing';

    /** @var array<int, string> */
    private array $createdBusinessIds = [];

    /** @var array<int, int> */
    private array $createdPlanIds = [];

    /** @var array<int, string> */
    private array $createdSubscriptionIds = [];

    /** @var array<int, string> */
    private array $createdPaymentIds = [];

    /** @var array<int, string> */
    private array $createdTokenIds = [];

    private ?string $ephemeralSigningKeyId = null;

    public function createApplication()
    {
        $app = parent::createApplication();

        $password = '';
        $envPath = base_path('.env');
        if (is_file($envPath)) {
            foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $trimmed = trim($line);
                if (str_starts_with($trimmed, 'DB_PASSWORD=')) {
                    $password = trim(substr($trimmed, strlen('DB_PASSWORD=')), "\"'");
                    break;
                }
            }
        }

        $app['config']->set('database.default', 'mysql');
        $app['config']->set('database.connections.mysql.host', '127.0.0.1');
        $app['config']->set('database.connections.mysql.port', '3306');
        $app['config']->set('database.connections.mysql.username', 'root');
        $app['config']->set('database.connections.mysql.password', $password);
        $app['config']->set('database.connections.mysql.database', self::ALLOWLISTED_DATABASE);

        return $app;
    }

    protected function tearDown(): void
    {
        $this->cleanupExactFixtures();
        $this->assertNoExactFixtureResidue();

        parent::tearDown();
    }

    private function requireIsolatedMySql(): void
    {
        DB::purge('mysql');
        $connection = DB::reconnect('mysql');
        $row = $connection->selectOne(
            'SELECT DATABASE() AS database_name, @@port AS server_port',
        );

        $this->assertSame('mysql', $connection->getDriverName());
        $this->assertSame('127.0.0.1', (string) $connection->getConfig('host'));
        $this->assertSame('3306', (string) $connection->getConfig('port'));
        $this->assertSame(self::ALLOWLISTED_DATABASE, (string) $connection->getDatabaseName());
        $this->assertSame(self::ALLOWLISTED_DATABASE, strtolower((string) ($row->database_name ?? '')));
    }

    /**
     * @param  array{key_id: string, private_key_base64: string}  $key
     * @return array<string, string>
     */
    private function ephemeralSigningKeyWorkerEnvironment(array $key): array
    {
        return [
            'SUBSCRIPTION_ED25519_ACTIVE_KEY_ID' => $key['key_id'],
            'SUBSCRIPTION_ED25519_PRIVATE_KEY' => $key['private_key_base64'],
            'SUBSCRIPTION_ED25519_PRIVATE_KEYS' => '',
        ];
    }

    private function assertNoExactFixtureResidue(): void
    {
        $businessIds = array_values(array_unique($this->createdBusinessIds));
        if ($businessIds !== []) {
            foreach ([
                'businesses',
                'business_license_tokens',
                'business_subscriptions',
                'subscription_payments',
                'subscription_audit_logs',
                'business_feature_entitlements',
                'business_limit_overrides',
            ] as $table) {
                $this->assertSame(0, DB::table($table)->whereIn('business_id', $businessIds)->count(), $table);
            }
        }

        $planIds = array_values(array_unique($this->createdPlanIds));
        if ($planIds !== []) {
            $this->assertSame(0, DB::table('plans')->whereIn('id', $planIds)->count());
            $this->assertSame(0, DB::table('plan_features')->whereIn('plan_id', $planIds)->count());
            $this->assertSame(0, DB::table('plan_limits')->whereIn('plan_id', $planIds)->count());
        }

        $paymentIds = array_values(array_unique($this->createdPaymentIds));
        if ($paymentIds !== []) {
            $this->assertSame(0, DB::table('subscription_payments')->whereIn('id', $paymentIds)->count());
            $this->assertSame(0, DB::table('subscription_payment_attempts')
                ->whereIn('subscription_payment_id', $paymentIds)
                ->count());
            $this->assertSame(0, DB::table('subscription_payment_events')->whereIn('payment_id', $paymentIds)->count());
        }

        $subscriptionIds = array_values(array_unique($this->createdSubscriptionIds));
        if ($subscriptionIds !== []) {
            $this->assertSame(0, DB::table('business_subscriptions')->whereIn('id', $subscriptionIds)->count());
            $this->assertSame(0, DB::table('business_subscription_features')
                ->whereIn('business_subscription_id', $subscriptionIds)
                ->count());
            $this->assertSame(0, DB::table('business_subscription_limits')
                ->whereIn('business_subscription_id', $subscriptionIds)
                ->count());
            $this->assertSame(0, DB::table('subscription_audit_logs')
                ->whereIn('business_subscription_id', $subscriptionIds)
                ->count());
        }

        $tokenIds = array_values(array_unique($this->createdTokenIds));
        if ($tokenIds !== []) {
            $this->assertSame(0, DB::table('business_license_tokens')->whereIn('id', $tokenIds)->count());
        }

        if ($this->ephemeralSigningKeyId !== null) {
            $this->assertSame(0, DB::table('license_signing_keys')
                ->where('key_id', $this->ephemeralSigningKeyId)
                ->count());
            $this->assertSame(0, DB::table('audit_logs')
                ->where('module', 'license_signing_keys')
                ->where('record_id', $this->ephemeralSigningKeyId)
                ->count());
        }
    }

    /**
     * @return array{business: Business, plan: Plan, subscription: BusinessSubscription}
     */
    private function createPrivatePaymentFixture(string $suffix): array
    {
        $unique = substr(str_replace('-', '', (string) Str::uuid()), 0, 8);
        $businessId = 'c3-biz-'.$suffix.'-'.$unique;

        $business = Business::create([
            'id' => $businessId,
            'name' => 'C3 Private Replay '.$suffix,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'business_id' => $businessId,
        ]);
        $this->createdBusinessIds[] = $businessId;

        $plan = Plan::create([
            'code' => 'C3_'.$suffix.'_'.$unique,
            'name' => 'C3 Private '.$suffix,
            'visibility' => Plan::VISIBILITY_PRIVATE,
            'target_business_id' => $businessId,
            'price_paise' => 120000,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'requires_payment_verification' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $this->createdPlanIds[] = (int) $plan->id;

        $atUtc = CarbonImmutable::create(2026, 12, 10, 23, 0, 0, 'UTC');
        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $subscription = $purchases->assignPrivatePlan(
            businessId: $businessId,
            planId: (int) $plan->id,
            adminActorId: 'C6_CONCURRENT_FIXTURE',
            reason: 'Concurrent private payment fixture',
            idempotencyKey: 'assignment-'.$suffix.'-'.$unique,
            atUtc: $atUtc,
        );
        $this->createdSubscriptionIds[] = (string) $subscription->id;

        return [
            'business' => $business,
            'plan' => $plan,
            'subscription' => $subscription,
        ];
    }

    /**
     * @return array{key_id: string, private_key_base64: string}
     */
    private function setupEphemeralActiveSigningKey(): array
    {
        $activeCount = (int) LicenseSigningKey::query()
            ->where('status', LicenseSigningKey::STATUS_ACTIVE)
            ->count();

        if ($activeCount !== 0) {
            $this->fail('Refusing to alter or replace a pre-existing active signing key.');
        }

        $pair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($pair);
        $privateKey = sodium_crypto_sign_secretkey($pair);
        sodium_memzero($pair);

        $publicKeyBase64 = base64_encode($publicKey);
        $privateKeyBase64 = base64_encode($privateKey);
        $keyId = 'c3-concurrency-'.$this->getUniqueSuffix();
        sodium_memzero($privateKey);
        sodium_memzero($publicKey);

        /** @var Ed25519KeyManager $keyManager */
        $keyManager = app(Ed25519KeyManager::class);
        $registered = $keyManager->registerPublicKey(
            keyId: $keyId,
            publicKeyBase64: $publicKeyBase64,
            activate: true,
            atUtc: CarbonImmutable::now('UTC'),
            actorId: 'C6_CONCURRENT_FIXTURE',
            reason: 'Ephemeral independent-process concurrency fixture',
        );
        $this->ephemeralSigningKeyId = (string) $registered->key_id;

        config([
            'subscription.signing.active_key_id' => $keyId,
            'subscription.signing.active_private_key' => $privateKeyBase64,
            'subscription.signing.private_keys' => [$keyId => $privateKeyBase64],
        ]);

        $material = $keyManager->resolveActiveSigningMaterial();
        $this->assertSame($keyId, (string) $material['key']->key_id);

        return [
            'key_id' => $keyId,
            'private_key_base64' => $privateKeyBase64,
        ];
    }

    private function getUniqueSuffix(): string
    {
        return substr(str_replace('-', '', (string) Str::uuid()), 0, 10);
    }

    /**
     * @return array{business: Business, plan: Plan, subscription: BusinessSubscription, payment: SubscriptionPayment}
     */
    private function createActiveLicenseFixture(string $suffix): array
    {
        $unique = substr(str_replace('-', '', (string) Str::uuid()), 0, 8);
        $businessId = 'c3-license-biz-'.$suffix.'-'.$unique;

        $business = Business::create([
            'id' => $businessId,
            'name' => 'C3 License '.$suffix,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'business_id' => $businessId,
        ]);
        $this->createdBusinessIds[] = $businessId;

        $plan = Plan::create([
            'code' => 'C3LIC_'.$suffix.'_'.$unique,
            'name' => 'C3 License Plan '.$suffix,
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'target_business_id' => null,
            'price_paise' => 7900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'requires_payment_verification' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $this->createdPlanIds[] = (int) $plan->id;

        $atUtc = CarbonImmutable::create(2026, 12, 10, 23, 30, 0, 'UTC');
        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $purchase = $purchases->purchasePublicPlan(
            businessId: $businessId,
            planId: (int) $plan->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_LICENSE_FIXTURE',
            paymentReference: 'C3-LIC-'.$unique,
            gatewayProvider: SubscriptionPayment::GATEWAY_RAZORPAY,
            idempotencyKey: 'license-purchase-'.$suffix.'-'.$unique,
            atUtc: $atUtc,
        );

        $subscription = $purchase['subscription'];
        $payment = $purchase['payment'];
        $this->createdSubscriptionIds[] = (string) $subscription->id;
        $this->createdPaymentIds[] = (string) $payment->id;

        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $subscription->fresh()->status);
        $this->assertSame($businessId, $subscription->fresh()->active_business_id);

        return [
            'business' => $business,
            'plan' => $plan,
            'subscription' => $subscription,
            'payment' => $payment,
        ];
    }

    private function captureExactTokenIds(string $businessId): void
    {
        $ids = BusinessLicenseToken::query()
            ->where('business_id', $businessId)
            ->pluck('id')
            ->all();

        foreach ($ids as $id) {
            $this->createdTokenIds[] = (string) $id;
        }
        $this->createdTokenIds = array_values(array_unique($this->createdTokenIds));
    }

    public function test_refresh_racing_business_license_invalidation_leaves_a_serialized_state(): void
    {
        $this->requireIsolatedMySql();
        $ephemeralKey = $this->setupEphemeralActiveSigningKey();
        $fixture = $this->createActiveLicenseFixture('refresh-invalidate-race');
        $atUtc = '2026-12-10T23:33:00+00:00';

        /** @var SubscriptionLicenseService $licenses */
        $licenses = app(SubscriptionLicenseService::class);
        $initialToken = $licenses->issueForBusiness(
            businessId: (string) $fixture['business']->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_LICENSE_FIXTURE',
            idempotencyKey: 'c3-refresh-invalidate-initial-'.$fixture['subscription']->id,
            atUtc: CarbonImmutable::parse($atUtc)->subMinute(),
        );
        $this->createdTokenIds[] = (string) $initialToken->id;

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers([
                'operation' => 'license_verify_refresh',
                'worker_environment' => $this->ephemeralSigningKeyWorkerEnvironment($ephemeralKey),
                'worker_payloads' => [
                    [
                        'operation' => 'license_verify_refresh',
                        'business_id' => (string) $fixture['business']->id,
                        'actor_type' => 'OWNER',
                        'actor_id' => 'C6_CONCURRENT_REFRESH_WORKER',
                        'canonical_payload' => (string) $initialToken->signed_payload,
                        'signature_base64' => (string) $initialToken->signature_base64,
                        'at_utc' => $atUtc,
                    ],
                    [
                        'operation' => 'license_invalidate',
                        'business_id' => (string) $fixture['business']->id,
                        'actor_type' => 'SUPERUSER',
                        'actor_id' => 'C6_CONCURRENT_INVALIDATION_WORKER',
                        'reason' => 'Independent-process refresh/invalidation race',
                        'at_utc' => $atUtc,
                    ],
                ],
            ], 10, 15);

            $refreshWorker = array_values($run['workers'])[0];
            $invalidationWorker = array_values($run['workers'])[1];
            $refreshResult = $refreshWorker['final'];
            $invalidationResult = $invalidationWorker['final'];

            $this->assertNotSame($refreshResult['process_id'], $invalidationResult['process_id']);
            $this->assertNotSame($refreshResult['connection_id'], $invalidationResult['connection_id']);
            foreach ([$refreshWorker, $invalidationWorker] as $worker) {
                $this->assertSame(0, $worker['exit_code']);
                $this->assertFalse($worker['timed_out']);
                $this->assertSame('released', $worker['final']['readiness']);
                $this->assertSame(self::ALLOWLISTED_DATABASE, $worker['final']['target_database']);
                $this->assertSame('127.0.0.1', $worker['final']['effective_host']);
                $this->assertSame('3306', $worker['final']['effective_port']);
            }

            $this->assertSame('license_verify_refresh', $refreshResult['operation']);
            $this->assertSame('license_invalidate', $invalidationResult['operation']);
            $this->assertSame('success', $invalidationResult['status']);

            $this->captureExactTokenIds((string) $fixture['business']->id);
            $tokens = BusinessLicenseToken::query()
                ->where('business_id', $fixture['business']->id)
                ->orderBy('token_version')
                ->get();
            $this->assertSame(0, $tokens->where('lifecycle_state', BusinessLicenseToken::STATE_ACTIVE)->count());
            foreach ($tokens as $token) {
                $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $token->lifecycleState());
                $this->assertNotNull($token->revoked_at);
            }

            $invalidationAudits = SubscriptionAuditLog::query()
                ->where('business_id', $fixture['business']->id)
                ->where('event_type', 'LICENSE_TOKEN_VERSION_INVALIDATED')
                ->get();
            $auditTokenIds = $invalidationAudits
                ->map(fn (SubscriptionAuditLog $audit): string => (string) ($audit->new_state['license_id'] ?? ''))
                ->sort()
                ->values()
                ->all();
            $tokenIds = $tokens->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all();
            $this->assertSame($tokenIds, $auditTokenIds);
            foreach ($invalidationAudits as $audit) {
                $this->assertSame(
                    BusinessLicenseToken::STATE_INVALIDATED,
                    $audit->new_state['lifecycle_state'] ?? null,
                );
            }

            $issuedAuditCount = SubscriptionAuditLog::query()
                ->where('business_id', $fixture['business']->id)
                ->where('event_type', 'LICENSE_ISSUED')
                ->count();
            $supersededAuditCount = SubscriptionAuditLog::query()
                ->where('business_id', $fixture['business']->id)
                ->where('event_type', 'LICENSE_SUPERSEDED')
                ->count();

            if ($refreshResult['status'] === 'success') {
                $this->assertSame(2, (int) $invalidationResult['operation_result']['affected_token_count']);
                $this->assertSame(2, $tokens->count());
                $this->assertSame([1, 2], $tokens->pluck('token_version')->map(fn (int $version): int => $version)->all());
                $this->assertSame((string) $tokens[1]->id, (string) $tokens[0]->superseded_by_token_id);
                $this->assertNull($tokens[1]->superseded_by_token_id);
                $this->assertSame((string) $tokens[1]->id, $refreshResult['operation_result']['token_id']);
                $this->assertSame(2, $issuedAuditCount);
                $this->assertSame(1, $supersededAuditCount);
                $this->assertSame(2, $invalidationAudits->count());
                $serializedOrder = 'refresh_then_invalidation';
            } else {
                $this->assertSame('domain_error', $refreshResult['status']);
                $this->assertSame('LICENSE_REVOKED', $refreshResult['exception']['code']);
                $this->assertSame(403, $refreshResult['exception']['status_code']);
                $this->assertSame(1, (int) $invalidationResult['operation_result']['affected_token_count']);
                $this->assertCount(1, $tokens);
                $this->assertSame(1, (int) $tokens[0]->token_version);
                $this->assertNull($tokens[0]->superseded_by_token_id);
                $this->assertSame(1, $issuedAuditCount);
                $this->assertSame(0, $supersededAuditCount);
                $this->assertSame(1, $invalidationAudits->count());
                $serializedOrder = 'invalidation_then_refresh';
            }

            fwrite(STDOUT, sprintf(
                "refresh-invalidate business=%s key_id=%s order=%s refresh_status=%s invalidated=%d pids=%d,%d connection_ids=%d,%d token_versions=%s audit_counts={issued:%d,superseded:%d,invalidated:%d}\n",
                $fixture['business']->id,
                $ephemeralKey['key_id'],
                $serializedOrder,
                $refreshResult['status'],
                $invalidationResult['operation_result']['affected_token_count'],
                $refreshResult['process_id'],
                $invalidationResult['process_id'],
                $refreshResult['connection_id'],
                $invalidationResult['connection_id'],
                implode(',', $tokens->pluck('token_version')->all()),
                $issuedAuditCount,
                $supersededAuditCount,
                $invalidationAudits->count(),
            ));
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_repeated_business_license_invalidation_is_idempotent_across_processes(): void
    {
        $this->requireIsolatedMySql();
        $this->setupEphemeralActiveSigningKey();
        $fixture = $this->createActiveLicenseFixture('repeated-invalidation');
        $atUtc = CarbonImmutable::parse('2026-12-10T23:34:00+00:00');

        /** @var SubscriptionLicenseService $licenses */
        $licenses = app(SubscriptionLicenseService::class);
        $firstToken = $licenses->issueForBusiness(
            businessId: (string) $fixture['business']->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_LICENSE_FIXTURE',
            idempotencyKey: 'c3-repeated-invalidation-v1-'.$fixture['subscription']->id,
            atUtc: $atUtc->subMinutes(2),
        );
        $secondToken = $licenses->issueForBusiness(
            businessId: (string) $fixture['business']->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_LICENSE_FIXTURE',
            idempotencyKey: 'c3-repeated-invalidation-v2-'.$fixture['subscription']->id,
            atUtc: $atUtc->subMinute(),
        );
        $this->createdTokenIds[] = (string) $firstToken->id;
        $this->createdTokenIds[] = (string) $secondToken->id;

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $payload = [
                'business_id' => (string) $fixture['business']->id,
                'actor_type' => 'SUPERUSER',
                'actor_id' => 'C6_CONCURRENT_REPEAT_INVALIDATION_WORKER',
                'reason' => 'Repeated independent-process invalidation',
                'at_utc' => $atUtc->toIso8601String(),
            ];
            $run = $coordinator->startTwoWorkers([
                'operation' => 'license_invalidate',
                'worker_payloads' => [$payload, $payload],
            ], 10, 15);

            $workers = array_values($run['workers']);
            $firstWorker = $workers[0];
            $secondWorker = $workers[1];
            $this->assertNotSame($firstWorker['final']['process_id'], $secondWorker['final']['process_id']);
            $this->assertNotSame($firstWorker['final']['connection_id'], $secondWorker['final']['connection_id']);

            foreach ($workers as $worker) {
                $this->assertSame(0, $worker['exit_code']);
                $this->assertFalse($worker['timed_out']);
                $this->assertSame('success', $worker['final']['status']);
                $this->assertSame('license_invalidate', $worker['final']['operation']);
                $this->assertSame('released', $worker['final']['readiness']);
                $this->assertSame(self::ALLOWLISTED_DATABASE, $worker['final']['target_database']);
            }

            $affectedCounts = array_map(
                fn (array $worker): int => (int) $worker['final']['operation_result']['affected_token_count'],
                $workers,
            );
            sort($affectedCounts);
            $this->assertSame([0, 2], $affectedCounts);

            $this->captureExactTokenIds((string) $fixture['business']->id);
            $tokens = BusinessLicenseToken::query()
                ->where('business_id', $fixture['business']->id)
                ->orderBy('token_version')
                ->get();
            $this->assertSame([1, 2], $tokens->pluck('token_version')->map(fn (int $version): int => $version)->all());
            $this->assertSame(0, $tokens->where('lifecycle_state', BusinessLicenseToken::STATE_ACTIVE)->count());
            $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $tokens[0]->lifecycleState());
            $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $tokens[1]->lifecycleState());
            $this->assertSame((string) $tokens[1]->id, (string) $tokens[0]->superseded_by_token_id);
            $this->assertNull($tokens[1]->superseded_by_token_id);

            $invalidationAudits = SubscriptionAuditLog::query()
                ->where('business_id', $fixture['business']->id)
                ->where('event_type', 'LICENSE_TOKEN_VERSION_INVALIDATED')
                ->get();
            $auditTokenIds = $invalidationAudits
                ->map(fn (SubscriptionAuditLog $audit): string => (string) ($audit->new_state['license_id'] ?? ''))
                ->sort()
                ->values()
                ->all();
            $this->assertSame(
                $tokens->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all(),
                $auditTokenIds,
            );
            $this->assertSame(2, array_sum($affectedCounts));
            $this->assertSame(2, $invalidationAudits->count());
            $this->assertSame(
                1,
                SubscriptionAuditLog::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('event_type', 'LICENSE_SUPERSEDED')
                    ->count(),
            );

            fwrite(STDOUT, sprintf(
                "repeated-invalidation business=%s key_id=%s affected_counts=%d,%d pids=%d,%d connection_ids=%d,%d token_versions=%s invalidation_audits=%d\n",
                $fixture['business']->id,
                $this->ephemeralSigningKeyId,
                $affectedCounts[0],
                $affectedCounts[1],
                $firstWorker['final']['process_id'],
                $secondWorker['final']['process_id'],
                $firstWorker['final']['connection_id'],
                $secondWorker['final']['connection_id'],
                implode(',', $tokens->pluck('token_version')->all()),
                $invalidationAudits->count(),
            ));
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_refresh_after_completed_invalidation_rejects_the_invalidated_license_proof(): void
    {
        $this->requireIsolatedMySql();
        $ephemeralKey = $this->setupEphemeralActiveSigningKey();
        $fixture = $this->createActiveLicenseFixture('refresh-after-invalidation');
        $atUtc = CarbonImmutable::parse('2026-12-10T23:35:00+00:00');

        /** @var SubscriptionLicenseService $licenses */
        $licenses = app(SubscriptionLicenseService::class);
        $token = $licenses->issueForBusiness(
            businessId: (string) $fixture['business']->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_LICENSE_FIXTURE',
            idempotencyKey: 'c3-refresh-after-invalidation-'.$fixture['subscription']->id,
            atUtc: $atUtc->subMinute(),
        );
        $this->createdTokenIds[] = (string) $token->id;

        $affectedTokenCount = $licenses->invalidateBusinessLicenses(
            businessId: (string) $fixture['business']->id,
            actorType: 'SUPERUSER',
            actorId: 'C6_COMPLETED_INVALIDATION',
            reason: 'Completed invalidation before independent refresh',
            atUtc: $atUtc,
        );
        $this->assertSame(1, $affectedTokenCount);

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $payload = [
                'business_id' => (string) $fixture['business']->id,
                'actor_type' => 'OWNER',
                'actor_id' => 'C6_CONCURRENT_REFRESH_WORKER',
                'canonical_payload' => (string) $token->signed_payload,
                'signature_base64' => (string) $token->signature_base64,
                'at_utc' => $atUtc->toIso8601String(),
            ];
            $run = $coordinator->startTwoWorkers([
                'operation' => 'license_verify_refresh',
                'worker_environment' => $this->ephemeralSigningKeyWorkerEnvironment($ephemeralKey),
                'worker_payloads' => [$payload, $payload],
            ], 10, 15);

            $workers = array_values($run['workers']);
            $firstWorker = $workers[0];
            $secondWorker = $workers[1];
            $this->assertNotSame($firstWorker['final']['process_id'], $secondWorker['final']['process_id']);
            $this->assertNotSame($firstWorker['final']['connection_id'], $secondWorker['final']['connection_id']);

            foreach ($workers as $worker) {
                $this->assertSame(0, $worker['exit_code']);
                $this->assertFalse($worker['timed_out']);
                $this->assertSame('domain_error', $worker['final']['status']);
                $this->assertSame('license_verify_refresh', $worker['final']['operation']);
                $this->assertSame('LICENSE_REVOKED', $worker['final']['exception']['code']);
                $this->assertSame(403, $worker['final']['exception']['status_code']);
                $this->assertSame('released', $worker['final']['readiness']);
                $this->assertSame(self::ALLOWLISTED_DATABASE, $worker['final']['target_database']);
            }

            $this->captureExactTokenIds((string) $fixture['business']->id);
            $storedToken = BusinessLicenseToken::query()
                ->where('business_id', $fixture['business']->id)
                ->firstOrFail();
            $this->assertSame(1, BusinessLicenseToken::query()
                ->where('business_id', $fixture['business']->id)
                ->count());
            $this->assertSame(1, (int) $storedToken->token_version);
            $this->assertSame(BusinessLicenseToken::STATE_INVALIDATED, $storedToken->lifecycleState());
            $this->assertNotNull($storedToken->revoked_at);
            $this->assertSame(0, BusinessLicenseToken::query()
                ->where('business_id', $fixture['business']->id)
                ->where('lifecycle_state', BusinessLicenseToken::STATE_ACTIVE)
                ->count());
            $this->assertSame(1, SubscriptionAuditLog::query()
                ->where('business_id', $fixture['business']->id)
                ->where('event_type', 'LICENSE_TOKEN_VERSION_INVALIDATED')
                ->count());
            $this->assertSame(1, SubscriptionAuditLog::query()
                ->where('business_id', $fixture['business']->id)
                ->where('event_type', 'LICENSE_ISSUED')
                ->count());
            $this->assertSame(0, SubscriptionAuditLog::query()
                ->where('business_id', $fixture['business']->id)
                ->where('event_type', 'LICENSE_SUPERSEDED')
                ->count());

            fwrite(STDOUT, sprintf(
                "refresh-after-invalidation business=%s key_id=%s domain_error=%s status_code=%d pids=%d,%d connection_ids=%d,%d token_version=%d lifecycle=%s invalidation_audits=1\n",
                $fixture['business']->id,
                $ephemeralKey['key_id'],
                $firstWorker['final']['exception']['code'],
                $firstWorker['final']['exception']['status_code'],
                $firstWorker['final']['process_id'],
                $secondWorker['final']['process_id'],
                $firstWorker['final']['connection_id'],
                $secondWorker['final']['connection_id'],
                $storedToken->token_version,
                $storedToken->lifecycleState(),
            ));
        } finally {
            $coordinator->cleanup();
        }
    }

    /**
     * @return array{business: Business, expired: BusinessSubscription, queued: BusinessSubscription}
     */
    private function createExpiredPublicQueueFixture(string $suffix): array
    {
        $unique = substr(str_replace('-', '', (string) Str::uuid()), 0, 8);
        $businessId = 'c3-expiry-biz-'.$suffix.'-'.$unique;
        $business = Business::create([
            'id' => $businessId,
            'name' => 'C3 Expiry '.$suffix,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'business_id' => $businessId,
        ]);
        $this->createdBusinessIds[] = $businessId;

        $expiredPlan = Plan::create([
            'code' => 'C3EXP_'.$suffix.'_A_'.$unique,
            'name' => 'C3 Expired '.$suffix,
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 7900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        $queuedPlan = Plan::create([
            'code' => 'C3EXP_'.$suffix.'_B_'.$unique,
            'name' => 'C3 Queued '.$suffix,
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 9900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        $this->createdPlanIds[] = (int) $expiredPlan->id;
        $this->createdPlanIds[] = (int) $queuedPlan->id;

        $t0 = CarbonImmutable::create(2026, 10, 1, 0, 0, 0, 'UTC');
        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $expiredPurchase = $purchases->purchasePublicPlan(
            businessId: $businessId,
            planId: (int) $expiredPlan->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_EXPIRY_FIXTURE',
            paymentReference: 'C3-EXP-OWNER-'.$unique,
            gatewayProvider: SubscriptionPayment::GATEWAY_RAZORPAY,
            idempotencyKey: 'c3-expiry-owner-'.$unique,
            atUtc: $t0,
        );
        $expired = $expiredPurchase['subscription'];
        $queuedPurchase = $purchases->purchasePublicPlan(
            businessId: $businessId,
            planId: (int) $queuedPlan->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_EXPIRY_FIXTURE',
            paymentReference: 'C3-EXP-QUEUE-'.$unique,
            gatewayProvider: SubscriptionPayment::GATEWAY_RAZORPAY,
            idempotencyKey: 'c3-expiry-queue-'.$unique,
            atUtc: $t0,
        );
        $queued = $queuedPurchase['subscription'];

        $this->createdSubscriptionIds[] = (string) $expired->id;
        $this->createdSubscriptionIds[] = (string) $queued->id;
        $this->createdPaymentIds[] = (string) $expiredPurchase['payment']->id;
        $this->createdPaymentIds[] = (string) $queuedPurchase['payment']->id;

        $expiryAt = $t0->addDays(30);
        $expired->expires_at = $expiryAt;
        $expired->save();

        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $expired->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_UNUSED, $queued->fresh()->status);

        return [
            'business' => $business,
            'expired' => $expired,
            'queued' => $queued,
        ];
    }

    /**
     * @return array{business: Business, expired: BusinessSubscription}
     */
    private function createExpiredPublicNoQueueFixture(string $suffix): array
    {
        $unique = substr(str_replace('-', '', (string) Str::uuid()), 0, 8);
        $businessId = 'c3-expiry-empty-biz-'.$suffix.'-'.$unique;
        $business = Business::create([
            'id' => $businessId,
            'name' => 'C3 Expiry No Queue '.$suffix,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'business_id' => $businessId,
        ]);
        $this->createdBusinessIds[] = $businessId;

        $plan = Plan::create([
            'code' => 'C3EXPNO_'.$suffix.'_'.$unique,
            'name' => 'C3 Expired Empty '.$suffix,
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 7900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        $this->createdPlanIds[] = (int) $plan->id;

        $t0 = CarbonImmutable::create(2026, 10, 10, 0, 0, 0, 'UTC');
        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $expiredPurchase = $purchases->purchasePublicPlan(
            businessId: $businessId,
            planId: (int) $plan->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_EXPIRY_FIXTURE',
            paymentReference: 'C3-EXP-NONE-'.$unique,
            gatewayProvider: SubscriptionPayment::GATEWAY_RAZORPAY,
            idempotencyKey: 'c3-expiry-none-'.$unique,
            atUtc: $t0,
        );
        $expired = $expiredPurchase['subscription'];
        $this->createdSubscriptionIds[] = (string) $expired->id;
        $this->createdPaymentIds[] = (string) $expiredPurchase['payment']->id;

        $expired->expires_at = $t0->addDays(30);
        $expired->save();

        return [
            'business' => $business,
            'expired' => $expired,
        ];
    }

    /**
     * @return array{business: Business, privateA: BusinessSubscription, privateB: BusinessSubscription, ownedA: BusinessSubscription, ownedB: BusinessSubscription, nullOwned: BusinessSubscription}
     */
    private function createPrivateExpiryOwnershipFixture(string $suffix): array
    {
        $unique = substr(str_replace('-', '', (string) Str::uuid()), 0, 8);
        $businessId = 'c3-private-expiry-biz-'.$suffix.'-'.$unique;
        $business = Business::create([
            'id' => $businessId,
            'name' => 'C3 Private Expiry '.$suffix,
            'status' => 'ACTIVE',
            'is_deleted' => false,
            'business_id' => $businessId,
        ]);
        $this->createdBusinessIds[] = $businessId;

        $t0 = CarbonImmutable::create(2026, 10, 15, 0, 0, 0, 'UTC');
        $privatePlanA = Plan::create([
            'code' => 'C3PRA_'.$suffix.'_'.$unique,
            'name' => 'C3 Private A '.$suffix,
            'visibility' => Plan::VISIBILITY_PRIVATE,
            'target_business_id' => $businessId,
            'price_paise' => 120000,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        $privatePlanB = Plan::create([
            'code' => 'C3PRB_'.$suffix.'_'.$unique,
            'name' => 'C3 Private B '.$suffix,
            'visibility' => Plan::VISIBILITY_PRIVATE,
            'target_business_id' => $businessId,
            'price_paise' => 130000,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        $publicPlan = Plan::create([
            'code' => 'C3PRPUB_'.$suffix.'_'.$unique,
            'name' => 'C3 Paused Public '.$suffix,
            'visibility' => Plan::VISIBILITY_PUBLIC,
            'price_paise' => 7900,
            'currency' => 'INR',
            'duration_seconds' => 2592000,
            'plan_version' => 1,
            'is_active' => true,
        ]);
        $this->createdPlanIds[] = (int) $privatePlanA->id;
        $this->createdPlanIds[] = (int) $privatePlanB->id;
        $this->createdPlanIds[] = (int) $publicPlan->id;

        /** @var SubscriptionPurchaseService $purchases */
        $purchases = app(SubscriptionPurchaseService::class);
        $privateA = $purchases->assignPrivatePlan(
            businessId: $businessId,
            planId: (int) $privatePlanA->id,
            adminActorId: 'C6_CONCURRENT_EXPIRY_FIXTURE',
            reason: 'Concurrent private ownership fixture A',
            idempotencyKey: 'c3-private-a-'.$unique,
            atUtc: $t0,
        );
        $privateB = $purchases->assignPrivatePlan(
            businessId: $businessId,
            planId: (int) $privatePlanB->id,
            adminActorId: 'C6_CONCURRENT_EXPIRY_FIXTURE',
            reason: 'Concurrent private ownership fixture B',
            idempotencyKey: 'c3-private-b-'.$unique,
            atUtc: $t0,
        );

        $privateA->status = BusinessSubscription::STATUS_ACTIVE;
        $privateA->starts_at = $t0;
        $privateA->expires_at = $t0->addDays(30);
        $privateA->syncActiveSlot();
        $privateA->save();

        $ownedAPurchase = $purchases->purchasePublicPlan(
            businessId: $businessId,
            planId: (int) $publicPlan->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_EXPIRY_FIXTURE',
            paymentReference: 'C3-OWNED-A-'.$unique,
            gatewayProvider: SubscriptionPayment::GATEWAY_RAZORPAY,
            idempotencyKey: 'c3-owned-a-'.$unique,
            atUtc: $t0,
        );
        $ownedA = $ownedAPurchase['subscription'];
        $ownedBPurchase = $purchases->purchasePublicPlan(
            businessId: $businessId,
            planId: (int) $publicPlan->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_EXPIRY_FIXTURE',
            paymentReference: 'C3-OWNED-B-'.$unique,
            gatewayProvider: SubscriptionPayment::GATEWAY_RAZORPAY,
            idempotencyKey: 'c3-owned-b-'.$unique,
            atUtc: $t0,
        );
        $ownedB = $ownedBPurchase['subscription'];
        $nullOwnedPurchase = $purchases->purchasePublicPlan(
            businessId: $businessId,
            planId: (int) $publicPlan->id,
            actorType: 'OWNER',
            actorId: 'C6_CONCURRENT_EXPIRY_FIXTURE',
            paymentReference: 'C3-OWNED-NULL-'.$unique,
            gatewayProvider: SubscriptionPayment::GATEWAY_RAZORPAY,
            idempotencyKey: 'c3-owned-null-'.$unique,
            atUtc: $t0,
        );
        $nullOwned = $nullOwnedPurchase['subscription'];

        $ownedA->status = BusinessSubscription::STATUS_PAUSED;
        $ownedA->active_business_id = null;
        $ownedA->paused_by_subscription_id = (string) $privateA->id;
        $ownedA->save();
        $ownedB->status = BusinessSubscription::STATUS_PAUSED;
        $ownedB->active_business_id = null;
        $ownedB->paused_by_subscription_id = (string) $privateB->id;
        $ownedB->save();
        $nullOwned->status = BusinessSubscription::STATUS_PAUSED;
        $nullOwned->active_business_id = null;
        $nullOwned->paused_by_subscription_id = null;
        $nullOwned->save();

        foreach ([$privateA, $privateB, $ownedA, $ownedB, $nullOwned] as $subscription) {
            $this->createdSubscriptionIds[] = (string) $subscription->id;
        }
        foreach ([$ownedAPurchase, $ownedBPurchase, $nullOwnedPurchase] as $purchase) {
            $this->createdPaymentIds[] = (string) $purchase['payment']->id;
        }

        $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $privateA->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $ownedA->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $ownedB->fresh()->status);
        $this->assertSame(BusinessSubscription::STATUS_PAUSED, $nullOwned->fresh()->status);

        return [
            'business' => $business,
            'privateA' => $privateA,
            'privateB' => $privateB,
            'ownedA' => $ownedA,
            'ownedB' => $ownedB,
            'nullOwned' => $nullOwned,
        ];
    }

    private function captureExactPaymentIds(string $businessId, string $paymentReference): void
    {
        $ids = SubscriptionPayment::query()
            ->where('business_id', $businessId)
            ->where('gateway_provider', SubscriptionPayment::GATEWAY_SUPERUSER_MANUAL)
            ->where('payment_reference', $paymentReference)
            ->pluck('id')
            ->all();

        foreach ($ids as $id) {
            $this->createdPaymentIds[] = (string) $id;
        }
        $this->createdPaymentIds = array_values(array_unique($this->createdPaymentIds));
    }

    private function cleanupExactFixtures(): void
    {
        $tokenIds = array_values(array_unique($this->createdTokenIds));
        $businessIds = array_values(array_unique($this->createdBusinessIds));
        if ($businessIds !== []) {
            $tokenIds = array_values(array_unique(array_merge(
                $tokenIds,
                DB::table('business_license_tokens')
                    ->whereIn('business_id', $businessIds)
                    ->pluck('id')
                    ->map(fn ($id): string => (string) $id)
                    ->all(),
            )));
        }
        if ($tokenIds !== []) {
            DB::table('business_license_tokens')->whereIn('id', $tokenIds)->delete();
        }

        $paymentIds = array_values(array_unique($this->createdPaymentIds));
        if ($businessIds !== []) {
            $paymentIds = array_values(array_unique(array_merge(
                $paymentIds,
                DB::table('subscription_payments')
                    ->whereIn('business_id', $businessIds)
                    ->pluck('id')
                    ->map(fn ($id): string => (string) $id)
                    ->all(),
            )));
        }
        if ($paymentIds !== []) {
            DB::table('subscription_payment_attempts')->whereIn('subscription_payment_id', $paymentIds)->delete();
            DB::table('subscription_payment_events')->whereIn('payment_id', $paymentIds)->delete();
            DB::table('subscription_payments')->whereIn('id', $paymentIds)->delete();
        }

        $subscriptionIds = array_values(array_unique($this->createdSubscriptionIds));
        if ($businessIds !== []) {
            $subscriptionIds = array_values(array_unique(array_merge(
                $subscriptionIds,
                DB::table('business_subscriptions')
                    ->whereIn('business_id', $businessIds)
                    ->pluck('id')
                    ->map(fn ($id): string => (string) $id)
                    ->all(),
            )));
        }
        if ($subscriptionIds !== []) {
            DB::table('subscription_audit_logs')->whereIn('business_subscription_id', $subscriptionIds)->delete();
            DB::table('business_subscription_features')->whereIn('business_subscription_id', $subscriptionIds)->delete();
            DB::table('business_subscription_limits')->whereIn('business_subscription_id', $subscriptionIds)->delete();
            DB::table('business_subscriptions')->whereIn('id', $subscriptionIds)->update([
                'paused_by_subscription_id' => null,
                'terminated_by_subscription_id' => null,
                'active_business_id' => null,
            ]);
            DB::table('business_subscriptions')->whereIn('id', $subscriptionIds)->delete();
        }

        $planIds = array_values(array_unique($this->createdPlanIds));
        if ($planIds !== []) {
            DB::table('plan_features')->whereIn('plan_id', $planIds)->delete();
            DB::table('plan_limits')->whereIn('plan_id', $planIds)->delete();
            DB::table('plans')->whereIn('id', $planIds)->delete();
        }

        if ($businessIds !== []) {
            DB::table('subscription_audit_logs')->whereIn('business_id', $businessIds)->delete();
            DB::table('business_feature_entitlements')->whereIn('business_id', $businessIds)->delete();
            DB::table('business_limit_overrides')->whereIn('business_id', $businessIds)->delete();
            DB::table('businesses')->whereIn('id', $businessIds)->delete();
        }

        if ($this->ephemeralSigningKeyId !== null) {
            DB::table('audit_logs')
                ->where('module', 'license_signing_keys')
                ->where('record_id', $this->ephemeralSigningKeyId)
                ->delete();
            DB::table('license_signing_keys')
                ->where('key_id', $this->ephemeralSigningKeyId)
                ->delete();

            $this->assertSame(
                0,
                (int) LicenseSigningKey::query()
                    ->where('key_id', $this->ephemeralSigningKeyId)
                    ->count(),
            );
            config([
                'subscription.signing.active_key_id' => null,
                'subscription.signing.active_private_key' => null,
                'subscription.signing.private_keys' => null,
            ]);
        }
    }

    public function test_same_key_and_reference_has_one_verified_payment_and_activation(): void
    {
        $this->requireIsolatedMySql();

        $fixture = $this->createPrivatePaymentFixture('same-key');
        $paymentReference = 'C3-SAME-KEY-'.$fixture['subscription']->id;
        $idempotencyKey = 'c3-same-key-'.$fixture['subscription']->id;
        $atUtc = '2026-12-10T23:00:00+00:00';

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers([
                'operation' => 'private_manual_payment_verify',
                'worker_payloads' => [
                    [
                        'business_id' => $fixture['business']->id,
                        'plan_id' => (int) $fixture['plan']->id,
                        'private_subscription_id' => (string) $fixture['subscription']->id,
                        'payment_reference' => $paymentReference,
                        'idempotency_key' => $idempotencyKey,
                        'reason' => 'Concurrent same-key replay',
                        'at_utc' => $atUtc,
                    ],
                    [
                        'business_id' => $fixture['business']->id,
                        'plan_id' => (int) $fixture['plan']->id,
                        'private_subscription_id' => (string) $fixture['subscription']->id,
                        'payment_reference' => $paymentReference,
                        'idempotency_key' => $idempotencyKey,
                        'reason' => 'Concurrent same-key replay',
                        'at_utc' => $atUtc,
                    ],
                ],
            ], 10, 15);

            $first = array_values($run['workers'])[0];
            $second = array_values($run['workers'])[1];

            $this->assertNotSame($first['final']['process_id'], $second['final']['process_id']);
            $this->assertNotSame($first['final']['connection_id'], $second['final']['connection_id']);
            $this->assertSame(0, $first['exit_code']);
            $this->assertSame(0, $second['exit_code']);
            $this->assertSame('success', $first['final']['status']);
            $this->assertSame('success', $second['final']['status']);
            $this->assertSame(
                $first['final']['operation_result']['payment_id'],
                $second['final']['operation_result']['payment_id'],
            );
            $this->assertSame(
                (string) $fixture['subscription']->id,
                $first['final']['operation_result']['subscription_id'],
            );

            $this->captureExactPaymentIds($fixture['business']->id, $paymentReference);

            $this->assertSame(
                1,
                SubscriptionPayment::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('gateway_provider', SubscriptionPayment::GATEWAY_SUPERUSER_MANUAL)
                    ->where('payment_reference', $paymentReference)
                    ->count(),
            );
            $this->assertSame(
                1,
                SubscriptionPaymentEvent::query()
                    ->whereIn('payment_id', $this->createdPaymentIds)
                    ->where('to_status', SubscriptionPayment::STATUS_VERIFIED)
                    ->count(),
            );
            $this->assertSame(
                1,
                BusinessSubscription::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('status', BusinessSubscription::STATUS_ACTIVE)
                    ->count(),
            );
            $this->assertSame(
                1,
                SubscriptionAuditLog::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('business_subscription_id', $fixture['subscription']->id)
                    ->where('event_type', 'PRIVATE_SUBSCRIPTION_ACTIVATED')
                    ->count(),
            );

            fwrite(STDOUT, sprintf(
                "same-key pids=%d,%d connection_ids=%d,%d\n",
                $first['final']['process_id'],
                $second['final']['process_id'],
                $first['final']['connection_id'],
                $second['final']['connection_id'],
            ));
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_same_reference_with_different_keys_has_one_success_and_duplicate_error(): void
    {
        $this->requireIsolatedMySql();

        $fixture = $this->createPrivatePaymentFixture('different-key');
        $paymentReference = 'C3-DIFF-KEY-'.$fixture['subscription']->id;
        $atUtc = '2026-12-10T23:05:00+00:00';

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers([
                'operation' => 'private_manual_payment_verify',
                'worker_payloads' => [
                    [
                        'business_id' => $fixture['business']->id,
                        'plan_id' => (int) $fixture['plan']->id,
                        'private_subscription_id' => (string) $fixture['subscription']->id,
                        'payment_reference' => $paymentReference,
                        'idempotency_key' => 'c3-different-key-a-'.$fixture['subscription']->id,
                        'reason' => 'Concurrent different-key attempt A',
                        'at_utc' => $atUtc,
                    ],
                    [
                        'business_id' => $fixture['business']->id,
                        'plan_id' => (int) $fixture['plan']->id,
                        'private_subscription_id' => (string) $fixture['subscription']->id,
                        'payment_reference' => $paymentReference,
                        'idempotency_key' => 'c3-different-key-b-'.$fixture['subscription']->id,
                        'reason' => 'Concurrent different-key attempt B',
                        'at_utc' => $atUtc,
                    ],
                ],
            ], 10, 15);

            $first = array_values($run['workers'])[0];
            $second = array_values($run['workers'])[1];

            $this->assertNotSame($first['final']['process_id'], $second['final']['process_id']);
            $this->assertNotSame($first['final']['connection_id'], $second['final']['connection_id']);
            $this->assertSame(0, $first['exit_code']);
            $this->assertSame(0, $second['exit_code']);

            $successWorkers = array_values(array_filter(
                [$first, $second],
                fn (array $worker): bool => ($worker['final']['status'] ?? null) === 'success',
            ));
            $domainErrors = array_values(array_filter(
                [$first, $second],
                fn (array $worker): bool => ($worker['final']['status'] ?? null) === 'domain_error',
            ));

            $this->assertCount(1, $successWorkers);
            $this->assertCount(1, $domainErrors);
            $this->assertSame(
                'DUPLICATE_PRIVATE_PAYMENT_REFERENCE',
                $domainErrors[0]['final']['exception']['code'],
            );
            $this->assertSame(
                409,
                $domainErrors[0]['final']['exception']['status_code'],
            );

            $this->captureExactPaymentIds($fixture['business']->id, $paymentReference);

            $this->assertSame(
                1,
                SubscriptionPayment::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('gateway_provider', SubscriptionPayment::GATEWAY_SUPERUSER_MANUAL)
                    ->where('payment_reference', $paymentReference)
                    ->where('status', SubscriptionPayment::STATUS_VERIFIED)
                    ->count(),
            );
            $this->assertSame(
                1,
                SubscriptionPaymentEvent::query()
                    ->whereIn('payment_id', $this->createdPaymentIds)
                    ->where('to_status', SubscriptionPayment::STATUS_VERIFIED)
                    ->count(),
            );
            $this->assertSame(
                1,
                BusinessSubscription::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('status', BusinessSubscription::STATUS_ACTIVE)
                    ->count(),
            );
            $this->assertSame(
                1,
                SubscriptionAuditLog::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('business_subscription_id', $fixture['subscription']->id)
                    ->where('event_type', 'PRIVATE_SUBSCRIPTION_ACTIVATED')
                    ->count(),
            );

            fwrite(STDOUT, sprintf(
                "different-key pids=%d,%d connection_ids=%d,%d\n",
                $first['final']['process_id'],
                $second['final']['process_id'],
                $first['final']['connection_id'],
                $second['final']['connection_id'],
            ));
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_same_business_same_license_idempotency_key_creates_one_token(): void
    {
        $this->requireIsolatedMySql();
        $ephemeralKey = $this->setupEphemeralActiveSigningKey();

        $fixture = $this->createActiveLicenseFixture('same-license-key');
        $idempotencyKey = 'c3-license-same-'.$fixture['subscription']->id;
        $atUtc = '2026-12-10T23:31:00+00:00';

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers([
                'operation' => 'license_issue',
                'worker_environment' => [
                    'SUBSCRIPTION_ED25519_ACTIVE_KEY_ID' => $ephemeralKey['key_id'],
                    'SUBSCRIPTION_ED25519_PRIVATE_KEY' => $ephemeralKey['private_key_base64'],
                    'SUBSCRIPTION_ED25519_PRIVATE_KEYS' => json_encode([
                        $ephemeralKey['key_id'] => $ephemeralKey['private_key_base64'],
                    ], JSON_THROW_ON_ERROR),
                ],
                'worker_payloads' => [
                    [
                        'business_id' => $fixture['business']->id,
                        'idempotency_key' => $idempotencyKey,
                        'at_utc' => $atUtc,
                    ],
                    [
                        'business_id' => $fixture['business']->id,
                        'idempotency_key' => $idempotencyKey,
                        'at_utc' => $atUtc,
                    ],
                ],
            ], 10, 15);

            $first = array_values($run['workers'])[0];
            $second = array_values($run['workers'])[1];

            $this->assertNotSame($first['final']['process_id'], $second['final']['process_id']);
            $this->assertNotSame($first['final']['connection_id'], $second['final']['connection_id']);
            $this->assertSame(0, $first['exit_code']);
            $this->assertSame(0, $second['exit_code']);
            $this->assertSame('success', $first['final']['status']);
            $this->assertSame('success', $second['final']['status']);
            $this->assertSame(
                $first['final']['operation_result']['token_id'],
                $second['final']['operation_result']['token_id'],
            );

            $this->captureExactTokenIds($fixture['business']->id);

            $this->assertSame(
                1,
                BusinessLicenseToken::query()
                    ->where('business_id', $fixture['business']->id)
                    ->count(),
            );
            $this->assertSame(
                1,
                BusinessLicenseToken::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('lifecycle_state', BusinessLicenseToken::STATE_ACTIVE)
                    ->count(),
            );
            $this->assertSame(
                1,
                BusinessLicenseToken::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->count(),
            );
            $token = BusinessLicenseToken::query()
                ->where('business_id', $fixture['business']->id)
                ->firstOrFail();
            $this->assertSame(1, (int) $token->token_version);
            $this->assertSame(BusinessLicenseToken::STATE_ACTIVE, $token->lifecycleState());
            $this->assertNull($token->superseded_by_token_id);

            $this->assertSame(
                1,
                SubscriptionAuditLog::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('event_type', 'LICENSE_ISSUED')
                    ->count(),
            );
            $this->assertSame(
                0,
                SubscriptionAuditLog::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('event_type', 'LICENSE_SUPERSEDED')
                    ->count(),
            );

            fwrite(STDOUT, sprintf(
                "license-same-key pids=%d,%d connection_ids=%d,%d token_id=%s version=%d\n",
                $first['final']['process_id'],
                $second['final']['process_id'],
                $first['final']['connection_id'],
                $second['final']['connection_id'],
                $token->id,
                $token->token_version,
            ));
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_different_license_idempotency_keys_create_one_active_supersession_chain(): void
    {
        $this->requireIsolatedMySql();
        $ephemeralKey = $this->setupEphemeralActiveSigningKey();

        $fixture = $this->createActiveLicenseFixture('different-license-key');
        $atUtc = '2026-12-10T23:32:00+00:00';

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers([
                'operation' => 'license_issue',
                'worker_environment' => [
                    'SUBSCRIPTION_ED25519_ACTIVE_KEY_ID' => $ephemeralKey['key_id'],
                    'SUBSCRIPTION_ED25519_PRIVATE_KEY' => $ephemeralKey['private_key_base64'],
                    'SUBSCRIPTION_ED25519_PRIVATE_KEYS' => json_encode([
                        $ephemeralKey['key_id'] => $ephemeralKey['private_key_base64'],
                    ], JSON_THROW_ON_ERROR),
                ],
                'worker_payloads' => [
                    [
                        'business_id' => $fixture['business']->id,
                        'idempotency_key' => 'c3-license-different-a-'.$fixture['subscription']->id,
                        'at_utc' => $atUtc,
                    ],
                    [
                        'business_id' => $fixture['business']->id,
                        'idempotency_key' => 'c3-license-different-b-'.$fixture['subscription']->id,
                        'at_utc' => $atUtc,
                    ],
                ],
            ], 10, 15);

            $first = array_values($run['workers'])[0];
            $second = array_values($run['workers'])[1];

            $this->assertNotSame($first['final']['process_id'], $second['final']['process_id']);
            $this->assertNotSame($first['final']['connection_id'], $second['final']['connection_id']);
            $this->assertSame(0, $first['exit_code']);
            $this->assertSame(0, $second['exit_code']);
            $this->assertSame('success', $first['final']['status']);
            $this->assertSame('success', $second['final']['status']);

            $this->captureExactTokenIds($fixture['business']->id);

            $tokens = BusinessLicenseToken::query()
                ->where('business_id', $fixture['business']->id)
                ->orderBy('token_version')
                ->get();

            $this->assertCount(2, $tokens);
            $this->assertSame(
                [1, 2],
                $tokens->pluck('token_version')->map(fn (int $version): int => $version)->all(),
            );

            $active = $tokens->firstWhere('lifecycle_state', BusinessLicenseToken::STATE_ACTIVE);
            $superseded = $tokens->firstWhere('lifecycle_state', BusinessLicenseToken::STATE_SUPERSEDED);

            $this->assertNotNull($active);
            $this->assertNotNull($superseded);
            $this->assertSame(1, (int) $superseded->token_version);
            $this->assertSame(2, (int) $active->token_version);
            $this->assertSame((string) $active->id, (string) $superseded->superseded_by_token_id);
            $this->assertNull($active->superseded_by_token_id);

            $this->assertSame(
                1,
                BusinessLicenseToken::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('lifecycle_state', BusinessLicenseToken::STATE_ACTIVE)
                    ->count(),
            );
            $this->assertSame(
                1,
                BusinessLicenseToken::query()
                    ->where('business_id', $fixture['business']->id)
                    ->where('lifecycle_state', BusinessLicenseToken::STATE_SUPERSEDED)
                    ->count(),
            );

            $issuedAudits = SubscriptionAuditLog::query()
                ->where('business_id', $fixture['business']->id)
                ->where('event_type', 'LICENSE_ISSUED')
                ->get();
            $supersededAudits = SubscriptionAuditLog::query()
                ->where('business_id', $fixture['business']->id)
                ->where('event_type', 'LICENSE_SUPERSEDED')
                ->get();

            $this->assertCount(2, $issuedAudits);
            $this->assertCount(1, $supersededAudits);
            $supersededAudit = $supersededAudits->first();
            $this->assertSame(
                (string) $active->id,
                (string) ($supersededAudit->new_state['replacement_license_id'] ?? ''),
            );
            $this->assertSame(
                (string) $active->id,
                (string) ($supersededAudit->previous_state['superseded_by_token_id'] ?? ''),
            );

            fwrite(STDOUT, sprintf(
                "license-different-key pids=%d,%d connection_ids=%d,%d active_id=%s active_version=%d superseded_id=%s superseded_version=%d\n",
                $first['final']['process_id'],
                $second['final']['process_id'],
                $first['final']['connection_id'],
                $second['final']['connection_id'],
                $active->id,
                $active->token_version,
                $superseded->id,
                $superseded->token_version,
            ));
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_concurrent_public_expiry_activates_one_queued_entitlement_once(): void
    {
        $this->requireIsolatedMySql();
        $fixture = $this->createExpiredPublicQueueFixture('expiry-queue');
        $atUtc = CarbonImmutable::instance($fixture['expired']->expires_at)->utc();
        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers([
                'operation' => 'natural_expiry',
                'worker_payloads' => [
                    ['business_id' => $fixture['business']->id, 'at_utc' => $atUtc->toIso8601String()],
                    ['business_id' => $fixture['business']->id, 'at_utc' => $atUtc->toIso8601String()],
                ],
            ], 10, 15);

            $first = array_values($run['workers'])[0];
            $second = array_values($run['workers'])[1];
            $this->assertNotSame($first['final']['process_id'], $second['final']['process_id']);
            $this->assertNotSame($first['final']['connection_id'], $second['final']['connection_id']);
            $this->assertSame(0, $first['exit_code']);
            $this->assertSame(0, $second['exit_code']);
            $this->assertSame('success', $first['final']['status']);
            $this->assertSame('success', $second['final']['status']);
            $this->assertSame((string) $fixture['queued']->id, (string) $first['final']['operation_result']['subscription_id']);
            $this->assertSame((string) $fixture['queued']->id, (string) $second['final']['operation_result']['subscription_id']);

            $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $fixture['expired']->fresh()->status);
            $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $fixture['queued']->fresh()->status);
            $this->assertSame(1, BusinessSubscription::query()->where('business_id', $fixture['business']->id)->where('status', BusinessSubscription::STATUS_ACTIVE)->count());
            $this->assertSame(1, SubscriptionAuditLog::query()->where('business_id', $fixture['business']->id)->where('event_type', 'SUBSCRIPTION_EXPIRED')->count());
            $this->assertSame(1, SubscriptionAuditLog::query()->where('business_id', $fixture['business']->id)->where('event_type', 'SUBSCRIPTION_AUTO_ACTIVATED_ON_EXPIRY')->count());
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_concurrent_public_expiry_without_queue_leaves_no_active_subscription(): void
    {
        $this->requireIsolatedMySql();
        $fixture = $this->createExpiredPublicNoQueueFixture('expiry-empty');
        $atUtc = CarbonImmutable::instance($fixture['expired']->expires_at)->utc();
        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers([
                'operation' => 'natural_expiry',
                'worker_payloads' => [
                    ['business_id' => $fixture['business']->id, 'at_utc' => $atUtc->toIso8601String()],
                    ['business_id' => $fixture['business']->id, 'at_utc' => $atUtc->toIso8601String()],
                ],
            ], 10, 15);

            $first = array_values($run['workers'])[0];
            $second = array_values($run['workers'])[1];
            $this->assertNotSame($first['final']['process_id'], $second['final']['process_id']);
            $this->assertNotSame($first['final']['connection_id'], $second['final']['connection_id']);
            $this->assertSame(0, $first['exit_code']);
            $this->assertSame(0, $second['exit_code']);
            $this->assertSame('success', $first['final']['status']);
            $this->assertSame('success', $second['final']['status']);
            $this->assertNull($first['final']['operation_result']['subscription_id']);
            $this->assertNull($second['final']['operation_result']['subscription_id']);

            $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $fixture['expired']->fresh()->status);
            $this->assertSame(0, BusinessSubscription::query()->where('business_id', $fixture['business']->id)->where('status', BusinessSubscription::STATUS_ACTIVE)->count());
            $this->assertSame(1, SubscriptionAuditLog::query()->where('business_id', $fixture['business']->id)->where('event_type', 'SUBSCRIPTION_EXPIRED')->count());
            $this->assertSame(0, SubscriptionAuditLog::query()->where('business_id', $fixture['business']->id)->where('event_type', 'SUBSCRIPTION_AUTO_ACTIVATED_ON_EXPIRY')->count());
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_concurrent_private_expiry_resumes_only_matching_public_owner(): void
    {
        $this->requireIsolatedMySql();
        $fixture = $this->createPrivateExpiryOwnershipFixture('private-owner');
        $atUtc = CarbonImmutable::instance($fixture['privateA']->expires_at)->utc();
        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers([
                'operation' => 'natural_expiry',
                'worker_payloads' => [
                    ['business_id' => $fixture['business']->id, 'at_utc' => $atUtc->toIso8601String()],
                    ['business_id' => $fixture['business']->id, 'at_utc' => $atUtc->toIso8601String()],
                ],
            ], 10, 15);

            $first = array_values($run['workers'])[0];
            $second = array_values($run['workers'])[1];
            $this->assertNotSame($first['final']['process_id'], $second['final']['process_id']);
            $this->assertNotSame($first['final']['connection_id'], $second['final']['connection_id']);
            $this->assertSame(0, $first['exit_code']);
            $this->assertSame(0, $second['exit_code']);
            $this->assertSame('success', $first['final']['status']);
            $this->assertSame('success', $second['final']['status']);
            $this->assertSame((string) $fixture['ownedA']->id, (string) $first['final']['operation_result']['subscription_id']);
            $this->assertSame((string) $fixture['ownedA']->id, (string) $second['final']['operation_result']['subscription_id']);

            $this->assertSame(BusinessSubscription::STATUS_EXPIRED, $fixture['privateA']->fresh()->status);
            $this->assertSame(BusinessSubscription::STATUS_ACTIVE, $fixture['ownedA']->fresh()->status);
            $this->assertSame(BusinessSubscription::STATUS_PAUSED, $fixture['ownedB']->fresh()->status);
            $this->assertSame(BusinessSubscription::STATUS_PAUSED, $fixture['nullOwned']->fresh()->status);
            $this->assertNull($fixture['ownedA']->fresh()->paused_by_subscription_id);
            $this->assertSame(1, SubscriptionAuditLog::query()->where('business_id', $fixture['business']->id)->where('event_type', 'PUBLIC_QUEUE_ITEM_RESUMED')->count());
            $this->assertSame(1, SubscriptionAuditLog::query()->where('business_id', $fixture['business']->id)->where('event_type', 'SUBSCRIPTION_AUTO_ACTIVATED_ON_EXPIRY')->count());
        } finally {
            $coordinator->cleanup();
        }
    }

}
