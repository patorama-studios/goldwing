<?php
namespace App\Services\Mcp;

use App\Services\ActivityLogger;

/**
 * MCP over Streamable HTTP, stateless JSON responses (no SSE, no sessions).
 * Each POST carries one JSON-RPC 2.0 message; the request context (person,
 * scopes, client) comes from the bearer token, resolved by the endpoint.
 */
class McpServer
{
    public const SERVER_VERSION = '1.2.0';
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private const INSTRUCTIONS = <<<'TXT'
You are connected to the Australian Goldwing Association website (goldwing.org.au) database as a named admin. Everything you do is logged against that person.

- For a person, start with get_member (their whole record in one call); change their details with update_member, which keeps their login in step.
- To find out whether an order was really paid, use check_store_payment (asks Stripe, read-only).
- For anything else, start with list_tables / describe_table, then get_rows (structured, auto-redacted) or query (read-only SQL).
- Writes (update_member, insert_row / update_row / delete_row) change exactly one record by primary key. They write the database directly and do NOT run the site's workflows: no emails, no Stripe charges/refunds, no membership status recalculation, no cache clearing. When a change should trigger those, tell the person to use the admin screen instead.
- Always run a write with dry_run: true first and show the person the change before applying it.
- Logs (read_log, read_system_log, activity_summary) are read-only.
- If the person wants something added or changed on the website itself (a new feature, report, page or tool), offer to send it to the webmaster with suggest_feature. Agree the title and details with them first.
- Columns that hold secrets show as [redacted]; credential/session tables are blocked. Don't try to work around this.
- Log and row times are as stored by the database, mostly stamped by the database clock; whoami shows database_time next to the site's PHP time. Relative times like 24h are measured on the database clock.
TXT;

    public static function tools(): array
    {
        $tableProp = ['type' => 'string', 'description' => 'Table name (see list_tables).'];
        $keyProp = ['type' => 'object', 'description' => 'Primary key, e.g. {"id": 42}. Must contain exactly the primary key column(s).'];
        $timeHelp = 'Start/end time: 2026-12-01, 2026-12-01 13:00, ISO 8601, or relative like 24h / 7d.';
        return [
            [
                'name' => 'whoami',
                'title' => 'Who am I connected as',
                'description' => 'The person this connection acts as, the scopes it has, whether edits are switched on, and when the access token expires.',
                'scope' => null,
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'list_tables',
                'title' => 'List tables',
                'description' => 'Every table with its approximate row count and access level for this connector (readwrite, readonly, blocked).',
                'scope' => McpPolicy::SCOPE_READ,
                'inputSchema' => ['type' => 'object', 'properties' => ['filter' => ['type' => 'string', 'description' => 'Only tables whose name contains this text.']]],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'describe_table',
                'title' => 'Describe a table',
                'description' => 'Columns (type, nullability, default, key), primary key, foreign keys in and out, and which columns are redacted.',
                'scope' => McpPolicy::SCOPE_READ,
                'inputSchema' => ['type' => 'object', 'properties' => ['table' => $tableProp], 'required' => ['table']],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'get_rows',
                'title' => 'Get rows',
                'description' => 'Read rows from one table with simple filters. where is an object of column => value, or column => {"op": "=|!=|<|<=|>|>=|like|in|is_null|not_null", "value": …}. Secret columns are redacted. Max 200 rows per call; use offset to page.',
                'scope' => McpPolicy::SCOPE_READ,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'table' => $tableProp,
                        'where' => ['type' => 'object', 'description' => 'Filters, ANDed together.'],
                        'columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Columns to return (default all).'],
                        'order_by' => ['type' => 'string'],
                        'order_dir' => ['type' => 'string', 'enum' => ['ASC', 'DESC']],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                        'offset' => ['type' => 'integer', 'minimum' => 0],
                    ],
                    'required' => ['table'],
                ],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'query',
                'title' => 'Read-only SQL',
                'description' => 'Run one read-only SQL statement (SELECT, WITH, SHOW TABLES/COLUMNS/INDEX/CREATE TABLE, DESCRIBE, EXPLAIN). Runs in a read-only transaction that is always rolled back, 10-second timeout, max 500 rows. Blocked tables and secret column names are refused; on tables with secret columns name the columns instead of using *.',
                'scope' => McpPolicy::SCOPE_READ,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'sql' => ['type' => 'string'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Rows to return (default 100).'],
                    ],
                    'required' => ['sql'],
                ],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'insert_row',
                'title' => 'Insert a row',
                'description' => 'Insert one row. Writes the database directly (no emails, Stripe or other site workflows run). Use dry_run first. Logged with the full new row.',
                'scope' => McpPolicy::SCOPE_WRITE,
                'write' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'table' => $tableProp,
                        'values' => ['type' => 'object', 'description' => 'column => value. Objects/arrays are stored as JSON; true/false as 1/0.'],
                        'dry_run' => ['type' => 'boolean'],
                    ],
                    'required' => ['table', 'values'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false],
            ],
            [
                'name' => 'update_row',
                'title' => 'Update a row',
                'description' => 'Change columns on exactly one row, found by primary key. Writes the database directly (no emails, Stripe or other site workflows run). Use dry_run first to see the before/after. Logged with the full before and after row.',
                'scope' => McpPolicy::SCOPE_WRITE,
                'write' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'table' => $tableProp,
                        'key' => $keyProp,
                        'changes' => ['type' => 'object', 'description' => 'column => new value.'],
                        'dry_run' => ['type' => 'boolean'],
                    ],
                    'required' => ['table', 'key', 'changes'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true],
            ],
            [
                'name' => 'delete_row',
                'title' => 'Delete a row',
                'description' => 'Delete exactly one row by primary key. Needs confirm: true. The deleted row is kept in activity_log so it can be restored by hand. Use dry_run first.',
                'scope' => McpPolicy::SCOPE_WRITE,
                'write' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'table' => $tableProp,
                        'key' => $keyProp,
                        'confirm' => ['type' => 'boolean'],
                        'dry_run' => ['type' => 'boolean'],
                    ],
                    'required' => ['table', 'key'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true],
            ],
            [
                'name' => 'get_member',
                'title' => 'Get a member\'s full record',
                'description' => 'Find a member by member_id, member_number (e.g. 1234 or 1234.1), email or name, and return their whole record in one call: member row, linked login and roles, household (full member / associates), chapter, membership periods, orders, store orders, payments, refunds, bikes and vehicles, event RSVPs and tickets, AGM registrations, profile change requests, recent activity about them and emails sent to them. If several members match, returns the candidates instead. Secret columns are redacted.',
                'scope' => McpPolicy::SCOPE_READ,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'member_id' => ['type' => 'integer'],
                        'member_number' => ['type' => 'string'],
                        'email' => ['type' => 'string'],
                        'name' => ['type' => 'string', 'description' => 'Part of the first and/or last name.'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Rows per related list (default 25).'],
                        'include_email_bodies' => ['type' => 'boolean'],
                    ],
                ],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'update_member',
                'title' => 'Update a member\'s details',
                'description' => 'Change a member\'s details the way the admin member screen does: only member fields (' . implode(', ', McpMemberTools::updatableFields()) . '), with validation; email must not belong to another member or login; a changed email or name is copied to the member\'s login; a full member\'s chapter change moves their associates too (sync_household_chapter: false to skip). Does NOT send emails or recalculate memberships. Use dry_run first. Logged with before/after against the member.',
                'scope' => McpPolicy::SCOPE_WRITE,
                'write' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'member_id' => ['type' => 'integer'],
                        'changes' => ['type' => 'object', 'description' => 'field => new value, e.g. {"phone": "0400 000 000", "suburb": "Ballarat"}.'],
                        'sync_household_chapter' => ['type' => 'boolean'],
                        'dry_run' => ['type' => 'boolean'],
                    ],
                    'required' => ['member_id', 'changes'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true],
            ],
            [
                'name' => 'check_store_payment',
                'title' => 'Check a store payment with Stripe',
                'description' => 'Has an order really been paid? Finds a store order (or site order) by order_number, order_id or stripe_id (cs_… / pi_…), asks Stripe for its checkout session and payment intent (read-only: nothing is charged, refunded or changed) and compares with the database. Returns a verdict: paid, not_paid, mismatch_paid_in_stripe_not_in_database, mismatch_paid_in_database_not_in_stripe, mismatch_refunded_in_stripe, amount_differs, stripe_not_found, paid_in_database_only. With list_unpaid: true, lists recent orders not marked paid (check_stripe: true also asks Stripe about the newest 10).',
                'scope' => McpPolicy::SCOPE_READ,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_number' => ['type' => 'string'],
                        'order_id' => ['type' => 'integer'],
                        'stripe_id' => ['type' => 'string', 'description' => 'Checkout session (cs_…) or payment intent (pi_…) id.'],
                        'source' => ['type' => 'string', 'enum' => ['store_orders', 'orders'], 'description' => 'Which order table (default: store_orders for order_id, both otherwise).'],
                        'check_stripe' => ['type' => 'boolean', 'description' => 'Default true for one order, false for list_unpaid.'],
                        'list_unpaid' => ['type' => 'boolean'],
                        'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'list_unpaid: how far back (default 30).'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    ],
                ],
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => true],
            ],
            [
                'name' => 'suggest_feature',
                'title' => 'Suggest a feature',
                'description' => 'Send the webmaster a request to add or change something on the website, as the signed-in admin. It is saved with your name, recorded in the Audit Hub, and emailed to the webmaster (never to members). Write a short title and clear details: what it should do, who uses it, where on the site. Confirm the wording with the person before sending. Works even when edits are switched off.',
                'scope' => null,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'maxLength' => 200, 'description' => 'A few words, e.g. "Export chapter members to Excel".'],
                        'details' => ['type' => 'string', 'maxLength' => 5000],
                    ],
                    'required' => ['title', 'details'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false],
            ],
            [
                'name' => 'list_feature_requests',
                'title' => 'List feature requests',
                'description' => 'Feature requests admins have sent, newest first, with who asked, status and the webmaster\'s reply. status: open (default: not done or declined), all, new, planned, in_progress, done, declined. mine: true for only your own.',
                'scope' => null,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => ['open', 'all', 'new', 'planned', 'in_progress', 'done', 'declined']],
                        'mine' => ['type' => 'boolean'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                        'offset' => ['type' => 'integer', 'minimum' => 0],
                    ],
                ],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'update_feature_request',
                'title' => 'Update a feature request',
                'description' => 'Webmaster only (admin.feature_requests.manage): set a request\'s status (new, planned, in_progress, done, declined) and/or the reply shown to the person who asked. Logged in the Audit Hub. Sends no email.',
                'scope' => null,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'status' => ['type' => 'string', 'enum' => array_keys(\App\Services\FeatureRequestService::STATUSES)],
                        'response' => ['type' => 'string', 'maxLength' => 5000],
                    ],
                    'required' => ['id'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true],
            ],
            [
                'name' => 'read_log',
                'title' => 'Read a log',
                'description' => 'Read a site log, newest first. log: audit (unified Audit Hub: activity + settings + admin), '
                    . implode(', ', array_map(fn ($k, $v) => $k . ' (' . rtrim($v[1], '.') . ')', array_keys(McpLogTools::LOGS), McpLogTools::LOGS))
                    . '. Max 200 rows per call.',
                'scope' => McpPolicy::SCOPE_LOGS,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'log' => ['type' => 'string', 'enum' => array_merge(['audit'], array_keys(McpLogTools::LOGS))],
                        'since' => ['type' => 'string', 'description' => $timeHelp],
                        'until' => ['type' => 'string', 'description' => $timeHelp],
                        'search' => ['type' => 'string', 'description' => 'Text to look for in any text column.'],
                        'filters' => ['type' => 'object', 'description' => 'Exact column matches, e.g. {"sent": 0} or {"action": "security.login_failed"}. Not for audit.'],
                        'source' => ['type' => 'string', 'enum' => ['activity', 'settings', 'admin'], 'description' => 'audit only.'],
                        'action' => ['type' => 'string', 'description' => 'audit only: exact action.'],
                        'actor' => ['type' => 'string', 'description' => 'audit only: actor name or email contains.'],
                        'include_body' => ['type' => 'boolean', 'description' => 'email/webhooks: include the message body / payload.'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                        'offset' => ['type' => 'integer', 'minimum' => 0],
                    ],
                    'required' => ['log'],
                ],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'read_system_log',
                'title' => 'Read the PHP error log',
                'description' => 'Tail of the site\'s PHP/system log (app/storage/logs/system.log), optionally only lines containing some text.',
                'scope' => McpPolicy::SCOPE_LOGS,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2000],
                        'contains' => ['type' => 'string'],
                    ],
                ],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'activity_summary',
                'title' => 'Activity summary',
                'description' => 'Counts for every log over the last 24 hours and 7 days, emails sent vs failed, and the 10 most recent sign-ins.',
                'scope' => McpPolicy::SCOPE_LOGS,
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
                'annotations' => ['readOnlyHint' => true],
            ],
        ];
    }

    /** Tools this context may see. */
    public static function toolsFor(array $ctx): array
    {
        $out = [];
        foreach (self::tools() as $tool) {
            if (!self::toolAllowed($tool, $ctx)) {
                continue;
            }
            unset($tool['scope'], $tool['write']);
            $out[] = $tool;
        }
        return $out;
    }

    private static function toolAllowed(array $tool, array $ctx): bool
    {
        if ($tool['scope'] !== null && !in_array($tool['scope'], $ctx['scopes'], true)) {
            return false;
        }
        if (!empty($tool['write']) && !McpAuthService::settings()['write_enabled']) {
            return false;
        }
        return true;
    }

    /**
     * Handle one decoded JSON-RPC message. Returns the response array, or null
     * for notifications (the endpoint answers those with HTTP 202).
     */
    public static function handle($message, array $ctx): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || !isset($message['method']) || !is_string($message['method'])) {
            return self::error($message['id'] ?? null, -32600, 'Invalid Request');
        }
        $isNotification = !array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $method = $message['method'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        if ($isNotification) {
            return null;
        }

        switch ($method) {
            case 'initialize':
                $requested = (string) ($params['protocolVersion'] ?? '');
                $version = in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0];
                return self::result($id, [
                    'protocolVersion' => $version,
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'goldwing', 'title' => 'Goldwing website', 'version' => self::SERVER_VERSION],
                    'instructions' => self::INSTRUCTIONS,
                ]);
            case 'ping':
                return self::result($id, new \stdClass());
            case 'tools/list':
                return self::result($id, ['tools' => self::toolsFor($ctx)]);
            case 'tools/call':
                return self::result($id, self::callTool((string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : [], $ctx));
            case 'resources/list':
                return self::result($id, ['resources' => []]);
            case 'prompts/list':
                return self::result($id, ['prompts' => []]);
            default:
                return self::error($id, -32601, 'Method not found: ' . $method);
        }
    }

    public static function callTool(string $name, array $args, array $ctx): array
    {
        $tool = null;
        foreach (self::tools() as $t) {
            if ($t['name'] === $name) {
                $tool = $t;
            }
        }
        $started = microtime(true);
        try {
            if ($tool === null) {
                throw new McpToolError("Unknown tool '{$name}'.");
            }
            if ($tool['scope'] !== null && !in_array($tool['scope'], $ctx['scopes'], true)) {
                throw new McpToolError("This connection doesn't have the {$tool['scope']} scope. Reconnect and approve it, or ask a webmaster for the permission.");
            }
            if (!empty($tool['write']) && !McpAuthService::settings()['write_enabled']) {
                throw new McpToolError('Edits are switched off for the AI Connector (Admin → System → AI Connector → Allow edits).');
            }
            $data = match ($name) {
                'whoami' => self::whoami($ctx),
                'list_tables' => McpDataTools::listTables($args),
                'describe_table' => McpDataTools::describeTable($args),
                'get_rows' => McpDataTools::getRows($args),
                'query' => McpDataTools::query($args),
                'insert_row' => McpDataTools::insertRow($args, $ctx),
                'update_row' => McpDataTools::updateRow($args, $ctx),
                'delete_row' => McpDataTools::deleteRow($args, $ctx),
                'get_member' => McpMemberTools::getMember($args),
                'update_member' => McpMemberTools::updateMember($args, $ctx),
                'check_store_payment' => McpStoreTools::checkStorePayment($args),
                'suggest_feature' => McpFeatureTools::suggest($args, $ctx),
                'list_feature_requests' => McpFeatureTools::list($args, $ctx),
                'update_feature_request' => McpFeatureTools::update($args, $ctx),
                'read_log' => McpLogTools::readLog($args),
                'read_system_log' => McpLogTools::readSystemLog($args),
                'activity_summary' => McpLogTools::activitySummary($args),
            };
            self::logCall($name, $args, $ctx, true, null, $started, !empty($tool['write']) && empty($args['dry_run']));
            return [
                'content' => [['type' => 'text', 'text' => self::json($data)]],
                'structuredContent' => $data,
                'isError' => false,
            ];
        } catch (McpToolError $e) {
            self::logCall($name, $args, $ctx, false, $e->getMessage(), $started, false);
            return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        } catch (\Throwable $e) {
            error_log('[MCP] ' . $name . ' failed: ' . $e->getMessage());
            self::logCall($name, $args, $ctx, false, 'internal error', $started, false);
            return ['content' => [['type' => 'text', 'text' => 'The tool failed on the server. The error is in the system log.']], 'isError' => true];
        }
    }

    private static function whoami(array $ctx): array
    {
        $s = McpAuthService::settings();
        return [
            'user' => [
                'id' => (int) $ctx['user']['id'],
                'name' => $ctx['user']['name'],
                'email' => $ctx['user']['email'],
                'roles' => $ctx['user']['roles'],
            ],
            'client' => $ctx['client_name'],
            'scopes' => $ctx['scopes'],
            'edits_enabled' => $s['write_enabled'] && in_array(McpPolicy::SCOPE_WRITE, $ctx['scopes'], true),
            'daily_write_limit' => $s['daily_write_limit'],
            'access_token_expires_at' => $ctx['access_expires_at'],
            'site' => McpAuthService::baseUrl(),
            'site_time' => date('Y-m-d H:i:s T'),
            'database_time' => \App\Services\Database::connection()->query('SELECT NOW()')->fetchColumn(),
        ];
    }

    /**
     * Every call goes to activity_log as mcp.tool.<name>. Successful real
     * writes are skipped here because they already log the full row change.
     */
    private static function logCall(string $name, array $args, array $ctx, bool $ok, ?string $error, float $started, bool $skip): void
    {
        if ($skip) {
            return;
        }
        $summary = [];
        foreach ($args as $k => $v) {
            $encoded = is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $summary[$k] = mb_substr((string) $encoded, 0, $k === 'sql' ? 2000 : 300);
        }
        ActivityLogger::log('admin', (int) $ctx['user']['id'], null, 'mcp.tool.' . preg_replace('/[^a-z_]/', '', $name), [
            'ok' => $ok,
            'error' => $error,
            'args' => McpPolicy::redactRow('', $summary),
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'client' => $ctx['client_name'] ?? '',
            'token_family' => $ctx['family_id'] ?? '',
        ]);
    }

    public static function json($data): string
    {
        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function result($id, $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    public static function error($id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
