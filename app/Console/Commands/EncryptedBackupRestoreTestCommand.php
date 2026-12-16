<?php

namespace App\Console\Commands;

use App\Services\Backup\EncryptedDatabaseBackupService;
use Illuminate\Console\Command;

class EncryptedBackupRestoreTestCommand extends Command
{
    protected $signature = 'app:backup-restore-test
        {backup : Path to encrypted .nbk backup file}
        {--test-database= : Optional isolated MySQL test database name (never production/live DB)}';

    protected $description = 'Decrypt, verify integrity/SHA-256, and run isolated test restore verification for an .nbk backup';

    public function handle(EncryptedDatabaseBackupService $backupService): int
    {
        $rawKey = (string) config('backup.encryption_key', '');
        if ($rawKey === '') {
            $this->error('BACKUP_ENCRYPTION_KEY is not configured.');

            return self::FAILURE;
        }

        $backupPath = (string) $this->argument('backup');
        $testDatabase = $this->option('test-database');

        $result = $backupService->verifyIsolatedRestore(
            backupPath: $backupPath,
            rawMasterKey: $rawKey,
            isolatedMysqlDatabase: is_string($testDatabase) ? $testDatabase : null,
        );

        $this->info("Encrypted backup restore verification succeeded (mode: {$result['mode']}).");

        return self::SUCCESS;
    }
}
