<?php

namespace Tests\Feature\Email;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Genuine cross-process concurrency test using two real PHP CLI child processes
 * contending for the same shared SQLite database cache lock store.
 */
class OtpCrossProcessLockTest extends TestCase
{
    public function test_shared_database_lock_allows_only_one_process_at_a_time(): void
    {
        $dbFile = tempnam(sys_get_temp_dir(), 'nb_otp_lock_');
        $this->assertIsString($dbFile);

        try {
            $pdo = new \PDO("sqlite:{$dbFile}");
            $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
            $pdo->exec('CREATE TABLE cache_locks (key VARCHAR(255) PRIMARY KEY, owner VARCHAR(255) NOT NULL, expiration INTEGER NOT NULL);');
            $pdo = null;

            $autoload = base_path('vendor/autoload.php');
            $lockKey = 'otp_send:registration:'.sha1('race@test.example');

            $workerScript = sprintf(<<<'PHP'
<?php
require %s;
$app = require %s;
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config([
    'cache.default' => 'database',
    'database.connections.otp_lock_sqlite' => [
        'driver' => 'sqlite',
        'database' => %s,
        'prefix' => '',
        'busy_timeout' => 5000,
    ],
    'cache.stores.database.connection' => 'otp_lock_sqlite',
    'cache.stores.database.lock_connection' => 'otp_lock_sqlite',
    'cache.stores.database.lock_table' => 'cache_locks',
]);
$lock = Illuminate\Support\Facades\Cache::lock(%s, 90);
if (! $lock->get()) {
    echo "THROTTLED\n";
    exit(0);
}
usleep(400000);
echo "ACQUIRED\n";
$lock->release();
PHP,
                var_export($autoload, true),
                var_export(base_path('bootstrap/app.php'), true),
                var_export($dbFile, true),
                var_export($lockKey, true),
            );

            $scriptPath = tempnam(sys_get_temp_dir(), 'nb_otp_worker_');
            file_put_contents($scriptPath, $workerScript);

            $cmd = [PHP_BINARY, $scriptPath];
            $p1 = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
            usleep(60000); // Ensure process 1 enters lock acquisition first
            $p2 = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);

            $out1 = trim((string) stream_get_contents($pipes1[1]));
            $out2 = trim((string) stream_get_contents($pipes2[1]));
            fclose($pipes1[1]);
            fclose($pipes1[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);
            $code1 = proc_close($p1);
            $code2 = proc_close($p2);
            @unlink($scriptPath);

            $this->assertSame(0, $code1);
            $this->assertSame(0, $code2);

            $results = [$out1, $out2];
            sort($results);
            $this->assertSame(['ACQUIRED', 'THROTTLED'], $results);
        } finally {
            @unlink($dbFile);
            @unlink($dbFile.'-wal');
            @unlink($dbFile.'-shm');
        }
    }
}
