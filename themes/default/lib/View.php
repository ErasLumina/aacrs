<?php
/**
 * View — tiny rendering helpers for the default theme.
 *
 * Keeps the view templates readable: e() escapes, layout() wraps a content
 * fragment in the 3-zone chrome (top nav / left sidebar / main pane).
 */

declare(strict_types=1);

namespace AACRS\Theme;

final class View
{
    /** HTML-escape. */
    public static function e(?string $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /** Format a stored UTC timestamp for display (local browser time via JS is
     *  preferred, but a server-side fallback keeps it readable). */
    public static function dt(?string $ts): string
    {
        if (!$ts) {
            return '—';
        }
        $t = strtotime($ts);
        return $t ? date('d M Y H:i', $t) : $ts;
    }

    /**
     * Render the standalone login page (no 3-zone chrome — the user isn't in
     * the app yet).
     */
    public static function loginPage(?string $error): string
    {
        $errHtml = $error
            ? '<div class="alert alert-error">' . self::e($error) . '</div>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Login · AACRS</title>
<link rel="stylesheet" href="/app/assets/app.css">
</head>
<body class="login-body">
<div class="login-card">
  <h1 class="login-brand">AACRS</h1>
  <p class="login-sub">Case Record System</p>
  {$errHtml}
  <form method="post" action="/app/login">
    <label>Username
      <input type="text" name="username" autocomplete="username" required autofocus>
    </label>
    <label>Password
      <input type="password" name="password" autocomplete="current-password" required>
    </label>
    <button type="submit" class="btn btn-primary btn-block">Sign in</button>
  </form>
</div>
</body>
</html>
HTML;
    }

    /**
     * Render the 3-zone layout.
     *
     * @param array $ctx {
     *   @type string $title      page title
     *   @type string $active     active top-nav module key (cases|providers)
     *   @type string $sidebar    HTML for the left sidebar (pre-rendered)
     *   @type string $content    HTML for the main pane
     *   @type array  $user       current user (username, display_name, role)
     * }
     */
    public static function layout(array $ctx): string
    {
        $user    = $ctx['user'] ?? null;
        $active  = $ctx['active'] ?? '';
        $title   = $ctx['title'] ?? 'AACRS';
        $sidebar = $ctx['sidebar'] ?? '';
        $content = $ctx['content'] ?? '';

        $nav = [
            'cases'     => ['label' => 'Cases',     'href' => '/app/cases'],
            'providers' => ['label' => 'Providers', 'href' => '/app/providers'],
        ];

        $navHtml = '';
        foreach ($nav as $key => $item) {
            $cls = $key === $active ? 'nav-link active' : 'nav-link';
            $navHtml .= sprintf(
                '<a class="%s" href="%s">%s</a>',
                $cls,
                self::e($item['href']),
                self::e($item['label'])
            );
        }

        $userName = self::e($user['display_name'] ?? $user['username'] ?? 'guest');
        $userRole = self::e($user['role'] ?? '');
        // API base URL for the browser JS (injected so fetch() hits the API,
        // not the webapp host). Set by webapp.php via the AACRS_API_BASE const.
        $apiBase = self::e(defined('AACRS_API_BASE') ? AACRS_API_BASE : '');
        // Pre-compute the JSON (heredocs can't do ' . expr . ' concatenation).
        $userJson = json_encode($user ?? new \stdClass(), JSON_UNESCAPED_SLASHES);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title} · AACRS</title>
<script>window.AACRS_API_BASE = "{$apiBase}";</script>
<link rel="stylesheet" href="/app/assets/app.css">
</head>
<body>
<header class="topbar">
  <div class="topbar-brand">AACRS</div>
  <nav class="topbar-nav">{$navHtml}</nav>
  <div class="topbar-user">
    <span class="user-name">{$userName}</span>
    <span class="user-role">{$userRole}</span>
    <button class="btn btn-ghost" id="logout-btn">Logout</button>
  </div>
</header>
<div class="shell">
  <aside class="sidebar">{$sidebar}</aside>
  <main class="content">{$content}</main>
</div>
<script>window.AACRS_USER = {$userJson};</script>
<script src="/app/assets/app.js"></script>
</body>
</html>
HTML;
    }
}
