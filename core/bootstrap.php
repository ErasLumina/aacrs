<?php
/**
 * AACRS bootstrap — registers the autoloader.
 *
 * Kept separate from Kernel.php because a file that declares a namespace
 * cannot also hold the spl_autoload_register bootstrap cleanly. The front
 * controller and the test harness both require this first.
 */

declare(strict_types=1);

// PSR-4-ish autoloader: AACRS\Core\X -> core/X.php, AACRS\Modules\Cases\X -> modules/cases/X.php
spl_autoload_register(function (string $class): void {
    $prefix = 'AACRS\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    // AACRS\Core\Config -> core/Config.php ; AACRS\Modules\Cases\Module -> modules/cases/Module.php
    $parts = explode('\\', $relative);
    $parts[0] = strtolower($parts[0]);          // Core -> core, Modules -> modules
    if ($parts[0] === 'modules' && isset($parts[1])) {
        $parts[1] = strtolower($parts[1]);      // Cases -> cases
    }
    $file = __DIR__ . '/../' . implode('/', $parts) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
