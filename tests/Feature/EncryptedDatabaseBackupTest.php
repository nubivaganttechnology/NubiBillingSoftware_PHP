<?php

namespace Tests\Feature;

use App\Services\Backup\EncryptedDatabaseBackupService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class EncryptedDatabaseBackupTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        Schema::create('businesses', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
        });
        DB::table('businesses')->insert([
            'id' => 'BIZ-ZARA-1',
            'name' => 'ZARA ENTERPRISE',
        ]);

        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nubi_lar_bak_'.uniqid('', true);
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    public function test_encrypted_backup_round_trip_and_isolated_restore_verification(): void
    {
        $service = new EncryptedDatabaseBackupService;
        $rawKey = 'base64:'.base64_encode(random_bytes(32));
        $outPath = $this->tempDir.DIRECTORY_SEPARATOR.'backup.nbk';

        $summary = $service->createEncryptedBackup($outPath, $rawKey);

        $this->assertFileExists($outPath);
        $this->assertSame(EncryptedDatabaseBackupService::CONTAINER_FORMAT, $summary['format']);
        $this->assertSame(64, strlen($summary['sha256Plaintext']));

        // Ensure ciphertext file does not contain plaintext SQL DDL markers
        $rawContainer = file_get_contents($outPath);
        $this->assertIsString($rawContainer);
        $this->assertStringNotContainsString('CREATE TABLE', $rawContainer);

        $restoreCheck = $service->verifyIsolatedRestore($outPath, $rawKey);
        $this->assertTrue($restoreCheck['verified']);
        $this->assertSame('isolated_sqlite', $restoreCheck['mode']);
        $this->assertGreaterThan(0, $restoreCheck['restoredTables']);
    }

    public function test_wrong_key_and_tampered_backup_fail_closed(): void
    {
        $service = new EncryptedDatabaseBackupService;
        $key1 = 'base64:'.base64_encode(random_bytes(32));
        $key2 = 'base64:'.base64_encode(random_bytes(32));
        $outPath = $this->tempDir.DIRECTORY_SEPARATOR.'protected.nbk';

        $service->createEncryptedBackup($outPath, $key1);

        // 1. Wrong key must fail authentication
        $this->expectException(RuntimeException::class);
        $service->decryptAndVerify($outPath, $key2);
    }

    public function test_tampered_header_aad_or_tag_is_rejected(): void
    {
        $service = new EncryptedDatabaseBackupService;
        $key = 'base64:'.base64_encode(random_bytes(32));
        $outPath = $this->tempDir.DIRECTORY_SEPARATOR.'tamper.nbk';
        $service->createEncryptedBackup($outPath, $key);

        $json = json_decode((string) file_get_contents($outPath), true);
        $json['database'] = 'hijacked_db';
        $tamperedAadPath = $this->tempDir.DIRECTORY_SEPARATOR.'tampered_aad.nbk';
        file_put_contents($tamperedAadPath, json_encode($json));

        try {
            $service->decryptAndVerify($tamperedAadPath, $key);
            $this->fail('Tampered AAD metadata must fail GCM verification.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('authentication/decryption failed', $e->getMessage());
        }

        // Unsupported version rejected
        $badVer = json_decode((string) file_get_contents($outPath), true);
        $badVer['formatVersion'] = 99;
        $badVerPath = $this->tempDir.DIRECTORY_SEPARATOR.'bad_ver.nbk';
        file_put_contents($badVerPath, json_encode($badVer));

        $this->expectException(RuntimeException::class);
        $service->decryptAndVerify($badVerPath, $key);
    }

    public function test_artisan_commands_create_and_verify_encrypted_backup(): void
    {
        $key = 'base64:'.base64_encode(random_bytes(32));
        config(['backup.encryption_key' => $key]);

        $outPath = $this->tempDir.DIRECTORY_SEPARATOR.'artisan.nbk';

        $this->artisan('app:backup-encrypted', [
            '--output' => $outPath,
            '--verify' => true,
        ])->assertExitCode(0);

        $this->assertFileExists($outPath);

        $this->artisan('app:backup-restore-test', [
            'backup' => $outPath,
        ])->assertExitCode(0);
    }

    public function test_isolated_mysql_restore_refuses_active_database(): void
    {
        $service = new EncryptedDatabaseBackupService;
        $key = 'base64:'.base64_encode(random_bytes(32));
        $outPath = $this->tempDir.DIRECTORY_SEPARATOR.'mysql_sim.nbk';

        $rawKeyBytes = $service->resolveKeyBytes($key);
        $service->encryptSqlPayloadToFile(
            rawSql: 'SELECT 1;',
            destinationPath: $outPath,
            masterKey: $rawKeyBytes,
            databaseName: 'nubibilling',
            driver: 'mysql',
        );

        config(['database.connections.mysql.database' => 'nubibilling']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing restore verification into active database');
        $service->verifyIsolatedRestore($outPath, $key, 'nubibilling');
    }
}
