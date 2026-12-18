<?php
declare(strict_types=1);

namespace AACRS\Modules\Cases;

use AACRS\Core\Module;
use AACRS\Core\Router;
use AACRS\Core\HttpException;

/**
 * Cases module — the heart of AACRS.
 *
 * Owns the case record schema (see docs/case-record-schema.md) and the CRUD
 * endpoints. Every synced row carries updated_at / updated_by / rev so the
 * C++ offline client can do last-write-wins + idempotent sync.
 *
 * Endpoints (all auth-required unless noted):
 *   GET    /cases                 list (filter: status, q, page, per_page)
 *   POST   /cases                 create
 *   GET    /cases/{id}            detail (with parties, clinical, expenses, notes)
 *   PATCH  /cases/{id}            update header fields (rev-checked)
 *   POST   /cases/{id}/parties    upsert a party (role-scoped)
 *   POST   /cases/{id}/clinical   upsert clinical block
 *   POST   /cases/{id}/expenses   add an expense line
 *   DELETE /cases/{id}/expenses/{expenseId}
 *   POST   /cases/{id}/sync       idempotent offline-sync upsert (agent)
 */
final class CasesModule extends Module
{
    public function name(): string
    {
        return 'cases';
    }

    public function routes(Router $router): void
    {
        $auth = true;
        $admin = ['admin'];
        $agent = ['admin', 'agent'];

        $router->add('GET',    '/cases',                 fn($r, $s) => $this->list($r, $s),            ['auth' => $auth]);
        $router->add('POST',   '/cases',                 fn($r, $s) => $this->create($r, $s),          ['auth' => $agent]);
        $router->add('GET',    '/cases/{id}',            fn($r, $s) => $this->detail($r, $s),          ['auth' => $auth]);
        $router->add('PATCH',  '/cases/{id}',            fn($r, $s) => $this->update($r, $s),          ['auth' => $agent]);
        $router->add('POST',   '/cases/{id}/parties',    fn($r, $s) => $this->upsertParty($r, $s),     ['auth' => $agent]);
        $router->add('POST',   '/cases/{id}/clinical',   fn($r, $s) => $this->upsertClinical($r, $s),  ['auth' => $agent]);
        $router->add('POST',   '/cases/{id}/authorization', fn($r, $s) => $this->upsertAuthorization($r, $s), ['auth' => $agent]);
        $router->add('POST',   '/cases/{id}/expenses',   fn($r, $s) => $this->addExpense($r, $s),      ['auth' => $agent]);
        $router->add('DELETE', '/cases/{id}/expenses/{expenseId}', fn($r, $s) => $this->deleteExpense($r, $s), ['auth' => $agent]);
        $router->add('POST',   '/cases/{id}/sync',       fn($r, $s) => $this->sync($r, $s),            ['auth' => $agent]);
        // Advisory lock: who has the case open. Soft — reads stay open to all;
        // an admin can take over (force) a case held by someone else.
        $router->add('POST',   '/cases/{id}/hold',       fn($r, $s) => $this->hold($r, $s),            ['auth' => $agent]);
        $router->add('POST',   '/cases/{id}/release',    fn($r, $s) => $this->release($r, $s),         ['auth' => $agent]);

        // Expense types are seeded by this module — expose them so the theme
        // doesn't have to hardcode a mirror of the seed.
        $router->add('GET',    '/expense-types',         fn($r, $s) => $this->expenseTypes($r, $s),   ['auth' => $auth]);
    }

    public function migrate(\PDO $db): void
    {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS cases (
                id            SERIAL PRIMARY KEY,
                case_ref      VARCHAR(32)  NOT NULL UNIQUE,
                status        VARCHAR(24)  NOT NULL DEFAULT \'IN_PROGRESS\',
                case_type     VARCHAR(48)  NOT NULL DEFAULT \'\',
                incident_type VARCHAR(48)  NOT NULL DEFAULT \'\',
                incident_country VARCHAR(64) NOT NULL DEFAULT \'\',
                date_opened   DATE         NOT NULL,
                incident_date TIMESTAMP    NULL,
                estimated_cost DECIMAL(14,2) NULL,
                expenses_incurred DECIMAL(14,2) NULL DEFAULT 0,
                notes_initial TEXT         NULL,
                created_by    VARCHAR(64)  NOT NULL DEFAULT \'\',  -- which agent opened the case
                created_at    TIMESTAMP    NOT NULL,
                updated_at    TIMESTAMP    NOT NULL,
                updated_by    VARCHAR(64)  NOT NULL DEFAULT \'\',
                rev           INT          NOT NULL DEFAULT 1,
                -- Advisory lock: who currently has the case open (soft, not enforced).
                case_holder   VARCHAR(64)  NULL,
                held_since    TIMESTAMP    NULL,
                -- Tracking flags (schema doc Section 1: company sheet / Dropbox sync).
                company_sheet_updated BOOLEAN NOT NULL DEFAULT FALSE,
                dropbox_synced        BOOLEAN NOT NULL DEFAULT FALSE
            )'
        );
        // Idempotent upgrade path for databases created before the flags existed.
        $db->exec('ALTER TABLE cases ADD COLUMN IF NOT EXISTS company_sheet_updated BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('ALTER TABLE cases ADD COLUMN IF NOT EXISTS dropbox_synced        BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_case_status ON cases (status)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_case_opened ON cases (date_opened)');

        // Sequence table for concurrency-safe case_ref generation (one row per
        // date; the upsert is atomic, so simultaneous creates can't collide).
        $db->exec(
            'CREATE TABLE IF NOT EXISTS case_sequences (
                id            SERIAL PRIMARY KEY,
                seq_date      DATE         NOT NULL UNIQUE,
                last_seq      INT          NOT NULL DEFAULT 0
            )'
        );

        $db->exec(
            'CREATE TABLE IF NOT EXISTS case_parties (
                id            SERIAL PRIMARY KEY,
                case_id       INT          NOT NULL,
                role          VARCHAR(24)  NOT NULL,  -- client_company | member | insurance
                name          VARCHAR(190) NOT NULL DEFAULT \'\',
                ref_number    VARCHAR(64)  NOT NULL DEFAULT \'\',
                id_number     VARCHAR(64)  NOT NULL DEFAULT \'\',
                passport_number VARCHAR(64) NOT NULL DEFAULT \'\',
                contact_number VARCHAR(32) NOT NULL DEFAULT \'\',
                extra         JSONB        NULL,
                UNIQUE (case_id, role)
            )'
        );
        $db->exec(
            'DO $$ BEGIN
                 IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'fk_party_case\') THEN
                     ALTER TABLE case_parties
                         ADD CONSTRAINT fk_party_case
                         FOREIGN KEY (case_id) REFERENCES cases(id) ON DELETE CASCADE;
                 END IF;
             END $$;'
        );

        $db->exec(
            'CREATE TABLE IF NOT EXISTS case_clinical (
                case_id            INT PRIMARY KEY,
                diagnosis_initial  TEXT NULL,
                diagnosis_final    TEXT NULL,
                surgery            TEXT NULL,
                icd10_codes        VARCHAR(128) NOT NULL DEFAULT \'\',
                initial_email_subject TEXT NULL,
                notes_initial_request TEXT NULL,
                injury_date        DATE NULL,
                injury_description TEXT NULL,
                age                INT NULL,
                other_medical_conditions TEXT NULL,
                treatment_to_date  TEXT NULL,
                current_symptoms   TEXT NULL,
                referred_to        VARCHAR(24) NOT NULL DEFAULT \'\',
                date_symptoms      DATE NULL,
                medical_history    TEXT NULL,
                previous_illnesses_surgery TEXT NULL,
                current_medications TEXT NULL,
                existing_conditions TEXT NULL,
                new_condition      TEXT NULL,
                investigations_done TEXT NULL
            )'
        );
        // Idempotent upgrade path for databases created before the doc-named
        // columns existed (schema doc is the source of truth).
        $db->exec('ALTER TABLE case_clinical ADD COLUMN IF NOT EXISTS initial_email_subject TEXT NULL');
        $db->exec('ALTER TABLE case_clinical ADD COLUMN IF NOT EXISTS notes_initial_request TEXT NULL');
        $db->exec('ALTER TABLE case_clinical ADD COLUMN IF NOT EXISTS previous_illnesses_surgery TEXT NULL');
        $db->exec('ALTER TABLE case_clinical ADD COLUMN IF NOT EXISTS investigations_done TEXT NULL');
        // Backfill from the old column names where the new ones are empty.
        // Postgres-native guard: fresh databases created by the current
        // CREATE TABLE do not carry the legacy columns, so the block is a
        // no-op there. (A PHP-side information_schema probe misfired on the
        // real-DB test run — the DO $$ form checks in the same context.)
        $db->exec(
            'DO $$ BEGIN
                 IF EXISTS (SELECT 1 FROM information_schema.columns
                            WHERE table_name = \'case_clinical\' AND column_name = \'previous_illnesses\') THEN
                     UPDATE case_clinical SET previous_illnesses_surgery = previous_illnesses
                      WHERE previous_illnesses_surgery IS NULL AND previous_illnesses IS NOT NULL;
                     UPDATE case_clinical SET investigations_done = investigations
                      WHERE investigations_done IS NULL AND investigations IS NOT NULL;
                 END IF;
             END $$;'
        );
        $db->exec(
            'DO $$ BEGIN
                 IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'fk_clinical_case\') THEN
                     ALTER TABLE case_clinical
                         ADD CONSTRAINT fk_clinical_case
                         FOREIGN KEY (case_id) REFERENCES cases(id) ON DELETE CASCADE;
                 END IF;
             END $$;'
        );

        $db->exec(
            'CREATE TABLE IF NOT EXISTS case_authorization (
                case_id        INT PRIMARY KEY,
                authorized     BOOLEAN      NOT NULL DEFAULT FALSE,
                auth_number    VARCHAR(64)  NOT NULL DEFAULT \'\',
                date_admission DATE         NULL,
                hospital       VARCHAR(190) NOT NULL DEFAULT \'\',
                date_surgery   DATE         NULL
            )'
        );
        $db->exec(
            'DO $$ BEGIN
                 IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'fk_authz_case\') THEN
                     ALTER TABLE case_authorization
                         ADD CONSTRAINT fk_authz_case
                         FOREIGN KEY (case_id) REFERENCES cases(id) ON DELETE CASCADE;
                 END IF;
             END $$;'
        );

        $db->exec(
            'CREATE TABLE IF NOT EXISTS expense_types (
                code  VARCHAR(32) PRIMARY KEY,
                label VARCHAR(64) NOT NULL
            )'
        );

        $db->exec(
            'CREATE TABLE IF NOT EXISTS case_expenses (
                id            SERIAL PRIMARY KEY,
                case_id       INT          NOT NULL,
                type_code     VARCHAR(32)  NOT NULL,
                provider_name VARCHAR(190) NOT NULL DEFAULT \'\',
                provider_contact VARCHAR(64) NOT NULL DEFAULT \'\',
                practice_number VARCHAR(64) NOT NULL DEFAULT \'\',
                estimated_cost DECIMAL(14,2) NULL,
                invoice_number VARCHAR(64)  NOT NULL DEFAULT \'\',
                invoice_date_received DATE  NULL,
                amount        DECIMAL(14,2) NULL,
                invoiced      BOOLEAN      NOT NULL DEFAULT FALSE,
                created_at    TIMESTAMP    NOT NULL,
                updated_at    TIMESTAMP    NOT NULL,
                updated_by    VARCHAR(64)  NOT NULL DEFAULT \'\',
                rev           INT          NOT NULL DEFAULT 1
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS idx_exp_case ON case_expenses (case_id)');
        $db->exec(
            'DO $$ BEGIN
                 IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'fk_exp_case\') THEN
                     ALTER TABLE case_expenses
                         ADD CONSTRAINT fk_exp_case
                         FOREIGN KEY (case_id) REFERENCES cases(id) ON DELETE CASCADE;
                 END IF;
             END $$;'
        );

        $this->seedExpenseTypes($db);
    }

    private function seedExpenseTypes(\PDO $db): void
    {
        $types = [
            'AIR_AMBULANCE' => 'Air Ambulance',
            'ROAD_AMBULANCE' => 'Road Ambulance',
            'TRANSPORT_OTHER' => 'Transport (other)',
            'TRANSPORT_AT_LOCATION' => 'Transport at location',
            'TRANSPORT_AT_DESTINATION' => 'Transport at destination',
            'HOSPITAL_INITIAL' => 'Hospital (initial/referring)',
            'HOSPITAL_RECEIVING' => 'Hospital (receiving)',
            'HOSPITAL_ER' => 'Hospital ER',
            'LABORATORIES' => 'Laboratories',
            'X_RAYS' => 'X-Rays',
            'DOCTOR' => 'Doctor',
            'ANAESTHETIST' => 'Anaesthetist',
            'PHYSIOTHERAPIST' => 'Physiotherapist',
            'ORTHOTIST' => 'Orthotist',
            'OXYGEN' => 'Oxygen',
            'AIRLINE_TICKET_PATIENT' => 'Airline ticket (patient)',
            'AIRLINE_TICKET_ESCORT_1' => 'Airline ticket (escort 1)',
            'AIRLINE_TICKET_ESCORT_2' => 'Airline ticket (escort 2)',
            'HOTEL_ACCOMMODATION' => 'Hotel accommodation',
            'ESCORT_FEE_1' => 'Escort fee 1',
            'ESCORT_FEE_2' => 'Escort fee 2',
            'OTHER' => 'Other',
        ];

        $stmt = $db->prepare('INSERT INTO expense_types (code, label) VALUES (:c, :l) ON CONFLICT (code) DO NOTHING');
        foreach ($types as $code => $label) {
            $stmt->execute([':c' => $code, ':l' => $label]);
        }
    }

    // --- handlers ---

    /** GET /expense-types — the seeded expense type codes + labels. */
    private function expenseTypes(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $stmt = $this->db()->prepare('SELECT code, label FROM expense_types ORDER BY code');
        $stmt->execute();
        $s->ok(['items' => $stmt->fetchAll()]);
    }

    private function list(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $where = [];
        $params = [];

        if ($status = $r->query('status')) {
            $where[] = 'status = :status';
            $params[':status'] = $status;
        }
        if ($q = $r->query('q')) {
            $where[] = '(case_ref LIKE :q OR notes_initial LIKE :q)';
            $params[':q'] = "%{$q}%";
        }

        $page = max(1, (int) $r->query('page', 1));
        $perPage = min(200, max(1, (int) $r->query('per_page', 25)));
        $offset = ($page - 1) * $perPage;

        $sql = 'SELECT id, case_ref, status, case_type, incident_country, date_opened,
                       estimated_cost, expenses_incurred, updated_at, updated_by, rev
                 FROM cases';
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT :lim OFFSET :off';

        $stmt = $this->db()->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $countStmt = $this->db()->prepare('SELECT COUNT(*) AS c FROM cases' . ($where ? ' WHERE ' . implode(' AND ', $where) : ''));
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetch()['c'];

        $s->ok([
            'items' => $stmt->fetchAll(),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    private function create(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $b = $r->body();

        $dateOpened = $b['date_opened'] ?? gmdate('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateOpened)) {
            throw new HttpException('date_opened must be YYYY-MM-DD.', 422);
        }

        $caseRef = $b['case_ref'] ?? $this->generateCaseRef();

        // Note: creation does NOT auto-hold the case. The advisory lock is
        // explicit — an agent takes it with POST /cases/{id}/hold when they
        // start working, and it releases on the 90-min session timeout.
        $db = $this->db();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'INSERT INTO cases (case_ref, status, case_type, incident_type, incident_country,
                                    date_opened, incident_date, estimated_cost, notes_initial,
                                    created_by, created_at, updated_at, updated_by, rev)
                 VALUES (:ref, :status, :ctype, :itype, :icountry, :opened, :idate, :est, :notes,
                         :by, :now, :now, :by, 1)'
            );
            $stmt->execute([
                ':ref' => $caseRef,
                ':status' => $b['status'] ?? 'IN_PROGRESS',
                ':ctype' => $b['case_type'] ?? '',
                ':itype' => $b['incident_type'] ?? '',
                ':icountry' => $b['incident_country'] ?? '',
                ':opened' => $dateOpened,
                ':idate' => $b['incident_date'] ?? null,
                ':est' => $b['estimated_cost'] ?? null,
                ':notes' => $b['notes_initial'] ?? null,
                ':now' => $this->now(),
                ':by' => $user['username'],
            ]);

            $id = (int) $db->lastInsertId();

            // Optional inline parties/clinical on create (same transaction).
            if (!empty($b['parties']) && is_array($b['parties'])) {
                foreach ($b['parties'] as $role => $party) {
                    $this->insertParty($id, $role, $party, $user['username']);
                }
            }
            if (!empty($b['clinical']) && is_array($b['clinical'])) {
                $this->insertClinical($id, $b['clinical'], $user['username']);
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $s->ok(['id' => $id, 'case_ref' => $caseRef], 'case created', 201);
    }

    private function detail(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $id = (int) $r->param('id');
        $case = $this->fetchCase($id);
        if (!$case) {
            throw new HttpException('Case not found.', 404);
        }

        $case['parties'] = $this->fetchParties($id);
        $case['clinical'] = $this->fetchClinical($id);
        $case['authorization'] = $this->fetchAuthorization($id);
        $case['expenses'] = $this->fetchExpenses($id);
        $case['notes'] = $this->fetchNotes($id);

        $s->ok($case);
    }

    private function update(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        $case = $this->fetchCase($id);
        if (!$case) {
            throw new HttpException('Case not found.', 404);
        }

        $b = $r->body();
        $allowed = ['status', 'case_type', 'incident_type', 'incident_country',
                    'date_opened', 'incident_date', 'estimated_cost', 'notes_initial',
                    'company_sheet_updated', 'dropbox_synced'];

        $sets = [];
        $params = [':id' => $id];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $b)) {
                $sets[] = "{$field} = :{$field}";
                $params[":{$field}"] = $b[$field];
            }
        }
        if (!$sets) {
            throw new HttpException('No updatable fields provided.', 422);
        }

        // Optimistic concurrency: if the client sent a rev, it must match.
        if (isset($b['rev']) && (int) $b['rev'] !== (int) $case['rev']) {
            throw new HttpException('Conflict: case was modified by someone else. Reload and retry.', 409);
        }

        $sets[] = 'rev = rev + 1';
        $sets[] = 'updated_at = :now';
        $sets[] = 'updated_by = :by';
        $params[':now'] = $this->now();
        $params[':by'] = $user['username'];

        $sql = 'UPDATE cases SET ' . implode(', ', $sets) . ' WHERE id = :id';
        $this->db()->prepare($sql)->execute($params);

        $s->ok(['id' => $id, 'rev' => (int) $case['rev'] + 1], 'case updated');
    }

    private function upsertParty(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        if (!$this->fetchCase($id)) {
            throw new HttpException('Case not found.', 404);
        }
        $b = $r->body();
        $role = $b['role'] ?? '';
        if (!in_array($role, ['client_company', 'member', 'insurance'], true)) {
            throw new HttpException('role must be client_company, member, or insurance.', 422);
        }
        $this->insertParty($id, $role, $b, $user['username']);
        $s->ok(['case_id' => $id, 'role' => $role], 'party saved');
    }

    private function upsertClinical(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        if (!$this->fetchCase($id)) {
            throw new HttpException('Case not found.', 404);
        }
        $this->insertClinical($id, $r->body(), $user['username']);
        $s->ok(['case_id' => $id], 'clinical saved');
    }

    /** POST /cases/{id}/authorization — upsert the Section 3 authorization block. */
    private function upsertAuthorization(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        if (!$this->fetchCase($id)) {
            throw new HttpException('Case not found.', 404);
        }
        $b = $r->body();
        $fields = ['authorized', 'auth_number', 'date_admission', 'hospital', 'date_surgery'];
        $cols = [];
        $params = [':cid' => $id];
        foreach ($fields as $f) {
            if (array_key_exists($f, $b)) {
                $cols[] = $f;
                $params[":{$f}"] = ($f === 'authorized') ? (bool) $b[$f] : $b[$f];
            }
        }
        if (!$cols) {
            throw new HttpException('No authorization fields provided.', 422);
        }
        $colList = implode(', ', array_merge(['case_id'], $cols));
        $phList = implode(', ', array_merge([':cid'], array_map(fn($f) => ":{$f}", $cols)));
        $updates = implode(', ', array_map(fn($f) => "{$f} = EXCLUDED.{$f}", $cols));
        $sql = "INSERT INTO case_authorization ({$colList}) VALUES ({$phList})
                ON CONFLICT (case_id) DO UPDATE SET {$updates}";
        $this->db()->prepare($sql)->execute($params);
        $s->ok(['case_id' => $id], 'authorization saved');
    }

    private function addExpense(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        if (!$this->fetchCase($id)) {
            throw new HttpException('Case not found.', 404);
        }
        $b = $r->body();
        $type = $b['type_code'] ?? '';
        if (!$this->expenseTypeExists($type)) {
            throw new HttpException("Unknown expense type '{$type}'.", 422);
        }

        // Optional: link to a directory provider and auto-fill its details.
        $providerId = !empty($b['provider_id']) ? (int) $b['provider_id'] : null;
        $pname = $b['provider_name'] ?? '';
        $pcontact = $b['provider_contact'] ?? '';
        $practice = $b['practice_number'] ?? '';
        if ($providerId !== null) {
            $prov = $this->fetchProvider($providerId);
            if (!$prov) {
                throw new HttpException('provider_id not found.', 422);
            }
            // Auto-fill only the fields the client didn't explicitly provide.
            $pname = $pname !== '' ? $pname : $prov['name'];
            $pcontact = $pcontact !== '' ? $pcontact : $prov['contact_name'];
            $practice = $practice !== '' ? $practice : $prov['practice_number'];
        }

        $db = $this->db();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'INSERT INTO case_expenses (case_id, type_code, provider_id, provider_name,
                    provider_contact, practice_number, estimated_cost, invoice_number,
                    invoice_date_received, amount, invoiced, created_at, updated_at,
                    updated_by, rev)
                 VALUES (:cid, :type, :pid, :pname, :pcontact, :practice, :est, :inv,
                         :invdate, :amount, :invoiced, :now, :now, :by, 1)'
            );
            $stmt->execute([
                ':cid' => $id, ':type' => $type, ':pid' => $providerId,
                ':pname' => $pname, ':pcontact' => $pcontact, ':practice' => $practice,
                ':est' => $b['estimated_cost'] ?? null,
                ':inv' => $b['invoice_number'] ?? '',
                ':invdate' => $b['invoice_date_received'] ?? null,
                ':amount' => $b['amount'] ?? null,
                ':invoiced' => !empty($b['invoiced']) ? 1 : 0,
                ':now' => $this->now(), ':by' => $user['username'],
            ]);
            $newId = (int) $db->lastInsertId();
            $this->recalcExpensesIncurred($id);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $s->ok(['id' => $newId], 'expense added', 201);
    }

    /** Fetch a directory provider by id (NULL-safe if the module is absent). */
    private function fetchProvider(int $id): ?array
    {
        try {
            $stmt = $this->db()->prepare('SELECT * FROM providers WHERE id = :id');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            return $row ?: null;
        } catch (\PDOException $e) {
            return null; // providers module not enabled
        }
    }

    private function deleteExpense(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        $expenseId = (int) $r->param('expenseId');

        $stmt = $this->db()->prepare('DELETE FROM case_expenses WHERE id = :id AND case_id = :cid');
        $stmt->execute([':id' => $expenseId, ':cid' => $id]);
        if ($stmt->rowCount() === 0) {
            throw new HttpException('Expense not found.', 404);
        }
        $this->recalcExpensesIncurred($id);
        $s->ok(null, 'expense deleted');
    }

    /**
     * Idempotent offline-sync upsert. The C++ client pushes a full case
     * snapshot; we apply it if its rev is newer than what we have. This makes
     * retries safe and lets a remote agent's offline edits land on reconnect.
     */
    private function sync(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        $b = $r->body();
        $clientRev = (int) ($b['rev'] ?? 0);

        $existing = $this->fetchCase($id);
        if ($existing && $clientRev <= (int) $existing['rev']) {
            // Nothing newer — idempotent no-op.
            $s->ok(['applied' => false, 'server_rev' => (int) $existing['rev']], 'already current');
            return;
        }

        $allowed = ['status', 'case_type', 'incident_type', 'incident_country',
                    'date_opened', 'incident_date', 'estimated_cost', 'notes_initial',
                    'company_sheet_updated', 'dropbox_synced'];
        $sets = [];
        $params = [':id' => $id];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $b)) {
                $sets[] = "{$field} = :{$field}";
                $params[":{$field}"] = $b[$field];
            }
        }
        $sets[] = 'rev = :rev';
        $sets[] = 'updated_at = :now';
        $sets[] = 'updated_by = :by';
        $params[':rev'] = $clientRev;
        $params[':now'] = $this->now();
        $params[':by'] = $user['username'];

        $db = $this->db();
        $db->beginTransaction();
        try {
            $db->prepare('UPDATE cases SET ' . implode(', ', $sets) . ' WHERE id = :id')
                ->execute($params);

            if (!empty($b['parties']) && is_array($b['parties'])) {
                foreach ($b['parties'] as $role => $party) {
                    $this->insertParty($id, $role, $party, $user['username']);
                }
            }
            if (!empty($b['clinical']) && is_array($b['clinical'])) {
                $this->insertClinical($id, $b['clinical'], $user['username']);
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $s->ok(['applied' => true, 'server_rev' => $clientRev], 'sync applied');
    }

    /**
     * Advisory lock: mark the case as held by the current user.
     * Soft lock — it only records who is working on the case so the UI can
     * show a banner. It does NOT block reads (accounts/insurance can still
     * view the case) and an admin can take over with force=true.
     */
    private function hold(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        $this->fetchCase($id) or throw new HttpException('Case not found.', 404);

        $force = !empty($r->input('force'));
        $case = $this->fetchCase($id);

        // Already held by someone else?
        if ($case['case_holder'] && $case['case_holder'] !== $user['username']) {
            $isAdmin = ($user['role'] === 'admin');
            if (!$force || !$isAdmin) {
                throw new HttpException(
                    'Case is currently held by ' . $case['case_holder'] . '.', 409
                );
            }
        }

        $this->db()->prepare(
            'UPDATE cases SET case_holder = :by, held_since = :now WHERE id = :id'
        )->execute([':by' => $user['username'], ':now' => $this->now(), ':id' => $id]);

        $s->ok(['held_by' => $user['username'], 'held_since' => $this->now()], 'case held');
    }

    /** Release the advisory lock. Only the holder or an admin can release. */
    private function release(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        $case = $this->fetchCase($id);
        if (!$case) {
            throw new HttpException('Case not found.', 404);
        }

        $isHolder = ($case['case_holder'] === $user['username']);
        $isAdmin = ($user['role'] === 'admin');
        if (!$isHolder && !$isAdmin) {
            throw new HttpException('You do not hold this case.', 403);
        }

        $this->db()->prepare(
            'UPDATE cases SET case_holder = NULL, held_since = NULL WHERE id = :id'
        )->execute([':id' => $id]);

        $s->ok(null, 'case released');
    }

    // --- helpers ---

    private function fetchCase(int $id): ?array
    {
        $stmt = $this->db()->prepare('SELECT * FROM cases WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private function fetchParties(int $id): array
    {
        $stmt = $this->db()->prepare('SELECT * FROM case_parties WHERE case_id = :id ORDER BY role');
        $stmt->execute([':id' => $id]);
        return $stmt->fetchAll();
    }

    private function fetchClinical(int $id): ?array
    {
        $stmt = $this->db()->prepare('SELECT * FROM case_clinical WHERE case_id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private function fetchAuthorization(int $id): ?array
    {
        $stmt = $this->db()->prepare('SELECT * FROM case_authorization WHERE case_id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private function fetchExpenses(int $id): array
    {
        $stmt = $this->db()->prepare('SELECT * FROM case_expenses WHERE case_id = :id ORDER BY id');
        $stmt->execute([':id' => $id]);
        return $stmt->fetchAll();
    }

    private function fetchNotes(int $id): array
    {
        // Notes live in the notes module's table; keep the query here so the
        // case detail is one round-trip for clients.
        try {
            $stmt = $this->db()->prepare(
                'SELECT id, case_id, author, body, created_at FROM case_notes WHERE case_id = :id ORDER BY id DESC'
            );
            $stmt->execute([':id' => $id]);
            return $stmt->fetchAll();
        } catch (\PDOException $e) {
            return []; // notes module not enabled
        }
    }

    private function insertParty(int $caseId, string $role, array $p, string $by): void
    {
        $extra = $p['extra'] ?? null;
        $stmt = $this->db()->prepare(
            'INSERT INTO case_parties (case_id, role, name, ref_number, id_number,
                passport_number, contact_number, extra)
             VALUES (:cid, :role, :name, :ref, :idnum, :passport, :contact, :extra)
             ON CONFLICT (case_id, role) DO UPDATE SET
                name = EXCLUDED.name, ref_number = EXCLUDED.ref_number,
                id_number = EXCLUDED.id_number, passport_number = EXCLUDED.passport_number,
                contact_number = EXCLUDED.contact_number, extra = EXCLUDED.extra'
        );
        $stmt->execute([
            ':cid' => $caseId, ':role' => $role,
            ':name' => $p['name'] ?? '',
            ':ref' => $p['ref_number'] ?? '',
            ':idnum' => $p['id_number'] ?? '',
            ':passport' => $p['passport_number'] ?? '',
            ':contact' => $p['contact_number'] ?? '',
            ':extra' => $extra ? json_encode($extra) : null,
        ]);
    }

    private function insertClinical(int $caseId, array $c, string $by): void
    {
        $fields = ['diagnosis_initial', 'diagnosis_final', 'surgery', 'icd10_codes',
                   'initial_email_subject', 'notes_initial_request',
                   'injury_date', 'injury_description', 'age', 'other_medical_conditions',
                   'treatment_to_date', 'current_symptoms', 'referred_to', 'date_symptoms',
                   'medical_history', 'previous_illnesses_surgery', 'current_medications',
                   'existing_conditions', 'new_condition', 'investigations_done'];

        $cols = [];
        $params = [':cid' => $caseId];
        foreach ($fields as $f) {
            if (array_key_exists($f, $c)) {
                $cols[] = $f;
                $params[":{$f}"] = $c[$f];
            }
        }
        if (!$cols) {
            return;
        }

        $colList = implode(', ', array_merge(['case_id'], $cols));
        $phList = implode(', ', array_merge([':cid'], array_map(fn($f) => ":{$f}", $cols)));
        $updates = implode(', ', array_map(fn($f) => "{$f} = EXCLUDED.{$f}", $cols));

        $sql = "INSERT INTO case_clinical ({$colList}) VALUES ({$phList})
                ON CONFLICT (case_id) DO UPDATE SET {$updates}";
        $this->db()->prepare($sql)->execute($params);
    }

    private function expenseTypeExists(string $code): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM expense_types WHERE code = :c');
        $stmt->execute([':c' => $code]);
        return (bool) $stmt->fetch();
    }

    private function recalcExpensesIncurred(int $caseId): void
    {
        $stmt = $this->db()->prepare(
            'UPDATE cases SET expenses_incurred = (
                SELECT COALESCE(SUM(amount), 0) FROM case_expenses WHERE case_id = :cid
             ) WHERE id = :cid'
        );
        $stmt->execute([':cid' => $caseId]);
    }

    /**
     * Generate a case reference. Generic format: YYMMDD-NNNN (no org-specific
     * client codes — those belong to an org module if needed).
     */
    private function generateCaseRef(): string
    {
        $date = gmdate('ymd');
        $prefix = "CASE-{$date}-";

        // Atomic upsert on case_sequences: concurrent creates each get a
        // distinct last_seq (no COUNT(*) race). If the table is missing
        // (e.g. a partial test double), fall back to the COUNT(*) form.
        try {
            $stmt = $this->db()->prepare(
                'INSERT INTO case_sequences (seq_date, last_seq) VALUES (:d, 1)
                 ON CONFLICT (seq_date) DO UPDATE SET last_seq = case_sequences.last_seq + 1
                 RETURNING last_seq'
            );
            $stmt->execute([':d' => $date]);
            $seq = (int) $stmt->fetch()['last_seq'];
        } catch (\PDOException $e) {
            $stmt = $this->db()->prepare(
                'SELECT COUNT(*) AS c FROM cases WHERE case_ref LIKE :p'
            );
            $stmt->execute([':p' => $prefix . '%']);
            $seq = ((int) $stmt->fetch()['c']) + 1;
        }

        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
