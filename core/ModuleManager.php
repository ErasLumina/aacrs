<?php
declare(strict_types=1);

namespace AACRS\Core;

/**
 * ModuleManager — discovers, migrates, and wires up enabled modules.
 *
 * Discovery: scans modules/<name>/Module.php. A file is accepted when it declares
 * a class in the AACRS\Modules\<Name> namespace extending AACRS\Core\Module.
 * Only modules listed in config['modules']['enabled'] are loaded, so an org
 * can ship extra modules without activating them (WordPress-style).
 */
final class ModuleManager
{
    private Kernel $kernel;
    /** @var Module[] */
    private array $loaded = [];

    public function __construct(Kernel $kernel)
    {
        $this->kernel = $kernel;
    }

    public function discover(): void
    {
        $base = __DIR__ . '/../modules';
        if (!is_dir($base)) {
            return;
        }

        $enabled = $this->kernel->config()->enabledModules();
        $db = $this->kernel->db();
        $router = $this->kernel->router();

        foreach (scandir($base) as $entry) {
            if ($entry === '.' || $entry === '..' || !is_dir("$base/$entry")) {
                continue;
            }

            // Only load enabled modules.
            if (!in_array($entry, $enabled, true)) {
                continue;
            }

            $class = $this->loadClass($entry, "$base/$entry/Module.php");
            if ($class === null) {
                error_log("[aacrs] module '$entry' has no valid Module class; skipped.");
                continue;
            }

            /** @var Module $module */
            $module = new $class($this->kernel);

            $module->migrate($db);   // idempotent schema
            $module->routes($router); // register endpoints

            $this->loaded[$module->name()] = $module;
        }
    }

    /**
     * Require the module file and return the fully-qualified class name if it
     * declares a valid Module subclass. Returns null otherwise.
     */
    private function loadClass(string $dirName, string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        // Convention: modules/<name>/Module.php declares class
        // AACRS\Modules\<Name>Module (e.g. CasesModule). Load it directly.
        require_once $file;

        // Class is namespaced under the module dir: AACRS\Modules\Auth\AuthModule
        $flat = 'AACRS\\Modules\\' . ucfirst($dirName) . '\\' . ucfirst($dirName) . 'Module';
        if (class_exists($flat, false) && is_subclass_of($flat, Module::class)) {
            return $flat;
        }

        return null;
    }

    /** @return Module[] */
    public function loaded(): array
    {
        return $this->loaded;
    }
}
