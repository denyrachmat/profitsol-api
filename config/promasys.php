<?php

return [
    'portal_app_code' => env('PROMASYS_PORTAL_APP_CODE'),

    'allow_header_auth' => filter_var(
        env('PROMASYS_ALLOW_HEADER_AUTH', false),
        FILTER_VALIDATE_BOOL
    ),

    'portal_role_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('PROMASYS_PORTAL_ROLE_IDS', ''))
    ))),
];
