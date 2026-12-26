<?php

namespace App\Services\DataTransfer;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MySqlExportService
{
    public function __construct(
        private readonly UserDataScopeResolver $scopeResolver,
    ) {}

    /**
     * Build a table-by-table manifest with row counts for batched export.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function buildManifest(string $scope, ?string $userId, array $options = []): array
    {
        $includeGlobal = (bool) ($options['include_global'] ?? false);
        $includeSystem = (bool) ($options['include_system_tables'] ?? false);
        $includeStaffBusiness = (bool) ($options['include_staff_business'] ?? false);
        $includeEmpty = (bool) ($options['include_empty'] ?? ($scope === 'whole_db'));

        $userScope = null;
        if ($scope === 'user') {
            if (! $userId) {
                throw new \InvalidArgumentException('user_id is required when scope=user.');
            }
            $userScope = $this->scopeResolver->resolveUserScope($userId, $includeStaffBusiness);
        }

        $tablesMeta = $this->scopeResolver->discoverTables($scope, $includeGlobal, $includeSystem);
        $manifestTables = [];
        $totalRows = 0;

        foreach ($tablesMeta as $meta) {
            $query = DB::table($meta['name']);
            if ($userScope !== null) {
                $this->scopeResolver->applyUserScopeToQuery($query, $meta, $userScope);
            }
            $count = (int) $query->count();

            if ($count === 0 && ! $includeEmpty) {
                continue;
            }

            $totalRows += $count;
            $manifestTables[] = [
                'name' => $meta['name'],
                'primary_key' => $meta['primary_key'],
                'row_count' => $count,
                'is_global' => $meta['is_global'],
                'is_system' => $meta['is_system'],
            ];
        }

        return [
            'scope' => $scope,
            'user' => $userScope !== null ? [
                'id' => $userScope['userId'],
                'name' => $userScope['user']->name,
                'email' => $userScope['user']->email,
                'role' => $userScope['user']->role,
                'business_ids' => $userScope['businessIds'],
                'outlet_ids' => $userScope['outletIds'],
            ] : null,
            'driver' => DB::connection()->getDriverName(),
            'generated_at' => now()->toIso8601String(),
            'total_tables' => count($manifestTables),
            'total_rows' => $totalRows,
            'tables' => $manifestTables,
        ];
    }

    /**
     * Export a single bounded batch of rows from one table in JSON or SQL format.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function exportChunk(
        string $scope,
        ?string $userId,
        string $table,
        string $format,
        ?string $afterCursor = null,
        int $offset = 0,
        int $batchSize = 500,
        array $options = [],
    ): array {
        $batchSize = max(1, min($batchSize, 2000));
        $includeGlobal = (bool) ($options['include_global'] ?? true);
        $includeSystem = (bool) ($options['include_system_tables'] ?? true);
        $includeStaffBusiness = (bool) ($options['include_staff_business'] ?? false);
        $includeSchema = (bool) ($options['include_schema'] ?? true);
        // Secret redaction is mandatory and cannot be disabled by caller options.
        $redactSecrets = true;
        $sqlMode = strtoupper((string) ($options['sql_mode'] ?? 'UPSERT')); // UPSERT | REPLACE | INSERT_IGNORE

        $tables = $this->scopeResolver->discoverTables($scope, $includeGlobal, $includeSystem);
        $tableMeta = null;
        foreach ($tables as $t) {
            if ($t['name'] === $table) {
                $tableMeta = $t;
                break;
            }
        }
        if ($tableMeta === null) {
            throw new \InvalidArgumentException("Table '$table' is not accessible for scope '$scope'.");
        }

        $userScope = null;
        if ($scope === 'user') {
            if (! $userId) {
                throw new \InvalidArgumentException('user_id is required when scope=user.');
            }
            $userScope = $this->scopeResolver->resolveUserScope($userId, $includeStaffBusiness);
        }

        $query = DB::table($table);
        if ($userScope !== null) {
            $this->scopeResolver->applyUserScopeToQuery($query, $tableMeta, $userScope);
        }

        $pk = $tableMeta['primary_key'];
        if ($pk !== null) {
            if ($afterCursor !== null && $afterCursor !== '') {
                $query->where($pk, '>', $this->castCursorValue($table, $pk, $afterCursor));
            }
            $query->orderBy($pk, 'asc');
        } else {
            // Deterministic fallback ordering across all columns
            foreach ($tableMeta['columns'] as $col) {
                $query->orderBy($col, 'asc');
            }
            if ($offset > 0) {
                $query->offset($offset);
            }
        }

        $rawRows = $query->limit($batchSize + 1)->get();
        $hasMore = $rawRows->count() > $batchSize;
        $sliced = $hasMore ? $rawRows->slice(0, $batchSize) : $rawRows;

        $redactedCols = $redactSecrets ? (UserDataScopeResolver::REDACTED_COLUMNS[$table] ?? []) : [];
        $rows = [];
        $lastCursor = null;

        foreach ($sliced as $rowObj) {
            $rowArr = (array) $rowObj;
            if ($pk !== null && array_key_exists($pk, $rowArr)) {
                $lastCursor = (string) $rowArr[$pk];
            }
            foreach ($redactedCols as $secretCol) {
                if (array_key_exists($secretCol, $rowArr) && $rowArr[$secretCol] !== null) {
                    $rowArr[$secretCol] = '[REDACTED]';
                }
            }
            $rows[] = $rowArr;
        }

        $nextOffset = $pk === null ? $offset + count($rows) : 0;

        $result = [
            'table' => $table,
            'format' => $format,
            'primary_key' => $pk,
            'count' => count($rows),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore ? $lastCursor : null,
            'next_offset' => $hasMore ? $nextOffset : null,
        ];

        if ($format === 'sql') {
            $isFirstChunk = ($afterCursor === null || $afterCursor === '') && $offset === 0;
            $ddl = ($isFirstChunk && $includeSchema) ? $this->getCreateTableSql($table) : null;
            $result['ddl'] = $ddl;
            $result['sql'] = $this->rowsToSql($table, $tableMeta['columns'], $rows, $pk, $sqlMode);
        } else {
            $result['rows'] = $rows;
        }

        return $result;
    }

    private function castCursorValue(string $table, string $pk, string $cursor): int|string
    {
        try {
            foreach (Schema::getColumns($table) as $col) {
                $name = is_array($col) ? $col['name'] : $col->name;
                if ($name === $pk) {
                    $type = strtolower((string) (is_array($col) ? ($col['type_name'] ?? '') : ($col->type_name ?? '')));
                    if (str_contains($type, 'int') && is_numeric($cursor)) {
                        return (int) $cursor;
                    }
                    break;
                }
            }
        } catch (\Throwable) {
            // Fall through to string
        }

        return $cursor;
    }

    private function getCreateTableSql(string $table): ?string
    {
        $driver = DB::connection()->getDriverName();
        try {
            if ($driver === 'mysql' || $driver === 'mariadb') {
                $row = DB::selectOne("SHOW CREATE TABLE `{$table}`");
                if ($row) {
                    $arr = (array) $row;
                    $ddl = $arr['Create Table'] ?? array_values($arr)[1] ?? null;
                    if (is_string($ddl)) {
                        $ddl = preg_replace('/^CREATE TABLE\s+/i', 'CREATE TABLE IF NOT EXISTS ', $ddl, 1);

                        return rtrim($ddl, ';').';';
                    }
                }
            } elseif ($driver === 'sqlite') {
                $row = DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
                if ($row && ! empty($row->sql)) {
                    $ddl = preg_replace('/^CREATE TABLE\s+/i', 'CREATE TABLE IF NOT EXISTS ', (string) $row->sql, 1);

                    return rtrim((string) $ddl, ';').';';
                }
            }
        } catch (\Throwable) {
            // Non-fatal if DDL cannot be read
        }

        return null;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $rows
     */
    private function rowsToSql(string $table, array $columns, array $rows, ?string $pk, string $sqlMode): string
    {
        if ($rows === []) {
            return '';
        }

        $pdo = DB::getPdo();
        $colNames = array_keys($rows[0]);
        $quotedCols = implode(', ', array_map(fn (string $c): string => "`{$c}`", $colNames));

        $valueGroups = [];
        foreach ($rows as $row) {
            $vals = [];
            foreach ($colNames as $col) {
                $val = $row[$col] ?? null;
                $vals[] = $this->quoteSqlValue($pdo, $val);
            }
            $valueGroups[] = '('.implode(', ', $vals).')';
        }

        $verb = match ($sqlMode) {
            'REPLACE' => 'REPLACE INTO',
            'INSERT_IGNORE' => 'INSERT IGNORE INTO',
            default => 'INSERT INTO',
        };

        $sql = "{$verb} `{$table}` ({$quotedCols}) VALUES\n".implode(",\n", $valueGroups);

        if ($sqlMode === 'UPSERT') {
            $updateCols = array_values(array_filter($colNames, fn (string $c): bool => $c !== $pk));
            if ($updateCols !== []) {
                $assignments = implode(', ', array_map(
                    fn (string $c): string => "`{$c}` = VALUES(`{$c}`)",
                    $updateCols
                ));
                $sql .= "\nON DUPLICATE KEY UPDATE {$assignments}";
            }
        }

        return $sql.";\n";
    }

    private function quoteSqlValue(\PDO $pdo, mixed $val): string
    {
        if ($val === null) {
            return 'NULL';
        }
        if (is_bool($val)) {
            return $val ? '1' : '0';
        }
        if (is_int($val) || is_float($val)) {
            return (string) $val;
        }
        if (is_array($val) || is_object($val)) {
            $encoded = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $pdo->quote($encoded === false ? '{}' : $encoded);
        }

        return $pdo->quote((string) $val);
    }
}
