<?php

return [

    /*
    |--------------------------------------------------------------------------
    | DMS drive-letter mapping
    |--------------------------------------------------------------------------
    |
    | DMS database rows may store Windows mapped-drive paths such as
    | "P:/(BIZ) YEID". Mapped drives are per-user and are not visible to the
    | web service account, so translate the drive letter to the UNC path
    | before touching the filesystem.
    |
    */

    'drive_map' => array_filter([
        'P:' => env('DMS_P_DRIVE_ROOT', '//192.168.100.7/la_ems2'),
    ]),

];
