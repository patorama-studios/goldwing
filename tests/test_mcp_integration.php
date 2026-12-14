<?php
/**
 * End-to-end test of the AI Connector (MCP) against a THROWAWAY database and
 * a local PHP server. It creates users, roles, rows and settings, so it
 * refuses to run unless the database name contains "test".
 *
 *   # 1. a scratch DB with database/schema.sql + migrations applied
 *   # 2. a server:
 *   DB_HOST=127.0.0.1 DB_NAME=gw_test DB_USER=gw DB_PASS=gwpass \
 *     php -S 127.0.0.1:8765 -t public_html tests/mcp_test_router.php
 *   # 3. this test (same DB_* variables):
 *   DB_HOST=127.0.0.1 DB_NAME=gw_test DB_USER=gw DB_PASS=gwpass \
 *     MCP_TEST_BASE_URL=http://127.0.0.1:8765 php tests/test_mcp_integration.php
 */
$base = rtrim((string) getenv('MCP_TEST_BASE_URL'), '/');
$dbName = (string) getenv('DB_NAME');
if ($base === '' || !str_contains(strtolower($dbName), 'test')) {
    fwrite(STDERR, "Refusing to run: set MCP_TEST_BASE_URL and a DB_NAME containing 'test'.\n");
    exit(2);
}

require_once __DIR__ . '/../app/mcp_bootstrap.php';

use App\Services\Mcp\McpAuthService;
use App\Services\SettingsService;

$failures = 0;
$check = function (string $name, bool $ok, $detail = null) use (&$failures): void {
    if ($ok) {
        echo "PASS  {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$name}" . ($detail !== null ? "\n      " . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n";
};

function http(string $method, string $url, $body = null, array $headers = [], bool $form = false): array
{
    $ch = curl_init($url);
    $h = [];
    foreach ($headers as $k => $v) {
        $h[] = $k . ': ' . $v;
    }
    if ($body !== null) {
        if ($form) {
            $payload = http_build_query($body);
            $h[] = 'Content-Type: application/x-www-form-urlencoded';
        } else {
            $payload = json_encode($body);
            $h[] = 'Content-Type: application/json';
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
    ]);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headerText = substr($raw, 0, $headerSize);
    $bodyText = substr($raw, $headerSize);
    $parsed = [];
    foreach (explode("\r\n", $headerText) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $parsed[strtolower(trim($k))] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $parsed, 'body' => $bodyText, 'json' => json_decode($bodyText, true)];
}

$pdo = db();

// ── Setup ────────────────────────────────────────────────────────────────
SettingsService::setGlobal(1, 'site.base_url', $base);
SettingsService::setGlobal(1, 'mcp.enabled', true);
SettingsService::setGlobal(1, 'mcp.write_enabled', true);
SettingsService::setGlobal(1, 'mcp.daily_write_limit', 500);
$userId = (int) $pdo->query("SELECT id FROM users WHERE email = 'mcp-tester@example.test'")->fetchColumn();
if ($userId === 0) {
    $pdo->prepare("INSERT INTO users (name, email, password_hash, is_active, created_at) VALUES ('MCP Tester', 'mcp-tester@example.test', :h, 1, NOW())")
        ->execute(['h' => password_hash('irrelevant-' . bin2hex(random_bytes(4)), PASSWORD_DEFAULT)]);
    $userId = (int) $pdo->lastInsertId();
}
$pdo->prepare('UPDATE users SET is_active = 1 WHERE id = :u')->execute(['u' => $userId]);
// Start each run clean: only the mcp_connector role, no earlier row-change log.
$pdo->prepare('DELETE FROM user_roles WHERE user_id = :u')->execute(['u' => $userId]);
$pdo->prepare("DELETE FROM activity_log WHERE actor_id = :u AND action LIKE 'mcp.row_%'")->execute(['u' => $userId]);
$roleId = (int) $pdo->query("SELECT id FROM roles WHERE name = 'mcp_connector'")->fetchColumn();
$pdo->prepare("UPDATE role_permissions SET allowed = 1 WHERE role_id = :r")->execute(['r' => $roleId]);
$pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (:u, :r)')->execute(['u' => $userId, 'r' => $roleId]);
$pdo->prepare("INSERT INTO email_log (recipient, subject, body, sent, created_at) VALUES ('member@example.test', 'Your renewal is due', '<p>Hello</p>', 0, NOW())")->execute();
$check('test user has mcp_connector', McpAuthService::eligibilityProblem(McpAuthService::loadUser($userId)) === null, McpAuthService::eligibilityProblem(McpAuthService::loadUser($userId)));

// ── Discovery ────────────────────────────────────────────────────────────
$r = http('GET', $base . '/.well-known/oauth-protected-resource');
$check('PRM served', $r['status'] === 200 && ($r['json']['resource'] ?? '') === $base . '/mcp', $r['body']);
$check('PRM names this site as AS', ($r['json']['authorization_servers'][0] ?? '') === $base);
$r = http('GET', $base . '/.well-known/oauth-authorization-server');
$check('AS metadata served', $r['status'] === 200 && ($r['json']['code_challenge_methods_supported'] ?? []) === ['S256'], $r['body']);
$check('AS token endpoint', ($r['json']['token_endpoint'] ?? '') === $base . '/ai-connector/oauth/token.php');

// ── Unauthenticated /mcp ─────────────────────────────────────────────────
$r = http('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);
$check('no token → 401', $r['status'] === 401, $r['status']);
$check('401 points at PRM', str_contains($r['headers']['www-authenticate'] ?? '', 'resource_metadata="' . $base . '/.well-known/oauth-protected-resource"'), $r['headers']['www-authenticate'] ?? '');
$r = http('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => 'Bearer made-up-token']);
$check('bad token → 401', $r['status'] === 401);
$r = http('GET', $base . '/mcp');
$check('GET /mcp → 405', $r['status'] === 405);

// ── Registration ─────────────────────────────────────────────────────────
$r = http('POST', $base . '/ai-connector/oauth/register.php', ['client_name' => 'Evil', 'redirect_uris' => ['https://evil.example/cb'], 'token_endpoint_auth_method' => 'none']);
$check('evil redirect refused at registration', $r['status'] === 400, $r['body']);
$redirect = 'http://localhost:53682/callback';
$r = http('POST', $base . '/ai-connector/oauth/register.php', ['client_name' => 'Claude Code (test)', 'redirect_uris' => [$redirect], 'token_endpoint_auth_method' => 'none']);
$check('client registered', $r['status'] === 201 && str_starts_with($r['json']['client_id'] ?? '', 'mcp_'), $r['body']);
$clientId = (string) ($r['json']['client_id'] ?? '');

// ── Authorize page (pre-login behaviour) ─────────────────────────────────
$verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$q = ['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirect, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 'xyz', 'resource' => $base . '/mcp'];
$r = http('GET', $base . '/ai-connector/oauth/authorize.php?' . http_build_query(['client_id' => 'mcp_nope'] + $q));
$check('authorize: unknown client shows error, no redirect', $r['status'] === 400 && !isset($r['headers']['location']), $r['status']);
$r = http('GET', $base . '/ai-connector/oauth/authorize.php?' . http_build_query(['redirect_uri' => 'http://localhost:1/other'] + $q));
$check('authorize: unregistered redirect refused, no redirect', $r['status'] === 400 && !isset($r['headers']['location']), $r['status']);
$r = http('GET', $base . '/ai-connector/oauth/authorize.php?' . http_build_query(['code_challenge_method' => 'plain'] + $q));
$check('authorize: plain PKCE bounced with error', $r['status'] === 302 && str_contains($r['headers']['location'] ?? '', 'error=invalid_request') && str_contains($r['headers']['location'] ?? '', 'state=xyz'), $r['headers']['location'] ?? $r['status']);
$r = http('GET', $base . '/ai-connector/oauth/authorize.php?' . http_build_query($q));
$check('authorize: not signed in → login page', $r['status'] === 302 && ($r['headers']['location'] ?? '') === '/login.php', $r['headers']['location'] ?? $r['status']);

// ── Token exchange (consent simulated: authorize.php issues the code) ────
$resource = McpAuthService::resourceUrl();
$code = McpAuthService::issueCode($clientId, $userId, $redirect, $challenge, ['db:read', 'logs:read', 'db:write'], $resource);
$r = http('POST', $base . '/ai-connector/oauth/token.php', ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier . 'x'], [], true);
$check('wrong PKCE verifier refused', $r['status'] === 400 && ($r['json']['error'] ?? '') === 'invalid_grant', $r['body']);
$r = http('POST', $base . '/ai-connector/oauth/token.php', ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier], [], true);
$check('code is single-use even after a failed attempt', $r['status'] === 400, $r['body']);
$code = McpAuthService::issueCode($clientId, $userId, $redirect, $challenge, ['db:read', 'logs:read', 'db:write'], $resource);
$r = http('POST', $base . '/ai-connector/oauth/token.php', ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $code, 'redirect_uri' => 'http://localhost:9/x', 'code_verifier' => $verifier], [], true);
$check('mismatched redirect_uri refused', $r['status'] === 400, $r['body']);
$code = McpAuthService::issueCode($clientId, $userId, $redirect, $challenge, ['db:read', 'logs:read', 'db:write'], $resource);
$r = http('POST', $base . '/ai-connector/oauth/token.php', ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier, 'resource' => $resource], [], true);
$check('tokens issued', $r['status'] === 200 && !empty($r['json']['access_token']) && !empty($r['json']['refresh_token']), $r['body']);
$access = (string) ($r['json']['access_token'] ?? '');
$refresh = (string) ($r['json']['refresh_token'] ?? '');
$stored = $pdo->query('SELECT access_hash FROM mcp_oauth_tokens ORDER BY id DESC LIMIT 1')->fetchColumn();
$check('only the token hash is stored', $stored === hash('sha256', $access) && $stored !== $access);
$r = http('POST', $base . '/ai-connector/oauth/token.php', ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier], [], true);
$check('code replay refused', $r['status'] === 400);

$id = 0;
$rpc = function (string $method, array $params = [], array $extraHeaders = []) use ($base, &$access, &$id): array {
    return http('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method, 'params' => $params], ['Authorization' => 'Bearer ' . $access] + $extraHeaders);
};
$call = function (string $tool, array $args = []) use ($rpc): array {
    $r = $rpc('tools/call', ['name' => $tool, 'arguments' => $args]);
    $res = $r['json']['result'] ?? [];
    return ['error' => !empty($res['isError']), 'data' => $res['structuredContent'] ?? null, 'text' => $res['content'][0]['text'] ?? '', 'status' => $r['status']];
};

// ── MCP protocol ─────────────────────────────────────────────────────────
$r = $rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]);
$check('initialize', ($r['json']['result']['protocolVersion'] ?? '') === '2025-06-18' && isset($r['json']['result']['capabilities']['tools']), $r['body']);
$r = http('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['Authorization' => 'Bearer ' . $access]);
$check('notification → 202', $r['status'] === 202, $r['status']);
$r = $rpc('tools/list');
$names = array_column($r['json']['result']['tools'] ?? [], 'name');
$check('tools/list has 11 tools', count($names) === 11, $names);
$r = $rpc('no/such/method');
$check('unknown method → -32601', ($r['json']['error']['code'] ?? 0) === -32601);
$r = $rpc('ping', [], ['Origin' => 'https://evil.example']);
$check('foreign Origin → 403', $r['status'] === 403, $r['status']);

$w = $call('whoami');
$check('whoami', ($w['data']['user']['email'] ?? '') === 'mcp-tester@example.test' && ($w['data']['edits_enabled'] ?? false) === true, $w);

// ── Reads ────────────────────────────────────────────────────────────────
$t = $call('list_tables');
$access_by = array_column($t['data']['tables'] ?? [], 'access', 'table');
$check('list_tables: sessions blocked', ($access_by['sessions'] ?? '') === 'blocked');
$check('list_tables: email_log readonly', ($access_by['email_log'] ?? '') === 'readonly');
$check('list_tables: members readwrite', ($access_by['members'] ?? '') === 'readwrite');
$d = $call('describe_table', ['table' => 'users']);
$pw = array_values(array_filter($d['data']['columns'] ?? [], fn ($c) => $c['name'] === 'password_hash'));
$check('describe users: password_hash marked redacted', ($pw[0]['redacted'] ?? false) === true, $d['text']);
$g = $call('get_rows', ['table' => 'users', 'where' => ['email' => 'mcp-tester@example.test']]);
$check('get_rows users: password redacted', ($g['data']['rows'][0]['password_hash'] ?? '') === '[redacted]', $g['text']);
$g = $call('get_rows', ['table' => 'users', 'where' => ['password_hash' => ['op' => 'like', 'value' => '$2y%']]]);
$check('get_rows: filtering on a secret column refused', $g['error'], $g['text']);
$g = $call('get_rows', ['table' => 'sessions']);
$check('get_rows sessions: blocked', $g['error'], $g['text']);
$g = $call('get_rows', ['table' => 'users; DROP TABLE users']);
$check('get_rows: injected table name refused', $g['error'], $g['text']);
$g = $call('get_rows', ['table' => 'email_log', 'where' => ['sent' => 0, 'id' => ['op' => '>', 'value' => 0]], 'order_by' => 'id', 'order_dir' => 'DESC', 'limit' => 5]);
$check('get_rows with operators', !$g['error'] && ($g['total_matching'] ?? $g['data']['total_matching'] ?? 0) >= 1, $g['text']);

$s = $call('query', ['sql' => 'SELECT COUNT(*) AS n FROM users']);
$check('query: count users', !$s['error'] && ($s['data']['rows'][0]['n'] ?? 0) >= 1, $s['text']);
$s = $call('query', ['sql' => 'SELECT u.id, u.email, r.name FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id']);
$check('query: join', !$s['error'] && $s['data']['returned'] >= 1, $s['text']);
$s = $call('query', ['sql' => 'SELECT password_hash FROM users']);
$check('query: secret column refused', $s['error'], $s['text']);
$s = $call('query', ['sql' => 'SELECT * FROM users']);
$check('query: SELECT * on users refused', $s['error'], $s['text']);
$s = $call('query', ['sql' => "UPDATE users SET name = 'x'"]);
$check('query: UPDATE refused', $s['error'], $s['text']);
$s = $call('query', ['sql' => 'SELECT * FROM members', 'limit' => 1]);
$check('query: select * on members ok', !$s['error'], $s['text']);
$s = $call('query', ['sql' => 'SELECT nosuchcolumn FROM members']);
$check('query: SQL errors reported as tool errors', $s['error'] && str_contains($s['text'], 'SQL error'), $s['text']);
// Even if the guard were bypassed, the transaction is READ ONLY.
$pdoCheck = db();
$pdoCheck->exec('START TRANSACTION READ ONLY');
$blocked = false;
try {
    $pdoCheck->exec("UPDATE chapters SET name = name WHERE id = -1");
    $pdoCheck->exec("INSERT INTO chapters (name) VALUES ('x')");
} catch (Throwable $e) {
    $blocked = true;
}
$pdoCheck->exec('ROLLBACK');
$check('READ ONLY transaction blocks writes at the database', $blocked);

// ── Writes ───────────────────────────────────────────────────────────────
$i = $call('insert_row', ['table' => 'chapters', 'values' => ['name' => 'MCP Test Chapter', 'state' => 'NSW'], 'dry_run' => true]);
$check('insert dry_run', !$i['error'] && ($i['data']['dry_run'] ?? false) === true, $i['text']);
$before = (int) $pdo->query("SELECT COUNT(*) FROM chapters WHERE name = 'MCP Test Chapter'")->fetchColumn();
$check('dry_run wrote nothing', $before === 0);
$i = $call('insert_row', ['table' => 'chapters', 'values' => ['name' => 'MCP Test Chapter', 'state' => 'NSW']]);
$newId = (int) ($i['data']['key']['id'] ?? 0);
$check('insert_row', !$i['error'] && $newId > 0, $i['text']);
$u = $call('update_row', ['table' => 'chapters', 'key' => ['id' => $newId], 'changes' => ['region' => 'Hunter'], 'dry_run' => true]);
$check('update dry_run shows diff', ($u['data']['changes']['region']['to'] ?? '') === 'Hunter' && $pdo->query("SELECT region FROM chapters WHERE id = {$newId}")->fetchColumn() === null, $u['text']);
$u = $call('update_row', ['table' => 'chapters', 'key' => ['id' => $newId], 'changes' => ['region' => 'Hunter']]);
$check('update_row', !$u['error'] && $pdo->query("SELECT region FROM chapters WHERE id = {$newId}")->fetchColumn() === 'Hunter', $u['text']);
$u = $call('update_row', ['table' => 'chapters', 'key' => ['name' => 'x'], 'changes' => ['region' => 'Y']]);
$check('update_row needs the primary key', $u['error'], $u['text']);
$u = $call('update_row', ['table' => 'users', 'key' => ['id' => $userId], 'changes' => ['password_hash' => 'x']]);
$check('update secret column refused', $u['error'], $u['text']);
$u = $call('update_row', ['table' => 'email_log', 'key' => ['id' => 1], 'changes' => ['subject' => 'x']]);
$check('update log table refused', $u['error'], $u['text']);
$u = $call('insert_row', ['table' => 'user_roles', 'values' => ['user_id' => $userId, 'role_id' => 1]]);
$check('grant role refused (access control read-only)', $u['error'], $u['text']);
$u = $call('insert_row', ['table' => 'settings_global', 'values' => ['category' => 'security', 'key_name' => 'dev_access_expires_at', 'value_json' => '"2099-01-01"', 'updated_at' => date('Y-m-d H:i:s')]]);
$check('security setting insert refused', $u['error'], $u['text']);
$mcpRowId = (int) $pdo->query("SELECT id FROM settings_global WHERE category = 'mcp' AND key_name = 'daily_write_limit'")->fetchColumn();
$u = $call('update_row', ['table' => 'settings_global', 'key' => ['id' => $mcpRowId], 'changes' => ['value_json' => '999999']]);
$check('mcp setting update refused (no raising own limit)', $u['error'], $u['text']);
$siteRowId = (int) $pdo->query("SELECT id FROM settings_global WHERE category = 'site' AND key_name = 'base_url'")->fetchColumn();
$u = $call('update_row', ['table' => 'settings_global', 'key' => ['id' => $siteRowId], 'changes' => ['category' => 'mcp']]);
$check('moving a setting into a protected category refused', $u['error'], $u['text']);
$del = $call('delete_row', ['table' => 'chapters', 'key' => ['id' => $newId]]);
$check('delete without confirm refused', $del['error'], $del['text']);
$del = $call('delete_row', ['table' => 'chapters', 'key' => ['id' => $newId], 'confirm' => true]);
$check('delete_row', !$del['error'] && (int) $pdo->query("SELECT COUNT(*) FROM chapters WHERE id = {$newId}")->fetchColumn() === 0, $del['text']);

$logRows = $pdo->query("SELECT action, metadata FROM activity_log WHERE actor_id = {$userId} AND action LIKE 'mcp.row_%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$check('3 row changes logged', array_column($logRows, 'action') === ['mcp.row_inserted', 'mcp.row_updated', 'mcp.row_deleted'], array_column($logRows, 'action'));
$upd = json_decode($logRows[1]['metadata'] ?? '{}', true);
$check('update log has before/after', array_key_exists('region', $upd['before'] ?? []) && $upd['before']['region'] === null && ($upd['after']['region'] ?? '') === 'Hunter', $upd);
$l0 = $call('read_log', ['log' => 'audit', 'actor' => 'MCP Tester', 'limit' => 2]);
$check('read_log audit by actor', !$l0['error'] && $l0['data']['returned'] === 2, $l0['text']);
$deleted = json_decode($logRows[2]['metadata'] ?? '{}', true);
$check('delete log keeps the full row', ($deleted['before']['name'] ?? '') === 'MCP Test Chapter', $deleted);
$reads = (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE actor_id = {$userId} AND action LIKE 'mcp.tool.%'")->fetchColumn();
$check('reads logged as mcp.tool.*', $reads >= 10, $reads);

// ── Logs ─────────────────────────────────────────────────────────────────
$l = $call('read_log', ['log' => 'email', 'search' => 'renewal', 'since' => '7d']);
$check('read_log email', !$l['error'] && ($l['data']['rows'][0]['subject'] ?? '') === 'Your renewal is due' && !isset($l['data']['rows'][0]['body']), $l['text']);
$l = $call('read_log', ['log' => 'email', 'filters' => ['sent' => 0], 'include_body' => true]);
$check('read_log email failed + body', !$l['error'] && ($l['data']['rows'][0]['body'] ?? '') === '<p>Hello</p>', $l['text']);
$l = $call('read_log', ['log' => 'mcp', 'limit' => 5]);
$check('read_log mcp', !$l['error'] && $l['data']['returned'] === 5 && str_starts_with($l['data']['rows'][0]['action'], 'mcp.'), $l['text']);
$l = $call('read_log', ['log' => 'audit', 'source' => 'activity', 'limit' => 3]);
$check('read_log audit (Audit Hub)', !$l['error'] && $l['data']['returned'] === 3, $l['text']);
$l = $call('read_log', ['log' => 'audit', 'search' => 'mcp.', 'limit' => 3]);
$check('read_log audit with search', !$l['error'], $l['text']);
$l = $call('read_log', ['log' => 'login_attempts', 'since' => 'yesterday']);
$check('read_log login_attempts', !$l['error'], $l['text']);
$l = $call('read_log', ['log' => 'nope']);
$check('read_log unknown log refused', $l['error']);
$l = $call('read_system_log', ['lines' => 20]);
$check('read_system_log', !$l['error'] && array_key_exists('lines', $l['data']), $l['text']);
$l = $call('activity_summary');
$check('activity_summary', !$l['error'] && isset($l['data']['logs']['email']['last_24h']), $l['text']);

// ── Switches and permissions apply on the next call ──────────────────────
SettingsService::setGlobal(1, 'mcp.write_enabled', false);
$r = $rpc('tools/list');
$check('write off: write tools hidden', !in_array('update_row', array_column($r['json']['result']['tools'] ?? [], 'name'), true));
$u = $call('insert_row', ['table' => 'chapters', 'values' => ['name' => 'x']]);
$check('write off: insert refused', $u['error'], $u['text']);
SettingsService::setGlobal(1, 'mcp.write_enabled', true);
$pdo->prepare("UPDATE role_permissions SET allowed = 0 WHERE role_id = :r AND permission_key = 'admin.mcp.write'")->execute(['r' => $roleId]);
$w = $call('whoami');
$check('role loses write → scope dropped', !in_array('db:write', $w['data']['scopes'] ?? [], true), $w['data']['scopes'] ?? null);
$pdo->prepare("UPDATE role_permissions SET allowed = 1 WHERE role_id = :r AND permission_key = 'admin.mcp.write'")->execute(['r' => $roleId]);
SettingsService::setGlobal(1, 'mcp.daily_write_limit', 3);
$u = $call('insert_row', ['table' => 'chapters', 'values' => ['name' => 'over limit']]);
$check('daily write limit enforced', $u['error'] && str_contains($u['text'], 'limit'), $u['text']);
SettingsService::setGlobal(1, 'mcp.daily_write_limit', 500);

// ── Refresh rotation + reuse detection ───────────────────────────────────
$r = http('POST', $base . '/ai-connector/oauth/token.php', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh], [], true);
$check('refresh issues new pair', $r['status'] === 200 && ($r['json']['refresh_token'] ?? $refresh) !== $refresh, $r['body']);
$newAccess = (string) ($r['json']['access_token'] ?? '');
$r = http('POST', $base . '/ai-connector/oauth/token.php', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh], [], true);
$check('old refresh token replay refused', $r['status'] === 400);
$access = $newAccess;
$r = $rpc('ping');
$check('replay revoked the whole connection', $r['status'] === 401, $r['status']);
$reuse = (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE action = 'mcp.refresh_reuse_detected'")->fetchColumn();
$check('reuse logged', $reuse >= 1);

// ── Revocation, kill switch, role removal ────────────────────────────────
$mint = function () use ($clientId, $userId, $redirect, $challenge, $verifier, $resource, $base): array {
    $code = McpAuthService::issueCode($clientId, $userId, $redirect, $challenge, ['db:read'], $resource);
    $r = http('POST', $base . '/ai-connector/oauth/token.php', ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier], [], true);
    return $r['json'] ?? [];
};
$tok = $mint();
$access = (string) ($tok['access_token'] ?? '');
$check('read-only grant: no write tools', !in_array('insert_row', array_column($rpc('tools/list')['json']['result']['tools'] ?? [], 'name'), true));
http('POST', $base . '/ai-connector/oauth/revoke.php', ['token' => (string) ($tok['refresh_token'] ?? '')], [], true);
$check('RFC 7009 revoke works', $rpc('ping')['status'] === 401);

$tok = $mint();
$access = (string) ($tok['access_token'] ?? '');
SettingsService::setGlobal(1, 'mcp.enabled', false);
$check('kill switch → 401', $rpc('ping')['status'] === 401);
SettingsService::setGlobal(1, 'mcp.enabled', true);
$check('back on → 200', $rpc('ping')['status'] === 200);
$pdo->prepare('DELETE FROM user_roles WHERE user_id = :u AND role_id = :r')->execute(['u' => $userId, 'r' => $roleId]);
$check('role removed → 401', $rpc('ping')['status'] === 401);
$pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (:u, :r)')->execute(['u' => $userId, 'r' => $roleId]);
$pdo->prepare('UPDATE users SET is_active = 0 WHERE id = :u')->execute(['u' => $userId]);
$check('account disabled → 401', $rpc('ping')['status'] === 401);
$pdo->prepare('UPDATE users SET is_active = 1 WHERE id = :u')->execute(['u' => $userId]);
SettingsService::setGlobal(1, 'security.dev_access_lockout_enabled', true);
SettingsService::setGlobal(1, 'security.dev_access_email', 'mcp-tester@example.test');
SettingsService::setGlobal(1, 'security.dev_access_expires_at', '');
$check('developer lockout → 401', $rpc('ping')['status'] === 401);
SettingsService::setGlobal(1, 'security.dev_access_lockout_enabled', false);
$check('lockout off → 200', $rpc('ping')['status'] === 200);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
