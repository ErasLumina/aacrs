#!/usr/bin/env bash
# Run the AACRS API test suite against a SEPARATE test database (aacrs_test),
# so it never wipes your dev data in the 'aacrs' database.
#
# Usage:  ./dev-test.sh
#
# The test DB is dropped and re-migrated on every run (that's what the suite
# does) — but it's a throwaway DB, so your dev cases/users are untouched.

set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
API_DIR="$(cd "$SCRIPT_DIR/.." && pwd)/AACRS-api"
[ -f "$API_DIR/index.php" ] || API_DIR="$SCRIPT_DIR"

DB_HOST="${AACRS_DB_HOST:-127.0.0.1}"
DB_PORT="${AACRS_DB_PORT:-5433}"
DB_USER="${AACRS_DB_USER:-aacrs}"
DB_PASS="${AACRS_DB_PASS:-aacrs_dev_pw}"
TEST_DB="aacrs_test"

echo "→ Ensuring test database '$TEST_DB' exists…"
docker exec aacrs-pg psql -U "$DB_USER" -d postgres \
    -c "CREATE DATABASE $TEST_DB;" >/dev/null 2>&1 || true

echo "→ Running API test suite against '$TEST_DB' (dev 'aacrs' DB untouched)…"
docker run --rm --network host \
    -e AACRS_DB_HOST="$DB_HOST" -e AACRS_DB_PORT="$DB_PORT" \
    -e AACRS_DB_NAME="$TEST_DB" -e AACRS_DB_USER="$DB_USER" -e AACRS_DB_PASS="$DB_PASS" \
    -v "$API_DIR":/app -w /app aacrs-php:pg \
    php tests/run_real.php
