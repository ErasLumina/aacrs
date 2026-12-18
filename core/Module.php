<?php
declare(strict_types=1);

namespace AACRS\Core;

/**
 * Base class for modules.
 *
 * A module is a self-contained unit. Subclasses implement:
 *   - name():        unique module key (e.g. 'cases')
 *   - routes():      register this module's routes on the router
 *   - migrate():     (optional) apply schema — idempotent CREATE TABLE IF NOT EXISTS
 *
 * The ModuleManager discovers modules in modules/<name>/Module.php, checks the
 * enabled list in config, runs migrate(), then calls routes().
 */
abstract class Module
{
    protected Kernel $kernel;

    public function __construct(Kernel $kernel)
    {
        $this->kernel = $kernel;
    }

    abstract public function name(): string;

    /** Register this module's routes. */
    abstract public function routes(Router $router): void;

    /** Apply schema. Must be idempotent. Default: nothing. */
    public function migrate(\PDO $db): void
    {
    }

    protected function db(): \PDO
    {
        return $this->kernel->db();
    }

    protected function auth(): Auth
    {
        return $this->kernel->auth();
    }
}
