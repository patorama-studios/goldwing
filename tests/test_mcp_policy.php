<?php
/**
 * Pure checks for the AI Connector (MCP) access policy and SQL guard.
 * No database needed.
 *
 *   php tests/test_mcp_policy.php
 */
require_once __DIR__ . '/../app/Services/Mcp/McpPolicy.php';

use App\Services\Mcp\McpPolicy as P;

$failures = 0;
$check = function (string $name, $expected, $actual) use (&$failures): void {
    if ($expected === $actual) {
        echo "PASS  {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$name}\n      expected " . json_encode($expected) . "\n      got      " . json_encode($actual) . "\n";
};
$allowed = fn (string $sql, array $secretCols = ['password_hash', 'totp_secret_encrypted', 'token'], array $secretTables = ['users', 'wings_send_recipients']) => P::sqlRejectReason($sql, $secretCols, $secretTables) === null;

// ── Table classes ────────────────────────────────────────────────────────
$check('sessions blocked', P::ACCESS_BLOCKED, P::tableAccess('sessions'));
$check('user_2fa blocked', P::ACCESS_BLOCKED, P::tableAccess('user_2fa'));
$check('settings_payments blocked', P::ACCESS_BLOCKED, P::tableAccess('settings_payments'));
$check('own token table blocked', P::ACCESS_BLOCKED, P::tableAccess('mcp_oauth_tokens'));
$check('any future mcp_ table blocked', P::ACCESS_BLOCKED, P::tableAccess('mcp_something_new'));
$check('case-insensitive block', P::ACCESS_BLOCKED, P::tableAccess('SESSIONS'));
$check('email_log read-only', P::ACCESS_READONLY, P::tableAccess('email_log'));
$check('activity_log read-only', P::ACCESS_READONLY, P::tableAccess('activity_log'));
$check('user_roles read-only', P::ACCESS_READONLY, P::tableAccess('user_roles'));
$check('members read/write', P::ACCESS_READWRITE, P::tableAccess('members'));
$check('users read/write', P::ACCESS_READWRITE, P::tableAccess('users'));
$check('unknown table read/write', P::ACCESS_READWRITE, P::tableAccess('brand_new_table'));
$check('canWrite email_log', false, P::canWrite('email_log'));
$check('canRead email_log', true, P::canRead('email_log'));

// ── Secret columns + redaction ───────────────────────────────────────────
$check('password_hash secret', true, P::isSecretColumn('password_hash'));
$check('totp secret', true, P::isSecretColumn('totp_secret_encrypted'));
$check('token_hash secret', true, P::isSecretColumn('token_hash'));
$check('api_key_encrypted secret', true, P::isSecretColumn('api_key_encrypted'));
$check('email not secret', false, P::isSecretColumn('email'));
$check('created_at not secret', false, P::isSecretColumn('created_at'));
$check('redact users row', ['id' => 1, 'email' => 'a@b.c', 'password_hash' => P::REDACTED], P::redactRow('users', ['id' => 1, 'email' => 'a@b.c', 'password_hash' => '$2y$abc']));
$check('null secret stays null', ['token' => null], P::redactRow('x', ['token' => null]));
$enc = json_encode(['encrypted' => true, 'value' => 'abc123']);
$check('encrypted setting redacted', json_encode(['encrypted' => true, 'value' => P::REDACTED]), P::redactRow('settings_global', ['value_json' => $enc])['value_json']);
$check('encrypted json redacted in any table', true, str_contains(P::redactRow('', ['v' => $enc])['v'], P::REDACTED));
$check('plain json untouched', '{"a":1}', P::redactRow('settings_global', ['value_json' => '{"a":1}'])['value_json']);

// ── Row-level write rules ────────────────────────────────────────────────
$check('security setting protected', true, P::rowWriteBlockReason('settings_global', ['category' => 'security', 'key_name' => 'dev_access_expires_at']) !== null);
$check('mcp setting protected', true, P::rowWriteBlockReason('settings_global', ['category' => 'mcp', 'key_name' => 'enabled']) !== null);
$check('padded/upper category protected', true, P::rowWriteBlockReason('settings_global', ['category' => ' MCP ']) !== null);
$check('migrations setting protected', true, P::rowWriteBlockReason('settings_global', ['category' => 'migrations']) !== null);
$check('site setting allowed', null, P::rowWriteBlockReason('settings_global', ['category' => 'site', 'value_json' => '"Goldwing"']));
$check('encrypted value protected', true, P::rowWriteBlockReason('settings_global', ['category' => 'integrations', 'value_json' => $enc]) !== null);
$check('members row allowed', null, P::rowWriteBlockReason('members', ['id' => 1, 'first_name' => 'A']));

// ── Scopes ───────────────────────────────────────────────────────────────
$holdsAll = fn ($p) => true;
$holdsNoWrite = fn ($p) => $p !== 'admin.mcp.write';
$holdsNothing = fn ($p) => false;
$check('all scopes kept', ['db:read', 'logs:read', 'db:write'], P::effectiveScopes(['db:read', 'logs:read', 'db:write'], $holdsAll));
$check('write dropped without permission', ['db:read', 'logs:read'], P::effectiveScopes(['db:read', 'logs:read', 'db:write'], $holdsNoWrite));
$check('nothing without connect', [], P::effectiveScopes(['db:read', 'db:write'], fn ($p) => $p === 'admin.mcp.write'));
$check('nothing held', [], P::effectiveScopes(['db:read'], $holdsNothing));
$check('ungranted scope not added', ['db:read'], P::effectiveScopes(['db:read'], $holdsAll));
$check('empty scope string = all', ['db:read', 'logs:read', 'db:write'], P::normaliseScopes(''));
$check('unknown scopes ignored', ['db:read'], P::normaliseScopes('db:read admin:everything'));

// ── Read-only SQL guard ──────────────────────────────────────────────────
$check('simple select', true, $allowed('SELECT id, first_name FROM members WHERE id = 1'));
$check('select with trailing semicolon', true, $allowed('SELECT 1;'));
$check('CTE', true, $allowed('WITH x AS (SELECT id FROM members) SELECT * FROM x'));
$check('show tables', true, $allowed('SHOW TABLES'));
$check('show create table', true, $allowed('SHOW CREATE TABLE members'));
$check('describe', true, $allowed('DESCRIBE members'));
$check('explain', true, $allowed('EXPLAIN SELECT * FROM members'));
$check('keyword inside string ok', true, $allowed("SELECT * FROM email_log WHERE subject LIKE '%delete your account%'"));
$check('REPLACE() function ok', true, $allowed("SELECT REPLACE(email, '@', ' at ') FROM members"));
$check('count(*) on users ok', true, $allowed('SELECT COUNT(*) FROM users'));
$check('named columns on users ok', true, $allowed('SELECT u.id, u.name, u.email FROM users u'));
$check('multiplication on users ok', true, $allowed('SELECT id, id * 2 AS twice FROM users'));
$check('information_schema.columns ok', true, $allowed("SELECT column_name FROM information_schema.columns WHERE table_name = 'members'"));
$check('created_at not mistaken for CREATE', true, $allowed('SELECT created_at, updated_at FROM members'));

$check('update refused', false, $allowed('UPDATE members SET first_name = 1'));
$check('delete refused', false, $allowed('DELETE FROM members'));
$check('insert refused', false, $allowed('INSERT INTO members (id) VALUES (1)'));
$check('drop refused', false, $allowed('DROP TABLE members'));
$check('stacked statements refused', false, $allowed('SELECT 1; DELETE FROM members'));
$check('stacked after comment refused', false, $allowed("SELECT 1 -- x\n; DROP TABLE members"));
$check('executable comment refused', false, $allowed('SELECT 1 /*!50000 , (DELETE) */'));
$check('outfile refused', false, $allowed("SELECT * FROM members INTO OUTFILE '/tmp/x'"));
$check('load_file refused', false, $allowed("SELECT LOAD_FILE('/etc/passwd')"));
$check('sleep refused', false, $allowed('SELECT SLEEP(100)'));
$check('for update refused', false, $allowed('SELECT * FROM members FOR UPDATE'));
$check('set refused', false, $allowed('SET @a = 1'));
$check('select into var refused', false, $allowed('SELECT id INTO @x FROM members LIMIT 1'));
$check('blocked table refused', false, $allowed('SELECT * FROM sessions'));
$check('blocked table backticked refused', false, $allowed('SELECT * FROM `user_2fa`'));
$check('blocked table in join refused', false, $allowed('SELECT u.id FROM users u JOIN password_resets p ON p.user_id = u.id'));
$check('own tokens refused', false, $allowed('SELECT id FROM mcp_oauth_tokens'));
$check('secret column refused', false, $allowed('SELECT password_hash FROM users'));
$check('secret column aliased refused', false, $allowed('SELECT u.`password_hash` AS x FROM users u'));
$check('secret column in where refused', false, $allowed("SELECT id FROM users WHERE password_hash LIKE '$2y%'"));
$check('star on secret table refused', false, $allowed('SELECT * FROM users'));
$check('t.* on secret table refused', false, $allowed('SELECT u.* FROM users u'));
$check('union star relabel refused', false, $allowed('SELECT id, name, email, email, is_active, created_at, updated_at, member_id FROM users WHERE 0 UNION ALL SELECT * FROM users'));
$check('cte column list star refused', false, $allowed('WITH x(a,b,c,d,e) AS (SELECT * FROM users) SELECT e FROM x'));
$check('processlist refused', false, $allowed('SHOW PROCESSLIST'));
$check('show full processlist refused', false, $allowed('SHOW FULL PROCESSLIST'));
$check('information_schema.processlist refused', false, $allowed('SELECT info FROM information_schema.processlist'));
$check('innodb_trx refused', false, $allowed('SELECT trx_query FROM information_schema.innodb_trx'));
$check('mysql schema refused', false, $allowed('SELECT user FROM mysql.user'));
$check('show variables refused', false, $allowed('SHOW VARIABLES'));
$check('empty refused', false, $allowed('   '));
$check('TABLE statement refused', false, $allowed('TABLE users'));

// ── Identifiers, redirects, PKCE ─────────────────────────────────────────
$check('identifier ok', true, P::isValidIdentifier('store_orders'));
$check('identifier with backtick refused', false, P::isValidIdentifier('x`; DROP'));
$check('identifier with dot refused', false, P::isValidIdentifier('mysql.user'));
$check('claude.ai callback ok', true, P::isAllowedRedirectUri('https://claude.ai/api/mcp/auth_callback'));
$check('claude.com callback ok', true, P::isAllowedRedirectUri('https://claude.com/api/mcp/auth_callback'));
$check('localhost any port ok', true, P::isAllowedRedirectUri('http://localhost:53682/callback'));
$check('127.0.0.1 ok', true, P::isAllowedRedirectUri('http://127.0.0.1:9000/cb'));
$check('evil host refused', false, P::isAllowedRedirectUri('https://evil.example/api/mcp/auth_callback'));
$check('claude.ai other path refused', false, P::isAllowedRedirectUri('https://claude.ai/evil'));
$check('https localhost refused', false, P::isAllowedRedirectUri('https://localhost/cb'));
$check('localhost lookalike refused', false, P::isAllowedRedirectUri('http://localhost.evil.com/cb'));
$check('userinfo trick refused', false, P::isAllowedRedirectUri('http://localhost@evil.com/cb'));
$check('fragment refused', false, P::isAllowedRedirectUri('http://localhost:1/cb#x'));
$verifier = str_repeat('a1B2c3D4', 6);
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$check('pkce matches', true, P::pkceMatches($verifier, $challenge));
$check('pkce wrong verifier', false, P::pkceMatches($verifier . 'x', $challenge));
$check('pkce short verifier refused', false, P::pkceMatches('short', $challenge));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
