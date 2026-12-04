<?php

return [

    /*
    |--------------------------------------------------------------------------
    | CMS approval callback key
    |--------------------------------------------------------------------------
    |
    | Shared secret used by AMS when calling /api/cms/updateApprovalStatus.
    | When empty, a value derived from APP_KEY is used so same-app deployments
    | work without extra configuration. Set CMS_APPROVAL_CALLBACK_KEY when the
    | AMS side is a separate deployment.
    |
    */

    'approval_callback_key' => env('CMS_APPROVAL_CALLBACK_KEY', ''),

];
