<?php
/**
 * Test harness for the AACRS API.
 *
 * There is no PDO driver (mysql/sqlite) available in this environment, so we
 * exercise the real application code against a small in-memory fake PDO that
 * understands the specific queries the app issues. This lets us verify
 * routing, auth, module wiring, and handler logic end-to-end without a server.
 *
 * Run:  php tests/run.php
 */

declare(strict_types=1);

require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/../core/Kernel.php';

// ---------------------------------------------------------------------------
// FakePDO — just enough of PDO for the AACRS queries used in tests.
// ---------------------------------------------------------------------------
class FakePDO extends \PDO
{
    /** @var array<string, array<int, array>> table => rows (each row assoc) */
    public array $tables = [];
    /** @var array<string, int> auto-increment counters */
    public array $autoInc = [];
    private int $lastId = 0;

    public function __construct()
    {
        // Skip PDO's real connection — we never open a socket. Calling the
        // parent with a dummy DSN would try to connect, so we don't.
    }

    public function exec(string $statement): int|false
    {
        // DDL: parse CREATE TABLE IF NOT EXISTS <name> and register an empty table.
        if (preg_match('/CREATE TABLE IF NOT EXISTS `?(\w+)`?/i', $statement, $m)) {
            $this->tables[$m[1]] = $this->tables[$m[1]] ?? [];
            return 0;
        }
        // ALTER TABLE ... ADD COLUMN IF NOT EXISTS — no-op in the fake (the
        // column is tracked implicitly by the rows we store).
        if (stripos($statement, 'ALTER TABLE') !== false) {
            return 0;
        }
        return 0;
    }

    // --- transactions (no-ops in the fake; the real DB does the work) ---
    public function beginTransaction(): bool { return true; }
    public function commit(): bool { return true; }
    public function rollBack(): bool { return true; }
    public function inTransaction(): bool { return false; }

    public function prepare(string $query, ?array $options = null): FakeStatement|false
    {
        return new FakeStatement($this, trim($query));
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string) $this->lastId;
    }

    // --- helpers used by FakeStatement ---
    public function nextId(string $table): int
    {
        $this->autoInc[$table] = ($this->autoInc[$table] ?? 0) + 1;
        $this->lastId = $this->autoInc[$table];
        return $this->autoInc[$table];
    }

    public function &table(string $name): array
    {
        if (!isset($this->tables[$name])) {
            $this->tables[$name] = [];
        }
        return $this->tables[$name];
    }
}

class FakeStatement
{
    private FakePDO $pdo;
    private string $sql;
    private array $params = [];
    private ?array $result = null;
    private int $rowCount = 0;

    public function __construct(FakePDO $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function bindValue(string $name, $value, int $type = 1): bool
    {
        $this->params[ltrim($name, ':')] = $value;
        return true;
    }

    public function execute(?array $params = null): bool
    {
        if ($params) {
            foreach ($params as $k => $v) {
                $this->params[ltrim((string) $k, ':')] = $v;
            }
        }
        $this->result = null;
        $this->rowCount = 0;
        $this->run();
        return true;
    }

    public function fetch(int $mode = 0): mixed
    {
        if (!$this->result) {
            return false;
        }
        $row = array_shift($this->result);
        return $row === null ? false : $row;
    }

    public function fetchAll(int $mode = 0): array
    {
        return $this->result ?? [];
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if (!$this->result) {
            return false;
        }
        $row = array_shift($this->result);
        if ($row === null) {
            return false;
        }
        $values = array_values($row);
        return $values[$column] ?? false;
    }

    public function rowCount(): int
    {
        return $this->rowCount;
    }

    private function run(): void
    {
        $sql = $this->sql;
        $p = $this->params;

        // ---- SELECT ... FROM auth_tokens t JOIN users u ... (token lookup) ----
        if (preg_match('/FROM auth_tokens t\s+JOIN users u ON u\.id = t\.user_id\s+WHERE t\.token_hash = :hash\s+AND t\.expires_at > :now/is', $sql)) {
            $tokens = $this->pdo->table('auth_tokens');
            $users = $this->pdo->table('users');
            $userById = [];
            foreach ($users as $u) {
                $userById[$u['id']] = $u;
            }
            $found = null;
            foreach ($tokens as $t) {
                if (($t['token_hash'] ?? null) === ($p['hash'] ?? null) && ($t['expires_at'] ?? '') > ($p['now'] ?? '')) {
                    $u = $userById[$t['user_id']] ?? null;
                    if ($u) {
                        $found = [
                            'id' => $u['id'],
                            'username' => $u['username'],
                            'display_name' => $u['display_name'],
                            'role' => $u['role'],
                            'email' => $u['email'] ?? '',
                        ];
                        break;
                    }
                }
            }
            $this->result = $found ? [$found] : [];
            return;
        }

        // ---- SELECT COUNT(*) ----
        if (preg_match('/SELECT COUNT\(\*\) AS c FROM (\w+)( WHERE (.+))?/i', $sql, $m)) {
            $table = $m[1];
            $where = $m[3] ?? null;
            $rows = $this->pdo->table($table);
            $matched = $where ? array_filter($rows, fn($r) => $this->matchWhere($r, $where, $p)) : $rows;
            $this->result = [['c' => count($matched)]];
            return;
        }

        // ---- SELECT * / cols FROM table [WHERE ...] [ORDER BY ...] [LIMIT/OFFSET] ----
        if (preg_match('/^SELECT (.+) FROM (\w+)( WHERE (.+?))?( ORDER BY .+?)?( LIMIT (\d+|:lim))?( OFFSET (\d+|:off))?$/is', $sql, $m)) {
            $cols = trim($m[1]);
            $table = $m[2];
            $where = $m[4] ?? null;
            $lim = $m[7] ?? null;
            $off = $m[9] ?? null;

            $rows = $this->pdo->table($table);
            if ($where) {
                $rows = array_values(array_filter($rows, fn($r) => $this->matchWhere($r, $where, $p)));
            }

            // ORDER BY id DESC (the only ordering the app uses)
            if (preg_match('/ORDER BY (\w+) DESC/i', $sql, $om)) {
                usort($rows, function ($a, $b) use ($om) {
                    return ($b[$om[1]] ?? 0) <=> ($a[$om[1]] ?? 0);
                });
            }

            if ($off !== null) {
                $offVal = ($off[0] === ':') ? (int) ($p[substr($off, 1)] ?? 0) : (int) $off;
                $rows = array_slice($rows, $offVal);
            }
            if ($lim !== null) {
                $limVal = ($lim[0] === ':') ? (int) ($p[substr($lim, 1)] ?? 0) : (int) $lim;
                $rows = array_slice($rows, 0, $limVal);
            }

            // Project columns
            if ($cols !== '*') {
                $colNames = array_map(fn($c) => trim(explode(' ', trim($c))[0]), explode(',', $cols));
                $rows = array_map(function ($r) use ($colNames) {
                    $out = [];
                    foreach ($colNames as $c) {
                        $out[$c] = $r[$c] ?? null;
                    }
                    return $out;
                }, $rows);
            }

            $this->result = $rows;
            return;
        }

        // ---- SELECT 1 FROM table WHERE ... (existence checks) ----
        if (preg_match('/^SELECT 1 FROM (\w+) WHERE (.+)$/is', $sql, $m)) {
            $rows = $this->pdo->table($m[1]);
            $found = array_filter($rows, fn($r) => $this->matchWhere($r, $m[2], $p));
            $this->result = count($found) ? [['1' => 1]] : [];
            return;
        }

        // ---- INSERT ... (with optional ON CONFLICT upsert / RETURNING) ----
        if (preg_match('/^INSERT (IGNORE )?INTO (\w+) \((.+)\)\s+VALUES\s+\((.+)\)\s*(?:ON CONFLICT.*)?\s*(?:RETURNING .+)?$/is', $sql, $m)) {
            $ignore = !empty($m[1]);
            $table = $m[2];
            // Split on top-level commas only — a VALUES list may contain a
            // jsonb/expression with nested parens (e.g. json_build_object(...)).
            $cols = array_map('trim', $this->splitTopLevel($m[3]));
            $vals = array_map(fn($v) => $this->resolveVal(trim($v), $p), $this->splitTopLevel($m[4]));

            $row = [];
            foreach ($cols as $i => $c) {
                $row[$c] = $vals[$i];
            }

            // Postgres upsert: ON CONFLICT (...) DO UPDATE SET col = EXCLUDED.col
            if (preg_match('/ON CONFLICT \((.+)\) DO UPDATE SET (.+?)(?:\s+RETURNING .+)?$/is', $sql, $dm)) {
                $existing = $this->findUpsertMatch($table, $row);
                if ($existing !== null) {
                    // Apply only the columns in the SET clause (EXCLUDED.col).
                    // $existing is a copy — write the merged row back by key.
                    foreach ($this->splitTopLevel($dm[2]) as $assign) {
                        if (preg_match('/^(\w+) = EXCLUDED\.(\w+)$/i', trim($assign), $am)) {
                            $existing[$am[1]] = $row[$am[2]] ?? $existing[$am[1]];
                        }
                    }
                    $keyCols = $this->upsertKeyCols($table);
                    $rows = &$this->pdo->table($table);
                    foreach ($rows as $i => $r) {
                        $match = true;
                        foreach ($keyCols as $kc) {
                            if (($r[$kc] ?? null) != ($existing[$kc] ?? null)) { $match = false; break; }
                        }
                        if ($match) { $rows[$i] = $existing; break; }
                    }
                    $this->rowCount = 1;
                    return;
                }
            }

            // ON CONFLICT ... DO NOTHING (or legacy INSERT IGNORE): skip on collision.
            if (preg_match('/ON CONFLICT .*DO NOTHING/i', $sql) || $ignore) {
                if ($this->findUpsertMatch($table, $row) !== null) {
                    $this->rowCount = 0;
                    return;
                }
            }

            // Plain INSERT (no ON CONFLICT): a collision on the table's unique
            // key is a real 23505 — throw so modules can map it to HTTP 409.
            // (The DO UPDATE branch above already returned when it matched.)
            if (!preg_match('/ON CONFLICT /i', $sql)) {
                $dup = $this->findUpsertMatch($table, $row);
                if ($dup !== null) {
                    throw new \PDOException('duplicate key value violates unique constraint', 23505);
                }
            }

            $row['id'] = $this->pdo->nextId($table);
            $this->pdo->table($table)[] = $row;
            $this->rowCount = 1;

            // RETURNING id — expose the new id as a fetchable result.
            if (preg_match('/RETURNING\s+id/i', $sql)) {
                $this->result = [['id' => $row['id']]];
            }
            return;
        }

        // ---- UPDATE table SET ... WHERE ... [RETURNING * | RETURNING id] ----
        if (preg_match('/^UPDATE (\w+) SET (.+) WHERE (.+?)(?: RETURNING (\*|id))?$/is', $sql, $m)) {
            $table = $m[1];
            $setClause = $m[2];
            $where = $m[3];

            // Parse assignments (handles "col = :param", "col = col + 1",
            // and the subquery form used by recalcExpensesIncurred).
            $assignments = [];
            foreach ($this->splitTopLevel($setClause) as $assign) {
                if (preg_match('/^(\w+) = (.+)$/s', trim($assign), $am)) {
                    $assignments[$am[1]] = trim($am[2]);
                }
            }

            $rows = &$this->pdo->table($table);
            $this->rowCount = 0;
            foreach ($rows as $i => $r) {
                if (!$this->matchWhere($r, $where, $p)) {
                    continue;
                }
                foreach ($assignments as $col => $expr) {
                    $rows[$i][$col] = $this->evalExpr($expr, $r, $p);
                }
                $this->rowCount++;
                // RETURNING * | RETURNING id — expose the updated row(s).
                if (preg_match('/RETURNING \*$/i', $sql)) {
                    $this->result = [$rows[$i]];
                } elseif (preg_match('/RETURNING id$/i', $sql)) {
                    $this->result = [['id' => $rows[$i]['id']]];
                }
            }
            return;
        }

        // ---- DELETE FROM table WHERE ... ----
        if (preg_match('/^DELETE FROM (\w+) WHERE (.+)$/is', $sql, $m)) {
            $table = $m[1];
            $where = $m[2];
            $rows = &$this->pdo->table($table);
            $kept = [];
            foreach ($rows as $r) {
                if ($this->matchWhere($r, $where, $p)) {
                    $this->rowCount++;
                } else {
                    $kept[] = $r;
                }
            }
            $rows = $kept;
            return;
        }

        throw new RuntimeException("FakePDO: unhandled SQL: " . substr($sql, 0, 120));
    }

    /** Split a SET clause on top-level commas (ignores commas inside parens). */
    private function splitTopLevel(string $s): array
    {
        $parts = [];
        $depth = 0;
        $cur = '';
        for ($i = 0; $i < strlen($s); $i++) {
            $ch = $s[$i];
            if ($ch === '(') $depth++;
            elseif ($ch === ')') $depth--;
            if ($ch === ',' && $depth === 0) {
                $parts[] = $cur;
                $cur = '';
            } else {
                $cur .= $ch;
            }
        }
        if ($cur !== '') $parts[] = $cur;
        return $parts;
    }

    private function resolveVal(string $v, array $p)
    {
        $v = trim($v);
        if (preg_match('/^:([a-zA-Z_]\w*)$/', $v, $m)) {
            return $p[$m[1]] ?? null;
        }
        if ($v === 'NULL' || $v === 'null') {
            return null;
        }
        if ($v === 'true') return 1;
        if ($v === 'false') return 0;
        // Strip surrounding double quotes (SQL string literal) or single quotes.
        if (strlen($v) >= 2 && $v[0] === '"' && substr($v, -1) === '"') {
            return substr($v, 1, -1);
        }
        if (strlen($v) >= 2 && $v[0] === "'" && substr($v, -1) === "'") {
            return substr($v, 1, -1);
        }
        // Bare integer literal -> int
        if (preg_match('/^-?\d+$/', $v)) {
            return (int) $v;
        }
        return $v;
    }

    private function evalExpr(string $expr, array $row, array $p)
    {
        // "rev + 1"
        if (preg_match('/^(\w+) \+ (\d+)$/', $expr, $m)) {
            return (int) ($row[$m[1]] ?? 0) + (int) $m[2];
        }
        // ":param"
        if (preg_match('/^:([a-zA-Z_]\w*)$/', $expr, $m)) {
            return $p[$m[1]] ?? null;
        }
        // subquery: ( SELECT COALESCE(SUM(amount),0) FROM case_expenses WHERE case_id = :cid )
        if (preg_match('/SELECT COALESCE\(SUM\((\w+)\), ?(\d+)\) FROM (\w+) WHERE (\w+) = :(\w+)/i', $expr, $m)) {
            $sumCol = $m[1];
            $from = $m[3];
            $wcol = $m[4];
            $wparam = $m[5];
            $sum = 0;
            foreach ($this->pdo->table($from) as $er) {
                if (($er[$wcol] ?? null) == ($p[$wparam] ?? null)) {
                    $sum += (float) ($er[$sumCol] ?? 0);
                }
            }
            return $sum;
        }
        // bare column reference (rare)
        if (preg_match('/^\w+$/', $expr)) {
            return $row[$expr] ?? null;
        }
        return $expr;
    }

    private function matchWhere(array $row, string $where, array $p): bool
    {
        // Split on AND (the app only uses AND in WHERE).
        $conditions = preg_split('/\s+AND\s+/i', trim($where));
        foreach ($conditions as $cond) {
            $cond = trim($cond);

            // LIKE :param  (and ILIKE — both case-insensitive in the fake)
            if (preg_match('/^(\w+) I?LIKE :(\w+)$/', $cond, $m)) {
                $needle = (string) ($p[$m[2]] ?? '');
                $like = str_replace(['%', '_'], ['.*', '.'], preg_quote($needle, '/'));
                if (!preg_match('#^' . $like . '$#i', (string) ($row[$m[1]] ?? ''))) {
                    return false;
                }
                continue;
            }
            // col = TRUE / col = FALSE  (Postgres booleans)
            if (preg_match('/^(\w+) = (TRUE|FALSE)$/i', $cond, $m)) {
                $want = stripos($m[2], 'TRUE') === 0;
                $have = !empty($row[$m[1]]);
                if ($have !== $want) {
                    return false;
                }
                continue;
            }
            // col > :param  (datetime string compare)
            if (preg_match('/^(\w+) > :(\w+)$/', $cond, $m)) {
                if (!($row[$m[1]] ?? '') > ($p[$m[2]] ?? '')) {
                    return false;
                }
                continue;
            }
            // col = :param
            if (preg_match('/^(\w+) = :(\w+)$/', $cond, $m)) {
                if (($row[$m[1]] ?? null) != ($p[$m[2]] ?? null)) {
                    return false;
                }
                continue;
            }
            // (col ILIKE :p OR col ILIKE :p OR col ILIKE :p)  — provider search
            if (preg_match('/^\((\w+) I?LIKE :(\w+)( OR (\w+) I?LIKE :(\w+))*\)$/', $cond, $m)) {
                // Extract all (col, param) pairs inside the parens.
                preg_match_all('/(\w+) I?LIKE :(\w+)/', $cond, $pairs, PREG_SET_ORDER);
                $any = false;
                foreach ($pairs as $pair) {
                    if (stripos((string) ($row[$pair[1]] ?? ''), str_replace('%', '', $p[$pair[2]] ?? '')) !== false) {
                        $any = true;
                        break;
                    }
                }
                if (!$any) {
                    return false;
                }
                continue;
            }
            throw new RuntimeException("FakePDO: unhandled WHERE condition: $cond");
        }
        return true;
    }

    /** Unique-key columns per table, used to find ON CONFLICT matches. */
    private function upsertKeyCols(string $table): array
    {
        return match ($table) {
            'case_parties' => ['case_id', 'role'],
            'case_clinical' => ['case_id'],
            'case_authorization' => ['case_id'],
            'clients' => ['name'],
            'expense_types' => ['code'],
            'users' => ['username'],
            'case_sequences' => ['client_code', 'case_date'],
            default => ['id'],
        };
    }

    private function findUpsertMatch(string $table, array $row): ?array
    {
        $rows = $this->pdo->table($table);
        $keyCols = $this->upsertKeyCols($table);
        foreach ($rows as $r) {
            $allMatch = true;
            foreach ($keyCols as $kc) {
                if (($r[$kc] ?? null) != ($row[$kc] ?? null)) {
                    $allMatch = false;
                    break;
                }
            }
            if ($allMatch) {
                return $r;
            }
        }
        return null;
    }
}

// ---------------------------------------------------------------------------
// Tiny test framework
// ---------------------------------------------------------------------------
$PASS = 0;
$FAIL = 0;
$FAILURES = [];

function check(string $name, bool $cond, string $detail = ''): void
{
    global $PASS, $FAIL, $FAILURES;
    if ($cond) {
        $PASS++;
        echo "  \033[32m✓\033[0m $name\n";
    } else {
        $FAIL++;
        $FAILURES[] = "$name" . ($detail ? " — $detail" : '');
        echo "  \033[31m✗\033[0m $name" . ($detail ? "  ($detail)" : '') . "\n";
    }
}

function section(string $title): void
{
    echo "\n\033[1m$title\033[0m\n";
}

// ---------------------------------------------------------------------------
// Boot the kernel against the fake PDO
// ---------------------------------------------------------------------------
$GLOBALS['AACRS_FAKE_PDO'] = new FakePDO();

$configPath = __DIR__ . '/../config/config.php';
// Build a config that injects the fake PDO (referenced via a global so the
// temp config file stays plain data).
$baseConfig = require $configPath;
$baseConfig['modules']['enabled'] = ['auth', 'cases', 'notes', 'providers', 'clients'];

$tmpConfig = tempnam(sys_get_temp_dir(), 'aacrs_cfg_') . '.php';
file_put_contents($tmpConfig, '<?php $c = ' . var_export($baseConfig, true) . '; $c["pdo"] = $GLOBALS["AACRS_FAKE_PDO"]; return $c;');

$kernel = new \AACRS\Core\Kernel($tmpConfig);

// Helper to run a request through the kernel and return [status, payload].
function call(\AACRS\Core\Kernel $kernel, string $method, string $path, array $body = [], ?string $token = null): array
{
    // Reset per-request state.
    $kernel->auth()->setToken($token);

    $request = new \AACRS\Core\Request($method, $path, [], $body, []);
    $response = new \AACRS\Core\Response();
    $kernel->router()->dispatch($request, $response, $kernel->auth());

    return [$response->status(), $response->payload()];
}

// Create a test user directly in the (fake) DB. Fake-PDO mode only.
function create_test_user(string $username, string $password, string $role): void
{
    $fake = $GLOBALS['AACRS_FAKE_PDO'];
    $fake->table('users')[] = [
        'id' => $fake->nextId('users'),
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_BCRYPT),
        'display_name' => ucfirst($role) . ' Test',
        'email' => '',
        'role' => $role,
        'active' => 1,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ];
}

// ---------------------------------------------------------------------------
// Tests (shared body — also used by run_real.php against a real database)
// ---------------------------------------------------------------------------
require __DIR__ . '/_body.php';
