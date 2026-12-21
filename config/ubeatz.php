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

];
