<?php
/**
 * AI Connector sign-in + consent (OAuth authorization endpoint).
 * Uses the normal site login (with its 2FA), then step-up, then an explicit
 * consent screen. Only people holding the mcp_connector role get past it.
 */
require_once __DIR__ . '/../../../app/bootstrap.php';

use App\Services\ActivityLogger;
use App\Services\Csrf;
use App\Services\Mcp\McpAuthService;
use App\Services\Mcp\McpPolicy;

$render = static function (string $title, string $bodyHtml, int $status = 200): void {
    http_response_code($status);
    header('Cache-Control: no-store');
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title><?= e($title) ?> — Goldwing</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; background: #f8fafc; color: #0f172a; margin: 0; padding: 2rem 1rem; }
    .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 1.75rem; max-width: 520px; margin: 0 auto; }
    h1 { font-size: 1.25rem; margin: 0 0 .75rem; }
    p, li { font-size: .925rem; line-height: 1.5; }
    .muted { color: #64748b; font-size: .825rem; }
    .scope { display: flex; gap: .6rem; align-items: flex-start; padding: .6rem 0; border-top: 1px solid #f1f5f9; }
    .scope input { margin-top: .25rem; }
    .warn { background: #fffbeb; border: 1px solid #fde68a; border-radius: 8px; padding: .6rem .8rem; font-size: .85rem; }
    .err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; border-radius: 8px; padding: .75rem .9rem; }
    .actions { display: flex; gap: .75rem; margin-top: 1.25rem; }
    button { border: 0; border-radius: 8px; padding: .65rem 1.1rem; font-size: .9rem; font-weight: 600; cursor: pointer; }
    .approve { background: #1d4ed8; color: #fff; }
    .deny { background: #f1f5f9; color: #0f172a; }
    code { background: #f1f5f9; padding: 1px 5px; border-radius: 4px; font-size: .85em; }
  </style>
</head>
<body><div class="card"><?= $bodyHtml ?></div></body>
</html><?php
    exit;
};
$fail = static function (string $message, int $status = 400) use ($render): void {
    $render('AI Connector', '<h1>AI Connector</h1><div class="err">' . e($message) . '</div>'
        . '<p class="muted">Nothing was shared. You can close this window.</p>', $status);
};
$redirectWith = static function (string $redirectUri, array $params): void {
    $sep = str_contains($redirectUri, '?') ? '&' : '?';
    header('Cache-Control: no-store');
    header('Location: ' . $redirectUri . $sep . http_build_query($params));
    exit;
};

if (!McpAuthService::tablesReady()) {
    $fail('The AI Connector is not installed on this site yet.', 503);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$_SESSION['mcp_auth_requests'] = array_slice((array) ($_SESSION['mcp_auth_requests'] ?? []), -5, null, true);

// ── 1. Work out the request (GET = new; POST = consent for a stored one) ──
if ($method === 'POST') {
    $nonce = (string) ($_POST['request'] ?? '');
    $req = $_SESSION['mcp_auth_requests'][$nonce] ?? null;
    if (!is_array($req)) {
        $fail('This sign-in request has expired. Start again from your AI client.');
    }
} else {
    $q = static fn (string $k): string => is_string($_GET[$k] ?? null) ? trim($_GET[$k]) : '';
    $req = [
        'client_id' => $q('client_id'),
        'redirect_uri' => $q('redirect_uri'),
        'response_type' => $q('response_type'),
        'state' => $q('state'),
        'code_challenge' => $q('code_challenge'),
        'code_challenge_method' => $q('code_challenge_method'),
        'scope' => $q('scope'),
        'resource' => $q('resource'),
    ];
    $nonce = bin2hex(random_bytes(16));
}

// Client + redirect are checked before anything is sent back to redirect_uri.
$client = McpAuthService::getClient($req['client_id']);
if ($client === null) {
    $fail('Unknown AI client. Remove the connector in your AI app and add it again.');
}
if (!McpAuthService::clientAllowsRedirect($client, $req['redirect_uri'])) {
    $fail('This AI client asked to return to an address that is not allowed.');
}
$errorBack = static function (string $error, string $description = '') use ($req, $redirectWith): void {
    $params = ['error' => $error, 'iss' => McpAuthService::baseUrl()];
    if ($description !== '') {
        $params['error_description'] = $description;
    }
    if ($req['state'] !== '') {
        $params['state'] = $req['state'];
    }
    $redirectWith($req['redirect_uri'], $params);
};
if ($req['response_type'] !== 'code') {
    $errorBack('unsupported_response_type');
}
if ($req['code_challenge_method'] !== 'S256' || !preg_match('/^[A-Za-z0-9\-_]{43,128}$/', $req['code_challenge'])) {
    $errorBack('invalid_request', 'PKCE with S256 is required.');
}
if ($req['resource'] !== '' && rtrim($req['resource'], '/') !== rtrim(McpAuthService::resourceUrl(), '/')) {
    $errorBack('invalid_target', 'Unknown resource.');
}
if (strlen($req['state']) > 500) {
    $errorBack('invalid_request', 'state is too long.');
}

// ── 2. Signed in? (normal login, with its 2FA) ──
$sessionUser = current_user();
if (!$sessionUser) {
    // Always come back through the extensionless address (see .htaccess).
    $_SESSION['mcp_authorize_return'] = '/oauth/authorize?' . (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: /login.php');
    exit;
}
if (is_impersonating()) {
    $fail('Stop viewing the site as a member before connecting an AI client.', 403);
}
unset($_SESSION['mcp_authorize_return']);

// ── 3. Allowed to use the connector? ──
$user = McpAuthService::loadUser((int) $sessionUser['id']);
$problem = McpAuthService::eligibilityProblem($user);
if ($problem !== null) {
    ActivityLogger::log('admin', (int) $sessionUser['id'], null, 'mcp.authorize_refused', ['client' => $client['client_name'], 'reason' => $problem]);
    $fail($problem, 403);
}

// ── 4. Fresh proof of identity (step-up), even if already signed in ──
// stepup.php returns to this URL afterwards (and replays a consent POST).
require_stepup('/oauth/authorize?' . http_build_query(array_filter($req, fn ($v) => $v !== '')));

$settings = McpAuthService::settings();
$requested = McpPolicy::normaliseScopes($req['scope']);
$available = array_values(array_filter($requested, fn ($s) => McpAuthService::userHolds($user, McpPolicy::SCOPE_PERMISSIONS[$s])));
if (!in_array(McpPolicy::SCOPE_READ, $available, true)) {
    $available = array_merge([McpPolicy::SCOPE_READ], $available);
}

// ── 5. Consent ──
if ($method === 'POST') {
    if (!Csrf::verify($_POST['csrf_token'] ?? '')) {
        $fail('Your session expired. Start again from your AI client.');
    }
    unset($_SESSION['mcp_auth_requests'][$nonce]);
    if (($_POST['decision'] ?? '') !== 'approve') {
        ActivityLogger::log('admin', (int) $user['id'], null, 'mcp.authorize_denied', ['client' => $client['client_name']]);
        $errorBack('access_denied', 'The person declined.');
    }
    $chosen = array_values(array_intersect($available, array_map('strval', (array) ($_POST['scopes'] ?? []))));
    if (!in_array(McpPolicy::SCOPE_READ, $chosen, true)) {
        $chosen[] = McpPolicy::SCOPE_READ;
    }
    $code = McpAuthService::issueCode($client['client_id'], (int) $user['id'], $req['redirect_uri'], $req['code_challenge'], $chosen, McpAuthService::resourceUrl());
    ActivityLogger::log('admin', (int) $user['id'], null, 'mcp.authorized', [
        'client' => $client['client_name'],
        'client_id' => $client['client_id'],
        'scopes' => $chosen,
        'redirect_host' => parse_url($req['redirect_uri'], PHP_URL_HOST),
    ]);
    $params = ['code' => $code, 'iss' => McpAuthService::baseUrl()];
    if ($req['state'] !== '') {
        $params['state'] = $req['state'];
    }
    $redirectWith($req['redirect_uri'], $params);
}

$_SESSION['mcp_auth_requests'][$nonce] = $req;
$labels = [
    McpPolicy::SCOPE_READ => ['Read site data', 'Members, orders, events, pages, settings and so on. Passwords, 2FA secrets and keys stay hidden.'],
    McpPolicy::SCOPE_LOGS => ['Read activity and logs', 'Email log, sign-ins, audit trail, webhook and system logs.'],
    McpPolicy::SCOPE_WRITE => ['Edit data', 'Insert, change and delete single rows. Every change is logged with before and after values.'
        . ($settings['write_enabled'] ? '' : ' Edits are currently switched off site-wide, so this only takes effect if a webmaster turns them on.')],
];
$host = (string) parse_url($req['redirect_uri'], PHP_URL_HOST);
ob_start();
?>
<h1>Connect an AI client to Goldwing</h1>
<p><strong><?= e($client['client_name']) ?></strong> wants to act as <strong><?= e($user['name']) ?></strong> (<?= e($user['email']) ?>) on this website.</p>
<p class="muted">It will return to <code><?= e($host) ?></code>. Only approve this if you just started connecting from your AI app.</p>
<form method="post" action="/oauth/authorize">
  <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
  <input type="hidden" name="request" value="<?= e($nonce) ?>">
  <?php foreach ($available as $scope): [$label, $help] = $labels[$scope]; ?>
    <label class="scope">
      <input type="checkbox" name="scopes[]" value="<?= e($scope) ?>" checked <?= $scope === McpPolicy::SCOPE_READ ? 'disabled' : '' ?>>
      <span><strong><?= e($label) ?></strong><br><span class="muted"><?= e($help) ?></span></span>
    </label>
  <?php endforeach; ?>
  <input type="hidden" name="scopes[]" value="<?= e(McpPolicy::SCOPE_READ) ?>">
  <p class="warn">Everything the AI does is recorded in the Audit Hub under your name. You can disconnect it any time in Admin → System → AI Connector.</p>
  <div class="actions">
    <button class="approve" type="submit" name="decision" value="approve">Approve</button>
    <button class="deny" type="submit" name="decision" value="deny">Deny</button>
  </div>
</form>
<?php
$render('Connect an AI client', (string) ob_get_clean());
