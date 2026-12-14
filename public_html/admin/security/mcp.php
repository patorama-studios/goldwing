<?php
// Admin → System → AI Connector (MCP): on/off switches, live connections
// (revoke one or all), who holds the role, and recent MCP activity.
// See docs/MCP_CONNECTOR.md.
require_once __DIR__ . '/../../../app/bootstrap.php';

use App\Services\Csrf;
use App\Services\Mcp\McpAuthService;
use App\Services\SettingsService;

require_permission('admin.mcp.manage');

$user = current_user();
$ready = McpAuthService::tablesReady();
$errors = [];
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::verify($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Your session expired. Reload the page and try again.';
    } elseif (!$ready) {
        $errors[] = 'Run Migration 059 first.';
    } else {
        require_stepup('/admin/security/mcp.php');
        $actorId = (int) $user['id'];
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'settings') {
            $enabled = !empty($_POST['enabled']);
            $write = !empty($_POST['write_enabled']);
            $limit = max(0, min(100000, (int) ($_POST['daily_write_limit'] ?? 500)));
            SettingsService::setGlobal($actorId, 'mcp.enabled', $enabled);
            SettingsService::setGlobal($actorId, 'mcp.write_enabled', $write);
            SettingsService::setGlobal($actorId, 'mcp.daily_write_limit', $limit);
            App\Services\ActivityLogger::log('admin', $actorId, null, 'mcp.settings_changed', [
                'enabled' => $enabled, 'write_enabled' => $write, 'daily_write_limit' => $limit,
            ]);
            $notice = 'Saved.';
        } elseif ($action === 'revoke' && preg_match('/^[a-f0-9]{32}$/', (string) ($_POST['family_id'] ?? ''))) {
            McpAuthService::revokeFamily((string) $_POST['family_id'], 'admin_revoked', $actorId);
            $notice = 'Connection revoked. The AI client is signed out on its next call.';
        } elseif ($action === 'revoke_all') {
            $count = McpAuthService::revokeAll($actorId);
            $notice = 'All connections revoked (' . (int) $count . ' token(s)).';
        }
    }
}

$settings = McpAuthService::settings();
$connections = $ready ? McpAuthService::connections() : [];
$connectorUrl = McpAuthService::resourceUrl();

$holders = [];
$activity = [];
try {
    $stmt = db()->prepare("SELECT u.id, u.name, u.email,
            EXISTS (SELECT 1 FROM user_roles ar JOIN roles rr ON rr.id = ar.role_id WHERE ar.user_id = u.id AND rr.name = :admin) AS is_admin
        FROM users u
        JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
        WHERE r.name = :role ORDER BY u.name");
    $stmt->execute(['role' => McpAuthService::ROLE, 'admin' => McpAuthService::ADMIN_ROLE]);
    $holders = $stmt->fetchAll();
    $stmt = db()->query("SELECT a.action, a.metadata, a.created_at, a.ip_address, u.name AS actor_name
        FROM activity_log a LEFT JOIN users u ON u.id = a.actor_id
        WHERE a.action LIKE 'mcp.%' ORDER BY a.created_at DESC, a.id DESC LIMIT 40");
    $activity = $stmt->fetchAll();
} catch (Throwable $e) {
}

$summarise = static function (array $row): string {
    $m = json_decode((string) ($row['metadata'] ?? ''), true) ?: [];
    if (str_starts_with($row['action'], 'mcp.row_')) {
        $key = isset($m['key']) ? json_encode($m['key']) : '';
        $cols = '';
        if (isset($m['before'], $m['after']) && is_array($m['before']) && is_array($m['after'])) {
            $changed = array_keys(array_filter($m['after'], fn ($v, $k) => ($m['before'][$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
            $cols = $changed ? ' — ' . implode(', ', array_slice($changed, 0, 6)) : '';
        }
        return ($m['target_type'] ?? '') . ' ' . $key . $cols;
    }
    if (isset($m['args']) && is_array($m['args'])) {
        $bits = [];
        foreach ($m['args'] as $k => $v) {
            $bits[] = $k . '=' . mb_strimwidth((string) $v, 0, 80, '…');
        }
        return ($m['ok'] ?? true ? '' : '✗ ' . ($m['error'] ?? '') . ' · ') . implode(' ', $bits);
    }
    return mb_strimwidth(json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '', 0, 160, '…');
};

$pageTitle = 'AI Connector';
$activePage = 'ai-connector';
require __DIR__ . '/../../../app/Views/partials/backend_head.php';
?>
<div class="flex h-screen overflow-hidden">
  <?php require __DIR__ . '/../../../app/Views/partials/backend_admin_sidebar.php'; ?>
  <main class="flex-1 overflow-y-auto bg-background-light relative">
    <?php $topbarTitle = 'AI Connector'; require __DIR__ . '/../../../app/Views/partials/backend_mobile_topbar.php'; ?>
    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

      <div>
        <h1 class="font-display text-2xl font-bold text-gray-900">AI Connector (MCP)</h1>
        <p class="text-sm text-gray-500">Lets an AI client such as Claude sign in as a named admin to read and edit site data and read logs. Every call is recorded in the Audit Hub.</p>
      </div>

      <?php foreach ($errors as $error): ?>
        <div class="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"><?= e($error) ?></div>
      <?php endforeach; ?>
      <?php if ($notice !== ''): ?>
        <div class="rounded-2xl border border-green-200 bg-green-50 p-4 text-sm text-green-800"><?= e($notice) ?></div>
      <?php endif; ?>

      <?php if (!$ready): ?>
        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-800">
          Not installed yet. Run <a class="underline" href="/admin/run-migration.php">the migration runner</a> (Migration 059).
        </div>
      <?php else: ?>

      <section class="rounded-2xl border border-gray-200 bg-white shadow-sm p-6 space-y-4">
        <h2 class="font-semibold text-gray-900">Switches</h2>
        <form method="post" class="space-y-4">
          <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
          <input type="hidden" name="action" value="settings">
          <label class="flex items-start gap-3 text-sm">
            <input type="checkbox" name="enabled" value="1" class="mt-1 rounded border-gray-300" <?= $settings['enabled'] ? 'checked' : '' ?>>
            <span><strong>Enable connector</strong><br><span class="text-gray-500">Off = no AI client can sign in, and every existing connection stops on its next call.</span></span>
          </label>
          <label class="flex items-start gap-3 text-sm">
            <input type="checkbox" name="write_enabled" value="1" class="mt-1 rounded border-gray-300" <?= $settings['write_enabled'] ? 'checked' : '' ?>>
            <span><strong>Allow edits</strong><br><span class="text-gray-500">Off = read-only for everyone, whatever their role allows. Edits write the database directly: they don't send emails or run Stripe.</span></span>
          </label>
          <label class="flex items-center gap-3 text-sm">
            <span class="w-56"><strong>Daily edit limit per person</strong></span>
            <input type="number" min="0" max="100000" name="daily_write_limit" value="<?= (int) $settings['daily_write_limit'] ?>" class="w-28 rounded-lg border border-gray-200 px-3 py-1.5 text-sm">
            <span class="text-gray-500">rows / 24 h (0 = no limit)</span>
          </label>
          <button class="rounded-full bg-primary-strong px-5 py-2 text-sm font-semibold text-white">Save</button>
        </form>
        <div class="rounded-xl bg-gray-50 p-4 text-sm text-gray-700 space-y-1">
          <div><strong>Connector URL:</strong> <code><?= e($connectorUrl) ?></code></div>
          <div class="text-gray-500">claude.ai: Settings → Connectors → Add custom connector. Claude Code: <code>claude mcp add --transport http goldwing <?= e($connectorUrl) ?></code>, then <code>/mcp</code> to sign in.</div>
        </div>
      </section>

      <section class="rounded-2xl border border-gray-200 bg-white shadow-sm p-6 space-y-3">
        <h2 class="font-semibold text-gray-900">Who can connect</h2>
        <?php if (!$holders): ?>
          <p class="text-sm text-gray-500">Nobody yet. Give an admin the <strong>mcp_connector</strong> (AI Connector) role from their member profile → Roles. Only people who also hold the <strong>admin</strong> role can connect, and they need 2FA.</p>
        <?php else: ?>
          <ul class="text-sm text-gray-700 list-disc pl-5">
            <?php foreach ($holders as $h): ?><li><?= e($h['name']) ?> <span class="text-gray-400"><?= e($h['email']) ?></span><?php if (!(int) $h['is_admin']): ?> <span class="text-red-600 font-medium">· not an admin, so can't connect</span><?php endif; ?></li><?php endforeach; ?>
          </ul>
          <p class="text-xs text-gray-500">What they can do comes from the role's permissions in the Role Builder (section "AI Connector (MCP)"). Untick "AI client can edit data" for a read-only connector.</p>
        <?php endif; ?>
      </section>

      <section class="rounded-2xl border border-gray-200 bg-white shadow-sm p-6 space-y-3">
        <div class="flex items-center justify-between">
          <h2 class="font-semibold text-gray-900">Live connections</h2>
          <?php if ($connections): ?>
            <form method="post" onsubmit="return confirm('Sign out every AI client now?');">
              <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
              <input type="hidden" name="action" value="revoke_all">
              <button class="rounded-full border border-red-200 px-4 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50">Revoke all</button>
            </form>
          <?php endif; ?>
        </div>
        <?php if (!$connections): ?>
          <p class="text-sm text-gray-500">No AI clients are connected.</p>
        <?php else: ?>
          <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
              <thead class="text-left text-xs uppercase text-gray-500"><tr>
                <th class="py-2 pr-4">Person</th><th class="py-2 pr-4">Client</th><th class="py-2 pr-4">Scopes</th>
                <th class="py-2 pr-4">Connected</th><th class="py-2 pr-4">Last used</th><th class="py-2 pr-4">Expires</th><th></th>
              </tr></thead>
              <tbody class="divide-y divide-gray-100">
              <?php foreach ($connections as $c): ?>
                <tr>
                  <td class="py-2 pr-4"><?= e($c['user_name'] ?? ('User #' . (int) $c['user_id'])) ?></td>
                  <td class="py-2 pr-4"><?= e($c['client_name'] ?? $c['client_id']) ?></td>
                  <td class="py-2 pr-4 text-xs"><?= e($c['scopes']) ?></td>
                  <td class="py-2 pr-4 text-xs"><?= e($c['connected_at']) ?></td>
                  <td class="py-2 pr-4 text-xs"><?= e($c['last_used_at'] ?? '—') ?><?= $c['last_ip'] ? '<br><span class="text-gray-400">' . e($c['last_ip']) . '</span>' : '' ?></td>
                  <td class="py-2 pr-4 text-xs"><?= e($c['refresh_expires_at']) ?></td>
                  <td class="py-2">
                    <form method="post">
                      <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                      <input type="hidden" name="action" value="revoke">
                      <input type="hidden" name="family_id" value="<?= e($c['family_id']) ?>">
                      <button class="rounded-full border border-gray-200 px-3 py-1 text-xs font-semibold text-gray-700 hover:border-red-300 hover:text-red-700">Revoke</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

      <section class="rounded-2xl border border-gray-200 bg-white shadow-sm p-6 space-y-3">
        <div class="flex items-center justify-between">
          <h2 class="font-semibold text-gray-900">Recent AI Connector activity</h2>
          <a class="text-xs font-semibold text-blue-600 hover:underline" href="/admin/audit/?source=activity&amp;q=mcp.">Open in Audit Hub</a>
        </div>
        <?php if (!$activity): ?>
          <p class="text-sm text-gray-500">Nothing yet.</p>
        <?php else: ?>
          <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
              <thead class="text-left text-xs uppercase text-gray-500"><tr>
                <th class="py-2 pr-4">When</th><th class="py-2 pr-4">Who</th><th class="py-2 pr-4">Action</th><th class="py-2">Detail</th>
              </tr></thead>
              <tbody class="divide-y divide-gray-100">
              <?php foreach ($activity as $a): ?>
                <tr>
                  <td class="py-2 pr-4 text-xs whitespace-nowrap"><?= e($a['created_at']) ?></td>
                  <td class="py-2 pr-4 text-xs"><?= e($a['actor_name'] ?? 'System') ?></td>
                  <td class="py-2 pr-4 text-xs font-mono"><?= e($a['action']) ?></td>
                  <td class="py-2 text-xs text-gray-600"><?= e($summarise($a)) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

      <?php endif; ?>
    </div>
  </main>
</div>
<?php require __DIR__ . '/../../../app/Views/partials/backend_footer.php'; ?>
