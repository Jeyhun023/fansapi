<?php

return [

    'base_url' => env('ONLYFANS_BASE_URL', 'https://onlyfans.com'),

    'connect_timeout' => 3,
    'timeout' => 10,

    'user_agent' => env(
        'ONLYFANS_USER_AGENT',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36',
    ),

    /*
    | Values the public web client uses to sign its requests. They belong to a
    | site build (seen in build 202612081710) and can change without notice.
    | When they do, every request fails with HTTP 400 and they must be updated.
    */
    'signing' => [
        'app_token' => '33d57ade8c02dbc5a333db99ff9ae26a',
        'static_key' => 'owtIu0eCDabKF89fcjIuclTX8LpJJkKC',
        'prefix' => '69351',
        'suffix' => '6b183a22',
        'checksum_constant' => -122,
        'checksum_positions' => [
            32, 24, 1, 29, 0, 2, 32, 1, 11, 35, 6, 28, 21, 13, 6, 16,
            0, 8, 31, 37, 28, 20, 5, 11, 27, 21, 34, 18, 16, 5, 30, 4,
        ],
    ],

];
