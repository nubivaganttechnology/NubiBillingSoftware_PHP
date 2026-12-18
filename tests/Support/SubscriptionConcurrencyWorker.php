<?php

declare(strict_types=1);

use App\Exceptions\SubscriptionException;
use App\Services\Subscription\SubscriptionLifecycleService;
use App\Services\Subscription\SubscriptionLicenseService;
use App\Services\Subscription\SubscriptionPurchaseService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

const ALLOWLISTED_DATABASE = 'nubibill_phase62_isolated_testing';
const ALLOWLISTED_HOST = '127.0.0.1';
const ALLOWLISTED_PORT = '3306';

/**
 * @return array<string, mixed>
 */
function emitWorkerJson(array $payload): void
{
    fwrite(STDOUT, json_encode($payload, JSON_UNESCAPED_SLASHES).PHP_EOL);
}

/**
 * @return array<string, mixed>
 */
function decodeWorkerRequest(): array
{
    $raw = stream_get_contents(STDIN);
    $decoded = json_decode($raw, true);

    if (! is_array($decoded)) {
        throw new RuntimeException('Worker request must be valid JSON.');
    }

    return $decoded;
}

function readDatabasePassword(string $baseDir): string
{
    $envPath = $baseDir.DIRECTORY_SEPARATOR.'.env';
    if (! is_file($envPath)) {
        return '';
    }

    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $trimmed = trim($line);
        if (str_starts_with($trimmed, 'DB_PASSWORD=')) {
            return trim(substr($trimmed, strlen('DB_PASSWORD=')), "\"'");
        }
    }

    return '';
}

$baseDir = dirname(__DIR__, 2);
$pid = getmypid();
$workerId = 'unknown';

try {
    $request = decodeWorkerRequest();
    $workerId = is_string($request['worker_id'] ?? null) ? trim((string) $request['worker_id']) : '';
    $targetDatabase = is_string($request['target_database'] ?? null)
        ? strtolower(trim((string) $request['target_database']))
        : '';

    if ($workerId === '') {
        throw new RuntimeException('Worker ID is required.');
    }

    if ($targetDatabase !== ALLOWLISTED_DATABASE) {
        emitWorkerJson([
            'protocol_version' => 1,
            'worker_id' => $workerId,
            'status' => 'rejected',
            'readiness' => 'not_started',
            'process_id' => $pid,
            'exit_code' => 78,
            'operation_result' => null,
            'exception' => [
                'code' => 'UNSAFE_DATABASE_TARGET',
                'message' => 'Database target is not allowlisted.',
                'class' => RuntimeException::class,
            ],
        ]);
        exit(78);
    }

    $operation = is_string($request['operation'] ?? null)
        ? trim((string) $request['operation'])
        : '';
    if (! in_array($operation, [
        'infrastructure_self_test',
        'infrastructure_wait_for_timeout',
        'private_manual_payment_verify',
        'license_issue',
        'license_verify_refresh',
        'license_invalidate',
        'natural_expiry',
    ], true)) {
        throw new RuntimeException('Worker operation is not registered.');
    }

    require $baseDir.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';

    $app = require $baseDir.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
    /** @var Kernel $kernel */
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();

    $password = readDatabasePassword($baseDir);
    $app['config']->set('database.default', 'mysql');
    $app['config']->set('database.connections.mysql.host', ALLOWLISTED_HOST);
    $app['config']->set('database.connections.mysql.port', ALLOWLISTED_PORT);
    $app['config']->set('database.connections.mysql.username', 'root');
    $app['config']->set('database.connections.mysql.password', $password);
    $app['config']->set('database.connections.mysql.database', ALLOWLISTED_DATABASE);

    $testKeyId = getenv('SUBSCRIPTION_ED25519_ACTIVE_KEY_ID');
    $testPrivateKey = getenv('SUBSCRIPTION_ED25519_PRIVATE_KEY');
    $testPrivateKeys = getenv('SUBSCRIPTION_ED25519_PRIVATE_KEYS');
    if (is_string($testKeyId) && $testKeyId !== ''
        && is_string($testPrivateKey) && $testPrivateKey !== '') {
        $app['config']->set('subscription.signing.active_key_id', $testKeyId);
        $app['config']->set('subscription.signing.active_private_key', $testPrivateKey);
        if (is_string($testPrivateKeys) && $testPrivateKeys !== '') {
            $app['config']->set('subscription.signing.private_keys', $testPrivateKeys);
        } else {
            $app['config']->set('subscription.signing.private_keys', [$testKeyId => $testPrivateKey]);
        }
    }

    DB::purge('mysql');
    $pdo = DB::reconnect('mysql')->getPdo();

    $config = DB::connection('mysql')->getConfig();
    if (DB::connection('mysql')->getDriverName() !== 'mysql') {
        throw new RuntimeException('Effective Laravel database driver is not mysql.');
    }
    if (strtolower((string) (DB::connection('mysql')->getDatabaseName())) !== ALLOWLISTED_DATABASE) {
        throw new RuntimeException('Effective Laravel database name is not allowlisted.');
    }
    if ((string) ($config['host'] ?? '') !== ALLOWLISTED_HOST) {
        throw new RuntimeException('Effective Laravel database host is unsafe.');
    }
    if ((string) ($config['port'] ?? '') !== ALLOWLISTED_PORT) {
        throw new RuntimeException('Effective Laravel database port is unsafe.');
    }

    $serverIdentity = DB::selectOne(
        'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name, @@hostname AS server_hostname, @@port AS server_port',
    );
    if (strtolower((string) ($serverIdentity->database_name ?? '')) !== ALLOWLISTED_DATABASE) {
        throw new RuntimeException('Fresh PDO connection resolved to an unsafe database.');
    }
    if ((string) ($serverIdentity->server_port ?? '') !== ALLOWLISTED_PORT) {
        throw new RuntimeException('Fresh PDO connection resolved to an unsafe port.');
    }

    $startBarrier = is_string($request['start_barrier'] ?? null)
        ? (string) $request['start_barrier']
        : '';
    $readyFile = is_string($request['ready_file'] ?? null)
        ? (string) $request['ready_file']
        : '';

    if ($startBarrier === '' || $readyFile === '') {
        throw new RuntimeException('Start barrier and ready file are required.');
    }

    $readiness = [
        'protocol_version' => 1,
        'worker_id' => $workerId,
        'status' => 'ready',
        'readiness' => 'ready',
        'process_id' => $pid,
        'target_database' => ALLOWLISTED_DATABASE,
        'effective_host' => ALLOWLISTED_HOST,
        'effective_port' => ALLOWLISTED_PORT,
        'connection_id' => (int) $serverIdentity->connection_id,
        'server_hostname' => (string) $serverIdentity->server_hostname,
        'server_port' => (int) $serverIdentity->server_port,
        'pdo_object_id' => spl_object_id($pdo),
    ];

    $readyTemp = $readyFile.'.tmp';
    file_put_contents($readyTemp, json_encode($readiness, JSON_UNESCAPED_SLASHES));
    rename($readyTemp, $readyFile);
    emitWorkerJson($readiness);

    $deadline = microtime(true) + 10;
    while (! is_file($startBarrier)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for the coordinator start barrier.');
        }
        usleep(20_000);
    }

    if ($operation === 'infrastructure_wait_for_timeout') {
        usleep(60_000_000);
    }

    if ($operation === 'private_manual_payment_verify') {
        $businessId = is_string($request['business_id'] ?? null) ? trim((string) $request['business_id']) : '';
        $planId = filter_var($request['plan_id'] ?? null, FILTER_VALIDATE_INT);
        $privateSubscriptionId = is_string($request['private_subscription_id'] ?? null)
            ? trim((string) $request['private_subscription_id'])
            : '';
        $paymentReference = is_string($request['payment_reference'] ?? null)
            ? trim((string) $request['payment_reference'])
            : '';
        $idempotencyKey = is_string($request['idempotency_key'] ?? null)
            ? trim((string) $request['idempotency_key'])
            : '';
        $reason = is_string($request['reason'] ?? null)
            ? trim((string) $request['reason'])
            : '';

        if ($businessId === '' || $planId === false || $privateSubscriptionId === '' || $paymentReference === '' || $idempotencyKey === '' || $reason === '') {
            throw new RuntimeException('Private manual payment worker request is incomplete.');
        }

        try {
            /** @var SubscriptionPurchaseService $purchases */
            $purchases = app(SubscriptionPurchaseService::class);
            $result = $purchases->verifyAndActivatePrivatePlan(
                businessId: $businessId,
                planId: (int) $planId,
                adminActorId: 'C6_CONCURRENT_WORKER',
                paymentReference: $paymentReference,
                privateSubscriptionId: $privateSubscriptionId,
                reason: $reason,
                idempotencyKey: $idempotencyKey,
                atUtc: isset($request['at_utc']) && is_string($request['at_utc'])
                    ? CarbonImmutable::parse((string) $request['at_utc'])->utc()
                    : null,
            );

            $finalIdentity = DB::selectOne(
                'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name',
            );

            emitWorkerJson([
                'protocol_version' => 1,
                'worker_id' => $workerId,
                'status' => 'success',
                'readiness' => 'released',
                'process_id' => $pid,
                'exit_code' => 0,
                'target_database' => ALLOWLISTED_DATABASE,
                'effective_host' => ALLOWLISTED_HOST,
                'effective_port' => ALLOWLISTED_PORT,
                'connection_id' => (int) $finalIdentity->connection_id,
                'server_hostname' => (string) $serverIdentity->server_hostname,
                'server_port' => (int) $serverIdentity->server_port,
                'operation_result' => [
                    'operation' => $operation,
                    'payment_id' => (string) $result['payment']->id,
                    'payment_status' => (string) $result['payment']->status,
                    'subscription_id' => (string) $result['subscription']->id,
                    'subscription_status' => (string) $result['subscription']->status,
                ],
                'exception' => null,
            ]);
            exit(0);
        } catch (SubscriptionException $exception) {
            $finalIdentity = DB::selectOne(
                'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name',
            );

            emitWorkerJson([
                'protocol_version' => 1,
                'worker_id' => $workerId,
                'status' => 'domain_error',
                'readiness' => 'released',
                'process_id' => $pid,
                'exit_code' => 0,
                'target_database' => ALLOWLISTED_DATABASE,
                'effective_host' => ALLOWLISTED_HOST,
                'effective_port' => ALLOWLISTED_PORT,
                'connection_id' => (int) $finalIdentity->connection_id,
                'server_hostname' => (string) $serverIdentity->server_hostname,
                'server_port' => (int) $serverIdentity->server_port,
                'operation_result' => null,
                'exception' => [
                    'code' => $exception->errorCode,
                    'status_code' => $exception->statusCode,
                    'message' => $exception->getMessage(),
                    'class' => $exception::class,
                ],
            ]);
            exit(0);
        }
    }

    if ($operation === 'natural_expiry') {
        $businessId = is_string($request['business_id'] ?? null) ? trim((string) $request['business_id']) : '';
        $atUtc = isset($request['at_utc']) && is_string($request['at_utc'])
            ? CarbonImmutable::parse((string) $request['at_utc'])->utc()
            : null;

        if ($businessId === '' || $atUtc === null) {
            throw new RuntimeException('Natural expiry worker request is incomplete.');
        }

        try {
            /** @var SubscriptionLifecycleService $lifecycle */
            $lifecycle = app(SubscriptionLifecycleService::class);
            $result = $lifecycle->processNaturalExpiry($businessId, $atUtc);
            $finalIdentity = DB::selectOne(
                'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name',
            );

            emitWorkerJson([
                'protocol_version' => 1,
                'worker_id' => $workerId,
                'status' => 'success',
                'readiness' => 'released',
                'process_id' => $pid,
                'exit_code' => 0,
                'target_database' => ALLOWLISTED_DATABASE,
                'effective_host' => ALLOWLISTED_HOST,
                'effective_port' => ALLOWLISTED_PORT,
                'connection_id' => (int) $finalIdentity->connection_id,
                'server_hostname' => (string) $serverIdentity->server_hostname,
                'server_port' => (int) $serverIdentity->server_port,
                'operation_result' => [
                    'operation' => $operation,
                    'subscription_id' => $result !== null ? (string) $result->id : null,
                    'subscription_status' => $result !== null ? (string) $result->status : null,
                ],
                'exception' => null,
            ]);
            exit(0);
        } catch (SubscriptionException $exception) {
            $finalIdentity = DB::selectOne(
                'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name',
            );

            emitWorkerJson([
                'protocol_version' => 1,
                'worker_id' => $workerId,
                'status' => 'domain_error',
                'readiness' => 'released',
                'process_id' => $pid,
                'exit_code' => 0,
                'target_database' => ALLOWLISTED_DATABASE,
                'effective_host' => ALLOWLISTED_HOST,
                'effective_port' => ALLOWLISTED_PORT,
                'connection_id' => (int) $finalIdentity->connection_id,
                'server_hostname' => (string) $serverIdentity->server_hostname,
                'server_port' => (int) $serverIdentity->server_port,
                'operation_result' => null,
                'exception' => [
                    'code' => $exception->errorCode,
                    'status_code' => $exception->statusCode,
                    'message' => $exception->getMessage(),
                    'class' => $exception::class,
                ],
            ]);
            exit(0);
        }
    }

    if ($operation === 'license_issue') {
        $businessId = is_string($request['business_id'] ?? null) ? trim((string) $request['business_id']) : '';
        $idempotencyKey = is_string($request['idempotency_key'] ?? null)
            ? trim((string) $request['idempotency_key'])
            : '';
        $atUtc = isset($request['at_utc']) && is_string($request['at_utc'])
            ? CarbonImmutable::parse((string) $request['at_utc'])->utc()
            : null;

        if ($businessId === '') {
            throw new RuntimeException('License issuance worker request requires a business ID.');
        }

        try {
            /** @var SubscriptionLicenseService $licenses */
            $licenses = app(SubscriptionLicenseService::class);
            $token = $licenses->issueForBusiness(
                businessId: $businessId,
                actorType: 'SUPERUSER',
                actorId: 'C6_CONCURRENT_LICENSE_WORKER',
                idempotencyKey: $idempotencyKey !== '' ? $idempotencyKey : null,
                atUtc: $atUtc,
            );

            $finalIdentity = DB::selectOne(
                'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name',
            );

            emitWorkerJson([
                'protocol_version' => 1,
                'worker_id' => $workerId,
                'status' => 'success',
                'readiness' => 'released',
                'process_id' => $pid,
                'exit_code' => 0,
                'target_database' => ALLOWLISTED_DATABASE,
                'effective_host' => ALLOWLISTED_HOST,
                'effective_port' => ALLOWLISTED_PORT,
                'connection_id' => (int) $finalIdentity->connection_id,
                'server_hostname' => (string) $serverIdentity->server_hostname,
                'server_port' => (int) $serverIdentity->server_port,
                'operation_result' => [
                    'operation' => $operation,
                    'token_id' => (string) $token->id,
                    'token_version' => (int) $token->token_version,
                    'lifecycle_state' => (string) $token->lifecycleState(),
                    'subscription_id' => (string) $token->business_subscription_id,
                    'idempotency_key' => $token->idempotency_key,
                ],
                'exception' => null,
            ]);
            exit(0);
        } catch (SubscriptionException $exception) {
            $finalIdentity = DB::selectOne(
                'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name',
            );

            emitWorkerJson([
                'protocol_version' => 1,
                'worker_id' => $workerId,
                'status' => 'domain_error',
                'readiness' => 'released',
                'process_id' => $pid,
                'exit_code' => 0,
                'target_database' => ALLOWLISTED_DATABASE,
                'effective_host' => ALLOWLISTED_HOST,
                'effective_port' => ALLOWLISTED_PORT,
                'connection_id' => (int) $finalIdentity->connection_id,
                'server_hostname' => (string) $serverIdentity->server_hostname,
                'server_port' => (int) $serverIdentity->server_port,
                'operation_result' => null,
                'exception' => [
                    'code' => $exception->errorCode,
                    'status_code' => $exception->statusCode,
                    'message' => $exception->getMessage(),
                    'class' => $exception::class,
                ],
            ]);
            exit(0);
        }
    }

    if (in_array($operation, ['license_verify_refresh', 'license_invalidate'], true)) {
        $businessId = is_string($request['business_id'] ?? null) ? trim((string) $request['business_id']) : '';
        $actorType = is_string($request['actor_type'] ?? null) ? trim((string) $request['actor_type']) : '';
        $actorId = is_string($request['actor_id'] ?? null) ? trim((string) $request['actor_id']) : '';
        $atUtc = isset($request['at_utc']) && is_string($request['at_utc'])
            ? CarbonImmutable::parse((string) $request['at_utc'])->utc()
            : null;

        if ($businessId === '' || $actorType === '' || $actorId === '' || $atUtc === null) {
            throw new RuntimeException('License worker request is incomplete.');
        }

        if ($operation === 'license_verify_refresh') {
            $canonicalPayload = is_string($request['canonical_payload'] ?? null)
                ? (string) $request['canonical_payload']
                : '';
            $signatureBase64 = is_string($request['signature_base64'] ?? null)
                ? (string) $request['signature_base64']
                : '';

            if ($canonicalPayload === '' || $signatureBase64 === '') {
                throw new RuntimeException('License refresh worker request requires a signed proof.');
            }
        } else {
            $reason = is_string($request['reason'] ?? null) ? trim((string) $request['reason']) : '';
            if ($reason === '') {
                throw new RuntimeException('License invalidation worker request requires a reason.');
            }
        }

        try {
            /** @var SubscriptionLicenseService $licenses */
            $licenses = app(SubscriptionLicenseService::class);
            if ($operation === 'license_verify_refresh') {
                $token = $licenses->verifyAndRefreshForBusiness(
                    businessId: $businessId,
                    actorType: $actorType,
                    actorId: $actorId,
                    canonicalPayload: $canonicalPayload,
                    signatureBase64: $signatureBase64,
                    idempotencyKey: is_string($request['idempotency_key'] ?? null)
                        ? trim((string) $request['idempotency_key'])
                        : null,
                    atUtc: $atUtc,
                );
                $operationResult = [
                    'operation' => $operation,
                    'token_id' => (string) $token->id,
                    'token_version' => (int) $token->token_version,
                    'lifecycle_state' => $token->lifecycleState(),
                    'subscription_id' => (string) $token->business_subscription_id,
                ];
            } else {
                $affectedTokenCount = $licenses->invalidateBusinessLicenses(
                    businessId: $businessId,
                    actorType: $actorType,
                    actorId: $actorId,
                    reason: $reason,
                    atUtc: $atUtc,
                );
                $operationResult = [
                    'operation' => $operation,
                    'affected_token_count' => $affectedTokenCount,
                ];
            }

            $status = 'success';
            $exceptionResult = null;
        } catch (SubscriptionException $exception) {
            $operationResult = null;
            $status = 'domain_error';
            $exceptionResult = [
                'code' => $exception->errorCode,
                'status_code' => $exception->statusCode,
                'message' => $exception->getMessage(),
                'class' => $exception::class,
            ];
        }

        $finalIdentity = DB::selectOne(
            'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name',
        );

        emitWorkerJson([
            'protocol_version' => 1,
            'worker_id' => $workerId,
            'operation' => $operation,
            'status' => $status,
            'readiness' => 'released',
            'process_id' => $pid,
            'exit_code' => 0,
            'target_database' => ALLOWLISTED_DATABASE,
            'effective_host' => ALLOWLISTED_HOST,
            'effective_port' => ALLOWLISTED_PORT,
            'connection_id' => (int) $finalIdentity->connection_id,
            'server_hostname' => (string) $serverIdentity->server_hostname,
            'server_port' => (int) $serverIdentity->server_port,
            'operation_result' => $operationResult,
            'exception' => $exceptionResult,
        ]);
        exit(0);
    }

    $finalIdentity = DB::selectOne(
        'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name',
    );

    emitWorkerJson([
        'protocol_version' => 1,
        'worker_id' => $workerId,
        'status' => 'success',
        'readiness' => 'released',
        'process_id' => $pid,
        'exit_code' => 0,
        'target_database' => ALLOWLISTED_DATABASE,
        'effective_host' => ALLOWLISTED_HOST,
        'effective_port' => ALLOWLISTED_PORT,
        'connection_id' => (int) $finalIdentity->connection_id,
        'server_hostname' => (string) $serverIdentity->server_hostname,
        'server_port' => (int) $serverIdentity->server_port,
        'pdo_object_id' => spl_object_id($pdo),
        'operation_result' => [
            'operation' => $operation,
            'database_name' => (string) $finalIdentity->database_name,
            'connection_id' => (int) $finalIdentity->connection_id,
        ],
        'exception' => null,
    ]);

    exit(0);
} catch (Throwable $exception) {
    emitWorkerJson([
        'protocol_version' => 1,
        'worker_id' => $workerId,
        'status' => 'error',
        'readiness' => 'failed',
        'process_id' => $pid,
        'exit_code' => 1,
        'operation_result' => null,
        'exception' => [
            'code' => $exception->getCode(),
            'message' => $exception->getMessage(),
            'class' => $exception::class,
        ],
    ]);
    exit(1);
}
