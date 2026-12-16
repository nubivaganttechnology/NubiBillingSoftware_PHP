<?php

namespace App\Console\Commands;

use App\Services\Backup\EncryptedDatabaseBackupService;
use Illuminate\Console\Command;

class EncryptedBackupCommand extends Command
{
    protected $signature = 'app:backup-encrypted
        {--output= : Custom destination file path (.nbk)}
        {--connection= : Database connection name (defaults to database.default)}
        {--verify : Immediately decrypt and verify tag/SHA-256 after writing}';

    protected $description = 'Create an AES-256-GCM encrypted, compressed local database backup without retaining plaintext SQL';

    public function handle(EncryptedDatabaseBackupService $backupService): int
    {
        $rawKey = (string) config('backup.encryption_key', '');
        if ($rawKey === '') {
            $this->error('BACKUP_ENCRYPTION_KEY is not configured. Refusing unencrypted or weak backup.');

            return self::FAILURE;
        }

        $connection = $this->option('connection') ?: config('database.default');
        $dbName = (string) config("database.connections.{$connection}.database", $connection);
        $safeDbName = preg_replace('/[^A-Za-z0-9_-]+/', '_', basename($dbName)) ?: 'database';

        $output = (string) ($this->option('output') ?: '');
        if ($output === '') {
            $dir = (string) config('backup.storage_path', storage_path('app/encrypted_backups'));
            $output = $dir.DIRECTORY_SEPARATOR.$safeDbName.'_'.gmdate('Y-m-d_H-i-s').'.nbk';
        }

        $summary = $backupService->createEncryptedBackup(
            destinationPath: $output,
            rawMasterKey: $rawKey,
            connectionName: (string) $connection,
        );

        if ($this->option('verify')) {
            $backupService->decryptAndVerify($output, $rawKey);
            $this->info('AES-256-GCM tag and SHA-256 verification passed.');
        }

        $this->info("Encrypted backup written: {$summary['backupFilePath']}");
        $this->line("Format: {$summary['format']} v{$summary['formatVersion']} | SHA-256: {$summary['sha256Plaintext']}");

        return self::SUCCESS;
    }
}
