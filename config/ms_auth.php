<?php

$tenant = env('MS_TENANT_ID', '');

return [
    // Microsoft app (client) ID that the ID token audience must match.
    'client_id' => env('MS_CLIENT_ID', ''),

    // Directory (tenant) ID, or 'organizations' to accept any tenant.
    'tenant' => $tenant,

    // JWKS endpoint; override only for sovereign clouds / tests.
    'jwks_url' => env('MS_JWKS_URL', 'https://login.microsoftonline.com/' . $tenant . '/discovery/v2.0/keys'),

    // JWKS cache lifetime in seconds.
    'cache_ttl' => 86400,
];
