<?php
/**
 * Feature requests: service, permissions, notification and the AI Connector
 * tools, against a THROWAWAY database (refuses unless DB_NAME contains "test").
 * Needs Migrations 059 and 060 applied to it.
 *
 *   DB_HOST=127.0.0.1 DB_NAME=gw_test DB_USER=gw DB_PASS=gwpass php tests/test_feature_requests.php
 */
if (!str_contains(strtolower((string) getenv('DB_NAME')), 'test')) {
    fwrite(STDERR, "Refusing to run: DB_NAME must contain 'test'.\n");
    exit(2);
}
require_once __DIR__ . '/../app/mcp_bootstrap.php';

use App\Services\FeatureRequestService;
use App\Services\Mcp\McpAuthService;
use App\Services\Mcp\McpServer;
use App\Services\SettingsService;

$failures = 0;
$check = function (string $name, bool $ok, $detail = null) use (&$failures): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok || $detail === null ? '' : "\n      " . (is_string($detail) ? $detail : json_encode($detail))) . "\n";
    if (!$ok) {
        $failures++;
    }
};
$pdo = db();
$check('table installed (Migration 060)', FeatureRequestService::tableReady());

// People: an admin, and a non-admin (store manager).
$person = function (string $email, string $name, array $roles) use ($pdo): int {
    $id = (int) $pdo->query('SELECT id FROM users WHERE email = ' . $pdo->quote($email))->fetchColumn();
    if (!$id) {
        $pdo->prepare('INSERT INTO users (name, email, password_hash, is_active, created_at) VALUES (:n, :e, :h, 1, NOW())')->execute(['n' => $name, 'e' => $email, 'h' => 'x']);
        $id = (int) $pdo->lastInsertId();
    }
    $pdo->prepare('DELETE FROM user_roles WHERE user_id = :u')->execute(['u' => $id]);
    foreach ($roles as $role) {
        $pdo->prepare('INSERT INTO user_roles (user_id, role_id) SELECT :u, id FROM roles WHERE name = :r')->execute(['u' => $id, 'r' => $role]);
    }
    $pdo->prepare('DELETE FROM feature_requests WHERE user_id = :u')->execute(['u' => $id]);
    return $id;
};
$adminId = $person('fr-admin@example.test', 'Ada Admin', ['admin', 'mcp_connector']);
$storeId = $person('fr-store@example.test', 'Sam Store', ['store_manager']);
$admin = McpAuthService::loadUser($adminId);
$store = McpAuthService::loadUser($storeId);

$check('admin can submit', current_admin_can(FeatureRequestService::PERMISSION_SUBMIT, $admin));
$check('admin can manage', current_admin_can(FeatureRequestService::PERMISSION_MANAGE, $admin));
$check('store manager cannot submit', !current_admin_can(FeatureRequestService::PERMISSION_SUBMIT, $store));

// Validation.
foreach ([['', 'Some details here'], ['OK title', 'short'], [str_repeat('x', 201), 'Some details here']] as [$t, $d]) {
    try {
        FeatureRequestService::submit($admin, $t, $d, 'admin');
        $check('invalid request refused: ' . mb_substr($t, 0, 10), false);
    } catch (InvalidArgumentException $e) {
        $check('invalid request refused: ' . $e->getMessage(), true);
    }
}

// Notification address: none → saved but nobody emailed.
SettingsService::setGlobal(1, FeatureRequestService::NOTIFY_SETTING, '');
$beforeEmails = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM email_log')->fetchColumn();
$r = FeatureRequestService::submit($admin, 'Chapter export', "Export a chapter's members to Excel\nwith phone numbers.", 'admin');
$id1 = (int) $r['request']['id'];
$check('saved with who asked', $r['request']['requester_name'] === 'Ada Admin' && $r['request']['requester_email'] === 'fr-admin@example.test' && $r['request']['status'] === 'new');
$check('no address → not emailed', $r['notified'] === false && $r['request']['notified_at'] === null, $r['notify_note']);
$audit = $pdo->query("SELECT actor_id, metadata FROM activity_log WHERE action = 'feature_request.submitted' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$meta = json_decode($audit['metadata'] ?? '{}', true);
$check('audit: feature_request.submitted by the admin', (int) $audit['actor_id'] === $adminId && ($meta['target_type'] ?? '') === 'feature_request' && (int) ($meta['target_id'] ?? 0) === $id1, $audit);
$check('audit row shows in the Audit Hub', (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE action = 'feature_request.submitted' AND target_type = 'feature_request' AND target_id = {$id1}")->fetchColumn() === 1);

// With an address: exactly one email, to that address, admin-only.
SettingsService::setGlobal(1, FeatureRequestService::NOTIFY_SETTING, 'webmaster@example.test');
$r = FeatureRequestService::submit($admin, 'Rally map <b>', 'Show <script>x</script> rally routes on a map.', 'admin');
$id2 = (int) $r['request']['id'];
$emails = $pdo->query("SELECT recipient, subject, body FROM email_log WHERE id > {$beforeEmails} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$check('exactly one email, to the webmaster only', count($emails) === 1 && $emails[0]['recipient'] === 'webmaster@example.test', array_column($emails, 'recipient'));
$check('email names the request and who asked', str_contains($emails[0]['subject'] ?? '', '#' . $id2) && str_contains($emails[0]['body'] ?? '', 'Ada Admin'), $emails[0]['subject'] ?? null);
$check('email escapes what the admin typed', !str_contains($emails[0]['body'] ?? '', '<script>') && str_contains($emails[0]['body'] ?? '', '&lt;script&gt;'));
$check('notification outcome logged', (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE action IN ('feature_request.notified','feature_request.notify_failed') AND target_id = {$id2}")->fetchColumn() === 1);

// Status changes.
$after = FeatureRequestService::update($id1, $adminId, 'planned', 'Good idea, next month.');
$check('status + reply updated', $after['status'] === 'planned' && $after['response'] === 'Good idea, next month.' && (int) $after['status_changed_by'] === $adminId);
$check('update logged with before/after', str_contains((string) $pdo->query("SELECT metadata FROM activity_log WHERE action = 'feature_request.updated' AND target_id = {$id1} ORDER BY id DESC LIMIT 1")->fetchColumn(), '"planned"'));
try {
    FeatureRequestService::update($id1, $adminId, 'bogus', null);
    $check('bad status refused', false);
} catch (InvalidArgumentException $e) {
    $check('bad status refused', true);
}

// AI Connector tools (in-process, as the endpoint would call them).
$ctx = ['user' => $admin, 'scopes' => ['db:read'], 'client_name' => 'Claude (test)', 'family_id' => str_repeat('a', 32), 'access_expires_at' => null];
SettingsService::setGlobal(1, 'mcp.write_enabled', false);
$names = array_column(McpServer::toolsFor($ctx), 'name');
$check('tools listed even read-only with edits off', !array_diff(['suggest_feature', 'list_feature_requests', 'update_feature_request'], $names), $names);
$res = McpServer::callTool('suggest_feature', ['title' => 'Bulk renewal reminders', 'details' => 'Let me pick lapsed members and send one reminder.'], $ctx);
$data = $res['structuredContent'] ?? [];
$check('suggest_feature saves as source mcp', !$res['isError'] && ($data['saved'] ?? false) && FeatureRequestService::find((int) $data['request_id'])['source'] === 'mcp', $res['content'][0]['text'] ?? '');
$res = McpServer::callTool('list_feature_requests', ['status' => 'all', 'mine' => true], $ctx);
$check('list_feature_requests shows mine', !$res['isError'] && ($res['structuredContent']['returned'] ?? 0) === 3, $res['content'][0]['text'] ?? '');
$res = McpServer::callTool('update_feature_request', ['id' => $id2, 'status' => 'in_progress'], $ctx);
$check('update_feature_request (manager)', !$res['isError'] && FeatureRequestService::find($id2)['status'] === 'in_progress', $res['content'][0]['text'] ?? '');
$res = McpServer::callTool('suggest_feature', ['title' => 'x', 'details' => 'y'], $ctx);
$check('suggest_feature validation is a tool error', $res['isError']);
// Someone with the connector role but without the feature-request permission.
$pdo->exec("UPDATE role_permissions SET allowed = 0 WHERE permission_key = 'admin.feature_requests.submit' AND role_id = (SELECT id FROM roles WHERE name = 'admin')");
$res = McpServer::callTool('suggest_feature', ['title' => 'Blocked one', 'details' => 'Should not be saved at all.'], $ctx);
$check('permission removed → refused', $res['isError'] && str_contains($res['content'][0]['text'] ?? '', 'admin.feature_requests.submit'), $res['content'][0]['text'] ?? '');
$pdo->exec("UPDATE role_permissions SET allowed = 1 WHERE permission_key = 'admin.feature_requests.submit' AND role_id = (SELECT id FROM roles WHERE name = 'admin')");
$check('every call logged as mcp.tool.*', (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE actor_id = {$adminId} AND action = 'mcp.tool.suggest_feature'")->fetchColumn() >= 3);

// Daily limit.
for ($i = 0; $i < 30; $i++) {
    try {
        FeatureRequestService::submit($admin, 'Limit test ' . $i, 'Filling up the daily allowance.', 'admin');
    } catch (InvalidArgumentException $e) {
        break;
    }
}
$mine = (int) $pdo->query("SELECT COUNT(*) FROM feature_requests WHERE user_id = {$adminId}")->fetchColumn();
$check('daily limit of ' . FeatureRequestService::DAILY_LIMIT_PER_PERSON . ' per person', $mine === FeatureRequestService::DAILY_LIMIT_PER_PERSON, $mine);
$memberEmails = (int) $pdo->query("SELECT COUNT(*) FROM email_log WHERE id > {$beforeEmails} AND recipient <> 'webmaster@example.test'")->fetchColumn();
$check('no email to anyone but the webmaster', $memberEmails === 0, $memberEmails);

SettingsService::setGlobal(1, FeatureRequestService::NOTIFY_SETTING, '');
echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
