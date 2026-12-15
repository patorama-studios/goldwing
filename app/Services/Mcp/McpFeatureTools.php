<?php
namespace App\Services\Mcp;

use App\Services\FeatureRequestService;

/**
 * Feature requests through the AI Connector. The connector is already
 * admin-only (McpAuthService); on top of that these tools check the person's
 * own site permissions (admin.feature_requests.submit / .manage), not the
 * mcp_connector role's, because this is the person asking, not the AI client
 * editing data. They don't depend on "Allow edits".
 */
class McpFeatureTools
{
    public static function suggest(array $args, array $ctx): array
    {
        self::requirePermission($ctx, FeatureRequestService::PERMISSION_SUBMIT, 'send feature requests');
        try {
            $result = FeatureRequestService::submit(
                $ctx['user'],
                (string) ($args['title'] ?? ''),
                (string) ($args['details'] ?? ''),
                'mcp',
                ['client' => $ctx['client_name'] ?? null]
            );
        } catch (\InvalidArgumentException $e) {
            throw new McpToolError($e->getMessage());
        }
        return [
            'saved' => true,
            'request_id' => (int) $result['request']['id'],
            'title' => $result['request']['title'],
            'status' => $result['request']['status'],
            'webmaster_emailed' => $result['notified'],
            'note' => $result['notify_note'],
            'link' => FeatureRequestService::adminLink((int) $result['request']['id']),
        ];
    }

    public static function list(array $args, array $ctx): array
    {
        self::requirePermission($ctx, FeatureRequestService::PERMISSION_SUBMIT, 'see feature requests');
        $status = (string) ($args['status'] ?? 'open');
        if ($status === 'all') {
            $status = '';
        } elseif ($status !== 'open' && !isset(FeatureRequestService::STATUSES[$status])) {
            throw new McpToolError('status must be open, all, or one of: ' . implode(', ', array_keys(FeatureRequestService::STATUSES)) . '.');
        }
        $rows = FeatureRequestService::list($status, (int) ($args['limit'] ?? 50), (int) ($args['offset'] ?? 0));
        if (!empty($args['mine'])) {
            $rows = array_values(array_filter($rows, fn ($r) => (int) $r['user_id'] === (int) $ctx['user']['id']));
        }
        return [
            'counts' => FeatureRequestService::counts(),
            'returned' => count($rows),
            'requests' => array_map(fn ($r) => [
                'id' => (int) $r['id'],
                'title' => $r['title'],
                'details' => $r['details'],
                'status' => $r['status'],
                'asked_by' => $r['requester_name'],
                'asked_by_email' => $r['requester_email'],
                'source' => FeatureRequestService::SOURCES[$r['source']] ?? $r['source'],
                'created_at' => $r['created_at'],
                'response' => $r['response'],
            ], $rows),
        ];
    }

    public static function update(array $args, array $ctx): array
    {
        self::requirePermission($ctx, FeatureRequestService::PERMISSION_MANAGE, 'change feature requests');
        if (!array_key_exists('status', $args) && !array_key_exists('response', $args)) {
            throw new McpToolError('Give status and/or response.');
        }
        try {
            $after = FeatureRequestService::update(
                (int) ($args['id'] ?? 0),
                (int) $ctx['user']['id'],
                isset($args['status']) ? (string) $args['status'] : null,
                isset($args['response']) ? (string) $args['response'] : null
            );
        } catch (\InvalidArgumentException $e) {
            throw new McpToolError($e->getMessage());
        }
        return ['updated' => true, 'id' => (int) $after['id'], 'status' => $after['status'], 'response' => $after['response']];
    }

    private static function requirePermission(array $ctx, string $permission, string $what): void
    {
        if (!FeatureRequestService::tableReady()) {
            throw new McpToolError('Feature requests are not installed yet (run Migration 060).');
        }
        $roles = (array) ($ctx['user']['roles'] ?? []);
        if (!function_exists('current_admin_can') || !current_admin_can($permission, ['id' => $ctx['user']['id'], 'roles' => $roles])) {
            throw new McpToolError("Your account isn't allowed to {$what} ({$permission}).");
        }
    }
}
