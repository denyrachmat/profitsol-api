<?php

return [
    /*
    |--------------------------------------------------------------------------
    | RPA Bridge Endpoint
    |--------------------------------------------------------------------------
    |
    | RPA_URL is the full endpoint of the Python bridge (POST /run-robot).
    | When a portal_rpa_mstr row has a non-placeholder prm_host (anything other
    | than localhost/127.0.0.1/empty), the master host + port take precedence
    | so multiple robots on different hosts can be targeted. RPA_BRIDGE_PORT
    | is the fallback port when the master does not specify prm_port.
    |
    */
    'url' => env('RPA_URL', 'http://127.0.0.1:5000/run-robot'),
    'endpoint_path' => env('RPA_ENDPOINT_PATH', '/run-robot'),
    'bridge_port' => (int) env('RPA_BRIDGE_PORT', 5000),

    'queue' => env('RPA_QUEUE', 'rpa_jobs'),

    'connect_timeout' => (int) env('RPA_CONNECT_TIMEOUT', 5),
    'timeout' => (int) env('RPA_TIMEOUT', 60),

    'max_attempts' => (int) env('RPA_MAX_ATTEMPTS', 3),
    'backoff' => array_values(array_filter(
        array_map(
            'intval',
            explode(',', (string) env('RPA_BACKOFF', '10,60,300'))
        ),
        fn ($seconds) => $seconds >= 0
    )),

    // How long a job may stay in "running" before another worker may reclaim it.
    'stale_after' => (int) env('RPA_STALE_AFTER', 300),

    // Shared secret sent to the Python bridge in the X-RPA-Key request header.
    'bridge_key' => env('RPA_BRIDGE_KEY'),

    // When set, callbacks to the Laravel RPA endpoints must provide either
    // X-RPA-Key matching this value or a valid X-RPA-Timestamp + X-RPA-Signature.
    // Leave empty to keep the legacy unauthenticated callback behavior.
    'callback_key' => env('RPA_CALLBACK_KEY'),
    'callback_ttl' => (int) env('RPA_CALLBACK_TTL', 300),
];
