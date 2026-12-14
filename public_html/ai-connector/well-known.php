<?php
/**
 * OAuth discovery documents for the AI Connector, served at
 *   /.well-known/oauth-protected-resource      (RFC 9728)
 *   /.well-known/oauth-authorization-server    (RFC 8414)
 * via rewrites in public_html/.htaccess.
 */
require_once __DIR__ . '/../../app/mcp_bootstrap.php';

use App\Services\Mcp\McpAuthService;
use App\Services\Mcp\McpPolicy;

$base = McpAuthService::baseUrl();
$scopes = [McpPolicy::SCOPE_READ, McpPolicy::SCOPE_LOGS, McpPolicy::SCOPE_WRITE];

if (($_GET['type'] ?? '') === 'prm') {
    mcp_json_response([
        'resource' => McpAuthService::resourceUrl(),
        'authorization_servers' => [$base],
        'scopes_supported' => $scopes,
        'bearer_methods_supported' => ['header'],
        'resource_name' => 'Goldwing website (AI Connector)',
        'resource_documentation' => $base . '/admin/security/mcp.php',
    ]);
}

mcp_json_response([
    'issuer' => $base,
    'authorization_endpoint' => $base . '/ai-connector/oauth/authorize.php',
    'token_endpoint' => $base . '/ai-connector/oauth/token.php',
    'registration_endpoint' => $base . '/ai-connector/oauth/register.php',
    'revocation_endpoint' => $base . '/ai-connector/oauth/revoke.php',
    'response_types_supported' => ['code'],
    'grant_types_supported' => ['authorization_code', 'refresh_token'],
    'code_challenge_methods_supported' => ['S256'],
    'token_endpoint_auth_methods_supported' => ['none'],
    'revocation_endpoint_auth_methods_supported' => ['none'],
    'scopes_supported' => $scopes,
]);
