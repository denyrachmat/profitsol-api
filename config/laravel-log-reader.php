<?php

return [
    'api_route_path' => 'api/log-reader',
    'view_route_path' => 'log-reader',
    'admin_panel_path' => 'admin',
    'middleware' => [
        \App\Http\Middleware\ProtectLogReader::class,
    ],
    'auth' => [
        'username' => env('LOG_READER_USERNAME'),
        'password' => env('LOG_READER_PASSWORD'),
    ],
];
