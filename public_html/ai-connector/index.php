<?php
/**
 * AI Connector (MCP) endpoint — Streamable HTTP, JSON responses.
 * Connector URL: https://<site>/mcp   See docs/MCP_CONNECTOR.md.
 */
require_once __DIR__ . '/../../app/mcp_bootstrap.php';

use App\Services\Mcp\McpAuthService;
use App\Services\Mcp\McpServer;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$prmUrl = McpAuthService::baseUrl() . '/.well-known/oauth-protected-resource';

// DNS-rebinding guard (MCP spec): a browser Origin must be this site.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && rtrim(strtolower($origin), '/') !== strtolower(McpAuthService::baseUrl())) {
    mcp_json_response(['error' => 'Origin not allowed.'], 403);
}

if ($method !== 'POST') {
    // No server-initiated SSE stream and no sessions to delete.
    mcp_json_response(['error' => 'Use POST with a JSON-RPC message.'], 405, ['Allow' => 'POST']);
}

if (!McpAuthService::tablesReady()) {
    mcp_json_response(['error' => 'The AI Connector is not installed yet (run Migration 059).'], 503);
}

[$ctx, $authError] = McpAuthService::authenticate(mcp_bearer_token());
if ($ctx === null) {
    $desc = str_replace('"', "'", (string) $authError);
    mcp_json_response(['error' => 'invalid_token', 'error_description' => $authError], 401, [
        'WWW-Authenticate' => 'Bearer resource_metadata="' . $prmUrl . '", error="invalid_token", error_description="' . $desc . '"',
    ]);
}

$raw = file_get_contents('php://input', false, null, 0, 1048576);
$message = json_decode((string) $raw, true);
if (!is_array($message)) {
    mcp_json_response(McpServer::error(null, -32700, 'Parse error'), 400);
}

@set_time_limit(60);

// A JSON array is a (pre-2025-06-18) batch.
if (array_is_list($message) && $message !== []) {
    $responses = [];
    foreach ($message as $item) {
        $r = McpServer::handle($item, $ctx);
        if ($r !== null) {
            $responses[] = $r;
        }
    }
    if (!$responses) {
        http_response_code(202);
        exit;
    }
    mcp_json_response($responses);
}

$response = McpServer::handle($message, $ctx);
if ($response === null) {
    http_response_code(202);
    exit;
}
mcp_json_response($response);
