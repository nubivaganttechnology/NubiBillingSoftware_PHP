<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\SubscriptionConcurrencyCoordinator;
use Tests\TestCase;

class IndependentProcessSubscriptionConcurrencyInfrastructureTest extends TestCase
{
    private const ALLOWLISTED_DATABASE = 'nubibill_phase62_isolated_testing';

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

    private function requireIsolatedMySql(): void
    {
        try {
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
        } catch (\Throwable $exception) {
            $this->markTestSkipped('Isolated MySQL target is unavailable: '.$exception->getMessage());
        }
    }

    public function test_two_workers_have_distinct_processes_and_database_connections(): void
    {
        $this->requireIsolatedMySql();

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers();
            $workers = $run['workers'];
            $first = array_values($workers)[0]['final'];
            $second = array_values($workers)[1]['final'];

            $this->assertNotSame($first['process_id'], $second['process_id']);
            $this->assertNotSame($first['connection_id'], $second['connection_id']);
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_two_workers_validate_the_allowlisted_database(): void
    {
        $this->requireIsolatedMySql();

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers();

            foreach ($run['workers'] as $worker) {
                $this->assertSame(self::ALLOWLISTED_DATABASE, $worker['final']['target_database']);
                $this->assertSame('127.0.0.1', $worker['final']['effective_host']);
                $this->assertSame('3306', $worker['final']['effective_port']);
            }
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_workers_wait_until_the_coordinator_releases_the_barrier(): void
    {
        $this->requireIsolatedMySql();

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers();

            foreach ($run['workers'] as $worker) {
                $structured = $worker['structured_results'];
                $this->assertSame('ready', $structured[0]['readiness']);
                $this->assertSame('released', $worker['final']['readiness']);
            }
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_workers_return_valid_structured_json(): void
    {
        $this->requireIsolatedMySql();

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers();

            foreach ($run['workers'] as $worker) {
                $this->assertSame(0, $worker['exit_code']);
                $this->assertSame('success', $worker['final']['status']);
                $this->assertSame(0, $worker['final']['exit_code']);
                $this->assertSame('infrastructure_self_test', $worker['final']['operation_result']['operation']);
                $this->assertNull($worker['final']['exception']);
            }
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_worker_timeout_is_detected_and_terminated(): void
    {
        $this->requireIsolatedMySql();

        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $run = $coordinator->startTwoWorkers([
                'operation' => 'infrastructure_wait_for_timeout',
            ], 10, 1);

            foreach ($run['workers'] as $worker) {
                $this->assertTrue($worker['timed_out']);
            }
        } finally {
            $coordinator->cleanup();
        }
    }

    public function test_wrong_database_target_is_rejected_before_worker_connection(): void
    {
        $coordinator = new SubscriptionConcurrencyCoordinator;

        try {
            $worker = $coordinator->runWrongDatabaseTargetWorker();

            $this->assertSame(78, $worker['final']['exit_code']);
            $this->assertSame('rejected', $worker['final']['status']);
            $this->assertSame('UNSAFE_DATABASE_TARGET', $worker['final']['exception']['code']);
            $this->assertNull($worker['final']['operation_result']);
        } finally {
            $coordinator->cleanup();
        }
    }
}
