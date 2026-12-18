<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Throwable;

class SubscriptionConcurrencyCoordinator
{
    public const ALLOWLISTED_DATABASE = 'nubibill_phase62_isolated_testing';
    public const ALLOWLISTED_HOST = '127.0.0.1';
    public const ALLOWLISTED_PORT = '3306';

    private string $baseDir;

    private string $workerScript;

    private string $tempDir;

    /** @var array<string, callable(): void> */
    private array $cleanupCallbacks = [];

    /** @var array<string, resource> */
    private array $processes = [];

    /** @var array<string, array<string, resource>> */
    private array $pipes = [];

    public function __construct(?string $baseDir = null)
    {
        $this->baseDir = $baseDir ?? dirname(__DIR__, 2);
        $this->workerScript = $this->baseDir.DIRECTORY_SEPARATOR.'tests'.
            DIRECTORY_SEPARATOR.'Support'.DIRECTORY_SEPARATOR.'SubscriptionConcurrencyWorker.php';

        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.
            'nubibill-concurrency-'.bin2hex(random_bytes(8));

        if (! mkdir($this->tempDir, 0700, true) && ! is_dir($this->tempDir)) {
            throw new RuntimeException('Unable to create the concurrency test temporary directory.');
        }
    }

    public function registerCleanupCallback(string $name, callable $callback): void
    {
        $this->cleanupCallbacks[$name] = $callback;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function startTwoWorkers(
        array $options = [],
        int $readyTimeoutSeconds = 10,
        int $completionTimeoutSeconds = 10,
    ): array {
        $workerIds = [
            'worker-a-'.bin2hex(random_bytes(4)),
            'worker-b-'.bin2hex(random_bytes(4)),
        ];

        $targetDatabase = (string) ($options['target_database'] ?? self::ALLOWLISTED_DATABASE);
        $operation = (string) ($options['operation'] ?? 'infrastructure_self_test');
        $workerPayloads = is_array($options['worker_payloads'] ?? null)
            ? $options['worker_payloads']
            : [];
        $workerEnvironment = is_array($options['worker_environment'] ?? null)
            ? $options['worker_environment']
            : [];
        $processEnvironment = array_merge(getenv(), $workerEnvironment);
        $startBarrier = $this->tempDir.DIRECTORY_SEPARATOR.'start.barrier';

        foreach ($workerIds as $index => $workerId) {
            $readyFile = $this->tempDir.DIRECTORY_SEPARATOR.$workerId.'.ready.json';
            $workerPayload = is_array($workerPayloads[$index] ?? null)
                ? $workerPayloads[$index]
                : [];
            $workerOperation = is_string($workerPayload['operation'] ?? null)
                ? $workerPayload['operation']
                : $operation;
            $request = [
                'protocol_version' => 1,
                'worker_id' => $workerId,
                'target_database' => $targetDatabase,
                'operation' => $workerOperation,
                'start_barrier' => $startBarrier,
                'ready_file' => $readyFile,
            ];
            if ($workerPayload !== []) {
                $request = array_merge($request, $workerPayload);
                $request['worker_id'] = $workerId;
                $request['target_database'] = $targetDatabase;
                $request['operation'] = $workerOperation;
                $request['start_barrier'] = $startBarrier;
                $request['ready_file'] = $readyFile;
            }

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = proc_open(
                [PHP_BINARY, $this->workerScript],
                $descriptors,
                $pipes,
                $this->baseDir,
                $processEnvironment,
            );

            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start the PHP concurrency worker.');
            }

            fwrite($pipes[0], json_encode($request, JSON_UNESCAPED_SLASHES));
            fclose($pipes[0]);

            $this->processes[$workerId] = $process;
            $this->pipes[$workerId] = [
                'stdout' => $pipes[1],
                'stderr' => $pipes[2],
            ];
        }

        $this->waitForReadyFiles($workerIds, $readyTimeoutSeconds);
        file_put_contents($startBarrier, 'released');

        $results = $this->waitForWorkers($workerIds, $completionTimeoutSeconds);

        return [
            'worker_ids' => $workerIds,
            'workers' => $results,
        ];
    }

    public function runWrongDatabaseTargetWorker(
        int $readyTimeoutSeconds = 5,
        int $completionTimeoutSeconds = 5,
    ): array {
        $workerId = 'worker-wrong-db-'.bin2hex(random_bytes(4));
        $startBarrier = $this->tempDir.DIRECTORY_SEPARATOR.'wrong-db.barrier';
        $readyFile = $this->tempDir.DIRECTORY_SEPARATOR.$workerId.'.ready.json';
        $request = [
            'protocol_version' => 1,
            'worker_id' => $workerId,
            'target_database' => 'nubibilling',
            'operation' => 'infrastructure_self_test',
            'start_barrier' => $startBarrier,
            'ready_file' => $readyFile,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            [PHP_BINARY, $this->workerScript],
            $descriptors,
            $pipes,
            $this->baseDir,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start the wrong-database worker.');
        }

        fwrite($pipes[0], json_encode($request, JSON_UNESCAPED_SLASHES));
        fclose($pipes[0]);
        $this->processes[$workerId] = $process;
        $this->pipes[$workerId] = [
            'stdout' => $pipes[1],
            'stderr' => $pipes[2],
        ];

        $result = $this->waitForWorkers([$workerId], $completionTimeoutSeconds)[$workerId];

        return $result;
    }

    public function cleanup(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                $status = proc_get_status($process);
                if ($status['running']) {
                    proc_terminate($process);
                    usleep(100_000);
                    proc_terminate($process, 9);
                }
            }
        }

        foreach ($this->pipes as $workerPipes) {
            foreach ($workerPipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
        }

        foreach ($this->cleanupCallbacks as $callback) {
            try {
                $callback();
            } catch (Throwable) {
                // Test cleanup must not hide the original infrastructure failure.
            }
        }

        foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    /**
     * @param  array<int, string>  $workerIds
     */
    private function waitForReadyFiles(array $workerIds, int $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            $allReady = true;
            foreach ($workerIds as $workerId) {
                $status = proc_get_status($this->processes[$workerId]);
                if (! $status['running']) {
                    $stdout = stream_get_contents($this->pipes[$workerId]['stdout']);
                    $stderr = stream_get_contents($this->pipes[$workerId]['stderr']);
                    throw new RuntimeException(
                        "Worker {$workerId} exited before readiness. Stderr: ".$stderr.' Stdout: '.$stdout,
                    );
                }

                $readyFile = $this->tempDir.DIRECTORY_SEPARATOR.$workerId.'.ready.json';
                if (! is_file($readyFile)) {
                    $allReady = false;
                    break;
                }

                $decoded = json_decode((string) file_get_contents($readyFile), true);
                if (! is_array($decoded) || ($decoded['status'] ?? null) !== 'ready') {
                    throw new RuntimeException('A worker emitted malformed readiness JSON.');
                }
            }

            if ($allReady) {
                return;
            }

            usleep(20_000);
        }

        throw new RuntimeException('Workers did not become ready before the timeout.');
    }

    /**
     * @param  array<int, string>  $workerIds
     * @return array<string, array<string, mixed>>
     */
    private function waitForWorkers(array $workerIds, int $timeoutSeconds): array
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $results = [];

        foreach ($workerIds as $workerId) {
            while (microtime(true) < $deadline) {
                $process = $this->processes[$workerId];
                $status = proc_get_status($process);
                if (! $status['running']) {
                    break;
                }
                usleep(20_000);
            }

            $process = $this->processes[$workerId];
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process);
                usleep(100_000);
                proc_terminate($process, 9);
            }

            $stdout = stream_get_contents($this->pipes[$workerId]['stdout']);
            $stderr = stream_get_contents($this->pipes[$workerId]['stderr']);
            fclose($this->pipes[$workerId]['stdout']);
            fclose($this->pipes[$workerId]['stderr']);

            $exitCode = proc_close($process);

            $structured = [];
            foreach (preg_split('/\r\n|\r|\n/', trim($stdout)) ?: [] as $line) {
                if ($line === '') {
                    continue;
                }

                $decoded = json_decode($line, true);
                if (! is_array($decoded)) {
                    throw new RuntimeException("Worker {$workerId} emitted malformed JSON.");
                }
                if (($decoded['worker_id'] ?? null) !== $workerId) {
                    throw new RuntimeException("Worker {$workerId} emitted a duplicate or mismatched worker ID.");
                }

                $structured[] = $decoded;
            }

            if ($structured === []) {
                throw new RuntimeException("Worker {$workerId} emitted no structured JSON.");
            }

            $final = $structured[count($structured) - 1];
            $results[$workerId] = [
                'exit_code' => $exitCode,
                'stdout' => $stdout,
                'stderr' => $stderr,
                'timed_out' => $status['running'],
                'structured_results' => $structured,
                'final' => $final,
            ];
        }

        return $results;
    }

    public function tempDirectory(): string
    {
        return $this->tempDir;
    }
}
