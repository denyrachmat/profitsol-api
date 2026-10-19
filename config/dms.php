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

];
