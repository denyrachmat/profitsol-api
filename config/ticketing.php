<?php

return [
    'allow_header_auth' => filter_var(
        env('TICKETING_ALLOW_HEADER_AUTH', true),
        FILTER_VALIDATE_BOOL
    ),

    'statuses' => [
        'new',
        'waiting_approval',
        'open',
        'pending',
        'resolved',
        'closed',
        'reopened',
        'rejected',
        'cancelled',
    ],

    'status_transitions' => [
        'new' => ['open', 'pending', 'resolved', 'closed', 'cancelled'],
        'waiting_approval' => ['open', 'rejected', 'cancelled'],
        'open' => ['pending', 'resolved', 'closed', 'cancelled'],
        'pending' => ['open', 'resolved', 'closed', 'cancelled'],
        'resolved' => ['open', 'reopened', 'closed'],
        'closed' => ['reopened'],
        'reopened' => ['open', 'pending', 'resolved', 'closed', 'cancelled'],
        'rejected' => ['reopened', 'cancelled'],
        'cancelled' => [],
    ],

    'priorities' => ['low', 'medium', 'high', 'critical'],

    'categories' => ['incident', 'request', 'bug', 'access', 'other'],

    'admin_usernames' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TICKETING_ADMIN_USERNAMES', ''))
    ))),

    'callback_key' => env('TICKETING_CALLBACK_KEY', ''),

    // Promasys is the source of truth for work status once a ticket is linked
    // to a card. Map the card's stage type to the ticket status.
    'promasys_status_map' => [
        'backlog' => 'open',
        'todo' => 'open',
        'doing' => 'pending',
        'done' => 'resolved',
    ],

    // Ticket fields owned by Promasys; read-only in ticketing when linked.
    'promasys_locked_fields' => [
        'status',
        'assignee',
        'priority',
        'resolution_due_at',
    ],

    'ams' => [
        'url' => env('TICKETING_AMS_URL', env('APP_URL', '') . '/api/ams/external/initialize'),
        'api_key' => env('TICKETING_AMS_API_KEY', ''),
        'callback_url' => env('TICKETING_CALLBACK_URL', env('APP_URL', '') . '/api/ticketing/approval-callback'),
    ],
];
