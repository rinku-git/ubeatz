<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Administrator bootstrap
    |--------------------------------------------------------------------------
    |
    | Credentials for the initial administrator account, created by the
    | database seeder. These values are read from the environment and must
    | never be hardcoded.
    |
    */

    'admin' => [
        'name' => env('ADMIN_NAME', 'Administrator'),
        'email' => env('ADMIN_EMAIL', 'admin@example.com'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Music library
    |--------------------------------------------------------------------------
    |
    | Root directory of the local music library that the catalog importer
    | scans. This is only required on the machine that runs the import.
    |
    */

    'library' => [
        'path' => env('MUSIC_LIBRARY_PATH'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Importer upload concurrency
    |--------------------------------------------------------------------------
    |
    | Number of songs whose files are uploaded to B2 in parallel during a sync
    | import. Higher values speed up the upload at the cost of more bandwidth
    | and open file handles.
    |
    */

    'import' => [
        'concurrency' => (int) env('IMPORT_CONCURRENCY', 8),
    ],

    /*
    |--------------------------------------------------------------------------
    | Downloads
    |--------------------------------------------------------------------------
    |
    | Lifetime (in minutes) of the signed temporary URLs returned by the API
    | for streaming and downloading. Files never pass through the server: the
    | URL points directly to Backblaze B2 and expires after this many minutes.
    |
    */

    'download' => [
        'ttl' => (int) env('DOWNLOAD_URL_TTL', 60),
    ],

];
