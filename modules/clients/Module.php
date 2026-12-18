<?php
declare(strict_types=1);

namespace AACRS\Modules\Clients;

use AACRS\Core\Module;
use AACRS\Core\Router;
use AACRS\Core\HttpException;

/**
 * Clients module — the master list of client companies.
 *
 * A client company is the organisation that sends a case to AACRS (e.g. a
 * medical scheme, an employer, an assistance company). Agents pick a client
 * from this list when opening a case (a select, not free text), so the data
 * stays consistent and an admin can manage the list in one place.
 *
 * Endpoints:
 *   GET    /clients          list (q, active) — any authenticated user (for the dropdown)
 *   GET    /clients/{id}     detail
 *   POST   /clients          create (admin)
 *   PATCH  /clients/{id}     update (admin)
 *   DELETE /clients/{id}     deactivate (admin) — soft delete, keeps case history
 */
final class ClientsModule extends Module
{
    public function name(): string
    {
        return 'clients';
    }

    public function routes(Router $router): void
    {
        $auth  = true;
        $admin = ['admin'];

        $router->add('GET',    '/clients',      fn($r, $s) => $this->list($r, $s),     ['auth' => $auth]);
        $router->add('GET',    '/clients/{id}', fn($r, $s) => $this->detail($r, $s),   ['auth' => $auth]);
        $router->add('POST',   '/clients',      fn($r, $s) => $this->create($r, $s),   ['auth' => $admin]);
        $router->add('PATCH',  '/clients/{id}', fn($r, $s) => $this->update($r, $s),   ['auth' => $admin]);
        $router->add('DELETE', '/clients/{id}', fn($r, $s) => $this->deactivate($r, $s), ['auth' => $admin]);
    }

    public function migrate(\PDO $db): void
    {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS clients (
                id            SERIAL PRIMARY KEY,
                name          VARCHAR(190) NOT NULL,
                ref_number    VARCHAR(64)  NOT NULL DEFAULT \'\',  -- client\'s own account / policy ref
                contact_name  VARCHAR(128) NOT NULL DEFAULT \'\',
                contact_number VARCHAR(32) NOT NULL DEFAULT \'\',
                email         VARCHAR(190) NOT NULL DEFAULT \'\',
                country       VARCHAR(64)  NOT NULL DEFAULT \'\',
                comment       TEXT         NOT NULL DEFAULT \'\',
                active        BOOLEAN      NOT NULL DEFAULT TRUE,
                created_at    TIMESTAMP    NOT NULL,
                updated_at    TIMESTAMP    NOT NULL,
                updated_by    VARCHAR(64)  NOT NULL DEFAULT \'\',
                rev           INTEGER      NOT NULL DEFAULT 1,
                UNIQUE (name)
            )'
        );
    }

    // --- handlers ---

    private function list(\AACRS\Core\Request $req, \AACRS\Core\Response $res): void
    {
        $this->auth()->requireUser();

        $q      = trim((string) $req->query('q', ''));
        $active = $req->query('active', '1');
        $where  = [];
        $params = [];
        if ($active === '1') {
            $where[] = 'active = TRUE';
        }
        if ($q !== '') {
            $where[]  = '(name ILIKE :q OR ref_number ILIKE :q)';
            $params[':q'] = '%' . $q . '%';
        }
        $sql = 'SELECT * FROM clients'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY name LIMIT 200';
        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);
        $res->ok(['items' => $stmt->fetchAll()]);
    }

    private function detail(\AACRS\Core\Request $req, \AACRS\Core\Response $res): void
    {
        $this->auth()->requireUser();
        $id = (int) $req->param('id');
        $stmt = $this->db()->prepare('SELECT * FROM clients WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new HttpException('Client not found.', 404);
        }
        $res->ok($row);
    }

    private function create(\AACRS\Core\Request $req, \AACRS\Core\Response $res): void
    {
        $user = $this->auth()->requireRole('admin');
        $b = $req->body();
        $name = trim((string) ($b['name'] ?? ''));
        if ($name === '') {
            throw new HttpException('name is required.', 422);
        }
        $now = $this->now();
        try {
            $stmt = $this->db()->prepare(
                'INSERT INTO clients (name, ref_number, contact_name, contact_number, email, country, comment, active, created_at, updated_at, updated_by)
                 VALUES (:name, :ref, :cn, :cnum, :email, :country, :comment, TRUE, :now, :now, :by)
                 RETURNING id'
            );
            $stmt->execute([
                ':name'    => $name,
                ':ref'     => (string) ($b['ref_number'] ?? ''),
                ':cn'      => (string) ($b['contact_name'] ?? ''),
                ':cnum'    => (string) ($b['contact_number'] ?? ''),
                ':email'   => (string) ($b['email'] ?? ''),
                ':country' => (string) ($b['country'] ?? ''),
                ':comment' => (string) ($b['comment'] ?? ''),
                ':now'     => $now,
                ':by'      => $user['username'],
            ]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new HttpException('A client with that name already exists.', 409);
            }
            throw $e;
        }
        $id = (int) $stmt->fetchColumn();
        $res->ok(['id' => $id], 'client created', 201);
    }

    private function update(\AACRS\Core\Request $req, \AACRS\Core\Response $res): void
    {
        $user = $this->auth()->requireRole('admin');
        $id = (int) $req->param('id');
        $stmt = $this->db()->prepare('SELECT * FROM clients WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new HttpException('Client not found.', 404);
        }
        $b = $req->body();
        $fields = ['name', 'ref_number', 'contact_name', 'contact_number', 'email', 'country', 'comment'];
        $sets = [];
        $params = [':id' => $id];
        foreach ($fields as $f) {
            if (array_key_exists($f, $b)) {
                $sets[] = "$f = :$f";
                $params[":$f"] = (string) $b[$f];
            }
        }
        if (array_key_exists('active', $b)) {
            $sets[] = 'active = :active';
            $params[':active'] = (bool) $b['active'];
        }
        if (!$sets) {
            throw new HttpException('No fields to update.', 422);
        }
        $sets[] = 'updated_at = :now';
        $sets[] = 'updated_by = :by';
        $sets[] = 'rev = rev + 1';
        $params[':now'] = $this->now();
        $params[':by']  = $user['username'];
        $sql = 'UPDATE clients SET ' . implode(', ', $sets) . ' WHERE id = :id RETURNING *';
        $stmt = $this->db()->prepare($sql);
        try {
            $stmt->execute($params);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new HttpException('A client with that name already exists.', 409);
            }
            throw $e;
        }
        $res->ok($stmt->fetch(), 'client updated');
    }

    /** Soft delete — deactivate so case history that references the name is preserved. */
    private function deactivate(\AACRS\Core\Request $req, \AACRS\Core\Response $res): void
    {
        $user = $this->auth()->requireRole('admin');
        $id = (int) $req->param('id');
        $stmt = $this->db()->prepare(
            'UPDATE clients SET active = FALSE, updated_at = :now, updated_by = :by, rev = rev + 1 WHERE id = :id RETURNING id'
        );
        $stmt->execute([':now' => $this->now(), ':by' => $user['username'], ':id' => $id]);
        if (!$stmt->fetchColumn()) {
            throw new HttpException('Client not found.', 404);
        }
        $res->ok(null, 'client deactivated');
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
