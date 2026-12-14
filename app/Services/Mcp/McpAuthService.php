<?php
namespace App\Services\Mcp;

use App\Services\ActivityLogger;
use App\Services\AuthService;
use App\Services\Database;
use App\Services\DeveloperAccessService;
use App\Services\EmailOtpService;
use App\Services\Env;
use App\Services\SettingsService;
use App\Services\TwoFactorService;
use PDO;

/**
 * OAuth 2.1 (authorization code + PKCE S256, rotating refresh tokens) for the
 * AI Connector. Public clients only (no client secrets): PKCE + the redirect
 * allow-list + a logged-in, stepped-up, consenting person are what bind a code
 * to the right party. Only SHA-256 hashes of codes and tokens are stored.
 */
class McpAuthService
{
    public const ROLE = 'mcp_connector';
    public const CODE_TTL_SECONDS = 60;

    // ── Settings ──────────────────────────────────────────────────────────

    public static function settings(): array
    {
        return [
            'enabled' => (bool) SettingsService::getGlobal('mcp.enabled', false),
            'write_enabled' => (bool) SettingsService::getGlobal('mcp.write_enabled', false),
            'access_minutes' => max(5, min(1440, (int) SettingsService::getGlobal('mcp.access_token_minutes', 60))),
            'refresh_days' => max(1, min(90, (int) SettingsService::getGlobal('mcp.refresh_token_days', 30))),
            'daily_write_limit' => max(0, (int) SettingsService::getGlobal('mcp.daily_write_limit', 500)),
        ];
    }

    public static function tablesReady(): bool
    {
        try {
            $stmt = self::pdo()->query("SHOW TABLES LIKE 'mcp_oauth_tokens'");
            return (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Public base URL, e.g. https://goldwing.org.au (no trailing slash). */
    public static function baseUrl(): string
    {
        $configured = '';
        try {
            $configured = rtrim(trim((string) SettingsService::getGlobal('site.base_url', '')), '/');
        } catch (\Throwable $e) {
        }
        if ($configured === '') {
            $configured = rtrim(trim((string) Env::get('APP_BASE_URL', '')), '/');
        }
        if ($configured !== '') {
            return $configured;
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    public static function resourceUrl(): string
    {
        return self::baseUrl() . '/mcp';
    }

    // ── Eligibility ───────────────────────────────────────────────────────

    public static function loadUser(int $userId): ?array
    {
        $stmt = self::pdo()->prepare('SELECT id, member_id, name, email, is_active FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return null;
        }
        $raw = AuthService::getUserRoles($userId);
        // Role names exactly as stored, for the admin check: the site-wide
        // aliases map other names (committee, treasurer…) onto 'admin', and
        // those must not count here.
        $user['role_names'] = array_values(array_map(fn ($r) => strtolower(trim((string) $r)), $raw));
        $user['roles'] = function_exists('normalize_access_roles') ? normalize_access_roles($raw) : $raw;
        return $user;
    }

    /** Only people who hold the role named exactly 'admin' may use the connector. */
    public const ADMIN_ROLE = 'admin';

    public static function isAdmin(array $user): bool
    {
        // Needs the raw names from loadUser(); normalised roles can't tell a
        // real admin from an alias, so without them the answer is no.
        return in_array(self::ADMIN_ROLE, (array) ($user['role_names'] ?? []), true);
    }

    /**
     * Connector permissions come from the mcp_connector role alone, never from
     * the person's other roles, so unticking "AI client can edit data" on that
     * role is authoritative even for someone who is also an admin.
     */
    public static function userHolds(array $user, string $permissionKey): bool
    {
        if (!function_exists('current_admin_can') || !in_array(self::ROLE, (array) ($user['roles'] ?? []), true)) {
            return false;
        }
        return current_admin_can($permissionKey, ['roles' => [self::ROLE]]);
    }

    /** Null when this person may use the connector now; otherwise why not. */
    public static function eligibilityProblem(?array $user): ?string
    {
        if (!$user) {
            return 'Account not found.';
        }
        if (!self::settings()['enabled']) {
            return 'The AI Connector is switched off. A webmaster can turn it on under Admin → System → AI Connector.';
        }
        if (isset($user['is_active']) && (int) $user['is_active'] !== 1) {
            return 'This account is disabled.';
        }
        if (!self::isAdmin($user)) {
            return 'The AI Connector is for admins only. This account does not hold the admin role.';
        }
        if (!in_array(self::ROLE, (array) ($user['roles'] ?? []), true)) {
            return 'This account does not hold the AI Connector role.';
        }
        if (!self::userHolds($user, McpPolicy::SCOPE_PERMISSIONS[McpPolicy::SCOPE_READ])) {
            return 'The AI Connector role on this account does not include "Connect an AI client".';
        }
        if (DeveloperAccessService::isLocked((string) ($user['email'] ?? ''))) {
            return 'Developer access is currently locked.';
        }
        $id = (int) $user['id'];
        if (!TwoFactorService::isEnabled($id) && !EmailOtpService::isEnabled()) {
            return 'Turn on two-factor authentication for this account first.';
        }
        return null;
    }

    // ── Clients (RFC 7591 dynamic registration) ───────────────────────────

    /** @return array{0: ?array, 1: ?string} [client, error] */
    public static function registerClient(array $meta): array
    {
        $uris = $meta['redirect_uris'] ?? null;
        if (!is_array($uris) || !$uris || count($uris) > 10) {
            return [null, 'redirect_uris must be a non-empty array.'];
        }
        foreach ($uris as $uri) {
            if (!is_string($uri) || !McpPolicy::isAllowedRedirectUri($uri)) {
                return [null, 'redirect_uri not allowed: ' . (is_string($uri) ? $uri : '?')];
            }
        }
        $authMethod = (string) ($meta['token_endpoint_auth_method'] ?? 'none');
        if ($authMethod !== 'none') {
            return [null, 'Only public clients (token_endpoint_auth_method "none") are supported.'];
        }
        $name = trim((string) ($meta['client_name'] ?? 'MCP client'));
        $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? 'MCP client', 0, 200) ?: 'MCP client';
        $clientId = 'mcp_' . bin2hex(random_bytes(16));
        $now = self::now();
        self::pdo()->prepare('INSERT INTO mcp_oauth_clients (client_id, client_name, redirect_uris, created_at) VALUES (:c, :n, :r, :t)')
            ->execute(['c' => $clientId, 'n' => $name, 'r' => json_encode(array_values($uris)), 't' => $now]);
        return [[
            'client_id' => $clientId,
            'client_id_issued_at' => time(),
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], null];
    }

    public static function getClient(string $clientId): ?array
    {
        if ($clientId === '' || strlen($clientId) > 64) {
            return null;
        }
        $stmt = self::pdo()->prepare('SELECT * FROM mcp_oauth_clients WHERE client_id = :c LIMIT 1');
        $stmt->execute(['c' => $clientId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['redirect_uris'] = json_decode((string) $row['redirect_uris'], true) ?: [];
        return $row;
    }

    public static function clientAllowsRedirect(array $client, string $redirectUri): bool
    {
        return in_array($redirectUri, (array) $client['redirect_uris'], true)
            && McpPolicy::isAllowedRedirectUri($redirectUri);
    }

    // ── Authorization codes ───────────────────────────────────────────────

    public static function issueCode(string $clientId, int $userId, string $redirectUri, string $challenge, array $scopes, string $resource): string
    {
        $code = self::randomToken();
        self::pdo()->prepare('INSERT INTO mcp_oauth_codes (code_hash, client_id, user_id, redirect_uri, code_challenge, scopes, resource, expires_at, created_at)
            VALUES (:h, :c, :u, :r, :ch, :s, :res, :e, :t)')
            ->execute([
                'h' => self::hash($code),
                'c' => $clientId,
                'u' => $userId,
                'r' => $redirectUri,
                'ch' => $challenge,
                's' => implode(' ', $scopes),
                'res' => $resource,
                'e' => date('Y-m-d H:i:s', time() + self::CODE_TTL_SECONDS),
                't' => self::now(),
            ]);
        // Opportunistic clean-up of old codes.
        self::pdo()->prepare('DELETE FROM mcp_oauth_codes WHERE expires_at < :cut')
            ->execute(['cut' => date('Y-m-d H:i:s', time() - 86400)]);
        return $code;
    }

    /** @return array{0: ?array, 1: ?string} [token response, error code] */
    public static function exchangeCode(string $clientId, string $code, string $redirectUri, string $verifier, ?string $resource): array
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM mcp_oauth_codes WHERE code_hash = :h LIMIT 1 FOR UPDATE');
            $stmt->execute(['h' => self::hash($code)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['used_at'] !== null || strtotime((string) $row['expires_at']) < time()) {
                $pdo->rollBack();
                return [null, 'invalid_grant'];
            }
            $pdo->prepare('UPDATE mcp_oauth_codes SET used_at = :t WHERE id = :id')->execute(['t' => self::now(), 'id' => $row['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        if (!hash_equals((string) $row['client_id'], $clientId)
            || !hash_equals((string) $row['redirect_uri'], $redirectUri)
            || !McpPolicy::pkceMatches($verifier, (string) $row['code_challenge'])) {
            return [null, 'invalid_grant'];
        }
        if ($resource !== null && $resource !== '' && rtrim($resource, '/') !== rtrim((string) $row['resource'], '/')) {
            return [null, 'invalid_target'];
        }
        $user = self::loadUser((int) $row['user_id']);
        if (self::eligibilityProblem($user) !== null) {
            return [null, 'invalid_grant'];
        }
        $scopes = preg_split('/\s+/', trim((string) $row['scopes'])) ?: [];
        $tokens = self::createTokenRow(bin2hex(random_bytes(16)), (int) $row['user_id'], $clientId, $scopes, (string) $row['resource']);
        self::touchClient($clientId);
        return [$tokens, null];
    }

    // ── Tokens ────────────────────────────────────────────────────────────

    private static function createTokenRow(string $familyId, int $userId, string $clientId, array $scopes, string $resource): array
    {
        $s = self::settings();
        $access = self::randomToken();
        $refresh = self::randomToken();
        $accessTtl = $s['access_minutes'] * 60;
        self::pdo()->prepare('INSERT INTO mcp_oauth_tokens
            (family_id, user_id, client_id, scopes, resource, access_hash, access_expires_at, refresh_hash, refresh_expires_at, created_at, last_ip)
            VALUES (:f, :u, :c, :s, :r, :ah, :ae, :rh, :re, :t, :ip)')
            ->execute([
                'f' => $familyId,
                'u' => $userId,
                'c' => $clientId,
                's' => implode(' ', $scopes),
                'r' => $resource,
                'ah' => self::hash($access),
                'ae' => date('Y-m-d H:i:s', time() + $accessTtl),
                'rh' => self::hash($refresh),
                're' => date('Y-m-d H:i:s', time() + $s['refresh_days'] * 86400),
                't' => self::now(),
                'ip' => self::clientIp(),
            ]);
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => $accessTtl,
            'refresh_token' => $refresh,
            'scope' => implode(' ', $scopes),
        ];
    }

    /** @return array{0: ?array, 1: ?string} */
    public static function refresh(string $clientId, string $refreshToken): array
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM mcp_oauth_tokens WHERE refresh_hash = :h LIMIT 1 FOR UPDATE');
            $stmt->execute(['h' => self::hash($refreshToken)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || !hash_equals((string) $row['client_id'], $clientId)) {
                $pdo->rollBack();
                return [null, 'invalid_grant'];
            }
            if ($row['replaced_at'] !== null && $row['revoked_at'] === null) {
                // A refresh token that was already rotated is being replayed:
                // someone else may hold it. Kill the whole connection.
                $pdo->commit();
                self::revokeFamily((string) $row['family_id'], 'refresh_reuse', null);
                ActivityLogger::log('system', (int) $row['user_id'], null, 'mcp.refresh_reuse_detected', [
                    'client_id' => $clientId,
                    'family_id' => $row['family_id'],
                    'ip' => self::clientIp(),
                ]);
                return [null, 'invalid_grant'];
            }
            if ($row['revoked_at'] !== null || $row['replaced_at'] !== null || strtotime((string) $row['refresh_expires_at']) < time()) {
                $pdo->rollBack();
                return [null, 'invalid_grant'];
            }
            $pdo->prepare('UPDATE mcp_oauth_tokens SET replaced_at = :t WHERE id = :id')->execute(['t' => self::now(), 'id' => $row['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $user = self::loadUser((int) $row['user_id']);
        if (self::eligibilityProblem($user) !== null) {
            self::revokeFamily((string) $row['family_id'], 'no_longer_eligible', null);
            return [null, 'invalid_grant'];
        }
        $scopes = preg_split('/\s+/', trim((string) $row['scopes'])) ?: [];
        $tokens = self::createTokenRow((string) $row['family_id'], (int) $row['user_id'], $clientId, $scopes, (string) $row['resource']);
        self::touchClient($clientId);
        return [$tokens, null];
    }

    /**
     * Resolve a bearer token to a request context, or an error string.
     * @return array{0: ?array, 1: ?string}
     */
    public static function authenticate(string $bearer): array
    {
        if ($bearer === '' || strlen($bearer) > 200) {
            return [null, 'Missing or malformed access token.'];
        }
        $stmt = self::pdo()->prepare('SELECT * FROM mcp_oauth_tokens WHERE access_hash = :h LIMIT 1');
        $stmt->execute(['h' => self::hash($bearer)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['revoked_at'] !== null || strtotime((string) $row['access_expires_at']) < time()) {
            return [null, 'Access token is invalid, expired or revoked.'];
        }
        if (rtrim((string) $row['resource'], '/') !== rtrim(self::resourceUrl(), '/')) {
            return [null, 'Access token was issued for a different resource.'];
        }
        $user = self::loadUser((int) $row['user_id']);
        $problem = self::eligibilityProblem($user);
        if ($problem !== null) {
            return [null, $problem];
        }
        $granted = preg_split('/\s+/', trim((string) $row['scopes'])) ?: [];
        $scopes = McpPolicy::effectiveScopes($granted, fn (string $perm) => self::userHolds($user, $perm));
        if (!$scopes) {
            return [null, 'This account no longer holds any AI Connector permissions.'];
        }
        // Throttle last_used writes to once a minute per token.
        if ($row['last_used_at'] === null || strtotime((string) $row['last_used_at']) < time() - 60) {
            self::pdo()->prepare('UPDATE mcp_oauth_tokens SET last_used_at = :t, last_ip = :ip WHERE id = :id')
                ->execute(['t' => self::now(), 'ip' => self::clientIp(), 'id' => $row['id']]);
        }
        $client = self::getClient((string) $row['client_id']);
        return [[
            'user' => $user,
            'scopes' => $scopes,
            'token_id' => (int) $row['id'],
            'family_id' => (string) $row['family_id'],
            'client_id' => (string) $row['client_id'],
            'client_name' => (string) ($client['client_name'] ?? ''),
            'access_expires_at' => (string) $row['access_expires_at'],
        ], null];
    }

    public static function revokeFamily(string $familyId, string $reason, ?int $actorUserId): int
    {
        $stmt = self::pdo()->prepare('UPDATE mcp_oauth_tokens SET revoked_at = :t, revoked_reason = :r WHERE family_id = :f AND revoked_at IS NULL');
        $stmt->execute(['t' => self::now(), 'r' => mb_substr($reason, 0, 100), 'f' => $familyId]);
        $count = $stmt->rowCount();
        if ($actorUserId !== null) {
            ActivityLogger::log('admin', $actorUserId, null, 'mcp.revoked', ['family_id' => $familyId, 'reason' => $reason]);
        }
        return $count;
    }

    public static function revokeAll(int $actorUserId): int
    {
        $stmt = self::pdo()->prepare("UPDATE mcp_oauth_tokens SET revoked_at = :t, revoked_reason = 'revoke_all' WHERE revoked_at IS NULL");
        $stmt->execute(['t' => self::now()]);
        ActivityLogger::log('admin', $actorUserId, null, 'mcp.revoked_all', ['count' => $stmt->rowCount()]);
        return $stmt->rowCount();
    }

    /** RFC 7009: revoke by access or refresh token. Always "succeeds". */
    public static function revokeToken(string $token): void
    {
        $stmt = self::pdo()->prepare('SELECT family_id, user_id FROM mcp_oauth_tokens WHERE access_hash = :h OR refresh_hash = :h2 LIMIT 1');
        $hash = self::hash($token);
        $stmt->execute(['h' => $hash, 'h2' => $hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            self::revokeFamily((string) $row['family_id'], 'client_revoked', null);
            ActivityLogger::log('admin', (int) $row['user_id'], null, 'mcp.revoked', ['family_id' => $row['family_id'], 'reason' => 'client_revoked']);
        }
    }

    /** Live connections (one per family), newest first. */
    public static function connections(): array
    {
        $now = self::now();
        $stmt = self::pdo()->prepare("SELECT t.family_id, t.user_id, t.client_id, t.scopes, t.created_at, t.last_used_at, t.last_ip,
                    t.refresh_expires_at, u.name AS user_name, u.email AS user_email, c.client_name,
                    (SELECT MIN(t2.created_at) FROM mcp_oauth_tokens t2 WHERE t2.family_id = t.family_id) AS connected_at
               FROM mcp_oauth_tokens t
               LEFT JOIN users u ON u.id = t.user_id
               LEFT JOIN mcp_oauth_clients c ON c.client_id = t.client_id
              WHERE t.revoked_at IS NULL AND t.replaced_at IS NULL AND t.refresh_expires_at > :now
           ORDER BY COALESCE(t.last_used_at, t.created_at) DESC");
        $stmt->execute(['now' => $now]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    public static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function touchClient(string $clientId): void
    {
        self::pdo()->prepare('UPDATE mcp_oauth_clients SET last_used_at = :t WHERE client_id = :c')->execute(['t' => self::now(), 'c' => $clientId]);
    }

    public static function clientIp(): ?string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return $ip !== '' ? mb_substr($ip, 0, 45) : null;
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function pdo(): PDO
    {
        return Database::connection();
    }
}
