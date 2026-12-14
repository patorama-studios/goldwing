<?php
/**
 * Router for `php -S` that mimics the public_html/.htaccess rewrites the AI
 * Connector relies on. Test use only:
 *   php -S 127.0.0.1:8765 -t public_html tests/mcp_test_router.php
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/\.well-known/oauth-protected-resource(/mcp/?)?$#', $path)) {
    $_GET['type'] = 'prm';
    require __DIR__ . '/../public_html/ai-connector/well-known.php';
    return true;
}
if (preg_match('#^/\.well-known/oauth-authorization-server/?$#', $path)) {
    $_GET['type'] = 'as';
    require __DIR__ . '/../public_html/ai-connector/well-known.php';
    return true;
}
if ($path === '/mcp' || $path === '/mcp/') {
    require __DIR__ . '/../public_html/ai-connector/index.php';
    return true;
}
if (preg_match('#^/oauth/(register|token|revoke|authorize)/?$#', $path, $m)) {
    require __DIR__ . '/../public_html/ai-connector/oauth/' . $m[1] . '.php';
    return true;
}
return false;
