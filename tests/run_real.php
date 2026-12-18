<?php
/**
 * Real-database test runner.
 *
 * Boots the kernel against an ACTUAL PostgreSQL database (no fake PDO) and
 * runs the same test body as run.php. This validates the real Postgres DDL,
 * upserts, and dialect — the thing the fake-PDO harness can't prove.
 *
 * Run inside the aacrs-php:pg Docker container (which has pdo_pgsql), with the
 * Postgres container reachable at 127.0.0.1:5433:
 *
 *   docker run --rm --network host \
 *     -e AACRS_DB_HOST=127.0.0.1 -e AACRS_DB_PORT=5433 \
 *     -e AACRS_DB_NAME=aacrs -e AACRS_DB_USER=aacrs -e AACRS_DB_PASS=aacrs_dev_pw \
 *     -v "$PWD":/app -w /app aacrs-php:pg php tests/run_real.php
 *
 * The database is wiped and re-migrated on every run so it is repeatable.
 */

declare(strict_types=1);

require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/../core/Kernel.php';

$configPath = __DIR__ . '/../config/config.php';
$baseConfig = require $configPath;
// Pin the module set for repeatability — keep in sync with tests/run.php
// and config/config.php when enabling a new module (clients was missed here
// once: the real-DB suite 404'd every /clients check while FakePDO passed).
$baseConfig['modules']['enabled'] = ['auth', 'cases', 'notes', 'providers', 'clients'];

// Build a temp config that points at the real DB (no injected fake PDO).
$tmpConfig = tempnam(sys_get_temp_dir(), 'aacrs_real_') . '.php';
file_put_contents($tmpConfig, '<?php return ' . var_export($baseConfig, true) . ';');

// --- Wipe + fresh migrate so the run is repeatable ---
$pdo = new \PDO(
    sprintf('pgsql:host=%s;port=%s;dbname=%s',
        $baseConfig['db']['host'], $baseConfig['db']['port'], $baseConfig['db']['dbname']),
    $baseConfig['db']['username'],
    $baseConfig['db']['password'],
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
// Derive the wipe list from the live schema so new module tables are
// covered automatically (a hardcoded list silently keeps stale data).
$wipe = $pdo->query(
    "SELECT tablename FROM pg_tables WHERE schemaname = 'public'"
)->fetchAll(\PDO::FETCH_COLUMN);
if ($wipe) {
    $pdo->exec('DROP TABLE IF EXISTS ' . implode(', ', $wipe) . ' CASCADE');
}
echo "  (wiped database, running migrations against real Postgres)\n";

$kernel = new \AACRS\Core\Kernel($tmpConfig);

// Tiny test framework (same as run.php).
$PASS = 0; $FAIL = 0; $FAILURES = [];
function check(string $name, bool $cond, string $detail = ''): void
{
    global $PASS, $FAIL, $FAILURES;
    if ($cond) { $PASS++; echo "  \033[32m✓\033[0m $name\n"; }
    else { $FAIL++; $FAILURES[] = "$name" . ($detail ? " — $detail" : ''); echo "  \033[31m✗\033[0m $name" . ($detail ? "  ($detail)" : '') . "\n"; }
}
function section(string $title): void { echo "\n\033[1m$title\033[0m\n"; }

function call(\AACRS\Core\Kernel $kernel, string $method, string $path, array $body = [], ?string $token = null): array
{
    $kernel->auth()->setToken($token);
    $request = new \AACRS\Core\Request($method, $path, [], $body, []);
    $response = new \AACRS\Core\Response();
    $kernel->router()->dispatch($request, $response, $kernel->auth());
    return [$response->status(), $response->payload()];
}

// Create a test user in the REAL database.
function create_test_user(string $username, string $password, string $role): void
{
    global $pdo;
    $now = gmdate('Y-m-d H:i:s');
    $stmt = $pdo->prepare(
        'INSERT INTO users (username, password_hash, display_name, role, active, created_at, updated_at)
         VALUES (:u, :h, :d, :r, TRUE, :now, :now)'
    );
    $stmt->execute([
        ':u' => $username, ':h' => password_hash($password, PASSWORD_BCRYPT),
        ':d' => ucfirst($role) . ' Test', ':r' => $role, ':now' => $now,
    ]);
}

require __DIR__ . '/_body.php';
