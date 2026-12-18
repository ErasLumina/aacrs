#!/usr/bin/env bash
# Stop the AACRS local dev API + webapp containers (leaves Postgres running).
set -euo pipefail
echo "→ Stopping aacrs api/web containers…"
docker ps -aq --filter ancestor=aacrs-php:pg | xargs -r docker rm -f >/dev/null 2>&1 || true
echo "✓ Done. (Postgres 'aacrs-pg' is left running.)"
