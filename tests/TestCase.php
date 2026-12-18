<?php

namespace Tests;

use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        if (filter_var(env('PHPUNIT_USE_MYSQL', false), FILTER_VALIDATE_BOOLEAN)) {
            $dbName = (string) $app['config']->get('database.connections.mysql.database', '');
            if ($dbName === '' || $dbName === 'nubibilling' || ! str_ends_with($dbName, '_testing')) {
                throw new \RuntimeException("Refusing to run PHPUnit MySQL tests against non-isolated database '{$dbName}'.");
            }
            $app['config']->set('database.default', 'mysql');
        } else {
            $app['config']->set('database.default', 'sqlite');
            $app['config']->set('database.connections.sqlite.database', ':memory:');
        }
        $app['config']->set('session.driver', 'array');

        Event::listen(ConnectionEstablished::class, function ($event) {
            if ($event->connection->getDriverName() === 'sqlite') {
                $event->connection->getPdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($val) => is_string($val) ? trim($val, '"') : $val);
            }
        });

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($val) => is_string($val) ? trim($val, '"') : $val);
        }
    }
}
