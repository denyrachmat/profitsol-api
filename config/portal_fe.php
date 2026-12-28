<?php

/*
|--------------------------------------------------------------------------
| Portal Frontend Runtime Settings
|--------------------------------------------------------------------------
|
| These values are served to the static portal frontend so that each
| deployment can be configured at runtime (installer + domain setup)
| instead of being baked into the JavaScript build.
|
| The API/API_DOWNLOAD/API_DMS base URLs are intentionally NOT here: the
| frontend must already know where the backend lives before it can fetch
| these settings. Those three stay in the frontend build/host config.
|
*/

return [

    /*
    | Every runtime key the frontend understands. Unknown keys sent by a
    | client are ignored, and missing keys fall back to the defaults below.
    */
    'keys' => [
        'APP_NAME',
        'APP_LOGO',
        'BASE_COLOR',
        'MS_CLIENTID',
        'MS_AUTHORITY',
        'GRAPH_API',
        'SHAREPOINT_URL',
        'SOCKET_URL',
        'INTRANET_URL',
        'VAPID_KEY',
        'MS_LOGIN_ENABLED',
        'GOOGLE_LOGIN_ENABLED',
        'GOOGLE_CLIENT_ID',
        'FP_ENABLED',
    ],

    /*
    | Default values, overridable per deployment through .env. Tenants that
    | leave them empty simply get empty frontend values.
    */
    'defaults' => [
        'APP_NAME' => env('FE_APP_NAME', env('APP_NAME', 'Enterprise Portal')),
        'APP_LOGO' => env('FE_APP_LOGO', ''),
        'BASE_COLOR' => env('FE_BASE_COLOR', '#027be3'),
        'MS_CLIENTID' => env('FE_MS_CLIENTID', ''),
        'MS_AUTHORITY' => env('FE_MS_AUTHORITY', ''),
        'GRAPH_API' => env('FE_GRAPH_API', 'https://graph.microsoft.com/v1.0/'),
        'SHAREPOINT_URL' => env('FE_SHAREPOINT_URL', 'https://graph.microsoft.com/v1.0/sites/root?select=id,drive'),
        'SOCKET_URL' => env('FE_SOCKET_URL', ''),
        'INTRANET_URL' => env('FE_INTRANET_URL', ''),
        'VAPID_KEY' => env('FE_VAPID_KEY', ''),
        'MS_LOGIN_ENABLED' => env('FE_MS_LOGIN_ENABLED', '0'),
        'GOOGLE_LOGIN_ENABLED' => env('FE_GOOGLE_LOGIN_ENABLED', '0'),
        'GOOGLE_CLIENT_ID' => env('FE_GOOGLE_CLIENT_ID', ''),
        'FP_ENABLED' => env('FE_FP_ENABLED', '0'),
    ],

];
