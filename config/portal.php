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

    /*
    |--------------------------------------------------------------------------
    | Category mapping enforcement
    |--------------------------------------------------------------------------
    | When disabled (default) the front page is public: the category mapping is
    | stored and editable but does not hide posts nor return 403. Set
    | CATEGORY_MAPPING_ENFORCE=true to restrict posts to the mapped users/roles.
    | Anonymous visitors are never restricted when enabled either — only
    | signed-in users are matched against the mapping.
    */
    'category_mapping_enforce' => filter_var(
        env('CATEGORY_MAPPING_ENFORCE', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    |--------------------------------------------------------------------------
    | Login session length (hours)
    |--------------------------------------------------------------------------
    | The Sanctum token issued at login expires after this many hours.
    | "Keep me signed in" on the login page uses the longer value.
    */
    'auth_token_hours' => (float) env('AUTH_TOKEN_TTL_HOURS', 6),

    'auth_remember_hours' => (float) env('AUTH_REMEMBER_TTL_HOURS', 24),

];
