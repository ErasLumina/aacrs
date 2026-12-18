<?php
/**
 * AACRS Core Kernel — bootstrap.
 *
 * Loads the autoloader, configuration, and core services, then discovers and
 * loads enabled modules. This is the single entry point the front controller
 * (index.php) requires.
 *
 * Design goals (see AGENTS.md):
 *  - Modular monolith: core is org-agnostic; modules are swappable units.
 *  - Driver-agnostic: everything talks to a PDO instance injected by Config,
 *    so the same code runs against PostgreSQL (prod) or a test double (CI).
 */

declare(strict_types=1);

namespace AACRS\Core;

final class Kernel
{
    private Config $config;
    private Router $router;
    private Request $request;
    private Response $response;
    private Auth $auth;
    private ModuleManager $modules;

    public function __construct(?string $configPath = null)
    {
        $this->config = new Config($configPath ?? __DIR__ . '/../config/config.php');
        $this->request = new Request();
        $this->response = new Response();
        $this->router = new Router();
        $this->auth = new Auth($this->config->db(), $this->config);
        $this->modules = new ModuleManager($this);

        // Core routes that exist regardless of modules (auth, health).
        $this->registerCoreRoutes();

        // Discover + load enabled modules (each registers its own routes).
        $this->modules->discover();
    }

    private function registerCoreRoutes(): void
    {
        // Health check — no auth, used by load balancers / the C++ client.
        $this->router->add('GET', '/health', function (Request $r, Response $s): void {
            $s->json(['status' => 'ok', 'time' => gmdate('Y-m-d\TH:i:s\Z')], 200);
        });

        // Auth endpoints (public).
        $this->router->add('POST', '/auth/login', function (Request $r, Response $s): void {
            $this->auth->handleLogin($r, $s);
        });
        $this->router->add('POST', '/auth/logout', function (Request $r, Response $s): void {
            $this->auth->handleLogout($r, $s);
        });
        $this->router->add('GET', '/auth/me', function (Request $r, Response $s): void {
            $user = $this->auth->user();
            if (!$user) {
                $s->json(['error' => 'not_authenticated'], 401);
                return;
            }
            $s->json(['user' => $user], 200);
        });
    }

    public function handle(): void
    {
        $this->router->dispatch($this->request, $this->response, $this->auth);
    }

    // --- Service accessors for modules ---
    public function config(): Config        { return $this->config; }
    public function db(): \PDO              { return $this->config->db(); }
    public function router(): Router        { return $this->router; }
    public function request(): Request      { return $this->request; }
    public function response(): Response    { return $this->response; }
    public function auth(): Auth            { return $this->auth; }
    public function modules(): ModuleManager { return $this->modules; }
}
