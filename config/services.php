<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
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

    'doku' => [
        'client_id' => env('DOKU_CLIENT_ID'),
        'secret_key' => env('DOKU_SECRET_KEY'),
        'is_production' => (bool) env('DOKU_IS_PRODUCTION', false),
        'payment_due_minutes' => (int) env('DOKU_PAYMENT_DUE_MINUTES', 60),
    ],

    'mikrotik' => [
        'host' => env('MIKROTIK_HOST', '192.168.88.1'),
        'user' => env('MIKROTIK_USER', 'admin'),
        'pass' => env('MIKROTIK_PASS', ''),
        'port' => (int) env('MIKROTIK_PORT', 8728),
        'timeout' => (int) env('MIKROTIK_TIMEOUT', 3),
        'attempts' => (int) env('MIKROTIK_ATTEMPTS', 1),
    ],

    'whatsapp' => [
        'api_url' => env('WA_API_URL', 'http://127.0.0.1:3000'),
        'token' => env('WA_TOKEN'),
    ],

];
