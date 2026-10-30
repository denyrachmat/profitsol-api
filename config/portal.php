<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API rate limiting
    |--------------------------------------------------------------------------
    | Per-user requests per minute for the general API bucket. Read through
    | config() (not env() directly) so `php artisan config:cache` keeps working.
    */
    'api_rate_limit' => (int) env('API_RATE_LIMIT_PER_MINUTE', 240),

    // Thumbnails / streams / media viewer: one request per image or video.
    'dms_media_rate_limit' => (int) env('DMS_MEDIA_RATE_LIMIT', 1200),

];
