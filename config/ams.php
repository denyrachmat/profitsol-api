<?php

return [
    // Approval workflow (amsm_id) used by the HS Code upload integration.
    'hscode_amsm_id' => (int) env('AMS_HSCODE_AMS_M_ID', 1),

    // Allowed integration sources for an approval workflow.
    'sources' => [
        'auto',
        'generic',
        'cms',
        'ticketing',
        'hs_upload',
        'external',
    ],
];
