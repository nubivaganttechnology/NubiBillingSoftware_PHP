<?php

namespace App\Services\DataTransfer;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class MySqlImportService
{
    public function __construct(
        private readonly UserDataScopeResolver $scopeResolver,
    ) {}

    /**
     * Prepare a whole-DB clean restore (truncating non-system tables) when explicitly requested.
     *
     * @param  list<string>|null  $tables
     * @return array<string, mixed>
     */
    public function prepareCleanRestore(?array $tables = null, bool $includeSystem = false): array
    {
        $discovered = $this->scopeResolver->discoverTables('whole_db', true, $includeSystem);
        $allowedNames = array_column($discovered, 'name');
        $targetTables = $tables ? array_values(array_intersect($tables, $allowedNames)) : $allowedNames;

        // Avoid clearing users/personal_access_tokens mid-session unless user explicitly targets them;
        // keep current superuser session token intact by skipping personal_access_tokens and sessions by default.
        $targetTables = array_values(array_diff($targetTables, ['migrations', 'sessions', 'personal_access_tokens']));

        $driver = DB::connection()->getDriverName();
        $cleared = 0;

        $this->withForeignKeysDisabled($driver, function () use ($targetTables, &$cleared): void {
            foreach (array_reverse($targetTables) as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                    $cleared++;
                }
            }
        });

        return [
            'cleared_tables' => $cleared,
            'tables' => $targetTables,
        ];
    }

    /**
     * Import one batch of JSON rows into a table.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function importJsonChunk(
        string $scope,
        ?string $targetUserId,
        string $table,
        array $rows,
        array $options = [],
    ): array {
        if (! Schema::hasTable($table)) {
            throw new \InvalidArgumentException("Table '$table' does not exist.");
        }
        if (in_array($table, UserDataScopeResolver::NEVER_EXPORT_TABLES, true)) {
            throw new \InvalidArgumentException("Credential/session table '$table' cannot be imported.");
        }
        if (in_array($table, UserDataScopeResolver::SYSTEM_TABLES, true) && $scope === 'user') {
            throw new \InvalidArgumentException("System table '$table' cannot be modified in user scope.");
        }

        $foreignPolicy = strtolower((string) ($options['foreign_row_policy'] ?? 'skip')); // skip | fail
        $includeStaffBusiness = (bool) ($options['include_staff_business'] ?? true);

        $userScope = null;
        if ($scope === 'user') {
            if (! $targetUserId) {
                throw new \InvalidArgumentException('target_user_id is required when scope=user.');
            }
            $userScope = $this->scopeResolver->resolveUserScope($targetUserId, $includeStaffBusiness);
        }

        $tableColumns = array_map(
            fn ($col): string => is_array($col) ? (string) $col['name'] : (string) $col->name,
            Schema::getColumns($table)
        );
        $validColumnSet = array_flip($tableColumns);
        $pk = $this->resolvePrimaryKey($table, $tableColumns);

        $processed = 0;
        $skipped = 0;
        $errors = [];

        $driver = DB::connection()->getDriverName();
        $this->withForeignKeysDisabled($driver, function () use (
            $rows,
            $table,
            $scope,
            &$userScope,
            $foreignPolicy,
            $validColumnSet,
            $pk,
            &$processed,
            &$skipped,
            &$errors,
        ): void {
            DB::transaction(function () use (
                $rows,
                $table,
                $scope,
                &$userScope,
                $foreignPolicy,
                $validColumnSet,
                $pk,
                &$processed,
                &$skipped,
                &$errors,
            ): void {
                foreach ($rows as $idx => $rawRow) {
                    if (! is_array($rawRow)) {
                        $skipped++;

                        continue;
                    }

                    if ($scope === 'user' && $userScope !== null) {
                        if (! $this->scopeResolver->isRowAllowedForUser($table, $rawRow, $userScope)) {
                            if ($foreignPolicy === 'fail') {
                                throw new \RuntimeException(
                                    "Row #{$idx} in '$table' does not belong to target user {$userScope['userId']}."
                                );
                            }
                            $skipped++;

                            continue;
                        }
                    }

                    $filtered = $this->sanitizeRowForInsert($table, $rawRow, $validColumnSet);
                    if ($filtered === []) {
                        $skipped++;

                        continue;
                    }

                    try {
                        $this->upsertSingleRow($table, $filtered, $pk);
                        $processed++;
                    } catch (\Throwable $e) {
                        $errors[] = [
                            'row_index' => $idx,
                            'id' => $filtered[$pk ?? 'id'] ?? null,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            });
        });

        return [
            'table' => $table,
            'received' => count($rows),
            'processed' => $processed,
            'skipped' => $skipped,
            'failed' => count($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Import a batch of SQL statements safely.
     *
     * @param  list<string>  $statements
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function importSqlChunk(
        string $scope,
        ?string $targetUserId,
        array $statements,
        array $options = [],
    ): array {
        $foreignPolicy = strtolower((string) ($options['foreign_row_policy'] ?? 'skip'));
        $includeStaffBusiness = (bool) ($options['include_staff_business'] ?? true);

        $userScope = null;
        if ($scope === 'user') {
            if (! $targetUserId) {
                throw new \InvalidArgumentException('target_user_id is required when scope=user.');
            }
            $userScope = $this->scopeResolver->resolveUserScope($targetUserId, $includeStaffBusiness);
        }

        $executed = 0;
        $processedRows = 0;
        $skipped = 0;
        $errors = [];

        $driver = DB::connection()->getDriverName();

        $this->withForeignKeysDisabled($driver, function () use (
            $statements,
            $scope,
            &$userScope,
            $foreignPolicy,
            $driver,
            &$executed,
            &$processedRows,
            &$skipped,
            &$errors,
        ): void {
            DB::transaction(function () use (
                $statements,
                $scope,
                &$userScope,
                $foreignPolicy,
                $driver,
                &$executed,
                &$processedRows,
                &$skipped,
                &$errors,
            ): void {
                foreach ($statements as $idx => $rawSql) {
                    $sql = $this->stripLeadingComments(trim((string) $rawSql));
                    if ($sql === '' || $sql === ';') {
                        continue;
                    }

                    // Exported per-user SQL backups include CREATE TABLE IF NOT EXISTS DDL;
                    // skip benign table DDL cleanly so re-uploading an exported SQL file succeeds with 0 errors.
                    if ($scope === 'user' && preg_match('/^\s*CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\b/i', $sql)) {
                        $skipped++;

                        continue;
                    }

                    if ($this->isForbiddenSql($sql, $scope)) {
                        $errors[] = [
                            'statement_index' => $idx,
                            'error' => 'Statement rejected by safety guard for current scope.',
                        ];

                        continue;
                    }

                    // Skip MySQL session SET statements cleanly on SQLite or harmless comment lines
                    if (preg_match('/^SET\s+/i', $sql)) {
                        if ($driver === 'mysql' || $driver === 'mariadb') {
                            DB::unprepared($sql);
                        }
                        $executed++;

                        continue;
                    }

                    if ($scope === 'user') {
                        $parsed = $this->parseInsertStatement($sql);
                        if ($parsed === null) {
                            $errors[] = [
                                'statement_index' => $idx,
                                'error' => 'User-scoped SQL import only permits INSERT / REPLACE statements.',
                            ];

                            continue;
                        }

                        $chunkResult = $this->importJsonChunk(
                            'user',
                            $userScope['userId'],
                            $parsed['table'],
                            $parsed['rows'],
                            [
                                'foreign_row_policy' => $foreignPolicy,
                                'include_staff_business' => $userScope['includeBusinessData'],
                            ],
                        );
                        $processedRows += (int) $chunkResult['processed'];
                        $skipped += (int) $chunkResult['skipped'];
                        foreach ($chunkResult['errors'] as $err) {
                            $errors[] = $err;
                        }
                        $executed++;

                        continue;
                    }

                    // Whole-DB scope execution
                    try {
                        $execSql = $this->adaptSqlForDriver($sql, $driver);
                        DB::unprepared($execSql);
                        $executed++;
                        $processedRows++;
                    } catch (\Throwable $e) {
                        $errors[] = [
                            'statement_index' => $idx,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            });
        });

        return [
            'statements_received' => count($statements),
            'executed' => $executed,
            'processed_rows' => $processedRows,
            'skipped' => $skipped,
            'failed' => count($errors),
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<string, mixed>  $rawRow
     * @param  array<string, int>  $validColumnSet
     * @return array<string, mixed>
     */
    private function sanitizeRowForInsert(string $table, array $rawRow, array $validColumnSet): array
    {
        $filtered = [];
        foreach ($rawRow as $col => $val) {
            if (! isset($validColumnSet[$col])) {
                continue;
            }
            if ($table === 'users' && in_array($col, ['password', 'remember_token'], true) && $val === '[REDACTED]') {
                continue;
            }
            if (is_array($val) || is_object($val)) {
                $val = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $filtered[$col] = $val;
        }

        return $filtered;
    }

    private function upsertSingleRow(string $table, array $row, ?string $pk): void
    {
        if ($pk !== null && array_key_exists($pk, $row) && $row[$pk] !== null && $row[$pk] !== '') {
            $exists = DB::table($table)->where($pk, $row[$pk])->exists();
            if ($exists) {
                $updateData = $row;
                unset($updateData[$pk]);
                if ($updateData !== []) {
                    DB::table($table)->where($pk, $row[$pk])->update($updateData);
                }

                return;
            }
        }

        if ($table === 'users' && empty($row['password'])) {
            $row['password'] = Hash::make(bin2hex(random_bytes(16)));
        }

        DB::table($table)->insert($row);
    }

    private function withForeignKeysDisabled(string $driver, callable $fn): void
    {
        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
        } elseif ($driver === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = OFF');
        }

        try {
            $fn();
        } finally {
            if ($driver === 'mysql' || $driver === 'mariadb') {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            } elseif ($driver === 'sqlite') {
                DB::statement('PRAGMA foreign_keys = ON');
            }
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function resolvePrimaryKey(string $table, array $columns): ?string
    {
        try {
            foreach (Schema::getIndexes($table) as $idx) {
                $isPrimary = is_array($idx) ? (bool) ($idx['primary'] ?? false) : (bool) ($idx->primary ?? false);
                $idxCols = is_array($idx) ? ($idx['columns'] ?? []) : ($idx->columns ?? []);
                if ($isPrimary && is_array($idxCols) && count($idxCols) === 1) {
                    return (string) $idxCols[0];
                }
            }
        } catch (\Throwable) {
            // Fallback
        }

        return in_array('id', $columns, true) ? 'id' : null;
    }

    private function stripLeadingComments(string $sql): string
    {
        while (true) {
            $trimmed = ltrim($sql);
            if (str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
                $nl = strpos($trimmed, "\n");
                if ($nl === false) {
                    return '';
                }
                $sql = substr($trimmed, $nl + 1);
            } elseif (str_starts_with($trimmed, '/*')) {
                $end = strpos($trimmed, '*/');
                if ($end === false) {
                    return '';
                }
                $sql = substr($trimmed, $end + 2);
            } else {
                return $trimmed;
            }
        }
    }

    private function isForbiddenSql(string $sql, string $scope): bool
    {
        $forbiddenGlobal = [
            '/^\s*DROP\s+(DATABASE|SCHEMA|USER|TRIGGER|PROCEDURE|FUNCTION|EVENT)\b/i',
            '/^\s*CREATE\s+(DATABASE|SCHEMA|USER|TRIGGER|PROCEDURE|FUNCTION|EVENT)\b/i',
            '/^\s*(ALTER\s+USER|GRANT|REVOKE|SHUTDOWN|FLUSH|LOAD\s+DATA|RESET)\b/i',
            '/\bINTO\s+(OUTFILE|DUMPFILE)\b/i',
        ];
        foreach ($forbiddenGlobal as $pattern) {
            if (preg_match($pattern, $sql)) {
                return true;
            }
        }

        if (preg_match('/\b(personal_access_tokens|password_reset_tokens|email_otps|sessions)\b/i', $sql)) {
            return true;
        }

        if ($scope === 'user') {
            if (preg_match('/^\s*(DROP|TRUNCATE|ALTER|CREATE|RENAME|DELETE)\b/i', $sql)) {
                return true;
            }
        }

        return false;
    }

    private function adaptSqlForDriver(string $sql, string $driver): string
    {
        if ($driver !== 'sqlite') {
            return $sql;
        }

        // Convert MySQL INSERT ... ON DUPLICATE KEY UPDATE to SQLite-friendly INSERT OR REPLACE INTO when running in test SQLite
        if (preg_match('/^\s*INSERT\s+IGNORE\s+INTO\s+/i', $sql)) {
            $sql = preg_replace('/^\s*INSERT\s+IGNORE\s+INTO\s+/i', 'INSERT OR IGNORE INTO ', $sql, 1);
        }
        if (preg_match('/^\s*INSERT\s+INTO\s+/i', $sql) && preg_match('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+/is', $sql)) {
            $sql = preg_replace('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+.*$/is', '', $sql);
            $sql = preg_replace('/^\s*INSERT\s+INTO\s+/i', 'INSERT OR REPLACE INTO ', (string) $sql, 1);
        }

        return (string) $sql;
    }

    /**
     * Parse an INSERT / REPLACE statement into table + list of associative rows for safe user-scoped validation.
     *
     * @return array{table: string, rows: list<array<string, mixed>>}|null
     */
    private function parseInsertStatement(string $sql): ?array
    {
        $pattern = '/^\s*(?:INSERT(?:\s+IGNORE)?|REPLACE)\s+INTO\s+`?([A-Za-z0-9_]+)`?\s*\(([^)]+)\)\s*VALUES\s*(.+)$/is';
        if (! preg_match($pattern, $sql, $matches)) {
            return null;
        }

        $table = $matches[1];
        $colsRaw = explode(',', $matches[2]);
        $columns = array_map(
            fn (string $c): string => trim($c, " \t\n\r\0\x0B`\"'"),
            $colsRaw
        );

        $valuesPart = rtrim($matches[3], "; \t\n\r\0\x0B");
        // Strip trailing ON DUPLICATE KEY UPDATE ...
        $valuesPart = $this->stripTrailingOnDuplicate($valuesPart);

        $tuples = $this->splitSqlTuples($valuesPart);
        $rows = [];

        foreach ($tuples as $tuple) {
            $values = $this->splitTupleValues($tuple);
            if (count($values) !== count($columns)) {
                return null;
            }
            $row = [];
            foreach ($columns as $i => $colName) {
                $row[$colName] = $values[$i];
            }
            $rows[] = $row;
        }

        return ['table' => $table, 'rows' => $rows];
    }

    private function stripTrailingOnDuplicate(string $valuesPart): string
    {
        $len = strlen($valuesPart);
        $inQuote = null;
        $depth = 0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $valuesPart[$i];
            if ($inQuote !== null) {
                if ($ch === '\\') {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    if ($i + 1 < $len && $valuesPart[$i + 1] === $inQuote) {
                        $i++;

                        continue;
                    }
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            } elseif ($depth === 0 && stripos(substr($valuesPart, $i), 'ON DUPLICATE KEY UPDATE') === 0) {
                return rtrim(substr($valuesPart, 0, $i));
            }
        }

        return $valuesPart;
    }

    /**
     * @return list<string>
     */
    private function splitSqlTuples(string $valuesPart): array
    {
        $tuples = [];
        $len = strlen($valuesPart);
        $inQuote = null;
        $depth = 0;
        $start = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $valuesPart[$i];
            if ($inQuote !== null) {
                if ($ch === '\\') {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    if ($i + 1 < $len && $valuesPart[$i + 1] === $inQuote) {
                        $i++;

                        continue;
                    }
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
            } elseif ($ch === '(') {
                if ($depth === 0) {
                    $start = $i + 1;
                }
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0 && $start !== null) {
                    $tuples[] = substr($valuesPart, $start, $i - $start);
                    $start = null;
                }
            }
        }

        return $tuples;
    }

    /**
     * @return list<mixed>
     */
    private function splitTupleValues(string $tuple): array
    {
        $values = [];
        $len = strlen($tuple);
        $inQuote = null;
        $current = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $tuple[$i];
            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $next = $tuple[$i + 1];
                    $current .= match ($next) {
                        'n' => "\n",
                        'r' => "\r",
                        't' => "\t",
                        '0' => "\0",
                        default => $next,
                    };
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    if ($i + 1 < $len && $tuple[$i + 1] === $inQuote) {
                        $current .= $inQuote;
                        $i++;

                        continue;
                    }
                    $inQuote = null;
                    $current .= $ch;

                    continue;
                }
                $current .= $ch;

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
                $current .= $ch;
            } elseif ($ch === ',') {
                $values[] = $this->decodeSqlLiteral($current);
                $current = '';
            } else {
                $current .= $ch;
            }
        }

        $values[] = $this->decodeSqlLiteral($current);

        return $values;
    }

    private function decodeSqlLiteral(string $token): mixed
    {
        $trimmed = trim($token);
        if (strcasecmp($trimmed, 'NULL') === 0) {
            return null;
        }
        if ((str_starts_with($trimmed, '\'') && str_ends_with($trimmed, '\''))
            || (str_starts_with($trimmed, '"') && str_ends_with($trimmed, '"'))) {
            return substr($trimmed, 1, -1);
        }
        if (is_numeric($trimmed)) {
            return str_contains($trimmed, '.') ? (float) $trimmed : (int) $trimmed;
        }

        return $trimmed;
    }
}
