<?php
declare(strict_types=1);

namespace AACRS\Core;

/**
 * Configuration holder.
 *
 * Loads config/config.php (an array) and exposes typed accessors. The PDO
 * instance is created here and shared everywhere — this is the single seam
 * that lets tests inject a fake driver while production uses MySQL.
 */
final class Config
{
    private array $data;
    /** @var \PDO|object|null real PDO or a test double */
    private $db = null;

    public function __construct(string $path)
    {
        if (!is_file($path)) {
            throw new \RuntimeException("Config file not found: {$path}");
        }
        $this->data = require $path;
        if (!is_array($this->data)) {
            throw new \RuntimeException('Config file must return an array.');
        }
    }

    /**
     * Read a config value. Supports dot notation for nested keys:
     *   get('db.host')  ->  data['db']['host']
     * A plain key (no dot) is a top-level lookup.
     */
    public function get(string $key, $default = null)
    {
        if (!str_contains($key, '.')) {
            return $this->data[$key] ?? $default;
        }
        $value = $this->data;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    public function all(): array
    {
        return $this->data;
    }

    /**
     * Shared PDO instance.
     *
     * If config provides a pre-built PDO (tests), use it. Otherwise build one
     * from the 'db' settings using the configured driver (pgsql by default).
     */
    /** @return \PDO|object */
    public function db()
    {
        if ($this->db !== null) {
            return $this->db;
        }

        // Test seam: config may inject an already-constructed PDO (or a test
        // double implementing the same interface). Accept any object so the
        // harness can run without a real driver.
        $injected = $this->data['pdo'] ?? null;
        if ($injected !== null) {
            return $this->db = $injected;
        }

        $db = $this->data['db'] ?? [];
        $driver = $db['driver'] ?? 'pgsql';

        if ($driver === 'pgsql') {
            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                $db['host'] ?? '127.0.0.1',
                $db['port'] ?? 5432,
                $db['dbname'] ?? ''
            );
        } elseif ($driver === 'mysql') {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                $db['host'] ?? '127.0.0.1',
                $db['port'] ?? 3306,
                $db['dbname'] ?? '',
                $db['charset'] ?? 'utf8mb4'
            );
        } else {
            // Fallback for local dev without a server (e.g. sqlite).
            $dsn = sprintf('%s:%s', $driver, $db['path'] ?? ':memory:');
        }

        $options = [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        $this->db = new \PDO(
            $dsn,
            $db['username'] ?? null,
            $db['password'] ?? null,
            $options
        );

        return $this->db;
    }

    /** List of enabled module names (from config). */
    public function enabledModules(): array
    {
        return $this->data['modules']['enabled'] ?? [];
    }
}
