<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

class EncryptedDatabaseBackupService
{
    public const CONTAINER_FORMAT = 'NUBI_MYSQL_ENC_BACKUP_V1';

    public const FORMAT_VERSION = 1;

    public const ALGORITHM = 'AES-256-GCM';

    public const COMPRESSION = 'gzip';

    /**
     * Parses a 256-bit backup master key (`base64:...`, 64-char hex, or raw 32 bytes).
     */
    public function resolveKeyBytes(?string $rawKey): string
    {
        if ($rawKey === null || $rawKey === '') {
            throw new RuntimeException('Backup encryption key is missing or empty.');
        }

        $trimmed = trim($rawKey);
        if (str_starts_with($trimmed, 'base64:')) {
            $decoded = base64_decode(substr($trimmed, 7), true);
            if ($decoded === false || strlen($decoded) !== 32) {
                throw new RuntimeException('Invalid base64 BACKUP_ENCRYPTION_KEY (expected 32 bytes / 256 bits).');
            }

            return $decoded;
        }

        if (ctype_xdigit($trimmed) && strlen($trimmed) === 64) {
            $decoded = hex2bin($trimmed);
            if ($decoded === false || strlen($decoded) !== 32) {
                throw new RuntimeException('Invalid hex BACKUP_ENCRYPTION_KEY.');
            }

            return $decoded;
        }

        if (strlen($rawKey) === 32) {
            return $rawKey;
        }

        throw new RuntimeException('BACKUP_ENCRYPTION_KEY must decode to exactly 256 bits (32 bytes).');
    }

    /**
     * Dumps the configured connection safely (never placing passwords on argv) and
     * writes an AES-256-GCM authenticated `.nbk` archive without retaining plaintext `.sql`.
     *
     * @return array<string, mixed> Non-secret metadata summary
     */
    public function createEncryptedBackup(
        string $destinationPath,
        string $rawMasterKey,
        ?string $connectionName = null,
    ): array {
        $masterKey = $this->resolveKeyBytes($rawMasterKey);
        $connName = $connectionName ?: config('database.default');
        $config = config("database.connections.{$connName}");
        if (! is_array($config)) {
            throw new RuntimeException("Database connection [{$connName}] is not configured.");
        }

        $driver = (string) ($config['driver'] ?? 'mysql');
        $databaseName = (string) ($config['database'] ?? $connName);
        $tempSql = tempnam(sys_get_temp_dir(), 'nubi_dump_');
        if ($tempSql === false) {
            throw new RuntimeException('Unable to allocate temporary dump file.');
        }

        try {
            if ($driver === 'mysql' || $driver === 'mariadb') {
                $this->runMysqlDump($config, $tempSql);
            } elseif ($driver === 'sqlite') {
                $this->dumpSqliteConnection($connName, $tempSql);
            } else {
                throw new RuntimeException("Unsupported database driver for encrypted backup: {$driver}");
            }

            $rawSql = file_get_contents($tempSql);
            if ($rawSql === false) {
                throw new RuntimeException('Failed to read generated temporary SQL dump.');
            }

            return $this->encryptSqlPayloadToFile(
                rawSql: $rawSql,
                destinationPath: $destinationPath,
                masterKey: $masterKey,
                databaseName: $databaseName,
                driver: $driver,
            );
        } finally {
            $this->secureDeleteFile($tempSql);
            if (function_exists('sodium_memzero')) {
                @sodium_memzero($masterKey);
            }
        }
    }

    /**
     * Encrypts plaintext SQL bytes directly using AES-256-GCM + HKDF-SHA256.
     *
     * @return array<string, mixed>
     */
    public function encryptSqlPayloadToFile(
        string $rawSql,
        string $destinationPath,
        string $masterKey,
        string $databaseName,
        string $driver,
    ): array {
        if (strlen($masterKey) !== 32) {
            throw new RuntimeException('Encryption master key must be exactly 256 bits.');
        }

        $sha256Plain = hash('sha256', $rawSql);
        $plaintextSize = strlen($rawSql);
        $compressed = gzencode($rawSql, 6);
        if ($compressed === false) {
            throw new RuntimeException('Failed to compress SQL dump before encryption.');
        }

        $salt = random_bytes(16);
        $nonce = random_bytes(12); // 96-bit nonce
        $createdAt = gmdate('c');

        $derivedKey = hash_hkdf(
            'sha256',
            $masterKey,
            32,
            "ZARA.MySqlBackup.v1|{$databaseName}",
            $salt,
        );

        $metadata = [
            'format' => self::CONTAINER_FORMAT,
            'formatVersion' => self::FORMAT_VERSION,
            'algorithm' => self::ALGORITHM,
            'compression' => self::COMPRESSION,
            'database' => $databaseName,
            'driver' => $driver,
            'createdAt' => $createdAt,
            'plaintextByteLength' => $plaintextSize,
            'sha256Plaintext' => $sha256Plain,
        ];

        $aad = $this->buildAad($metadata, $salt);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $compressed,
            'aes-256-gcm',
            $derivedKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $aad,
            16,
        );

        if (function_exists('sodium_memzero')) {
            @sodium_memzero($derivedKey);
        }

        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('OpenSSL AES-256-GCM encryption failed.');
        }

        $container = array_merge($metadata, [
            'salt' => base64_encode($salt),
            'nonce' => base64_encode($nonce),
            'tag' => base64_encode($tag),
            'ciphertext' => base64_encode($ciphertext),
        ]);

        $dir = dirname($destinationPath);
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create backup directory: {$dir}");
        }

        $tmpDest = $destinationPath.'.tmp.'.uniqid('', true);
        $encoded = json_encode($container, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($tmpDest, $encoded, LOCK_EX) === false) {
            throw new RuntimeException("Failed writing encrypted backup: {$destinationPath}");
        }
        if (file_exists($destinationPath)) {
            @unlink($destinationPath);
        }
        if (! rename($tmpDest, $destinationPath)) {
            @unlink($tmpDest);
            throw new RuntimeException("Failed finalizing encrypted backup file: {$destinationPath}");
        }
        @chmod($destinationPath, 0600);

        return array_merge($metadata, [
            'backupFilePath' => $destinationPath,
            'encryptedSizeBytes' => filesize($destinationPath),
        ]);
    }

    /**
     * Decrypts, verifies 128-bit GCM tag, AAD, format version, and SHA-256 digest.
     *
     * @return array{metadata: array<string, mixed>, sql: string}
     */
    public function decryptAndVerify(string $backupPath, string $rawMasterKey): array
    {
        if (! is_file($backupPath)) {
            throw new RuntimeException("Backup file not found: {$backupPath}");
        }

        $masterKey = $this->resolveKeyBytes($rawMasterKey);
        try {
            $rawJson = file_get_contents($backupPath);
            if ($rawJson === false) {
                throw new RuntimeException("Unable to read backup file: {$backupPath}");
            }

            $envelope = json_decode($rawJson, true);
            if (! is_array($envelope)) {
                throw new RuntimeException('Malformed encrypted backup container JSON.');
            }

            if (($envelope['format'] ?? null) !== self::CONTAINER_FORMAT ||
                ($envelope['formatVersion'] ?? null) !== self::FORMAT_VERSION ||
                ($envelope['algorithm'] ?? null) !== self::ALGORITHM ||
                ($envelope['compression'] ?? null) !== self::COMPRESSION) {
                throw new RuntimeException('Unsupported encrypted backup format, version, or cipher.');
            }

            $salt = base64_decode((string) ($envelope['salt'] ?? ''), true);
            $nonce = base64_decode((string) ($envelope['nonce'] ?? ''), true);
            $tag = base64_decode((string) ($envelope['tag'] ?? ''), true);
            $ciphertext = base64_decode((string) ($envelope['ciphertext'] ?? ''), true);

            if ($salt === false || strlen($salt) !== 16 ||
                $nonce === false || strlen($nonce) !== 12 ||
                $tag === false || strlen($tag) !== 16 ||
                $ciphertext === false) {
                throw new RuntimeException('Invalid cryptographic container fields in backup file.');
            }

            $metadata = [
                'format' => (string) $envelope['format'],
                'formatVersion' => (int) $envelope['formatVersion'],
                'algorithm' => (string) $envelope['algorithm'],
                'compression' => (string) $envelope['compression'],
                'database' => (string) ($envelope['database'] ?? ''),
                'driver' => (string) ($envelope['driver'] ?? ''),
                'createdAt' => (string) ($envelope['createdAt'] ?? ''),
                'plaintextByteLength' => (int) ($envelope['plaintextByteLength'] ?? -1),
                'sha256Plaintext' => (string) ($envelope['sha256Plaintext'] ?? ''),
            ];

            $aad = $this->buildAad($metadata, $salt);
            $derivedKey = hash_hkdf(
                'sha256',
                $masterKey,
                32,
                "ZARA.MySqlBackup.v1|{$metadata['database']}",
                $salt,
            );

            $compressed = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                $derivedKey,
                OPENSSL_RAW_DATA,
                $nonce,
                $tag,
                $aad,
            );

            if (function_exists('sodium_memzero')) {
                @sodium_memzero($derivedKey);
            }

            if ($compressed === false) {
                throw new RuntimeException('Encrypted backup authentication/decryption failed (wrong key or tampered file).');
            }

            $sql = @gzdecode($compressed);
            if ($sql === false) {
                throw new RuntimeException('Backup payload decompression failed after decryption.');
            }

            if (strlen($sql) !== $metadata['plaintextByteLength']) {
                throw new RuntimeException('Plaintext SQL length does not match authenticated header.');
            }

            if (! hash_equals($metadata['sha256Plaintext'], hash('sha256', $sql))) {
                throw new RuntimeException('Plaintext SHA-256 checksum verification failed.');
            }

            return [
                'metadata' => $metadata,
                'sql' => $sql,
            ];
        } finally {
            if (function_exists('sodium_memzero')) {
                @sodium_memzero($masterKey);
            }
        }
    }

    /**
     * Decrypts a backup and restores SQL into an isolated temporary SQLite or
     * explicitly designated non-production test MySQL schema, verifying integrity.
     *
     * @return array<string, mixed>
     */
    public function verifyIsolatedRestore(
        string $backupPath,
        string $rawMasterKey,
        ?string $isolatedMysqlDatabase = null,
    ): array {
        $decrypted = $this->decryptAndVerify($backupPath, $rawMasterKey);
        $metadata = $decrypted['metadata'];
        $sql = $decrypted['sql'];

        if ($metadata['driver'] === 'sqlite') {
            $tmpSqlite = tempnam(sys_get_temp_dir(), 'nubi_restore_sqlite_');
            if ($tmpSqlite === false) {
                throw new RuntimeException('Failed creating temporary SQLite restore verification file.');
            }
            try {
                $pdo = new \PDO('sqlite:'.$tmpSqlite);
                $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
                $pdo->exec($sql);
                $tables = (int) $pdo->query("SELECT count(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchColumn();
                $integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
                if (strtolower(trim($integrity)) !== 'ok') {
                    throw new RuntimeException("Isolated SQLite restore integrity failed: {$integrity}");
                }

                return [
                    'verified' => true,
                    'mode' => 'isolated_sqlite',
                    'restoredTables' => $tables,
                    'metadata' => $metadata,
                ];
            } finally {
                @unlink($tmpSqlite);
            }
        }

        if ($isolatedMysqlDatabase !== null && $isolatedMysqlDatabase !== '') {
            $activeDb = (string) config('database.connections.mysql.database');
            if (strcasecmp($isolatedMysqlDatabase, $activeDb) === 0) {
                throw new RuntimeException("Refusing restore verification into active database [{$activeDb}].");
            }
            $this->restoreSqlToIsolatedMysqlSchema($isolatedMysqlDatabase, $sql);

            return [
                'verified' => true,
                'mode' => 'isolated_mysql',
                'targetDatabase' => $isolatedMysqlDatabase,
                'metadata' => $metadata,
            ];
        }

        return [
            'verified' => true,
            'mode' => 'cryptographic_and_sha256_only',
            'metadata' => $metadata,
        ];
    }

    private function runMysqlDump(array $config, string $outputSqlPath): void
    {
        $mysqldump = (string) config('backup.mysqldump_binary', 'mysqldump');
        $cnfPath = tempnam(sys_get_temp_dir(), 'nubi_mycnf_');
        if ($cnfPath === false) {
            throw new RuntimeException('Unable to create temporary MySQL defaults file.');
        }

        try {
            $cnfLines = [
                '[client]',
                'host='.(string) ($config['host'] ?? '127.0.0.1'),
                'port='.(string) ($config['port'] ?? '3306'),
                'user='.(string) ($config['username'] ?? ''),
                'password="'.str_replace('"', '\\"', (string) ($config['password'] ?? '')).'"',
            ];
            if (! empty($config['unix_socket'])) {
                $cnfLines[] = 'socket='.(string) $config['unix_socket'];
            }
            file_put_contents($cnfPath, implode(PHP_EOL, $cnfLines).PHP_EOL);
            @chmod($cnfPath, 0600);

            $process = new Process([
                $mysqldump,
                "--defaults-extra-file={$cnfPath}",
                '--single-transaction',
                '--routines',
                '--triggers',
                '--quick',
                '--default-character-set=utf8mb4',
                "--result-file={$outputSqlPath}",
                (string) ($config['database'] ?? ''),
            ]);
            $process->setTimeout(300);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new RuntimeException('mysqldump failed (exit code '.$process->getExitCode().').');
            }
        } finally {
            $this->secureDeleteFile($cnfPath);
        }
    }

    private function restoreSqlToIsolatedMysqlSchema(string $targetDb, string $sql): void
    {
        if (! preg_match('/^[A-Za-z0-9_]{1,64}$/', $targetDb)) {
            throw new RuntimeException('Invalid isolated target database name.');
        }

        $config = config('database.connections.mysql');
        if (! is_array($config)) {
            throw new RuntimeException('MySQL connection is not configured.');
        }

        $mysql = (string) config('backup.mysql_binary', 'mysql');
        $cnfPath = tempnam(sys_get_temp_dir(), 'nubi_mycnf_');
        if ($cnfPath === false) {
            throw new RuntimeException('Unable to allocate temporary MySQL restore config file.');
        }

        try {
            $cnfLines = [
                '[client]',
                'host='.(string) ($config['host'] ?? '127.0.0.1'),
                'port='.(string) ($config['port'] ?? '3306'),
                'user='.(string) ($config['username'] ?? ''),
                'password="'.str_replace('"', '\\"', (string) ($config['password'] ?? '')).'"',
            ];
            file_put_contents($cnfPath, implode(PHP_EOL, $cnfLines).PHP_EOL);
            @chmod($cnfPath, 0600);

            $bootstrapSql = "CREATE DATABASE IF NOT EXISTS `{$targetDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\nUSE `{$targetDb}`;\n";
            $process = new Process([
                $mysql,
                "--defaults-extra-file={$cnfPath}",
                '--default-character-set=utf8mb4',
            ]);
            $process->setInput($bootstrapSql.$sql);
            $process->setTimeout(300);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new RuntimeException('Isolated MySQL restore failed (exit code '.$process->getExitCode().').');
            }
        } finally {
            $this->secureDeleteFile($cnfPath);
        }
    }

    private function dumpSqliteConnection(string $connectionName, string $outputSqlPath): void
    {
        $pdo = DB::connection($connectionName)->getPdo();
        $tables = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(\PDO::FETCH_ASSOC);

        $lines = ['PRAGMA foreign_keys=OFF;', 'BEGIN TRANSACTION;'];
        foreach ($tables as $t) {
            $tableName = (string) $t['name'];
            $createSql = (string) $t['sql'];
            $lines[] = $createSql.';';

            $rows = $pdo->query('SELECT * FROM "'.str_replace('"', '""', $tableName).'"')->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $cols = array_map(fn ($c) => '"'.str_replace('"', '""', (string) $c).'"', array_keys($row));
                $vals = array_map(function ($v) use ($pdo) {
                    if ($v === null) {
                        return 'NULL';
                    }
                    if (is_int($v) || is_float($v)) {
                        return (string) $v;
                    }

                    return $pdo->quote((string) $v);
                }, array_values($row));
                $lines[] = 'INSERT INTO "'.str_replace('"', '""', $tableName).'" ('.implode(',', $cols).') VALUES ('.implode(',', $vals).');';
            }
        }
        $lines[] = 'COMMIT;';
        file_put_contents($outputSqlPath, implode(PHP_EOL, $lines).PHP_EOL);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function buildAad(array $metadata, string $salt): string
    {
        return implode('|', [
            $metadata['format'],
            (string) $metadata['formatVersion'],
            $metadata['algorithm'],
            $metadata['compression'],
            $metadata['database'],
            $metadata['driver'],
            $metadata['createdAt'],
            (string) $metadata['plaintextByteLength'],
            $metadata['sha256Plaintext'],
            base64_encode($salt),
        ]);
    }

    private function secureDeleteFile(?string $path): void
    {
        if ($path === null || ! is_file($path)) {
            return;
        }
        $size = filesize($path);
        if (is_int($size) && $size > 0 && $size <= 32 * 1024 * 1024) {
            @file_put_contents($path, str_repeat("\0", $size));
        }
        @unlink($path);
    }
}
