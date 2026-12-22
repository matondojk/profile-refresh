<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'onlyfans' => [
        'fetcher' => env('ONLYFANS_FETCHER', 'simulated'),
        'cookie' => env('ONLYFANS_COOKIE'),
        'user_agent' => env('ONLYFANS_USER_AGENT', 'Mozilla/5.0'),
        'x_bc' => env('ONLYFANS_X_BC'),
        'app_token' => env('ONLYFANS_APP_TOKEN'),
        'sign' => env('ONLYFANS_SIGN'),
        'time' => env('ONLYFANS_TIME'),
        'user_id' => env('ONLYFANS_USER_ID'),
        'noisy_fail_count' => (int) env('SIMULATED_NOISY_FAIL_COUNT', 15),
    ],

];
