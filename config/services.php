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

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        'signature_key' => env('MIDTRANS_SIGNATURE_KEY'),
        'is_production' => env('MIDTRANS_IS_PRODUCTION', false),
    ],

    'topup' => [
        'provider' => env('TOPUP_PROVIDER', 'mock'),
        'mock_mode' => env('TOPUP_MOCK_MODE', 'always_success'),
    ],

    'iak' => [
        'enabled' => filter_var(env('IAK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'is_production' => filter_var(env('IAK_IS_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN),
        'base_url' => env('IAK_BASE_URL', 'https://prepaid.iak.dev'),
        'username' => env('IAK_USERNAME'),
        'api_key' => env('IAK_API_KEY'),
        'connect_timeout' => (int) env('IAK_CONNECT_TIMEOUT', 10),
        'timeout' => (int) env('IAK_TIMEOUT', 30),
        'callback' => [
            'enabled' => filter_var(env('IAK_CALLBACK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'allowed_ips' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('IAK_CALLBACK_ALLOWED_IPS', '13.250.70.112'))
            ))),
        ],
    ],

];
