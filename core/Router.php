<?php
declare(strict_types=1);

namespace AACRS\Core;

/**
 * Router with path parameters and per-route auth guards.
 *
 * Routes are registered as (METHOD, pattern, handler, options). Patterns use
 * {param} placeholders, e.g. '/cases/{id}'. Handlers are callables receiving
 * (Request, Response). Options:
 *   - 'auth'    => bool|array  require auth (true) or specific roles (array)
 *   - 'module'  => string      owning module name (for bookkeeping)
 */
final class Router
{
    /** @var array<int, array{method:string,pattern:string,handler:callable,options:array}> */
    private array $routes = [];

    public function add(
        string $method,
        string $pattern,
        callable $handler,
        array $options = []
    ): void {
        $this->routes[] = [
            'method'  => strtoupper($method),
            'pattern' => $this->normalize($pattern),
            'handler' => $handler,
            'options' => $options,
        ];
    }

    private function normalize(string $pattern): string
    {
        $p = '/' . trim($pattern, '/');
        return $p === '/' ? '/' : rtrim($p, '/');
    }

    /**
     * Match the request and invoke the handler.
     *
     * @param Auth $auth used to enforce route guards.
     */
    public function dispatch(Request $request, Response $response, Auth $auth): void
    {
        $method = $request->method();
        $path = $request->path();

        // Track a path match with wrong method so we can return 405, not 404.
        $methodMismatch = null;

        foreach ($this->routes as $route) {
            $params = $this->match($route['pattern'], $path);
            if ($params === null) {
                continue;
            }

            if ($route['method'] !== $method) {
                $methodMismatch = $route;
                continue;
            }

            $request->setPathParams($params);

            // Enforce auth guard before the handler runs.
            $guard = $route['options']['auth'] ?? false;
            if ($guard) {
                $user = $auth->user();
                if (!$user) {
                    $response->unauthorized('Authentication required.');
                    return;
                }
                if (is_array($guard)) {
                    $roles = $guard;
                    if (!in_array($user['role'] ?? '', $roles, true)) {
                        $response->forbidden('Insufficient permissions.');
                        return;
                    }
                }
            }

            try {
                ($route['handler'])($request, $response);
            } catch (\Throwable $e) {
                $this->handleException($e, $response);
            }
            return;
        }

        if ($methodMismatch !== null) {
            $response->error('Method not allowed.', 405);
            return;
        }

        $response->notFound("No route for {$method} {$path}.");
    }

    /**
     * Match a {param} pattern against a concrete path.
     *
     * @return array<string,string>|null named params, or null if no match.
     */
    private function match(string $pattern, string $path): ?array
    {
        if ($pattern === $path) {
            return [];
        }

        // Build a regex from the pattern: /cases/{id} -> #^/cases/([^/]+)$#
        $regex = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', function ($m) {
            return '([^/]+)';
        }, $pattern);
        $regex = '#^' . $regex . '$#';

        if (!preg_match($regex, $path, $matches)) {
            return null;
        }
        array_shift($matches);

        $names = [];
        preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $pattern, $nm);
        foreach ($nm[1] as $i => $name) {
            $names[$name] = $matches[$i];
        }
        return $names;
    }

    private function handleException(\Throwable $e, Response $response): void
    {
        $config = null;
        // Log internally; never leak stack traces to clients.
        error_log('[aacrs] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());

        if ($e instanceof HttpException) {
            $response->error($e->getMessage(), $e->getStatusCode());
            return;
        }

        // Postgres unique-violation that a module failed to map to a 409 —
        // surface it as a conflict rather than a bare 500.
        if ($e instanceof \PDOException && (string) $e->getCode() === '23505') {
            $response->error('A record with that unique value already exists.', 409);
            return;
        }

        $response->error('Internal server error.', 500);
    }
}
