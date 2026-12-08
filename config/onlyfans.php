<?php

return [

    'base_url' => env('ONLYFANS_BASE_URL', 'https://onlyfans.com'),

    'connect_timeout' => 3,
    'timeout' => 10,

    'user_agent' => env(
        'ONLYFANS_USER_AGENT',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36',
    ),

    'retry' => [
        // Upstream calls one job may make before it gives up.
        'max_calls' => 5,
        'max_calls_timeout' => 3,

        // First delay in seconds. Doubles each time, is randomized, and never exceeds the cap.
        'temporary_base' => (int) env('ONLYFANS_TEMPORARY_BASE', 10),
        'timeout_base' => (int) env('ONLYFANS_TIMEOUT_BASE', 60),
        'rate_limit_base' => (int) env('ONLYFANS_RATE_LIMIT_BASE', 30),
        'cap' => 900,
    ],

    // With 4 workers, one account can never use more than half of them.
    'max_concurrent_per_account' => 2,

    /*
    | Values the public web client uses to sign its requests. They belong to a
    | site build (seen in build 202612081710) and can change without notice.
    | When they do, every request fails with HTTP 400 and they must be
    | updated. See docs/signing.md.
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
