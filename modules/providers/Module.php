<?php
declare(strict_types=1);

namespace AACRS\Modules\Providers;

use AACRS\Core\Module;
use AACRS\Core\Router;
use AACRS\Core\HttpException;

/**
 * Providers module — the service-provider directory (the "network").
 *
 * A master list of hospitals, doctors, labs, ambulances, clinics, etc. that
 * agents can search and pick from. Picking a provider auto-fills the expense
 * line (name, contact, practice number). Expense lines keep a free-text
 * fallback so ad-hoc providers that aren't in the directory still work.
 *
 * This powers the ProviderSearch screen in the webapp and the offline provider
 * list in the C++ client.
 *
 * Endpoints:
 *   GET    /providers          search (q, type, country, active) + list
 *   GET    /providers/{id}     detail
 *   POST   /providers          create (admin, agent)
 *   PATCH  /providers/{id}     update (admin, agent)
 */
final class ProvidersModule extends Module
{
    /** Provider types we support (kept generic, not org-specific). */
    private const TYPES = ['hospital', 'doctor', 'lab', 'ambulance', 'clinic', 'pharmacy', 'other'];

    public function name(): string
    {
        return 'providers';
    }

    public function routes(Router $router): void
    {
        $auth  = true;
        $agent = ['admin', 'agent'];

        $router->add('GET',   '/providers',      fn($r, $s) => $this->list($r, $s),     ['auth' => $auth]);
        $router->add('GET',   '/providers/{id}', fn($r, $s) => $this->detail($r, $s),   ['auth' => $auth]);
        $router->add('POST',  '/providers',      fn($r, $s) => $this->create($r, $s),   ['auth' => $agent]);
        $router->add('PATCH', '/providers/{id}', fn($r, $s) => $this->update($r, $s),   ['auth' => $agent]);
    }

    public function migrate(\PDO $db): void
    {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS providers (
                id            SERIAL PRIMARY KEY,
                name          VARCHAR(190) NOT NULL,
                type          VARCHAR(24)  NOT NULL DEFAULT \'other\',
                country       VARCHAR(64)  NOT NULL DEFAULT \'\',
                province      VARCHAR(64)  NOT NULL DEFAULT \'\',
                city          VARCHAR(64)  NOT NULL DEFAULT \'\',
                suburb        VARCHAR(64)  NOT NULL DEFAULT \'\',
                practice_number VARCHAR(64) NOT NULL DEFAULT \'\',
                contact_name  VARCHAR(128) NOT NULL DEFAULT \'\',
                phone1        VARCHAR(32)  NOT NULL DEFAULT \'\',
                phone2        VARCHAR(32)  NOT NULL DEFAULT \'\',
                email         VARCHAR(190) NOT NULL DEFAULT \'\',
                address       TEXT         NOT NULL DEFAULT \'\',
                gop_inpatient VARCHAR(64)  NOT NULL DEFAULT \'\',  -- GOP for inpatient, e.g. "Accepts GOP"
                gop_er        VARCHAR(64)  NOT NULL DEFAULT \'\',  -- GOP for ER, e.g. "Accepts GOP"
                comment       TEXT         NOT NULL DEFAULT \'\',
                active        BOOLEAN      NOT NULL DEFAULT TRUE,
                created_at    TIMESTAMP    NOT NULL,
                updated_at    TIMESTAMP    NOT NULL,
                updated_by    VARCHAR(64)  NOT NULL DEFAULT \'\'
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prov_name ON providers (name)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prov_type ON providers (type)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prov_country ON providers (country)');

        // Idempotent migration for databases created before the GOP split.
        // Order matters: rename the legacy gop_agreement -> gop_inpatient FIRST
        // (preserving its data), then add the two columns if they're still absent
        // (fresh DBs created by the new CREATE TABLE already have both).
        $db->exec(
            'DO $$ BEGIN
                 IF EXISTS (SELECT 1 FROM information_schema.columns
                             WHERE table_name = \'providers\' AND column_name = \'gop_agreement\')
                    AND NOT EXISTS (SELECT 1 FROM information_schema.columns
                                    WHERE table_name = \'providers\' AND column_name = \'gop_inpatient\') THEN
                     ALTER TABLE providers RENAME COLUMN gop_agreement TO gop_inpatient;
                 END IF;
             END $$;'
        );
        $db->exec('ALTER TABLE providers ADD COLUMN IF NOT EXISTS gop_inpatient VARCHAR(64) NOT NULL DEFAULT \'\'');
        $db->exec('ALTER TABLE providers ADD COLUMN IF NOT EXISTS gop_er VARCHAR(64) NOT NULL DEFAULT \'\'');

        // Link expense lines to a directory provider (optional — free-text
        // fallback still works when provider_id is NULL).
        $db->exec('ALTER TABLE case_expenses ADD COLUMN IF NOT EXISTS provider_id INT NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_exp_provider ON case_expenses (provider_id)');
        $db->exec(
            'DO $$ BEGIN
                 IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'fk_exp_provider\') THEN
                     ALTER TABLE case_expenses
                         ADD CONSTRAINT fk_exp_provider
                         FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE SET NULL;
                 END IF;
             END $$;'
        );
    }

    // --- handlers ---

    private function list(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $where = [];
        $params = [];

        if ($q = $r->query('q')) {
            $where[] = '(name ILIKE :q OR contact_name ILIKE :q OR practice_number ILIKE :q)';
            $params[':q'] = '%' . $q . '%';
        }
        if ($type = $r->query('type')) {
            $where[] = 'type = :type';
            $params[':type'] = $type;
        }
        if ($country = $r->query('country')) {
            $where[] = 'country = :country';
            $params[':country'] = $country;
        }
        // Default to active providers unless ?all=1.
        if (!$r->query('all')) {
            $where[] = 'active = TRUE';
        }

        $sql = 'SELECT id, name, type, country, province, city, practice_number,
                       contact_name, phone1, email, gop_inpatient, gop_er
                  FROM providers';
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY name ASC LIMIT 200';

        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);
        $s->ok(['items' => $stmt->fetchAll()]);
    }

    private function detail(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $id = (int) $r->param('id');
        $stmt = $this->db()->prepare('SELECT * FROM providers WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $p = $stmt->fetch();
        if (!$p) {
            throw new HttpException('Provider not found.', 404);
        }
        $s->ok($p);
    }

    private function create(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $b = $r->body();

        $name = trim((string) ($b['name'] ?? ''));
        if ($name === '') {
            throw new HttpException('name is required.', 422);
        }
        $type = $b['type'] ?? 'other';
        if (!in_array($type, self::TYPES, true)) {
            throw new HttpException('invalid type. Allowed: ' . implode(', ', self::TYPES), 422);
        }

        $now = $this->now();
        $stmt = $this->db()->prepare(
            'INSERT INTO providers (name, type, country, province, city, suburb,
                practice_number, contact_name, phone1, phone2, email, address,
                gop_inpatient, gop_er, comment, active, created_at, updated_at, updated_by)
             VALUES (:name, :type, :country, :province, :city, :suburb, :practice,
                     :contact, :phone1, :phone2, :email, :address, :gop_in, :gop_er, :comment,
                     :active, :now, :now, :by)
             RETURNING id'
        );
        $stmt->execute([
            ':name' => $name, ':type' => $type,
            ':country' => $b['country'] ?? '', ':province' => $b['province'] ?? '',
            ':city' => $b['city'] ?? '', ':suburb' => $b['suburb'] ?? '',
            ':practice' => $b['practice_number'] ?? '',
            ':contact' => $b['contact_name'] ?? '',
            ':phone1' => $b['phone1'] ?? '', ':phone2' => $b['phone2'] ?? '',
            ':email' => $b['email'] ?? '', ':address' => $b['address'] ?? '',
            ':gop_in' => $b['gop_inpatient'] ?? '', ':gop_er' => $b['gop_er'] ?? '',
            ':comment' => $b['comment'] ?? '',
            ':active' => array_key_exists('active', $b) ? !empty($b['active']) : true,
            ':now' => $now, ':by' => $user['username'],
        ]);
        $s->ok(['id' => (int) $stmt->fetchColumn()], 'provider created', 201);
    }

    private function update(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');

        $stmt = $this->db()->prepare('SELECT id FROM providers WHERE id = :id');
        $stmt->execute([':id' => $id]);
        if (!$stmt->fetch()) {
            throw new HttpException('Provider not found.', 404);
        }

        $b = $r->body();
        $allowed = ['name', 'type', 'country', 'province', 'city', 'suburb',
                    'practice_number', 'contact_name', 'phone1', 'phone2', 'email',
                    'address', 'gop_inpatient', 'gop_er', 'comment', 'active'];

        $sets = [];
        $params = [':id' => $id];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $b)) {
                if ($field === 'type' && !in_array($b[$field], self::TYPES, true)) {
                    throw new HttpException('invalid type.', 422);
                }
                if ($field === 'active') {
                    $b[$field] = !empty($b[$field]);
                }
                $sets[] = "{$field} = :{$field}";
                $params[":{$field}"] = $b[$field];
            }
        }
        if (!$sets) {
            throw new HttpException('no fields to update.', 422);
        }
        $sets[] = 'updated_at = :now';
        $sets[] = 'updated_by = :by';
        $params[':now'] = $this->now();
        $params[':by'] = $user['username'];

        $this->db()->prepare('UPDATE providers SET ' . implode(', ', $sets) . ' WHERE id = :id')
            ->execute($params);

        $s->ok(['id' => $id], 'provider updated');
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
