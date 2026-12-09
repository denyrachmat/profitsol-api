<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Snappy PDF / Image Configuration
    |--------------------------------------------------------------------------
    |
    | This option contains settings for PDF generation.
    |
    | Enabled:
    |    
    |    Whether to load PDF / Image generation.
    |
    | Binary:
    |    
    |    The file path of the wkhtmltopdf / wkhtmltoimage executable.
    |
    | Timout:
    |    
    |    The amount of time to wait (in seconds) before PDF / Image generation is stopped.
    |    Setting this to false disables the timeout (unlimited processing time).
    |
    | Options:
    |
    |    The wkhtmltopdf command options. These are passed directly to wkhtmltopdf.
    |    See https://wkhtmltopdf.org/usage/wkhtmltopdf.txt for all options.
    |
    | Env:
    |
    |    The environment variables to set while running the wkhtmltopdf process.
    |
    */
    
    'pdf' => [
        'enabled' => true,
        // On Windows, Snappy does not quote the binary path, so a path with
        // spaces fails. Use the 8.3 short path (or install without spaces).
        'binary'  => trim(env('WKHTML_PDF_BINARY', 'C:\PROGRA~1\wkhtmltopdf\bin\wkhtmltopdf.exe'), '"\''),
        'timeout' => false,
        'options' => [],
        'env'     => [],
    ],
    
    'image' => [
        'enabled' => true,
        'binary'  => trim(env('WKHTML_IMG_BINARY', 'C:\PROGRA~1\wkhtmltopdf\bin\wkhtmltoimage.exe'), '"\''),
        'timeout' => false,
        'options' => [],
        'env'     => [],
    ],

];
