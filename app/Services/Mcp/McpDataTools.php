<?php
namespace App\Services\Mcp;

use App\Services\ActivityLogger;
use App\Services\Database;
use PDO;

/**
 * Database tools for the AI Connector. Every table/column decision goes
 * through McpPolicy; every write is one row, by primary key, in a transaction,
 * with the before/after row written to activity_log.
 */
class McpDataTools
{
    public const MAX_ROWS = 200;
    public const MAX_QUERY_ROWS = 500;
    public const QUERY_TIMEOUT_SECONDS = 10;
    private const MAX_CELL_CHARS = 20000;

    private static ?array $schema = null;

    // ── Schema ────────────────────────────────────────────────────────────

    /** @return array<string, array{columns: array<string, array>, pk: string[], rows: int, type: string}> */
    public static function schema(bool $refresh = false): array
    {
        if (self::$schema !== null && !$refresh) {
            return self::$schema;
        }
        $pdo = self::pdo();
        $tables = [];
        $rows = $pdo->query("SELECT TABLE_NAME, TABLE_TYPE, TABLE_ROWS FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $tables[(string) $r['TABLE_NAME']] = [
                'columns' => [],
                'pk' => [],
                'rows' => (int) ($r['TABLE_ROWS'] ?? 0),
                'type' => (string) $r['TABLE_TYPE'] === 'VIEW' ? 'view' : 'table',
            ];
        }
        $cols = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY, EXTRA
                               FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cols as $c) {
            $t = (string) $c['TABLE_NAME'];
            if (!isset($tables[$t])) {
                continue;
            }
            $name = (string) $c['COLUMN_NAME'];
            $tables[$t]['columns'][$name] = [
                'type' => (string) $c['COLUMN_TYPE'],
                'data_type' => strtolower((string) $c['DATA_TYPE']),
                'nullable' => $c['IS_NULLABLE'] === 'YES',
                'default' => $c['COLUMN_DEFAULT'],
                'key' => (string) $c['COLUMN_KEY'],
                'extra' => (string) $c['EXTRA'],
            ];
            if ($c['COLUMN_KEY'] === 'PRI') {
                $tables[$t]['pk'][] = $name;
            }
        }
        return self::$schema = $tables;
    }

    /** All secret-looking column names in the schema (for the SQL guard). */
    public static function secretColumns(): array
    {
        $out = [];
        foreach (self::schema() as $info) {
            foreach (array_keys($info['columns']) as $col) {
                if (McpPolicy::isSecretColumn($col)) {
                    $out[strtolower($col)] = true;
                }
            }
        }
        return array_keys($out);
    }

    public static function tablesWithSecrets(): array
    {
        $out = [];
        foreach (self::schema() as $table => $info) {
            foreach (array_keys($info['columns']) as $col) {
                if (McpPolicy::isSecretColumn($col)) {
                    $out[] = $table;
                    break;
                }
            }
        }
        return $out;
    }

    public static function table(string $table, bool $forWrite = false): array
    {
        if (!McpPolicy::isValidIdentifier($table)) {
            throw new McpToolError('Invalid table name.');
        }
        $schema = self::schema();
        // Case-insensitive lookup; use the real name from here on.
        $real = null;
        foreach (array_keys($schema) as $name) {
            if (strcasecmp($name, $table) === 0) {
                $real = $name;
                break;
            }
        }
        if ($real === null) {
            throw new McpToolError("Table '{$table}' does not exist. Use list_tables.");
        }
        $access = McpPolicy::tableAccess($real);
        if ($access === McpPolicy::ACCESS_BLOCKED) {
            throw new McpToolError("Table '{$real}' is blocked for the AI Connector (credentials/sessions).");
        }
        if ($forWrite && $access !== McpPolicy::ACCESS_READWRITE) {
            throw new McpToolError("Table '{$real}' is read-only for the AI Connector (logs and access control can't be changed here).");
        }
        if ($forWrite && $schema[$real]['type'] === 'view') {
            throw new McpToolError("'{$real}' is a view; write to its base table instead.");
        }
        return ['name' => $real] + $schema[$real];
    }

    private static function column(array $table, string $column, bool $forWrite = false): string
    {
        foreach (array_keys($table['columns']) as $name) {
            if (strcasecmp($name, $column) === 0) {
                if (McpPolicy::isSecretColumn($name)) {
                    throw new McpToolError("Column '{$name}' holds secrets and is not available to the AI Connector.");
                }
                if ($forWrite && stripos($table['columns'][$name]['extra'], 'GENERATED') !== false) {
                    throw new McpToolError("Column '{$name}' is generated and cannot be written.");
                }
                return $name;
            }
        }
        throw new McpToolError("Column '{$column}' does not exist on '{$table['name']}'. Use describe_table.");
    }

    // ── Read tools ────────────────────────────────────────────────────────

    public static function listTables(array $args): array
    {
        $filter = strtolower(trim((string) ($args['filter'] ?? '')));
        $out = [];
        foreach (self::schema() as $name => $info) {
            if ($filter !== '' && !str_contains(strtolower($name), $filter)) {
                continue;
            }
            $out[] = [
                'table' => $name,
                'access' => McpPolicy::tableAccess($name),
                'approx_rows' => $info['rows'],
                'type' => $info['type'],
            ];
        }
        return ['tables' => $out, 'count' => count($out)];
    }

    public static function describeTable(array $args): array
    {
        $t = self::table((string) ($args['table'] ?? ''));
        $columns = [];
        foreach ($t['columns'] as $name => $c) {
            $secret = McpPolicy::isSecretColumn($name);
            $columns[] = [
                'name' => $name,
                'type' => $c['type'],
                'nullable' => $c['nullable'],
                'default' => $c['default'],
                'key' => $c['key'],
                'extra' => $c['extra'],
                'redacted' => $secret,
            ];
        }
        $fk = self::pdo()->prepare('SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND REFERENCED_TABLE_NAME IS NOT NULL');
        $fk->execute(['t' => $t['name']]);
        $refs = self::pdo()->prepare('SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = :t');
        $refs->execute(['t' => $t['name']]);
        $access = McpPolicy::tableAccess($t['name']);
        return [
            'table' => $t['name'],
            'access' => $access,
            'primary_key' => $t['pk'],
            'approx_rows' => $t['rows'],
            'columns' => $columns,
            'foreign_keys' => $fk->fetchAll(PDO::FETCH_ASSOC),
            'referenced_by' => $refs->fetchAll(PDO::FETCH_ASSOC),
            'notes' => $t['name'] === 'settings_global'
                ? 'Rows in the security, mcp and migrations categories and encrypted values are read-only.'
                : null,
        ];
    }

    public static function getRows(array $args): array
    {
        $t = self::table((string) ($args['table'] ?? ''));
        $limit = max(1, min(self::MAX_ROWS, (int) ($args['limit'] ?? 50)));
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $params = [];
        $where = self::buildWhere($t, (array) ($args['where'] ?? []), $params);

        $select = '*';
        if (!empty($args['columns']) && is_array($args['columns'])) {
            $cols = [];
            foreach ($args['columns'] as $col) {
                $cols[] = '`' . self::column($t, (string) $col) . '`';
            }
            $select = implode(', ', $cols);
        }
        $order = '';
        if (!empty($args['order_by'])) {
            $col = self::column($t, (string) $args['order_by']);
            $dir = strtoupper((string) ($args['order_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
            $order = " ORDER BY `{$col}` {$dir}";
        } elseif ($t['pk']) {
            $order = ' ORDER BY `' . $t['pk'][0] . '` DESC';
        }
        $sql = "SELECT {$select} FROM `{$t['name']}`" . ($where !== '' ? " WHERE {$where}" : '') . $order . " LIMIT {$limit} OFFSET {$offset}";
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = array_map(fn ($r) => self::presentRow($t['name'], $r), $stmt->fetchAll(PDO::FETCH_ASSOC));

        $countStmt = self::pdo()->prepare("SELECT COUNT(*) FROM `{$t['name']}`" . ($where !== '' ? " WHERE {$where}" : ''));
        $countStmt->execute($params);
        return [
            'table' => $t['name'],
            'total_matching' => (int) $countStmt->fetchColumn(),
            'offset' => $offset,
            'returned' => count($rows),
            'rows' => $rows,
        ];
    }

    private static function buildWhere(array $t, array $where, array &$params): string
    {
        $clauses = [];
        $i = 0;
        foreach ($where as $column => $cond) {
            $col = self::column($t, (string) $column);
            $op = '=';
            $value = $cond;
            if (is_array($cond) && array_key_exists('op', $cond)) {
                $op = strtolower((string) $cond['op']);
                $value = $cond['value'] ?? null;
            }
            $p = 'w' . $i++;
            switch ($op) {
                case '=': case '!=': case '<': case '<=': case '>': case '>=':
                    if ($value === null) {
                        $clauses[] = $op === '!=' ? "`{$col}` IS NOT NULL" : "`{$col}` IS NULL";
                        break;
                    }
                    $sqlOp = $op === '!=' ? '<>' : $op;
                    $clauses[] = "`{$col}` {$sqlOp} :{$p}";
                    $params[$p] = self::scalar($value);
                    break;
                case 'like':
                    $clauses[] = "`{$col}` LIKE :{$p}";
                    $params[$p] = (string) $value;
                    break;
                case 'in':
                    $list = array_values((array) $value);
                    if (!$list || count($list) > 500) {
                        throw new McpToolError("'in' needs 1–500 values.");
                    }
                    $names = [];
                    foreach ($list as $j => $v) {
                        $names[] = ":{$p}_{$j}";
                        $params["{$p}_{$j}"] = self::scalar($v);
                    }
                    $clauses[] = "`{$col}` IN (" . implode(', ', $names) . ')';
                    break;
                case 'is_null':
                    $clauses[] = "`{$col}` IS NULL";
                    break;
                case 'not_null':
                    $clauses[] = "`{$col}` IS NOT NULL";
                    break;
                default:
                    throw new McpToolError("Unknown operator '{$op}'. Use =, !=, <, <=, >, >=, like, in, is_null, not_null.");
            }
        }
        return implode(' AND ', $clauses);
    }

    public static function query(array $args): array
    {
        $sql = (string) ($args['sql'] ?? '');
        $limit = max(1, min(self::MAX_QUERY_ROWS, (int) ($args['limit'] ?? 100)));
        $reason = McpPolicy::sqlRejectReason($sql, self::secretColumns(), self::tablesWithSecrets());
        if ($reason !== null) {
            throw new McpToolError($reason);
        }
        $pdo = self::pdo();
        foreach (['SET SESSION max_execution_time = ' . (self::QUERY_TIMEOUT_SECONDS * 1000), 'SET SESSION max_statement_time = ' . self::QUERY_TIMEOUT_SECONDS] as $timeoutSql) {
            try {
                $pdo->exec($timeoutSql);
            } catch (\Throwable $e) {
                // MySQL knows one, MariaDB the other.
            }
        }
        $rows = [];
        $truncated = false;
        $columns = [];
        $pdo->exec('START TRANSACTION READ ONLY');
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $stmt = $pdo->query(rtrim(trim($sql), ';'));
            for ($i = 0; $i < $stmt->columnCount(); $i++) {
                $meta = $stmt->getColumnMeta($i);
                $columns[] = (string) ($meta['name'] ?? ('col' . $i));
            }
            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                if (count($rows) >= $limit) {
                    $truncated = true;
                    break;
                }
                $assoc = [];
                foreach ($row as $idx => $value) {
                    $name = $columns[$idx] ?? ('col' . $idx);
                    // Duplicate names (joins) get a suffix rather than overwriting.
                    $key = array_key_exists($name, $assoc) ? $name . '#' . $idx : $name;
                    $assoc[$key] = $value;
                }
                $rows[] = self::presentRow('', $assoc);
            }
            $stmt->closeCursor();
        } catch (\PDOException $e) {
            throw new McpToolError('SQL error: ' . $e->getMessage());
        } finally {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable $e) {
            }
            foreach (['SET SESSION max_execution_time = 0', 'SET SESSION max_statement_time = 0'] as $resetSql) {
                try {
                    $pdo->exec($resetSql);
                } catch (\Throwable $e) {
                }
            }
        }
        return [
            'columns' => $columns,
            'returned' => count($rows),
            'truncated' => $truncated,
            'rows' => $rows,
        ];
    }

    // ── Write tools ───────────────────────────────────────────────────────

    public static function insertRow(array $args, array $ctx): array
    {
        $t = self::table((string) ($args['table'] ?? ''), true);
        $values = self::writableValues($t, (array) ($args['values'] ?? []));
        if (!$values) {
            throw new McpToolError('values must name at least one column.');
        }
        self::assertRowAllowed($t['name'], $values);
        $dryRun = !empty($args['dry_run']);
        if ($dryRun) {
            return ['dry_run' => true, 'table' => $t['name'], 'would_insert' => self::presentRow($t['name'], $values)];
        }
        self::assertWriteBudget($ctx);
        $pdo = self::pdo();
        $cols = array_keys($values);
        $sql = "INSERT INTO `{$t['name']}` (`" . implode('`, `', $cols) . '`) VALUES (:' . implode(', :', array_map(fn ($i) => 'v' . $i, array_keys($cols))) . ')';
        $params = [];
        foreach ($cols as $i => $col) {
            $params['v' . $i] = $values[$col];
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare($sql)->execute($params);
            $insertId = $pdo->lastInsertId();
            $key = [];
            foreach ($t['pk'] as $pk) {
                $key[$pk] = $values[$pk] ?? $insertId;
            }
            $after = $key ? self::fetchByKey($t, $key) : $values;
            self::logWrite($ctx, 'mcp.row_inserted', $t['name'], $key, null, $after);
            $pdo->commit();
        } catch (\PDOException $e) {
            $pdo->rollBack();
            throw new McpToolError('Insert failed: ' . $e->getMessage());
        }
        return ['inserted' => true, 'table' => $t['name'], 'key' => $key, 'row' => self::presentRow($t['name'], $after ?? [])];
    }

    public static function updateRow(array $args, array $ctx): array
    {
        $t = self::table((string) ($args['table'] ?? ''), true);
        $key = self::keyFor($t, (array) ($args['key'] ?? []));
        $changes = self::writableValues($t, (array) ($args['changes'] ?? []));
        if (!$changes) {
            throw new McpToolError('changes must name at least one column.');
        }
        $dryRun = !empty($args['dry_run']);
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $before = self::fetchByKey($t, $key, true);
            if (!$before) {
                throw new McpToolError('No row matches that key.');
            }
            self::assertRowAllowed($t['name'], $before);
            self::assertRowAllowed($t['name'], array_merge($before, $changes));
            $diff = [];
            foreach ($changes as $col => $value) {
                if ((string) ($before[$col] ?? '') !== (string) ($value ?? '') || ($before[$col] === null) !== ($value === null)) {
                    $diff[$col] = ['from' => $before[$col] ?? null, 'to' => $value];
                }
            }
            if ($dryRun || !$diff) {
                $pdo->rollBack();
                return ['dry_run' => $dryRun, 'table' => $t['name'], 'key' => $key, 'changes' => self::presentDiff($diff), 'note' => $diff ? null : 'Nothing would change.'];
            }
            self::assertWriteBudget($ctx);
            $sets = [];
            $params = [];
            $i = 0;
            foreach ($diff as $col => $pair) {
                $sets[] = "`{$col}` = :s" . $i;
                $params['s' . $i++] = $pair['to'];
            }
            [$whereSql, $whereParams] = self::keyWhere($key);
            $stmt = $pdo->prepare("UPDATE `{$t['name']}` SET " . implode(', ', $sets) . " WHERE {$whereSql} LIMIT 1");
            $stmt->execute($params + $whereParams);
            $after = self::fetchByKey($t, $key);
            self::logWrite($ctx, 'mcp.row_updated', $t['name'], $key, $before, $after);
            $pdo->commit();
        } catch (McpToolError $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new McpToolError('Update failed: ' . $e->getMessage());
        }
        return ['updated' => true, 'table' => $t['name'], 'key' => $key, 'changes' => self::presentDiff($diff)];
    }

    public static function deleteRow(array $args, array $ctx): array
    {
        $t = self::table((string) ($args['table'] ?? ''), true);
        $key = self::keyFor($t, (array) ($args['key'] ?? []));
        $dryRun = !empty($args['dry_run']);
        if (!$dryRun && ($args['confirm'] ?? false) !== true) {
            throw new McpToolError('delete_row needs confirm: true (or dry_run: true to preview).');
        }
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $before = self::fetchByKey($t, $key, true);
            if (!$before) {
                throw new McpToolError('No row matches that key.');
            }
            self::assertRowAllowed($t['name'], $before);
            if ($dryRun) {
                $pdo->rollBack();
                return ['dry_run' => true, 'table' => $t['name'], 'key' => $key, 'would_delete' => self::presentRow($t['name'], $before)];
            }
            self::assertWriteBudget($ctx);
            [$whereSql, $whereParams] = self::keyWhere($key);
            $pdo->prepare("DELETE FROM `{$t['name']}` WHERE {$whereSql} LIMIT 1")->execute($whereParams);
            self::logWrite($ctx, 'mcp.row_deleted', $t['name'], $key, $before, null);
            $pdo->commit();
        } catch (McpToolError $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new McpToolError('Delete failed: ' . $e->getMessage() . ' (other rows may reference this one; see describe_table referenced_by).');
        }
        return ['deleted' => true, 'table' => $t['name'], 'key' => $key, 'deleted_row' => self::presentRow($t['name'], $before)];
    }

    // ── Write helpers ─────────────────────────────────────────────────────

    private static function writableValues(array $t, array $values): array
    {
        $out = [];
        foreach ($values as $column => $value) {
            $col = self::column($t, (string) $column, true);
            $out[$col] = self::dbValue($value);
        }
        return $out;
    }

    private static function keyFor(array $t, array $key): array
    {
        if (!$t['pk']) {
            throw new McpToolError("Table '{$t['name']}' has no primary key, so single rows can't be addressed safely.");
        }
        $out = [];
        foreach ($t['pk'] as $pk) {
            $found = false;
            foreach ($key as $k => $v) {
                if (strcasecmp((string) $k, $pk) === 0) {
                    $out[$pk] = self::scalar($v);
                    $found = true;
                }
            }
            if (!$found) {
                throw new McpToolError("key must give the full primary key: " . implode(', ', $t['pk']) . '.');
            }
        }
        if (count($key) !== count($t['pk'])) {
            throw new McpToolError("key must contain only the primary key columns: " . implode(', ', $t['pk']) . '.');
        }
        return $out;
    }

    private static function keyWhere(array $key): array
    {
        $parts = [];
        $params = [];
        $i = 0;
        foreach ($key as $col => $value) {
            $parts[] = "`{$col}` = :k" . $i;
            $params['k' . $i++] = $value;
        }
        return [implode(' AND ', $parts), $params];
    }

    private static function fetchByKey(array $t, array $key, bool $forUpdate = false): ?array
    {
        [$whereSql, $params] = self::keyWhere($key);
        $stmt = self::pdo()->prepare("SELECT * FROM `{$t['name']}` WHERE {$whereSql} LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function assertRowAllowed(string $table, array $row): void
    {
        $reason = McpPolicy::rowWriteBlockReason($table, $row);
        if ($reason !== null) {
            throw new McpToolError($reason);
        }
    }

    private static function assertWriteBudget(array $ctx): void
    {
        $limit = McpAuthService::settings()['daily_write_limit'];
        if ($limit <= 0) {
            return;
        }
        // activity_log.created_at is stamped by MySQL NOW(), so count against
        // the database clock (it can differ from PHP's timezone).
        $stmt = self::pdo()->prepare("SELECT COUNT(*) FROM activity_log WHERE actor_id = :u AND action IN ('mcp.row_inserted','mcp.row_updated','mcp.row_deleted') AND created_at >= NOW() - INTERVAL 1 DAY");
        $stmt->execute(['u' => (int) $ctx['user']['id']]);
        if ((int) $stmt->fetchColumn() >= $limit) {
            throw new McpToolError("Daily write limit reached ({$limit} rows in 24 hours). A webmaster can raise mcp.daily_write_limit.");
        }
    }

    private static function logWrite(array $ctx, string $action, string $table, array $key, ?array $before, ?array $after): void
    {
        $redact = fn (?array $r) => $r === null ? null : McpPolicy::redactRow($table, $r);
        $memberId = null;
        if ($table === 'members' && isset($key['id'])) {
            $memberId = (int) $key['id'];
        } elseif (isset(($after ?? $before ?? [])['member_id'])) {
            $memberId = (int) ($after ?? $before)['member_id'] ?: null;
        }
        ActivityLogger::log('admin', (int) $ctx['user']['id'], $memberId, $action, [
            'target_type' => $table,
            'target_id' => count($key) === 1 && is_numeric(reset($key)) ? (int) reset($key) : null,
            'key' => $key,
            'before' => $redact($before),
            'after' => $redact($after),
            'via' => 'mcp',
            'client' => $ctx['client_name'] ?? '',
            'token_family' => $ctx['family_id'] ?? '',
        ]);
    }

    // ── Value helpers ─────────────────────────────────────────────────────

    private static function scalar($value)
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_array($value) || is_object($value)) {
            throw new McpToolError('Filter and key values must be scalars.');
        }
        return $value;
    }

    private static function dbValue($value)
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return $value;
    }

    public static function presentRow(string $table, array $row): array
    {
        $row = McpPolicy::redactRow($table, $row);
        foreach ($row as $k => $v) {
            if (is_string($v) && strlen($v) > self::MAX_CELL_CHARS) {
                $row[$k] = substr($v, 0, self::MAX_CELL_CHARS) . '… [truncated, ' . strlen($v) . ' bytes]';
            } elseif (is_string($v) && !mb_check_encoding($v, 'UTF-8')) {
                $row[$k] = '[binary ' . strlen($v) . ' bytes]';
            }
        }
        return $row;
    }

    private static function presentDiff(array $diff): array
    {
        $out = [];
        foreach ($diff as $col => $pair) {
            $out[$col] = McpPolicy::isSecretColumn((string) $col) ? ['from' => McpPolicy::REDACTED, 'to' => McpPolicy::REDACTED] : $pair;
        }
        return $out;
    }

    private static function pdo(): PDO
    {
        return Database::connection();
    }
}
