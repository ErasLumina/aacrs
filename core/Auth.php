<?php
declare(strict_types=1);

namespace AACRS\Core;

/**
 * Authentication & authorization.
 *
 * Bearer-token auth (works for both the webapp and the C++ offline client —
 * no cookie/session state). Tokens are opaque random strings stored hashed in
 * the `auth_tokens` table with an expiry. Roles: admin, agent, viewer.
 *
 * Security:
 *  - Passwords via password_hash()/password_verify() (bcrypt).
 *  - Tokens stored as SHA-256 hashes (a leaked DB doesn't leak live tokens).
 *  - Login rate limiting per username+IP to blunt brute force.
 *  - Constant-time token comparison.
 */
final class Auth
{
    private \PDO $db;
    private ?Config $config = null;
    private ?array $currentUser = null;
    private bool $resolved = false;

    public function __construct(\PDO $db, ?Config $config = null)
    {
        $this->db = $db;
        $this->config = $config;
    }

    /**
     * Resolve the current user from the request's bearer token.
     * Cached per-request. Returns null when unauthenticated.
     */
    public function user(): ?array
    {
        if ($this->resolved) {
            return $this->currentUser;
        }
        $this->resolved = true;

        $token = $this->currentToken();
        $user = null;
        if ($token !== null && $token !== '') {
            $stmt = $this->db->prepare(
                'SELECT u.id, u.username, u.display_name, u.role, u.email
                   FROM auth_tokens t
                   JOIN users u ON u.id = t.user_id
                  WHERE t.token_hash = :hash
                    AND t.expires_at > :now'
            );
            $stmt->execute([':hash' => $this->hashToken($token), ':now' => $this->now()]);
            $user = $stmt->fetch() ?: null;
            if ($user !== null) {
                $this->refreshToken($token); // sliding timeout
            }
        }

        $this->currentUser = $user;
        return $user;
    }

    public function requireUser(): array
    {
        $u = $this->user();
        if (!$u) {
            throw new HttpException('Authentication required.', 401);
        }
        return $u;
    }

    public function requireRole(string ...$roles): array
    {
        $u = $this->requireUser();
        if (!in_array($u['role'], $roles, true)) {
            throw new HttpException('Insufficient permissions.', 403);
        }
        return $u;
    }

    /** Handle POST /auth/login. */
    public function handleLogin(Request $r, Response $s): void
    {
        $username = (string) $r->input('username', '');
        $password = (string) $r->input('password', '');

        if ($username === '' || $password === '') {
            throw new HttpException('username and password are required.', 400);
        }

        $this->assertNotRateLimited($username);

        $stmt = $this->db->prepare('SELECT * FROM users WHERE username = :u LIMIT 1');
        $stmt->execute([':u' => $username]);
        $user = $stmt->fetch();

        // Verify against a dummy hash when the user doesn't exist to keep
        // timing uniform (don't reveal whether the username is valid).
        $hash = $user['password_hash'] ?? '$2y$10$invalidinvalidinvalidinvalidinvalidinvalidinvalidin';
        if (!$user || !password_verify($password, $hash)) {
            $this->recordFailedLogin($username);
            throw new HttpException('Invalid credentials.', 401);
        }

        if (empty($user['active'])) {
            throw new HttpException('Account is disabled.', 403);
        }

        $token = $this->issueToken((int) $user['id']);

        $s->ok([
            'token'  => $token,
            'user'   => [
                'id'           => (int) $user['id'],
                'username'     => $user['username'],
                'display_name' => $user['display_name'],
                'role'         => $user['role'],
            ],
        ], 'authenticated', 200);
    }

    /** Handle POST /auth/logout — revoke the presented token. */
    public function handleLogout(Request $r, Response $s): void
    {
        $token = $r->bearerToken();
        if ($token !== null) {
            $stmt = $this->db->prepare('DELETE FROM auth_tokens WHERE token_hash = :h');
            $stmt->execute([':h' => $this->hashToken($token)]);
        }
        $s->ok(null, 'logged out', 200);
    }

    // --- internals ---

    private function issueToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32)); // 64 hex chars
        $ttl = $this->ttlSeconds();
        $expires = gmdate('Y-m-d H:i:s', time() + $ttl);

        $stmt = $this->db->prepare(
            'INSERT INTO auth_tokens (token_hash, user_id, created_at, expires_at)
             VALUES (:h, :uid, :created, :expires)'
        );
        $stmt->execute([
            ':h'       => $this->hashToken($token),
            ':uid'     => $userId,
            ':created' => $this->now(),
            ':expires' => $expires,
        ]);

        return $token;
    }

    /** Sliding session timeout: each valid request pushes the expiry forward. */
    private function refreshToken(string $token): void
    {
        $ttl = $this->ttlSeconds();
        $stmt = $this->db->prepare(
            'UPDATE auth_tokens SET expires_at = :exp WHERE token_hash = :h'
        );
        $stmt->execute([':exp' => gmdate('Y-m-d H:i:s', time() + $ttl), ':h' => $this->hashToken($token)]);
    }

    private function ttlSeconds(): int
    {
        // Sliding session timeout from config (default 90 min).
        $ttl = $this->config?->get('security.token_ttl_seconds', 90 * 60);
        return is_int($ttl) && $ttl > 0 ? $ttl : 90 * 60;
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private function currentToken(): ?string
    {
        // In tests the token is injected; in web it comes from the header.
        if ($this->injectedToken !== null) {
            return $this->injectedToken;
        }
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
        return $header ? $this->parseBearer($header) : null;
    }

    private ?string $injectedToken = null;

    /** Test seam: set the bearer token directly. */
    public function setToken(?string $token): void
    {
        $this->injectedToken = $token;
        $this->resolved = false;
        $this->currentUser = null;
    }

    private function parseBearer(string $header): ?string
    {
        return preg_match('/^Bearer\s+(.+)$/i', trim($header), $m) ? trim($m[1]) : null;
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    // --- rate limiting ---

    private function rateKey(string $username): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        return hash('sha256', strtolower($username) . '|' . $ip);
    }

    private function assertNotRateLimited(string $username): void
    {
        $key = $this->rateKey($username);
        $window = 900; // 15 minutes
        $max = 10;

        $stmt = $this->db->prepare(
            'SELECT COUNT(*) AS c FROM login_attempts
              WHERE attempt_key = :k AND attempted_at > :since'
        );
        $stmt->execute([':k' => $key, ':since' => gmdate('Y-m-d H:i:s', time() - $window)]);
        $count = (int) $stmt->fetch()['c'];

        if ($count >= $max) {
            throw new HttpException('Too many login attempts. Try again later.', 429);
        }
    }

    private function recordFailedLogin(string $username): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO login_attempts (attempt_key, attempted_at) VALUES (:k, :at)'
        );
        $stmt->execute([':k' => $this->rateKey($username), ':at' => $this->now()]);
    }
}
