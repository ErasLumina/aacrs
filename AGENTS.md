# AACRS — Agent Instructions

AACRS (formerly CASPI) is a **generic case record system** for medical
assistance / case management organizations. It was originally built for one
organization but must now be **organization-agnostic** — nothing in the core
may reference a specific company.

## Product Architecture (target state)

```
┌─────────────┐     REST/JSON      ┌──────────────────┐
│  C++ offline │ ◄────────────────► │  PHP REST API    │
│  desktop app │   (sync endpoint)  │  (core, generic) │
└─────────────┘                     └────────┬─────────┘
                                             │ JSON
                                    ┌────────▼─────────┐
                                    │  PHP web app     │
                                    │  (templates +    │
                                    │   module views)  │
                                    └──────────────────┘
```

1. **PHP REST API** — the core. Generic, modular, JSON. (Partially exists:
   `index.php`, `api/`, `core/`, `config/db.php`.)
2. **PHP web app** — consumes the API. Template-driven like WordPress:
   a main theme/template + swappable module views.
3. **C++ offline app** — desktop client, **Windows-first** (most users are on
   Windows; developer works on Linux via MinGW-w64 cross-compile). Works
   offline and syncs cases with the API the moment a connection is available
   (poll + connect-trigger, near-instant sync). Stack: C++17, SQLite (C API,
   static), libcurl, single-header JSON. Deliverable: one .exe + minimal dlls.

## Modularity (WordPress-style: plugins + themes over a stable core)

Architecture pattern: **modular monolith** — one deployable PHP app,
internally split so modules and themes are swappable like WordPress
plugins/themes (without adopting WordPress's actual code style).

```
aacrs/
├── core/          # kernel: router, db, auth, sync protocol, events
├── modules/
│   ├── cases/     #   manifest.php + routes/ + schema/ + views/
│   ├── notes/
│   ├── clients/
│   ├── providers/
│   ├── expenses/
│   └── claims/
├── themes/
│   └── default/   # templates; orgs swap this, not the code
└── config/
```

- **Core**: routing, DB, auth, sync protocol, case record model. Never
  org-specific.
- **Modules**: self-contained units. Each module = a directory with a
  `manifest.php` declaring its routes, migrations, and syncable entities;
  core discovers and loads modules at boot. Modules can be enabled/disabled
  in config.
- **Themes**: the web app's main template is the *New Case Record* form
  (see `docs/case-record-schema.md`). Orgs restyle by swapping themes, never
  by editing core or module code.

## Source of Truth

- **Data model**: `docs/case-record-schema.md` — derived from the
  "New Case Record plus notes_INTERNATIONAL.xlsx" template. Read this before
  touching schema or case-related code.
- **Old code** (pre-rebuild, for reference only): `../archive/CASPI BACKUP/`,
  `../legacy/`. Do NOT copy from these into the new codebase; mine them for
  business logic ideas only.

## Conventions

- PHP 8.1+, PDO with prepared statements only. No `mysql_*`.
- REST: JSON in/out, module-discovered routing (see `core/Router.php`).
- **DB: PostgreSQL.** Migrations are idempotent SQL run by each module's
  `migrate()` (CREATE TABLE IF NOT EXISTS, ON CONFLICT upserts, DO $$ blocks
  for idempotent FKs). The code is PDO-based; switching drivers means porting
  the dialect-specific SQL in the modules.
- Naming: `snake_case` tables/columns, `PascalCase` classes.
- No org-specific strings in core code, schema, or API responses.
- Keep the API usable by a dumb client: the C++ sync client will rely on
  stable, documented endpoints.

## Data integrity rules (non-negotiable)

- **Case notes are append-only** — no delete or edit endpoint, not even for
  admins. The timeline is a permanent audit record; every note ever added
  survives. This is what makes concurrent multi-agent work safe.
- **Case records are never deleted** — they move through statuses, never removed.
- **Audit trail:** `created_by` (who opened the case), `updated_by` (last
  modifier), and each note's `author` are always recorded.
- **Advisory case lock** (`case_holder`/`held_since`): soft lock showing who
  has a case open. Reads stay open to all roles; an admin can take over with
  `force=true`. Auto-releases on the 90-min session timeout.

## Auth & Security (phase 1, not later)

- Real authentication is required from the start: users table, roles
  (`admin`, `agent`, `viewer`), `password_hash()`/`password_verify()`.
- **Bearer tokens** (not cookie sessions) — the webapp and the C++ client
  share the same API; tokens are simpler for the C++ client and work over
  plain REST. Token = random opaque string in DB with expiry, or JWT if we
  want stateless; decide at implementation, keep behind one `Auth` class.
- Every route requires auth except login/token-refresh.
- HTTPS in production; CORS locked to the webapp origin (no `*` in prod).
- Rate-limit login attempts; log auth failures.

## Offline Sync Design (guiding principles)

- **Append-only notes are the source of truth for "what happened"** — they
  never conflict and never get lost. Structured fields (clinical, expenses,
  parties) are updatable; when two agents edit the same field, the latest wins
  in the field but the change is also recorded in the notes timeline so nothing
  is truly lost.
- Every synced row carries: `updated_at`, `updated_by`, `rev` (monotonic).
- Sync endpoint must be idempotent (client can safely retry) — pushing an older
  `rev` is a no-op.
- The C++ app stores cases locally (SQLite) **only as an offline queue** — the
  server is the single source of truth (agents can't be trusted with a local
  store). Sync is automatic when connectivity returns.
- **Session timeout: 90 minutes sliding** — each authenticated request resets
  the token expiry; idle 90 min → re-login. Works for the webapp and the C++
  client alike.

## Current State

- `api/` — working endpoints: cases (create/find/view/update), agents,
  records, reports/daily-run.
- `core/` — Router, Request, Response, Db, CaseNumber helpers.
- `config/db.php` — DB settings (placeholders; set real values locally,
  never commit real credentials).
- `funcs/` — legacy helpers from the old app; candidates for module
  extraction, not for new code to depend on.
- `tables/` — SQL schemas (mix of old dumps and newer `TABLES.sql`).

## Working Agreements for AI Agents

1. Read `docs/case-record-schema.md` before any schema/case work.
2. Prefer small, reviewable steps; run `php -l` on every changed file.
3. Don't reformat untouched files.
4. When adding an endpoint, add it to the endpoint list in `README.md`.
5. Ask before deleting anything; move to `../archive/` instead.
