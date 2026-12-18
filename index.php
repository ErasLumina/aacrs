<?php
/**
 * AACRS API — front controller.
 *
 * Single entry point. All requests route through here (via .htaccess / web
 * server rewrite). It boots the kernel and dispatches the request.
 *
 *   GET  /health            liveness probe (no auth)
 *   POST /auth/login        obtain a bearer token
 *   GET  /auth/me           current user (auth)
 *   POST /auth/logout       revoke token (auth)
 *   ...module routes...     (cases, notes, ...)
 */

declare(strict_types=1);

// Timezone from config (default UTC) so timestamps are consistent.
date_default_timezone_set('UTC');

// The webapp (themes/default) is served under /app. It is a separate front
// controller with its own routing + HTML output, so hand off early. The API
// (everything else) continues below.
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
if ($uri === '/app' || strpos($uri, '/app/') === 0) {
    require __DIR__ . '/themes/default/webapp.php';
    return;
}

require __DIR__ . '/core/bootstrap.php';
require __DIR__ . '/core/Kernel.php';

// CORS: only reflect an origin if it's on the allow-list. The C++ client is
// native and unaffected; this protects the browser webapp.
$kernel = new \AACRS\Core\Kernel();
$origins = $kernel->config()->get('security.cors_origins', []);
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $origins, true)) {
    header("Access-Control-Allow-Origin: " . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
}

// Handle CORS preflight and stop.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// JSON content type for all API responses.
header('Content-Type: application/json; charset=utf-8');

// Top-level safety net: anything uncaught becomes JSON, never an HTML trace.
set_exception_handler(function (\Throwable $e) use ($kernel): void {
    error_log('[aacrs] unhandled ' . get_class($e) . ': ' . $e->getMessage());
    $kernel->response()->error('Internal server error.', 500)->send();
});

$kernel->handle();
$kernel->response()->send();
