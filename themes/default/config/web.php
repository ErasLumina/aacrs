<?php
/**
 * Webapp-local configuration.
 *
 * The webapp is a standalone client of the API. Its only real setting is the
 * API base URL. Everything else (auth, data) comes from the API over HTTP.
 *
 * Precedence for the API base URL:
 *   1. api_base_url below (if non-empty)
 *   2. AACRS_API_BASE environment variable
 *   3. same-origin default (scheme://HTTP_HOST) — handy for single-server dev
 */

declare(strict_types=1);

return [
    // Point this at your API deployment. Leave '' to use AACRS_API_BASE or
    // the same-origin default.
    'api_base_url' => '',
];
