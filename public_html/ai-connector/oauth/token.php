<?php
/** OAuth token endpoint: authorization_code (PKCE S256) and refresh_token grants. */
require_once __DIR__ . '/../../../app/mcp_bootstrap.php';

use App\Services\Mcp\McpAuthService;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    mcp_json_response(['error' => 'invalid_request'], 405, ['Allow' => 'POST']);
}
if (!McpAuthService::tablesReady()) {
    mcp_json_response(['error' => 'temporarily_unavailable'], 503);
}

$p = mcp_request_params();
$str = static fn (string $k): string => is_string($p[$k] ?? null) ? trim($p[$k]) : '';
$clientId = $str('client_id');
if ($clientId === '' || McpAuthService::getClient($clientId) === null) {
    mcp_json_response(['error' => 'invalid_client'], 401);
}

$grant = $str('grant_type');
if ($grant === 'authorization_code') {
    if ($str('code') === '' || $str('code_verifier') === '' || $str('redirect_uri') === '') {
        mcp_json_response(['error' => 'invalid_request', 'error_description' => 'code, code_verifier and redirect_uri are required.'], 400);
    }
    [$tokens, $error] = McpAuthService::exchangeCode($clientId, $str('code'), $str('redirect_uri'), $str('code_verifier'), $str('resource') ?: null);
} elseif ($grant === 'refresh_token') {
    if ($str('refresh_token') === '') {
        mcp_json_response(['error' => 'invalid_request', 'error_description' => 'refresh_token is required.'], 400);
    }
    [$tokens, $error] = McpAuthService::refresh($clientId, $str('refresh_token'));
} else {
    mcp_json_response(['error' => 'unsupported_grant_type'], 400);
}

if ($tokens === null) {
    mcp_json_response(['error' => $error ?? 'invalid_grant'], 400);
}
mcp_json_response($tokens, 200, ['Pragma' => 'no-cache']);
