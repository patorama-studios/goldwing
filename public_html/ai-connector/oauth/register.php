<?php
/** RFC 7591 Dynamic Client Registration for the AI Connector (public clients). */
require_once __DIR__ . '/../../../app/mcp_bootstrap.php';

use App\Services\Database;
use App\Services\Mcp\McpAuthService;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    mcp_json_response(['error' => 'invalid_request', 'error_description' => 'POST JSON client metadata.'], 405, ['Allow' => 'POST']);
}
if (!McpAuthService::tablesReady() || !McpAuthService::settings()['enabled']) {
    mcp_json_response(['error' => 'temporarily_unavailable', 'error_description' => 'The AI Connector is switched off.'], 503);
}

// Registration is open (as MCP clients expect), so keep it from being used to
// fill the table: drop registrations that were never used after a day, and
// refuse bursts.
$pdo = Database::connection();
$pdo->prepare('DELETE FROM mcp_oauth_clients WHERE last_used_at IS NULL AND created_at < :cut')
    ->execute(['cut' => date('Y-m-d H:i:s', time() - 86400)]);
$recent = $pdo->prepare('SELECT COUNT(*) FROM mcp_oauth_clients WHERE created_at >= :since');
$recent->execute(['since' => date('Y-m-d H:i:s', time() - 3600)]);
if ((int) $recent->fetchColumn() >= 30) {
    mcp_json_response(['error' => 'temporarily_unavailable', 'error_description' => 'Too many registrations; try again later.'], 429);
}

[$client, $error] = McpAuthService::registerClient(mcp_request_params());
if ($client === null) {
    mcp_json_response(['error' => 'invalid_redirect_uri', 'error_description' => $error], 400);
}
mcp_json_response($client, 201);
