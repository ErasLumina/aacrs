<?php
/**
 * AACRS webapp — standalone front controller.
 *
 * The webapp is a separate deployment from the API. This is its entry point:
 * it serves the theme's HTML pages. All data comes from the API over HTTP
 * (see themes/default/lib/ApiClient.php) — the webapp shares no code with the
 * API and has no database access.
 *
 * The theme is served under /app (its links and asset paths are written for
 * that prefix). Deploy with a web server that routes /app/* here, or run:
 *
 *   php -S 0.0.0.0:8001 public/index.php
 *
 * and open http://localhost:8001/app
 *
 *   /app            → redirect to /app/cases
 *   /app/login      → login form / handle login
 *   /app/logout     → clear token, redirect to /app/login
 *   /app/cases      → case list
 *   /app/cases/new  → new case form
 *   /app/cases/{id} → case detail (sub-tabs)
 *   /app/providers  → provider search
 *   /app/assets/*   → static CSS/JS
 */

declare(strict_types=1);

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';

// Serve static assets directly (works with `php -S` and simple web servers).
if (strpos($uri, '/app/assets/') === 0) {
    $file = __DIR__ . '/../themes/default' . substr($uri, strlen('/app'));
    if (is_file($file)) {
        $ext   = pathinfo($file, PATHINFO_EXTENSION);
        $types = ['css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'svg' => 'image/svg+xml'];
        header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
        readfile($file);
        exit;
    }
}

// Only the webapp lives here. Anything not under /app is a 404.
if ($uri !== '/app' && strpos($uri, '/app/') !== 0) {
    http_response_code(404);
    echo 'Not found';
    exit;
}

require __DIR__ . '/../themes/default/webapp.php';
