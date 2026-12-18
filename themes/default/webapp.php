<?php
/**
 * AACRS webapp — front controller for the default theme.
 *
 * This is the PHP webapp entry point (served at /app/...). It is a pure
 * *client* of the JSON API: it knows only the API's base URL (config/web.php
 * or AACRS_API_BASE) and the endpoint contract. It shares no code with the
 * API — no kernel, no modules, no database access. All data is fetched over
 * HTTP via ApiClient, exactly like the C++ offline client.
 *
 * Routing (path after /app):
 *   /            → redirect to /app/cases
 *   /login       → login form (GET) or handle login (POST)
 *   /logout      → clear token, redirect to /app/login
 *   /cases       → case list
 *   /cases/new   → new case form
 *   /cases/{id}  → case detail (sub-tabs)
 *   /providers   → provider search
 *
 * Auth: the bearer token is kept in an HttpOnly cookie (set by the login
 * handler) and sent to the API as a Bearer header on every call. If the token
 * is missing/expired the user is bounced to /app/login.
 */

declare(strict_types=1);

require __DIR__ . '/lib/ApiClient.php';
require __DIR__ . '/lib/View.php';
require __DIR__ . '/controllers/CasesController.php';
require __DIR__ . '/controllers/ProvidersController.php';

use AACRS\Theme\ApiClient;
use AACRS\Theme\View;
use AACRS\Theme\CasesController;
use AACRS\Theme\ProvidersController;

// Webapp-local config: the API base URL. Falls back to AACRS_API_BASE, then
// to a same-origin default (scheme://host) so a single-server dev setup works.
$webCfg = require __DIR__ . '/config/web.php';
$apiBase = $webCfg['api_base_url']
    ?: (getenv('AACRS_API_BASE') ?: null);
if (!$apiBase) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $apiBase = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8000');
}
$apiBase = rtrim($apiBase, '/');
// Exposed to the browser JS (View::layout injects it as window.AACRS_API_BASE)
// so fetch() calls hit the API host, not the webapp host.
define('AACRS_API_BASE', $apiBase);

// Build the API client (over HTTP) with the current token.
$api = new ApiClient($apiBase);

// Resolve the current user from the token cookie via the API's /auth/me.
$token = $_COOKIE['aacrs_token'] ?? null;
$user  = null;
if ($token) {
    $api->setToken($token);
    $res = $api->get('/auth/me');
    if ($res['status'] === 200) {
        // /auth/me returns {"user": {...}} (not the standard data envelope).
        $user = $res['body']['user'] ?? null;
    } else {
        $token = null; // expired/invalid — force re-login
    }
}

// --- Routing ---
$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Strip the /app prefix (the webapp is served under /app).
$rel = $uri;
if (strpos($rel, '/app') === 0) {
    $rel = substr($rel, 4) ?: '/';
}
$rel = '/' . trim($rel, '/');

header('Content-Type: text/html; charset=utf-8');

try {
    // --- Public routes ---
    if ($rel === '/login') {
        if ($method === 'POST') {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $res = $api->post('/auth/login', ['username' => $username, 'password' => $password]);
            if ($res['status'] === 200) {
                $data = $res['body']['data'] ?? [];
                $newToken = $data['token'] ?? null;
                if ($newToken) {
                    // Keep the token in a cookie (HttpOnly) so the webapp stays
                    // logged in. The API itself is still bearer-token based.
                    // Not HttpOnly: the browser JS reads it to add the Bearer
                    // header on API calls (the API reads the token from the
                    // header, not the cookie). Acceptable for this same-trust
                    // webapp — the token is already in the browser's cookie jar.
                    // Session cookie (no 'expires') — dies when the browser
                    // closes, so you're not still logged in next session.
                    // The API token itself still has its 90-min sliding TTL.
                    setcookie('aacrs_token', $newToken, [
                        'path'     => '/',
                        'httponly' => false,
                        'samesite' => 'Lax',
                    ]);
                    $token = $newToken;
                    $api->setToken($token);
                    $user = $data['user'] ?? null;
                }
                header('Location: /app/cases');
                exit;
            }
            $error = $res['body']['message'] ?? 'Login failed.';
            echo View::loginPage($error);
            exit;
        }
        echo View::loginPage(null);
        exit;
    }

    if ($rel === '/logout') {
        $api->post('/auth/logout');
        setcookie('aacrs_token', '', ['expires' => time() - 3600, 'path' => '/']);
        header('Location: /app/login');
        exit;
    }

    // --- Everything below requires auth ---
    if (!$user) {
        header('Location: /app/login');
        exit;
    }

    // Dispatch to controllers.
    if ($rel === '/' ) {
        header('Location: /app/cases');
        exit;
    }

    if ($rel === '/cases') {
        (new CasesController($api, $user))->index();
        exit;
    }
    if ($rel === '/cases/new') {
        (new CasesController($api, $user))->create();
        exit;
    }
    if (preg_match('#^/cases/(\d+)$#', $rel, $m)) {
        (new CasesController($api, $user))->show((int) $m[1]);
        exit;
    }
    if ($rel === '/providers') {
        (new ProvidersController($api, $user))->index();
        exit;
    }

    // Fallback.
    http_response_code(404);
    echo View::layout([
        'title'   => 'Not found',
        'active'  => '',
        'sidebar' => '',
        'content' => '<h1>404</h1><p>Unknown page: ' . View::e($rel) . '</p>',
        'user'    => $user,
    ]);
    exit;
} catch (\AACRS\Theme\ApiException $e) {
    // An API error mid-render (e.g. 409 on a stale rev). Show it, don't 500.
    http_response_code($e->httpStatus());
    echo View::layout([
        'title'   => 'Error',
        'active'  => '',
        'sidebar' => '',
        'content' => '<div class="alert alert-error"><h2>Something went wrong</h2><p>'
                    . View::e($e->getMessage()) . '</p><p><a href="/app/cases">Back to cases</a></p></div>',
        'user'    => $user ?? null,
    ]);
    exit;
}
