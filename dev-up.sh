#!/usr/bin/env bash
# AACRS local dev — start (or restart) the API and webapp together.
#
# Usage:
#   ./dev-up.sh          # start both (kills any existing ones first)
#   ./dev-down.sh        # stop both
#
# The API runs from the aacrs-api worktree, the webapp from the app-web
# worktree. Both talk over HTTP. Postgres must already be running (aacrs-pg).
#
# Paths are resolved from THIS script's location, so it works no matter
# which directory you run it from.

set -euo pipefail

# Resolve the repo root (the dir that contains both worktrees).
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# This script lives in the app-web worktree (AACRS/). The API worktree is a sibling.
WEB_DIR="$SCRIPT_DIR"
API_DIR="$(cd "$SCRIPT_DIR/.." && pwd)/AACRS-api"

# Fall back to a single checkout if the worktree layout isn't present.
if [ ! -f "$API_DIR/index.php" ]; then
    echo "⚠  API worktree not found at $API_DIR"
    echo "   Falling back to a single checkout (API + webapp from $WEB_DIR)."
    API_DIR="$WEB_DIR"
fi

DB_HOST="${AACRS_DB_HOST:-127.0.0.1}"
DB_PORT="${AACRS_DB_PORT:-5433}"
DB_NAME="${AACRS_DB_NAME:-aacrs}"
DB_USER="${AACRS_DB_USER:-aacrs}"
DB_PASS="${AACRS_DB_PASS:-aacrs_dev_pw}"
API_PORT="${AACRS_API_PORT:-8000}"
WEB_PORT="${AACRS_WEB_PORT:-8001}"

echo "→ Cleaning up any existing aacrs api/web containers…"
docker ps -aq --filter ancestor=aacrs-php:pg | xargs -r docker rm -f >/dev/null 2>&1 || true

# The webapp's origin, allowed to call the API cross-origin (CORS).
WEB_ORIGIN="http://localhost:$WEB_PORT"

echo "→ Starting API on :$API_PORT  (from $API_DIR)"
docker run -d --name aacrs-api --network host \
    -e AACRS_DB_HOST="$DB_HOST" -e AACRS_DB_PORT="$DB_PORT" \
    -e AACRS_DB_NAME="$DB_NAME" -e AACRS_DB_USER="$DB_USER" -e AACRS_DB_PASS="$DB_PASS" \
    -e AACRS_CORS_ORIGINS="$WEB_ORIGIN" \
    -v "$API_DIR":/app -w /app aacrs-php:pg \
    php -S 0.0.0.0:"$API_PORT" index.php >/dev/null

echo "→ Starting webapp on :$WEB_PORT  (from $WEB_DIR)"
docker run -d --name aacrs-web --network host \
    -e AACRS_API_BASE="http://127.0.0.1:$API_PORT" \
    -v "$WEB_DIR":/app -w /app aacrs-php:pg \
    php -S 0.0.0.0:"$WEB_PORT" public/index.php >/dev/null

sleep 2

echo ""
echo "✓ API:     http://localhost:$API_PORT/health"
echo "✓ Webapp:  http://localhost:$WEB_PORT/app   (login: admin / ChangeMe-Admin-1 — or set AACRS_ADMIN_PASSWORD)"
echo ""
echo "  Stop with:  ./dev-down.sh"
echo "  API logs:   docker logs -f aacrs-api"
echo "  Web logs:   docker logs -f aacrs-web"
