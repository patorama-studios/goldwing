<?php
/**
 * Bootstrap for the AI Connector's machine endpoints (/mcp, /ai-connector/oauth/token,
 * /ai-connector/oauth/register, /.well-known/*). Unlike app/bootstrap.php it starts no
 * PHP session and sets no cookies: those requests authenticate with a bearer
 * token (or not at all), and a session row per API call would only be noise.
 * The browser-facing /ai-connector/oauth/authorize page uses the normal bootstrap.
 */
require_once __DIR__ . '/Services/Env.php';
require_once __DIR__ . '/Services/Database.php';

use App\Services\Database;
use App\Services\Env;
use App\Services\LogViewerService;

Env::load(__DIR__ . '/../.env');
Env::load(__DIR__ . '/../.env.local');

spl_autoload_register(function ($class) {
    $prefix = 'App\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

LogViewerService::configurePhpLogging();

if (!function_exists('db')) {
    function db(): PDO
    {
        return Database::connection();
    }
}

if (!function_exists('e')) {
    // Same as app/bootstrap.php; EmailService uses it (feature-request emails).
    function e(?string $value): string
    {
        return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('current_user')) {
    // No session here: permission helpers are always given an explicit user.
    function current_user(): ?array
    {
        return null;
    }
}

try {
    $timezone = App\Services\SettingsService::getGlobal('site.timezone', 'Australia/Sydney');
    date_default_timezone_set($timezone ?: 'Australia/Sydney');
} catch (Throwable $e) {
    date_default_timezone_set('Australia/Sydney');
}

require_once __DIR__ . '/../includes/access_control.php';
require_once __DIR__ . '/../includes/admin_permissions.php';

/** JSON response helper for the machine endpoints. */
function mcp_json_response($data, int $status = 200, array $headers = []): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Request body as an array: JSON or form-encoded. */
function mcp_request_params(): array
{
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($type, 'application/json')) {
        $raw = file_get_contents('php://input', false, null, 0, 1048576);
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : [];
    }
    return $_POST;
}

/** Bearer token from the Authorization header (cPanel/CGI variants included). */
function mcp_bearer_token(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $header = $value;
            }
        }
    }
    return preg_match('/^Bearer\s+([A-Za-z0-9\-._~+\/]+=*)\s*$/i', (string) $header, $m) ? $m[1] : '';
}
