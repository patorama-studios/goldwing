<?php
namespace App\Services\Mcp;

use App\Services\AuditHubService;
use App\Services\Database;
use App\Services\LogViewerService;
use PDO;

/**
 * Activity and log reading for the AI Connector (scope logs:read).
 * Log tables have drifted over the years, so columns are taken from the live
 * schema rather than hard-coded: each log names its table and preferred
 * time column, and search runs over its text columns.
 */
class McpLogTools
{
    public const MAX_ROWS = 200;
    private const EMAIL_BODY_CHARS = 8000;

    /** log name => [table, description, extra where (static SQL), hidden columns unless asked] */
    public const LOGS = [
        'email' => ['email_log', 'Every email the site sent or tried to send (recipient, subject, sent flag; body with include_body).', null, ['body']],
        'sms' => ['sms_log', 'SMS messages sent.', null, []],
        'activity' => ['activity_log', 'Admin, member and system actions (logins, payments, edits, MCP calls).', null, []],
        'mcp' => ['activity_log', 'AI Connector activity only (mcp.* actions).', "action LIKE 'mcp.%'", []],
        'settings_audit' => ['audit_log', 'Settings changes with before/after diffs.', null, []],
        'admin_audit' => ['audit_logs', 'Older admin action log.', null, []],
        'logins' => ['user_logins', 'Successful sign-ins.', null, []],
        'login_attempts' => ['login_attempts', 'Sign-in attempts, including failures.', null, []],
        'webhooks' => ['webhook_events', 'Stripe webhook events received.', null, ['payload', 'payload_json']],
        'stripe_errors' => ['stripe_errors', 'Stripe API errors logged by the site.', null, []],
        'page_views' => ['page_views', 'Pages viewed by signed-in users.', null, []],
        'downloads' => ['downloads_log', 'File downloads.', null, []],
        'store_order_events' => ['store_order_events', 'Store order history events.', null, []],
        'wings_sends' => ['wings_sends', 'Wings magazine email sends.', null, []],
    ];

    private const TIME_COLUMNS = ['created_at', 'attempted_at', 'occurred_at', 'received_at', 'sent_at', 'viewed_at', 'logged_at'];

    public static function readLog(array $args): array
    {
        $name = (string) ($args['log'] ?? '');
        if ($name === 'audit') {
            return self::readAuditHub($args);
        }
        if (!isset(self::LOGS[$name])) {
            throw new McpToolError('Unknown log. Choose one of: audit, ' . implode(', ', array_keys(self::LOGS)) . '.');
        }
        [$tableName, , $extraWhere, $hidden] = self::LOGS[$name];
        $schema = McpDataTools::schema();
        if (!isset($schema[$tableName])) {
            throw new McpToolError("The {$tableName} table does not exist on this site.");
        }
        $columns = $schema[$tableName]['columns'];
        $timeCol = null;
        foreach (self::TIME_COLUMNS as $candidate) {
            if (isset($columns[$candidate])) {
                $timeCol = $candidate;
                break;
            }
        }
        $limit = max(1, min(self::MAX_ROWS, (int) ($args['limit'] ?? 50)));
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $includeBody = !empty($args['include_body']);

        $where = [];
        $params = [];
        if ($extraWhere !== null) {
            $where[] = $extraWhere;
        }
        if ($timeCol !== null) {
            if (($since = self::parseTime($args['since'] ?? null)) !== null) {
                $where[] = "`{$timeCol}` >= :since";
                $params['since'] = $since;
            }
            if (($until = self::parseTime($args['until'] ?? null, true)) !== null) {
                $where[] = "`{$timeCol}` <= :until";
                $params['until'] = $until;
            }
        }
        $search = trim((string) ($args['search'] ?? ''));
        if ($search !== '') {
            $or = [];
            $i = 0;
            foreach ($columns as $col => $info) {
                if (McpPolicy::isSecretColumn($col)) {
                    continue;
                }
                if (in_array($info['data_type'], ['varchar', 'char', 'text', 'mediumtext', 'longtext', 'tinytext', 'json', 'enum'], true)) {
                    $or[] = "`{$col}` LIKE :q{$i}";
                    $params['q' . $i++] = '%' . $search . '%';
                }
            }
            if ($or) {
                $where[] = '(' . implode(' OR ', $or) . ')';
            }
        }
        // Simple equality filters on any (non-secret) column, e.g. {"action": "security.login_failed"}.
        foreach ((array) ($args['filters'] ?? []) as $col => $value) {
            $real = null;
            foreach (array_keys($columns) as $c) {
                if (strcasecmp($c, (string) $col) === 0) {
                    $real = $c;
                }
            }
            if ($real === null || McpPolicy::isSecretColumn($real) || is_array($value) || is_object($value)) {
                throw new McpToolError("Can't filter {$name} on '{$col}'.");
            }
            $p = 'f' . count($params);
            $where[] = "`{$real}` = :{$p}";
            $params[$p] = is_bool($value) ? (int) $value : $value;
        }

        $select = [];
        foreach (array_keys($columns) as $col) {
            if (in_array($col, $hidden, true) && !$includeBody) {
                continue;
            }
            $select[] = "`{$col}`";
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $order = $timeCol !== null ? "`{$timeCol}` DESC" : (isset($columns['id']) ? '`id` DESC' : '1');
        if (isset($columns['id']) && $timeCol !== null) {
            $order .= ', `id` DESC';
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT ' . implode(', ', $select) . " FROM `{$tableName}`{$whereSql} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($includeBody) {
                foreach ($hidden as $h) {
                    if (isset($row[$h]) && is_string($row[$h]) && strlen($row[$h]) > self::EMAIL_BODY_CHARS) {
                        $row[$h] = substr($row[$h], 0, self::EMAIL_BODY_CHARS) . '… [truncated]';
                    }
                }
            }
            $rows[] = McpDataTools::presentRow($tableName, self::decodeJsonColumns($row));
        }
        $count = $pdo->prepare("SELECT COUNT(*) FROM `{$tableName}`{$whereSql}");
        $count->execute($params);
        return [
            'log' => $name,
            'table' => $tableName,
            'time_column' => $timeCol,
            'total_matching' => (int) $count->fetchColumn(),
            'offset' => $offset,
            'returned' => count($rows),
            'rows' => $rows,
        ];
    }

    private static function readAuditHub(array $args): array
    {
        $filters = [];
        foreach (['source', 'action', 'actor', 'search'] as $k) {
            if (!empty($args[$k]) && is_string($args[$k])) {
                $filters[$k] = $args[$k];
            }
        }
        if (($since = self::parseTime($args['since'] ?? null)) !== null) {
            $filters['start'] = substr($since, 0, 10);
        }
        if (($until = self::parseTime($args['until'] ?? null, true)) !== null) {
            $filters['end'] = substr($until, 0, 10);
        }
        $limit = max(1, min(self::MAX_ROWS, (int) ($args['limit'] ?? 50)));
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $result = AuditHubService::query($filters, $limit, $offset);
        $rows = [];
        foreach ($result['rows'] as $row) {
            $rows[] = McpDataTools::presentRow('', self::decodeJsonColumns($row));
        }
        return [
            'log' => 'audit',
            'sources' => $result['available_sources'] ?? [],
            'total_matching' => $result['total'],
            'offset' => $offset,
            'returned' => count($rows),
            'rows' => $rows,
        ];
    }

    public static function readSystemLog(array $args): array
    {
        $lines = max(1, min(2000, (int) ($args['lines'] ?? 200)));
        $contains = trim((string) ($args['contains'] ?? ''));
        // Read more than asked when filtering, so a filter still finds matches.
        $tail = LogViewerService::readTail($contains !== '' ? 5000 : $lines, 2000000);
        $all = $tail['content'] !== '' ? preg_split('/\r\n|\r|\n/', $tail['content']) : [];
        if ($contains !== '') {
            $all = array_values(array_filter($all, fn ($l) => stripos($l, $contains) !== false));
        }
        $all = array_slice($all, -$lines);
        return [
            'file' => 'app/storage/logs/system.log',
            'size_bytes' => $tail['size'],
            'error' => $tail['error'],
            'returned_lines' => count($all),
            'lines' => $all,
        ];
    }

    public static function activitySummary(array $args): array
    {
        $pdo = Database::connection();
        $schema = McpDataTools::schema();
        $counts = [];
        foreach (self::LOGS as $name => [$table, $description, $extraWhere]) {
            if (!isset($schema[$table])) {
                continue;
            }
            $timeCol = null;
            foreach (self::TIME_COLUMNS as $c) {
                if (isset($schema[$table]['columns'][$c])) {
                    $timeCol = $c;
                    break;
                }
            }
            if ($timeCol === null) {
                continue;
            }
            $extra = $extraWhere !== null ? " AND {$extraWhere}" : '';
            try {
                $stmt = $pdo->query("SELECT
                        SUM(`{$timeCol}` >= NOW() - INTERVAL 1 DAY) AS last_24h,
                        COUNT(*) AS last_7d,
                        MAX(`{$timeCol}`) AS latest
                    FROM `{$table}` WHERE `{$timeCol}` >= NOW() - INTERVAL 7 DAY{$extra}");
                $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $counts[$name] = [
                    'description' => $description,
                    'last_24h' => (int) ($r['last_24h'] ?? 0),
                    'last_7d' => (int) ($r['last_7d'] ?? 0),
                    'latest_in_7d' => $r['latest'] ?? null,
                ];
            } catch (\Throwable $e) {
                $counts[$name] = ['error' => $e->getMessage()];
            }
        }
        $extra = [];
        if (isset($schema['email_log']['columns']['sent'])) {
            $stmt = $pdo->query('SELECT SUM(sent = 1) AS sent, SUM(sent = 0) AS failed FROM email_log WHERE created_at >= NOW() - INTERVAL 7 DAY');
            $extra['emails_last_7d'] = array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC) ?: []);
        }
        if (isset($schema['user_logins'])) {
            $stmt = $pdo->query('SELECT l.created_at, l.ip_address, u.name, u.email FROM user_logins l LEFT JOIN users u ON u.id = l.user_id ORDER BY l.created_at DESC LIMIT 10');
            $extra['recent_sign_ins'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return [
            'generated_at' => date('c'),
            'database_now' => $pdo->query('SELECT NOW()')->fetchColumn(),
            'note' => 'Log times are as stored by the database (most rows use the database clock, database_now).',
            'logs' => $counts,
        ] + $extra;
    }

    /** Accepts 2026-12-01, 2026-12-01 13:00, ISO 8601, or relative 30m / 24h / 7d. */
    public static function parseTime($value, bool $endOfDay = false): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^(\d+)\s*([mhd])$/i', $value, $m)) {
            // Relative to the database clock: log rows are stamped with NOW().
            $mult = ['m' => 60, 'h' => 3600, 'd' => 86400][strtolower($m[2])];
            return date('Y-m-d H:i:s', self::dbNow() - (int) $m[1] * $mult);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
        }
        $ts = strtotime($value);
        if ($ts === false) {
            throw new McpToolError("Couldn't read the time '{$value}'. Use 2026-12-01, 2026-12-01 13:00, or 24h / 7d.");
        }
        return date('Y-m-d H:i:s', $ts);
    }

    /** Current database time as a Unix-style timestamp in PHP's frame. */
    public static function dbNow(): int
    {
        static $offset = null;
        if ($offset === null) {
            $dbNow = strtotime((string) Database::connection()->query('SELECT NOW()')->fetchColumn());
            $offset = $dbNow !== false ? $dbNow - time() : 0;
        }
        return time() + $offset;
    }

    private static function decodeJsonColumns(array $row): array
    {
        foreach (['metadata', 'metadata_json', 'diff_json'] as $col) {
            if (isset($row[$col]) && is_string($row[$col]) && $row[$col] !== '') {
                $decoded = json_decode($row[$col], true);
                if (is_array($decoded)) {
                    $row[$col] = McpPolicy::redactRow('', $decoded);
                }
            }
        }
        return $row;
    }
}
