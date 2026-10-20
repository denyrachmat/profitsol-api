<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Video rendition (transcoding) binaries
    |--------------------------------------------------------------------------
    |
    | Absolute paths (or PATH command names) to the ffmpeg/ffprobe executables
    | used to lazily generate lower-quality renditions for DMS videos. On
    | Windows set e.g. FFMPEG_PATH=C:\ffmpeg\bin\ffmpeg.exe
    |
    */

    'ffmpeg' => env('FFMPEG_PATH', 'ffmpeg'),

    'ffprobe' => env('FFPROBE_PATH', 'ffprobe'),

    /*
    |--------------------------------------------------------------------------
    | Dedicated queue for video renditions
    |--------------------------------------------------------------------------
    |
    | Transcoding is long-running (minutes), so it gets its own queue and its
    | own worker instead of blocking the default queue (notifications, etc.).
    |
    */

    'rendition_queue' => env('DMS_RENDITION_QUEUE', 'renditions'),

    /*
    |--------------------------------------------------------------------------
    | Dedicated queue for image thumbnails
    |--------------------------------------------------------------------------
    |
    | Thumbnail conversion is short but bursty (a whole uploaded folder at
    | once), so it gets its own queue/worker instead of sharing the default
    | queue with notifications or the long-running rendition jobs.
    |
    */

    'thumbnail_queue' => env('DMS_THUMBNAIL_QUEUE', 'thumbnails'),

];
