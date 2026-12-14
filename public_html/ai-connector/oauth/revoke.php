<?php
/** RFC 7009 token revocation (access or refresh token; revokes the connection). */
require_once __DIR__ . '/../../../app/mcp_bootstrap.php';

use App\Services\Mcp\McpAuthService;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    mcp_json_response(['error' => 'invalid_request'], 405, ['Allow' => 'POST']);
}
$p = mcp_request_params();
$token = is_string($p['token'] ?? null) ? trim($p['token']) : '';
if ($token !== '' && McpAuthService::tablesReady()) {
    McpAuthService::revokeToken($token);
}
http_response_code(200);
header('Cache-Control: no-store');
