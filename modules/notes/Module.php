<?php
declare(strict_types=1);

namespace AACRS\Modules\Notes;

use AACRS\Core\Module;
use AACRS\Core\Router;
use AACRS\Core\HttpException;

/**
 * Notes module — append-only case timeline.
 *
 * This is the primary offline-sync unit. Notes are NEVER edited or deleted —
 * not even by admins. The timeline is a permanent audit record: every note
 * that was ever added survives, always. This makes conflict-free sync trivial
 * (the C++ client just appends its local notes on reconnect) and guarantees
 * that concurrent work by multiple agents can never lose a note.
 *
 * Endpoints:
 *   GET  /cases/{id}/notes        list notes for a case (newest first)
 *   POST /cases/{id}/notes        add a note (admin or agent)
 */
final class NotesModule extends Module
{
    public function name(): string
    {
        return 'notes';
    }

    public function routes(Router $router): void
    {
        $router->add('GET',  '/cases/{id}/notes', fn($r, $s) => $this->list($r, $s), ['auth' => true]);
        $router->add('POST', '/cases/{id}/notes', fn($r, $s) => $this->add($r, $s),  ['auth' => ['admin', 'agent']]);
        // No DELETE route: notes are append-only and can never be removed.
    }

    public function migrate(\PDO $db): void
    {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS case_notes (
                id         SERIAL PRIMARY KEY,
                case_id    INT         NOT NULL,
                author     VARCHAR(64) NOT NULL DEFAULT \'\',
                body       TEXT        NOT NULL,
                created_at TIMESTAMP   NOT NULL
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS idx_note_case ON case_notes (case_id, id)');
        $db->exec(
            'DO $$ BEGIN
                 IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'fk_note_case\') THEN
                     ALTER TABLE case_notes
                         ADD CONSTRAINT fk_note_case
                         FOREIGN KEY (case_id) REFERENCES cases(id) ON DELETE CASCADE;
                 END IF;
             END $$;'
        );
    }

    private function list(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $id = (int) $r->param('id');
        $this->assertCaseExists($id);

        $stmt = $this->db()->prepare(
            'SELECT id, case_id, author, body, created_at
               FROM case_notes WHERE case_id = :id ORDER BY id DESC'
        );
        $stmt->execute([':id' => $id]);
        $s->ok(['items' => $stmt->fetchAll()]);
    }

    private function add(\AACRS\Core\Request $r, \AACRS\Core\Response $s): void
    {
        $user = $this->auth()->requireRole('admin', 'agent');
        $id = (int) $r->param('id');
        $this->assertCaseExists($id);

        $body = trim((string) $r->input('body', ''));
        if ($body === '') {
            throw new HttpException('body is required.', 422);
        }

        $stmt = $this->db()->prepare(
            'INSERT INTO case_notes (case_id, author, body, created_at)
             VALUES (:cid, :author, :body, :now)'
        );
        $stmt->execute([
            ':cid' => $id,
            ':author' => $user['username'],
            ':body' => $body,
            ':now' => gmdate('Y-m-d H:i:s'),
        ]);

        $s->ok(['id' => (int) $this->db()->lastInsertId()], 'note added', 201);
    }

    private function assertCaseExists(int $id): void
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM cases WHERE id = :id');
        $stmt->execute([':id' => $id]);
        if (!$stmt->fetch()) {
            throw new HttpException('Case not found.', 404);
        }
    }
}
