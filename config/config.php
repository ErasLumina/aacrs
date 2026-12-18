<?php
/**
 * AACRS runtime configuration.
 *
 * This file is committed with SAFE PLACEHOLDERS. Real credentials must never
 * be committed. For local dev, set environment variables — the values below
 * fall back to env where sensible.
 *
 * Database: PostgreSQL (default). The code is PDO-based; to use a different
 * driver you would change 'driver' and port the dialect-specific SQL in the
 * modules (see AGENTS.md).
 */

return [
    // --- Database (PostgreSQL) ---
    'db' => [
        'driver'   => getenv('AACRS_DB_DRIVER') ?: 'pgsql',
        'host'     => getenv('AACRS_DB_HOST') ?: '127.0.0.1',
        'port'     => (int) (getenv('AACRS_DB_PORT') ?: 5433), // 5433 = local dev container; 5432 = prod
        'dbname'   => getenv('AACRS_DB_NAME') ?: 'aacrs',
        'username' => getenv('AACRS_DB_USER') ?: 'aacrs',
        'password' => getenv('AACRS_DB_PASS') ?: 'aacrs_dev_pw', // dev default; set AACRS_DB_PASS in prod
    ],

    // --- Modules ---
    // WordPress-style: ship all modules, enable the ones you want.
    'modules' => [
        'enabled' => [
            'auth',
            'cases',
            'notes',
            'providers',
            'clients',
        ],
    ],

    // --- Security ---
    'security' => [
        // Comma-separated list of allowed CORS origins. Empty = same-origin only.
        // The C++ client is native (no CORS), so this is for the webapp.
        'cors_origins' => array_filter(explode(',', getenv('AACRS_CORS_ORIGINS') ?: '')),
        // Sliding session timeout: each authenticated request resets the timer.
        // Idle for this long (seconds) and the token is dead -> re-login.
        'token_ttl_seconds' => 90 * 60, // 90 minutes
    ],

    // --- App ---
    'app' => [
        'name'     => 'AACRS',
        'version'  => '1.0.0',
        'timezone' => 'UTC', // stored in UTC; the webapp displays local time
        // Org-specific branding/labels live here or in an org module — never
        // hardcoded in core. Example: 'org_name' => 'My Assistance Org'.
    ],
];
