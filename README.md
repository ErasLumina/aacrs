# AACRS — Case Record System

A **generic, modular** PHP REST API for managing medical case records. Originally
built for a medical-assistance provider (as "CASPI"), it has been rebuilt as an
org-agnostic modular monolith so any organisation can run it with its own
modules and theme.

> **CASPI and AACRS are the same system.** CASPI was the original name.

## Architecture

Modular monolith (WordPress-style): a stable, org-agnostic **core** kernel, with
swappable **modules** (plugins) and a **theme** (presentation layer) on top.

```
index.php            Front controller (boots the kernel)
core/                The kernel — org-agnostic, never org-specific
  Kernel.php         Bootstrap: autoloader, config, services, module discovery
  Router.php         Path-parameter routing + auth guards + 404/405
  Request.php        Request value object (JSON body, bearer token)
  Response.php       JSON response builder
  Auth.php           Bearer-token auth, login/logout, roles, rate limiting
  Config.php         Config loading + PDO creation/injection (test seam)
  Module.php         Abstract base every module extends
  ModuleManager.php  Discovers enabled modules, runs migrations, wires routes
  HttpException.php  Status-code exception for expected errors
  bootstrap.php      Autoloader registration
modules/             Swappable feature units (each owns schema + routes)
  auth/              users, auth_tokens, login_attempts + default admin seed
  cases/             The case record (header, parties, clinical, expenses)
  notes/             Append-only case timeline (primary offline-sync unit)
  providers/         Service-provider directory (hospitals, doctors, labs, ...)
config/
  config.php         DB creds, enabled modules, app settings
themes/
  default/           PHP webapp UI (3-zone layout, case sub-tabs)
    webapp.php         Webapp front controller (served at /app/...)
    lib/ApiClient.php  HTTP client for the JSON API (same endpoints as C++ client)
    lib/View.php       Layout + escaping helpers
    controllers/       CasesController, ProvidersController
    assets/            app.css, app.js (vanilla, no build step)
tests/
  run.php            Test harness (runs the real app against a fake PDO)
docs/
  case-record-schema.md   Source-of-truth data model (from the xlsx template)
legacy/              Old flat API + reference material (not part of the new core)
Guides/              Local-only reference material (screen captures, decks) — gitignored
```

### How it works

1. `index.php` requires `core/bootstrap.php` (autoloader) + `core/Kernel.php`.
2. The Kernel loads `config/config.php`, creates the PDO, and discovers enabled
   modules from `modules/*/Module.php`.
3. Each module runs its idempotent `migrate()` (CREATE TABLE IF NOT EXISTS) and
   registers its routes with the Router.
4. The Router dispatches the request, enforcing the route's auth guard
   (`['auth' => true]` or `['auth' => ['admin','agent']]`) before the handler.

## Authentication

Bearer-token auth (works for the webapp and the C++ offline client). Roles:
`admin`, `agent`, `viewer`.

- `POST /auth/login`  → `{ username, password }` → `{ token, user }`
- `GET  /auth/me`     → current user (requires token)
- `POST /auth/logout` → revoke the presented token

Tokens are 64-char random hex, stored as SHA-256 hashes with a 7-day expiry.
Passwords use `password_hash()`/`password_verify()`. Login is rate-limited.

> **First run:** a default `admin` account is seeded. Set the
> `AACRS_ADMIN_PASSWORD` env var before first boot to choose the password
> (otherwise it defaults to `ChangeMe-Admin-1` and a warning is logged).

## Endpoints

### Auth
| Method | Path | Roles | Description |
|--------|------|-------|-------------|
| POST | `/auth/login` | — | Log in, get a bearer token |
| GET | `/auth/me` | any | Current user |
| POST | `/auth/logout` | any | Revoke token |

### Cases
| Method | Path | Roles | Description |
|--------|------|-------|-------------|
| GET | `/cases` | any | List (filter: `status`, `q`, `page`, `per_page`) |
| POST | `/cases` | admin, agent | Create (optionally with inline `parties` + `clinical`) |
| GET | `/cases/{id}` | any | Detail (parties, clinical, authorization, expenses, notes) |
| PATCH | `/cases/{id}` | admin, agent | Update header fields (rev-checked, 409 on conflict) |
| POST | `/cases/{id}/parties` | admin, agent | Upsert a party (`client_company`/`member`/`insurance`) |
| POST | `/cases/{id}/clinical` | admin, agent | Upsert the clinical block |
| POST | `/cases/{id}/authorization` | admin, agent | Upsert the authorization block (Section 3) |
| POST | `/cases/{id}/expenses` | admin, agent | Add an expense line |
| DELETE | `/cases/{id}/expenses/{expenseId}` | admin, agent | Remove an expense |
| POST | `/cases/{id}/sync` | admin, agent | Idempotent offline-sync upsert |
| POST | `/cases/{id}/hold` | admin, agent | Take the advisory lock (admin: `force=true` to take over) |
| POST | `/cases/{id}/release` | holder, admin | Release the advisory lock |

### Notes
| Method | Path | Roles | Description |
|--------|------|-------|-------------|
| GET | `/cases/{id}/notes` | any | List notes (newest first) |
| POST | `/cases/{id}/notes` | admin, agent | Add a note (append-only) |

> Notes are append-only: there is no delete or edit route — not even for admin.

### Clients (master list of client companies)
| Method | Path | Roles | Description |
|--------|------|-------|-------------|
| GET | `/clients` | any | List/search (`q`, `active`) — powers the New Case client dropdown |
| GET | `/clients/{id}` | any | Client detail |
| POST | `/clients` | admin | Create (409 on duplicate name) |
| PATCH | `/clients/{id}` | admin | Update fields / reactivate |
| DELETE | `/clients/{id}` | admin | Deactivate (soft delete — case history preserved) |

### Providers (service-provider directory)
| Method | Path | Roles | Description |
|--------|------|-------|-------------|
| GET | `/providers` | any | Search (`q`, `type`, `country`, `all=1`) — powers ProviderSearch |
| GET | `/providers/{id}` | any | Provider detail |
| POST | `/providers` | admin, agent | Add a provider (hospital/doctor/lab/ambulance/clinic/pharmacy) |
| PATCH | `/providers/{id}` | admin, agent | Update a provider |

> Expense lines can link to a directory provider via `provider_id`; the
> provider's name/contact/practice number auto-fill the expense line (free-text
> fallback still works when `provider_id` is omitted).

### System
| Method | Path | Description |
|--------|------|-------------|
| GET | `/health` | Liveness check |

## Offline sync (C++ client)

The C++ offline client (Phase 3) stores cases in local SQLite and syncs when a
connection returns. The design relies on:

- **`updated_at` / `updated_by` / `rev`** on every synced row — last-write-wins
  with optimistic concurrency (a stale `rev` gets a `409`).
- **`POST /cases/{id}/sync`** — idempotent upsert: pushing a `rev` older than
  the server's is a no-op, so retries are safe.
- **Append-only notes** — the primary sync unit; the client just appends its
  local notes on reconnect (no edit/delete conflicts).

## Running

```bash
# Requires PHP 8.1+ with pdo_pgsql. Database: PostgreSQL (see config/config.php).
# Serves BOTH the JSON API (at /) and the webapp (at /app).
php -S 0.0.0.0:8000 index.php
```

- **API** — `http://localhost:8000/health`, `/auth/login`, `/cases`, …
- **Webapp** — `http://localhost:8000/app` (redirects to `/app/cases`; log in first).

### The webapp (`themes/default`)

The webapp is a *client* of the API — it calls the same endpoints the C++
offline client uses, so both see identical data. It is served under `/app` and
uses a 3-zone layout (top nav / left sidebar / main pane) with case sub-tabs
(Summary | Clinical | Parties | Expenses | Notes) and the advisory-lock banner.

- **Auth:** the bearer token is kept in an HttpOnly cookie (set on login) and
  sent to the API on every call. The API itself stays bearer-token based.
- **No build step:** `assets/app.css` + `assets/app.js` are plain files.
- **In-process API calls:** the webapp dispatches requests through the kernel's
  router in-process (not over HTTP), so it works on the single-threaded PHP dev
  server and can't drift from the API.

## Tests — two modes

**1. No database** (in-memory fake PDO) — quick logic check:

```bash
php tests/run.php
```

**2. Against a REAL PostgreSQL** (validates the actual dialect) — needs the
`aacrs-php:pg` Docker image + a Postgres container (see below). Prefer
`./dev-test.sh`: it runs the same suite against a throwaway `aacrs_test`
database so your dev data is never wiped:

```bash
./dev-test.sh
```

### Local dev with Docker (Postgres)

```bash
# 1. Start a Postgres container (port 5433 to avoid clashing with others):
docker run -d --name aacrs-pg \
  -e POSTGRES_USER=aacrs -e POSTGRES_PASSWORD=aacrs_dev_pw -e POSTGRES_DB=aacrs \
  -p 5433:5432 postgres:16-alpine
#    Or simply: docker compose up -d (docker-compose.yml at repo root)

# 2. Build the PHP image with pdo_pgsql (one time):
docker build -t aacrs-php:pg -f Dockerfile.php .

# 3. Run the app or the real-DB tests (see above).
```

## Data integrity rules (non-negotiable)

- **Case notes are append-only.** There is no delete or edit endpoint — not even
  for admins. The timeline is a permanent audit record; every note ever added
  survives, always. This is what makes concurrent work by multiple agents safe.
- **Case records are never deleted.** A case moves through statuses
  (IN_PROGRESS → CLOSED, etc.) but is never removed.
- **`created_by`** records which agent opened the case; **`updated_by`** the
  last person to modify it; every note records its **`author`**.
- **Advisory case lock** (`case_holder` / `held_since`): when an agent opens a
  case the UI shows *"🔒 [Agent] is working on this case"*. It is **soft** —
  accounts/insurance can still **read** the case, and an admin can **take over**
  (`POST /cases/{id}/hold` with `force=true`). It auto-releases on the 90-min
  session timeout.

## Roadmap

- [x] **Phase 1** — API core: modular kernel, auth, cases + notes modules, sync
- [x] **Phase 2** — `themes/default` PHP webapp (3-zone layout, case sub-tabs, ProviderSearch, advisory-lock banner)
- [ ] **Phase 3** — C++ offline client (Windows-first, SQLite, libcurl, MinGW)

See `AGENTS.md` for the full working agreements and
`docs/case-record-schema.md` for the data model.

## License

AACRS is free software: you can redistribute it and/or modify it under the terms
of the GNU Affero General Public License as published by the Free Software
Foundation, version 3 of the License (SPDX: `AGPL-3.0-only`). See
[LICENSE](LICENSE) for the full text.

Copyright © 2026 ErasLumina
