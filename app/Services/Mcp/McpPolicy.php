<?php
namespace App\Services\Mcp;

/**
 * Access rules for the AI Connector (MCP). Pure functions only (no database),
 * so tests/test_mcp_policy.php can check every rule without a server.
 *
 * Tables fall into three classes:
 *   blocked   — never readable or writable (credentials, sessions, MCP tokens)
 *   readonly  — readable, never writable (logs, access-control tables)
 *   readwrite — everything else
 * Within readable tables, columns whose names look like secrets are redacted
 * and never writable. See docs/MCP_CONNECTOR.md for the reasoning.
 */
class McpPolicy
{
    public const ACCESS_BLOCKED = 'blocked';
    public const ACCESS_READONLY = 'readonly';
    public const ACCESS_READWRITE = 'readwrite';

    public const REDACTED = '[redacted]';

    public const SCOPE_READ = 'db:read';
    public const SCOPE_WRITE = 'db:write';
    public const SCOPE_LOGS = 'logs:read';

    /** Scope → permission key a person must hold for a token to use it. */
    public const SCOPE_PERMISSIONS = [
        self::SCOPE_READ => 'admin.mcp.connect',
        self::SCOPE_LOGS => 'admin.mcp.logs',
        self::SCOPE_WRITE => 'admin.mcp.write',
    ];

    public const BLOCKED_TABLES = [
        'sessions',
        'user_2fa',
        'password_resets',
        'stepup_tokens',
        'email_otp_codes',
        'email_otp_trust',
        'trusted_devices',
        'membership_migration_tokens',
        'ai_provider_keys',
        'settings_payments',
        'mcp_oauth_clients',
        'mcp_oauth_codes',
        'mcp_oauth_tokens',
    ];

    public const LOG_TABLES = [
        'activity_log',
        'audit_log',
        'audit_logs',
        'email_log',
        'sms_log',
        'login_attempts',
        'user_logins',
        'webhook_events',
        'stripe_errors',
        'page_views',
        'downloads_log',
        'store_order_events',
        'file_integrity_baseline',
        'wings_sends',
        'wings_send_recipients',
        'tour_test_runs',
        'ai_usage_monthly',
    ];

    public const ACCESS_CONTROL_TABLES = [
        'roles',
        'user_roles',
        'role_permissions',
        'page_role_access',
        'user_security_overrides',
        'security_settings',
    ];

    /** settings_global categories the connector may read but never change. */
    public const PROTECTED_SETTING_CATEGORIES = ['security', 'mcp', 'migrations'];

    private const SECRET_COLUMN_PATTERN = '/(password|secret|token|_encrypted|recovery_code|api_key|totp|fingerprint)/i';

    public static function tableAccess(string $table): string
    {
        $t = strtolower($table);
        if (in_array($t, self::BLOCKED_TABLES, true) || str_starts_with($t, 'mcp_')) {
            return self::ACCESS_BLOCKED;
        }
        if (in_array($t, self::LOG_TABLES, true) || in_array($t, self::ACCESS_CONTROL_TABLES, true)) {
            return self::ACCESS_READONLY;
        }
        return self::ACCESS_READWRITE;
    }

    public static function canRead(string $table): bool
    {
        return self::tableAccess($table) !== self::ACCESS_BLOCKED;
    }

    public static function canWrite(string $table): bool
    {
        return self::tableAccess($table) === self::ACCESS_READWRITE;
    }

    public static function isSecretColumn(string $column): bool
    {
        return (bool) preg_match(self::SECRET_COLUMN_PATTERN, $column);
    }

    /** Replace secret columns (and encrypted settings values) with a marker. */
    public static function redactRow(string $table, array $row): array
    {
        foreach ($row as $col => $value) {
            if ($value !== null && self::isSecretColumn((string) $col)) {
                $row[$col] = self::REDACTED;
            }
        }
        // Encrypted settings values ({"encrypted":true,"value":"..."}) in any
        // table/column, including raw query results where the table is unknown.
        foreach ($row as $col => $value) {
            if (self::isEncryptedJson($value)) {
                $row[$col] = json_encode(['encrypted' => true, 'value' => self::REDACTED]);
            }
        }
        return $row;
    }

    public static function isEncryptedJson($value): bool
    {
        if (!is_string($value) || $value === '' || $value[0] !== '{' || !str_contains($value, 'encrypted')) {
            return false;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) && !empty($decoded['encrypted']);
    }

    /**
     * Row-level write rule. Returns null when allowed, or the reason it is not.
     * $row is the current row (update/delete) or the new values (insert).
     */
    public static function rowWriteBlockReason(string $table, array $row): ?string
    {
        foreach ($row as $value) {
            if (self::isEncryptedJson($value)) {
                return 'Encrypted settings (passwords, keys) cannot be changed through the AI Connector.';
            }
        }
        if (strtolower($table) !== 'settings_global') {
            return null;
        }
        $category = strtolower(trim((string) ($row['category'] ?? '')));
        if (in_array($category, self::PROTECTED_SETTING_CATEGORIES, true)) {
            return "Settings in the '{$category}' category are read-only for the AI Connector. Change them in Admin → Settings.";
        }
        return null;
    }

    /** Scopes a set of granted scopes + held permissions actually allows. */
    public static function effectiveScopes(array $grantedScopes, callable $holdsPermission): array
    {
        $out = [];
        foreach ($grantedScopes as $scope) {
            $perm = self::SCOPE_PERMISSIONS[$scope] ?? null;
            if ($perm !== null && $holdsPermission($perm)) {
                $out[] = $scope;
            }
        }
        // Every useful scope implies being allowed to connect at all.
        if ($out && !$holdsPermission(self::SCOPE_PERMISSIONS[self::SCOPE_READ])) {
            return [];
        }
        return array_values(array_unique($out));
    }

    public static function normaliseScopes(string $scopeString): array
    {
        $known = array_keys(self::SCOPE_PERMISSIONS);
        $parts = preg_split('/\s+/', trim($scopeString)) ?: [];
        $scopes = array_values(array_unique(array_intersect($parts, $known)));
        return $scopes ?: [self::SCOPE_READ, self::SCOPE_LOGS, self::SCOPE_WRITE];
    }

    /**
     * Validate a read-only SQL statement for the `query` tool. Returns null when
     * acceptable, otherwise a human-readable reason. The statement also runs
     * inside START TRANSACTION READ ONLY, so this is a second line of defence
     * and the place where blocked tables / secret columns are enforced.
     *
     * @param string[] $secretColumns      secret column names present in the schema
     * @param string[] $tablesWithSecrets  tables that have at least one secret column
     */
    public static function sqlRejectReason(string $sql, array $secretColumns = [], array $tablesWithSecrets = []): ?string
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return 'Empty query.';
        }
        if (strlen($trimmed) > 20000) {
            return 'Query is too long.';
        }
        $stripped = self::stripSqlLiteralsAndComments($trimmed);
        if (str_contains($stripped, '__MCP_EXECUTABLE_COMMENT__')) {
            return 'MySQL executable comments (/*! … */) are not allowed.';
        }
        $stripped = rtrim(trim($stripped), ';');
        if (str_contains($stripped, ';')) {
            return 'Only one statement per query.';
        }
        if (!preg_match('/^\s*\(*\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH)\b/i', $stripped)) {
            return 'Only SELECT, SHOW, DESCRIBE, EXPLAIN or WITH queries are allowed. Use insert_row / update_row / delete_row to change data.';
        }
        $forbidden = [
            '/\bINTO\s+(OUTFILE|DUMPFILE)\b/i' => 'INTO OUTFILE/DUMPFILE is not allowed.',
            '/\bINTO\s+@/i' => 'SELECT … INTO variables is not allowed.',
            '/\bLOAD_FILE\s*\(/i' => 'LOAD_FILE is not allowed.',
            '/\b(SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK)\s*\(/i' => 'SLEEP/BENCHMARK/locks are not allowed.',
            '/\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\s+MODE\b|\bFOR\s+SHARE\b/i' => 'Locking reads are not allowed.',
        ];
        // SHOW / DESCRIBE cannot write, and SHOW CREATE TABLE is legitimate.
        if (!preg_match('/^\s*(SHOW|DESCRIBE|DESC)\b/i', $stripped)) {
            // INSERT( and REPLACE( are string functions; only the statements are refused.
            $forbidden['/\b(UPDATE|DELETE|ALTER|DROP|CREATE|TRUNCATE|RENAME|GRANT|REVOKE|SET|CALL|DO|HANDLER|LOAD)\b|\b(INSERT|REPLACE)\b(?!\s*\()/i']
                = 'Write or admin keywords are not allowed in query; use the write tools.';
        }
        foreach ($forbidden as $pattern => $reason) {
            if (preg_match($pattern, $stripped)) {
                return $reason;
            }
        }
        // Identifiers with backticks/quotes removed, lower-cased, for name checks.
        $identText = strtolower(str_replace('`', '', $stripped));
        if (preg_match('/\bmcp_[a-z0-9_]+/', $identText)) {
            return 'The connector\'s own token tables cannot be queried.';
        }
        foreach (self::BLOCKED_TABLES as $table) {
            if (preg_match('/\b' . preg_quote($table, '/') . '\b/', $identText)) {
                return "Table '{$table}' is blocked for the AI Connector.";
            }
        }
        foreach ($secretColumns as $column) {
            $column = strtolower((string) $column);
            if ($column !== '' && preg_match('/\b' . preg_quote($column, '/') . '\b/', $identText)) {
                return "Column '{$column}' holds secrets and cannot be used in queries.";
            }
        }
        // SHOW is limited to schema questions: SHOW PROCESSLIST / ENGINE STATUS
        // would expose other connections' statements (session ids included).
        if (preg_match('/^\s*SHOW\b/i', $stripped)
            && !preg_match('/^\s*SHOW\s+(FULL\s+)?(TABLES|COLUMNS|FIELDS|INDEX|INDEXES|KEYS|CREATE\s+TABLE|CREATE\s+VIEW|TABLE\s+STATUS)\b/i', $stripped)) {
            return 'Only SHOW TABLES / COLUMNS / INDEX / CREATE TABLE / TABLE STATUS are allowed.';
        }
        if (preg_match('/\b(performance_schema|mysql|sys)\s*\./', $identText) || preg_match('/\bprocesslist\b/', $identText)) {
            return 'System schemas are not available to the AI Connector.';
        }
        if (preg_match_all('/\binformation_schema\s*\.\s*([a-z_]+)/', $identText, $m)) {
            $allowed = ['tables', 'columns', 'key_column_usage', 'statistics', 'referential_constraints', 'table_constraints', 'views'];
            foreach ($m[1] as $view) {
                if (!in_array($view, $allowed, true)) {
                    return "information_schema.{$view} is not available to the AI Connector.";
                }
            }
        }
        // Secret columns are redacted by *name* in results, so a query must not
        // be able to move them under another name without naming them: no
        // SELECT * / t.* (UNION, derived-table column lists and CTE column
        // lists could otherwise re-label them) on tables that hold secrets.
        $usesSecretTable = false;
        foreach ($tablesWithSecrets as $table) {
            $table = strtolower((string) $table);
            if ($table !== '' && preg_match('/\b' . preg_quote($table, '/') . '\b/', $identText)) {
                $usesSecretTable = $table;
                break;
            }
        }
        if ($usesSecretTable !== false) {
            $noCount = preg_replace('/\bCOUNT\s*\(\s*\*\s*\)/i', 'COUNT(1)', $stripped) ?? $stripped;
            if (preg_match('/(\bSELECT|\bDISTINCT|\bALL|\bSTRAIGHT_JOIN|\bHIGH_PRIORITY|\bSQL_[A-Z_]+|,|\.)\s*\*/i', $noCount)) {
                return "Table '{$usesSecretTable}' has secret columns, so name the columns you want instead of using * (or use get_rows, which redacts automatically).";
            }
        }
        return null;
    }

    /**
     * Blank out string literals and comments so keyword checks only see SQL
     * structure (a WHERE subject LIKE '%delete%' must not be refused). Quoted
     * strings become '' — the content does not matter for these checks.
     */
    public static function stripSqlLiteralsAndComments(string $sql): string
    {
        $out = '';
        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            $c = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($c === '-' && $next === '-') {
                while ($i < $len && $sql[$i] !== "\n") { $i++; }
                $out .= ' ';
                continue;
            }
            if ($c === '#') {
                while ($i < $len && $sql[$i] !== "\n") { $i++; }
                $out .= ' ';
                continue;
            }
            if ($c === '/' && $next === '*') {
                // MySQL executes /*! ... */ "comments" — refuse them by keeping a marker.
                if ($i + 2 < $len && $sql[$i + 2] === '!') {
                    $out .= ' __MCP_EXECUTABLE_COMMENT__ ';
                }
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 2;
                $out .= ' ';
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                $i++;
                while ($i < $len) {
                    if ($sql[$i] === '\\') { $i += 2; continue; }
                    if ($sql[$i] === $quote) {
                        if ($i + 1 < $len && $sql[$i + 1] === $quote) { $i += 2; continue; }
                        break;
                    }
                    $i++;
                }
                $i++;
                $out .= "''";
                continue;
            }
            $out .= $c;
            $i++;
        }
        return $out;
    }

    /** Safe identifier check for table/column names passed by the client. */
    public static function isValidIdentifier(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_]{1,64}$/', $name);
    }

    /** Allow-listed redirect URIs for OAuth clients. */
    public static function isAllowedRedirectUri(string $uri, array $extraAllowed = []): bool
    {
        $uri = trim($uri);
        if ($uri === '' || strlen($uri) > 500) {
            return false;
        }
        $fixed = array_merge([
            'https://claude.ai/api/mcp/auth_callback',
            'https://claude.com/api/mcp/auth_callback',
        ], $extraAllowed);
        if (in_array($uri, $fixed, true)) {
            return true;
        }
        $parts = parse_url($uri);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'http') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        return in_array(strtolower($parts['host'] ?? ''), ['localhost', '127.0.0.1'], true);
    }

    /** RFC 7636 S256 check. */
    public static function pkceMatches(string $verifier, string $challenge): bool
    {
        if (!preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
            return false;
        }
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return hash_equals($challenge, $computed);
    }
}
