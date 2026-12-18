<?php
declare(strict_types=1);

namespace AACRS\Modules\Auth;

use AACRS\Core\Module;
use AACRS\Core\Router;

/**
 * Auth module — owns the identity schema (users, tokens, login attempts).
 *
 * The Auth *service* lives in core (core/Auth.php) because the router needs it
 * for guards; this module just owns the tables it reads/writes and seeds a
 * default admin on first run so the system is usable out of the box.
 */
final class AuthModule extends Module
{
    public function name(): string
    {
        return 'auth';
    }

    public function routes(Router $router): void
    {
        // Auth endpoints are registered by the Kernel (they're core, not
        // swappable). Nothing to add here.
    }

    public function migrate(\PDO $db): void
    {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS users (
                id            SERIAL PRIMARY KEY,
                username      VARCHAR(64)  NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                display_name  VARCHAR(128) NOT NULL DEFAULT \'\',
                email         VARCHAR(190) NOT NULL DEFAULT \'\',
                role          VARCHAR(16)  NOT NULL DEFAULT \'agent\',
                active        BOOLEAN      NOT NULL DEFAULT TRUE,
                created_at    TIMESTAMP    NOT NULL,
                updated_at    TIMESTAMP    NOT NULL
            )'
        );

        $db->exec(
            'CREATE TABLE IF NOT EXISTS auth_tokens (
                id         SERIAL PRIMARY KEY,
                token_hash CHAR(64)    NOT NULL,
                user_id    INT         NOT NULL,
                created_at TIMESTAMP    NOT NULL,
                expires_at TIMESTAMP    NOT NULL
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS idx_token_hash ON auth_tokens (token_hash)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_token_user ON auth_tokens (user_id)');
        // Idempotent FK (Postgres has no ADD CONSTRAINT IF NOT EXISTS).
        $db->exec(
            'DO $$ BEGIN
                 IF NOT EXISTS (
                     SELECT 1 FROM pg_constraint WHERE conname = \'fk_token_user\'
                 ) THEN
                     ALTER TABLE auth_tokens
                         ADD CONSTRAINT fk_token_user
                         FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;
                 END IF;
             END $$;'
        );

        $db->exec(
            'CREATE TABLE IF NOT EXISTS login_attempts (
                id           SERIAL PRIMARY KEY,
                attempt_key  CHAR(64) NOT NULL,
                attempted_at TIMESTAMP NOT NULL
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS idx_key_time ON login_attempts (attempt_key, attempted_at)');

        $this->seedDefaultAdmin($db);
    }

    /**
     * Create a default admin on first run so the API is usable immediately.
     * The password is read from env (AACRS_ADMIN_PASSWORD) or a dev default
     * that MUST be changed. Never creates the user if one already exists.
     */
    private function seedDefaultAdmin(\PDO $db): void
    {
        $stmt = $db->prepare('SELECT COUNT(*) AS c FROM users WHERE username = :u');
        $stmt->execute([':u' => 'admin']);
        if ((int) $stmt->fetch()['c'] > 0) {
            return;
        }

        $password = getenv('AACRS_ADMIN_PASSWORD') ?: 'ChangeMe-Admin-1';
        $now = gmdate('Y-m-d H:i:s');

        $ins = $db->prepare(
            'INSERT INTO users (username, password_hash, display_name, role, active, created_at, updated_at)
             VALUES (:u, :h, :d, \'admin\', TRUE, :now, :now)'
        );
        $ins->execute([
            ':u'   => 'admin',
            ':h'   => password_hash($password, PASSWORD_BCRYPT),
            ':d'   => 'Administrator',
            ':now' => $now,
        ]);

        if (!getenv('AACRS_ADMIN_PASSWORD')) {
            error_log('[aacrs] WARNING: default admin password in use. Set AACRS_ADMIN_PASSWORD and change it.');
        }
    }
}
