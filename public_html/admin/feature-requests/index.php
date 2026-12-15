<?php
// Admin → System → Feature Requests: admins ask for something to be added or
// changed on the site; the webmaster sees the list, replies and sets status.
// Requests can also come from the AI Connector's suggest_feature tool.
// See App\Services\FeatureRequestService.
require_once __DIR__ . '/../../../app/bootstrap.php';

use App\Services\ActivityLogger;
use App\Services\Csrf;
use App\Services\FeatureRequestService;
use App\Services\SettingsService;

require_permission(FeatureRequestService::PERMISSION_SUBMIT);

$user = current_user();
$canManage = current_admin_can(FeatureRequestService::PERMISSION_MANAGE, $user);
$ready = FeatureRequestService::tableReady();
$errors = [];
$notice = '';
$form = ['title' => '', 'details' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!Csrf::verify($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Your session expired. Reload the page and try again.';
    } elseif (!$ready) {
        $errors[] = 'Run Migration 060 first.';
    } elseif ($action === 'submit') {
        $form = ['title' => (string) ($_POST['title'] ?? ''), 'details' => (string) ($_POST['details'] ?? '')];
        try {
            $result = FeatureRequestService::submit($user, $form['title'], $form['details'], 'admin');
            $notice = 'Thanks! Your request #' . (int) $result['request']['id'] . ' was saved. ' . $result['notify_note'];
            $form = ['title' => '', 'details' => ''];
        } catch (\InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    } elseif ($action === 'update' && $canManage) {
        try {
            FeatureRequestService::update(
                (int) ($_POST['id'] ?? 0),
                (int) $user['id'],
                isset($_POST['status']) ? (string) $_POST['status'] : null,
                isset($_POST['response']) ? (string) $_POST['response'] : null
            );
            $notice = 'Request #' . (int) ($_POST['id'] ?? 0) . ' updated.';
        } catch (\InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    } elseif ($action === 'notify_settings' && $canManage) {
        // Where request emails go is a routing change: ask for step-up.
        require_stepup('/admin/feature-requests/');
        $email = trim((string) ($_POST['notify_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'That is not a valid email address.';
        } else {
            $old = FeatureRequestService::notifyEmail();
            SettingsService::setGlobal((int) $user['id'], FeatureRequestService::NOTIFY_SETTING, $email);
            ActivityLogger::log('admin', (int) $user['id'], null, 'feature_request.notify_address_changed', [
                'before' => $old, 'after' => $email,
            ]);
            $notice = $email === '' ? 'Request emails switched off. New requests still appear here.' : 'New requests will be emailed to ' . $email . '.';
        }
    } else {
        $errors[] = 'You can\'t do that here.';
    }
}

$statusFilter = (string) ($_GET['status'] ?? 'open');
if ($statusFilter !== 'open' && $statusFilter !== 'all' && !isset(FeatureRequestService::STATUSES[$statusFilter])) {
    $statusFilter = 'open';
}
$requests = $ready ? FeatureRequestService::list($statusFilter === 'all' ? '' : $statusFilter, 200) : [];
$counts = $ready ? FeatureRequestService::counts() : [];
$notifyEmail = FeatureRequestService::notifyEmail();
$statusClasses = [
    'new' => 'bg-amber-100 text-amber-800',
    'planned' => 'bg-blue-100 text-blue-800',
    'in_progress' => 'bg-indigo-100 text-indigo-800',
    'done' => 'bg-green-100 text-green-800',
    'declined' => 'bg-gray-100 text-gray-600',
];

$pageTitle = 'Feature Requests';
$activePage = 'feature-requests';
require __DIR__ . '/../../../app/Views/partials/backend_head.php';
?>
<div class="flex h-screen overflow-hidden">
  <?php require __DIR__ . '/../../../app/Views/partials/backend_admin_sidebar.php'; ?>
  <main class="flex-1 overflow-y-auto bg-background-light relative">
    <?php $topbarTitle = 'Feature Requests'; require __DIR__ . '/../../../app/Views/partials/backend_mobile_topbar.php'; ?>
    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

      <div>
        <h1 class="font-display text-2xl font-bold text-gray-900">Feature Requests</h1>
        <p class="text-sm text-gray-500">Need something added or changed on the website? Describe it here and the webmaster is told straight away. You can also ask Claude to send one through the AI Connector ("suggest a feature").</p>
      </div>

      <?php foreach ($errors as $error): ?>
        <div class="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"><?= e($error) ?></div>
      <?php endforeach; ?>
      <?php if ($notice !== ''): ?>
        <div class="rounded-2xl border border-green-200 bg-green-50 p-4 text-sm text-green-800"><?= e($notice) ?></div>
      <?php endif; ?>

      <?php if (!$ready): ?>
        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-800">
          Not installed yet. Run <a class="underline" href="/admin/run-migration.php">the migration runner</a> (Migration 060).
        </div>
      <?php else: ?>

      <section class="rounded-2xl border border-gray-200 bg-white shadow-sm p-6 space-y-4" id="new-request">
        <h2 class="font-semibold text-gray-900">Ask for a feature</h2>
        <form method="post" class="space-y-4">
          <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
          <input type="hidden" name="action" value="submit">
          <label class="block text-sm">
            <span class="font-medium text-gray-700">What do you need, in a few words?</span>
            <input type="text" name="title" maxlength="<?= FeatureRequestService::MAX_TITLE ?>" required value="<?= e($form['title']) ?>" placeholder="e.g. Export the chapter member list to Excel" class="mt-1 block w-full rounded-lg border-gray-300 text-sm">
          </label>
          <label class="block text-sm">
            <span class="font-medium text-gray-700">Details</span>
            <span class="block text-xs text-gray-500">What should it do, who would use it, and where on the site? Examples help.</span>
            <textarea name="details" rows="5" maxlength="<?= FeatureRequestService::MAX_DETAILS ?>" required class="mt-1 block w-full rounded-lg border-gray-300 text-sm"><?= e($form['details']) ?></textarea>
          </label>
          <button type="submit" class="inline-flex items-center rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:opacity-90">Send request</button>
          <p class="text-xs text-gray-500">Your name and email are saved with the request. Nothing is sent to members.</p>
        </form>
      </section>

      <?php if ($canManage): ?>
      <section class="rounded-2xl border border-gray-200 bg-white shadow-sm p-6 space-y-3">
        <h2 class="font-semibold text-gray-900">Who gets told about new requests</h2>
        <?php if ($notifyEmail === ''): ?>
          <p class="text-sm text-amber-700">Nobody is emailed yet. New requests only show here (with a count next to <strong>Feature Requests</strong> in the menu) until you set an address.</p>
        <?php endif; ?>
        <form method="post" class="flex flex-wrap items-end gap-3">
          <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
          <input type="hidden" name="action" value="notify_settings">
          <label class="block text-sm">
            <span class="font-medium text-gray-700">Email new requests to</span>
            <input type="email" name="notify_email" value="<?= e($notifyEmail) ?>" placeholder="webmaster's email" class="mt-1 block w-80 max-w-full rounded-lg border-gray-300 text-sm">
          </label>
          <button type="submit" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Save</button>
        </form>
        <p class="text-xs text-gray-500">One address only. The email wording is under Settings → Notifications ("Admin: feature request"), where it can also be switched off.</p>
      </section>
      <?php endif; ?>

      <section class="rounded-2xl border border-gray-200 bg-white shadow-sm p-6 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h2 class="font-semibold text-gray-900">Requests</h2>
          <div class="flex flex-wrap gap-2 text-xs">
            <?php
            $tabs = ['open' => 'Open', 'all' => 'All'] + FeatureRequestService::STATUSES;
            foreach ($tabs as $key => $label):
                $n = $key === 'all' ? array_sum($counts) : ($key === 'open' ? array_sum($counts) - ($counts['done'] ?? 0) - ($counts['declined'] ?? 0) : ($counts[$key] ?? 0));
            ?>
              <a href="?status=<?= e($key) ?>" class="rounded-full px-3 py-1 font-semibold <?= $statusFilter === $key ? 'bg-gray-900 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200' ?>"><?= e($label) ?> (<?= (int) $n ?>)</a>
            <?php endforeach; ?>
          </div>
        </div>
        <?php if (!$requests): ?>
          <p class="text-sm text-gray-500">No requests here yet.</p>
        <?php endif; ?>
        <div class="divide-y divide-gray-100">
        <?php foreach ($requests as $r): ?>
          <article id="request-<?= (int) $r['id'] ?>" class="py-4 space-y-2">
            <div class="flex flex-wrap items-center gap-2">
              <span class="text-xs font-mono text-gray-400">#<?= (int) $r['id'] ?></span>
              <h3 class="font-semibold text-gray-900"><?= e($r['title']) ?></h3>
              <span class="rounded-full px-2 py-0.5 text-xs font-semibold <?= $statusClasses[$r['status']] ?? 'bg-gray-100 text-gray-600' ?>"><?= e(FeatureRequestService::STATUSES[$r['status']] ?? $r['status']) ?></span>
            </div>
            <p class="text-xs text-gray-500">
              Asked by <?= e($r['requester_name']) ?> <span class="text-gray-400"><?= e($r['requester_email']) ?></span>
              · <?= e(FeatureRequestService::SOURCES[$r['source']] ?? $r['source']) ?>
              · <?= e($r['created_at']) ?>
              <?php if ($canManage): ?> · <?= $r['notified_at'] ? 'emailed ' . e($r['notified_at']) : 'not emailed' ?><?php endif; ?>
            </p>
            <div class="text-sm text-gray-700 whitespace-pre-line"><?= e($r['details']) ?></div>
            <?php if (!empty($r['response']) && !$canManage): ?>
              <div class="rounded-lg bg-gray-50 p-3 text-sm text-gray-700"><span class="font-semibold">Reply:</span> <span class="whitespace-pre-line"><?= e($r['response']) ?></span></div>
            <?php endif; ?>
            <?php if ($canManage): ?>
              <form method="post" class="flex flex-wrap items-start gap-3 pt-1">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <select name="status" class="rounded-lg border-gray-300 text-sm">
                  <?php foreach (FeatureRequestService::STATUSES as $key => $label): ?>
                    <option value="<?= e($key) ?>" <?= $r['status'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                  <?php endforeach; ?>
                </select>
                <textarea name="response" rows="1" placeholder="Reply to the requester (shown on this page)" class="flex-1 min-w-[16rem] rounded-lg border-gray-300 text-sm"><?= e((string) ($r['response'] ?? '')) ?></textarea>
                <button type="submit" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Update</button>
              </form>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
        </div>
      </section>

      <?php endif; ?>
    </div>
  </main>
</div>
<?php require __DIR__ . '/../../../app/Views/partials/backend_footer.php'; ?>
