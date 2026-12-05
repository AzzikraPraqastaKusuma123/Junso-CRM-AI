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

    'junso_web' => [
        'base_url' => env('JUNSO_WEB_BASE_URL', 'http://127.0.0.1:8000'),
        'secret' => env('JUNSO_BRIDGE_SECRET', ''),
        'timeout' => (int) env('JUNSO_WEB_TIMEOUT', 10),
    ],

    'shopee' => [
        'partner_id' => env('SHOPEE_PARTNER_ID'),
        'partner_key' => env('SHOPEE_PARTNER_KEY'),
        'env' => env('SHOPEE_ENV', 'sandbox'),
        'sandbox_url' => 'https://partner.test-stable.shopeemobile.com',
        'production_url' => 'https://partner.shopeemobile.com',
    ],

    'tiktok' => [
        'app_key' => env('TIKTOK_APP_KEY'),
        'app_secret' => env('TIKTOK_APP_SECRET'),
        'env' => env('TIKTOK_ENV', 'sandbox'),
        'service_id' => env('TIKTOK_SERVICE_ID'),
        'sandbox_url' => 'https://open-api-sandbox.tiktokglobalshop.com',
        'production_url' => 'https://open-api.tiktokglobalshop.com',
    ],

    'ai' => [
        'provider' => env('AI_PROVIDER', 'local'),
        'api_key' => env('AI_API_KEY'),
        'model' => env('AI_MODEL', 'gemini-2.5-flash'),
    ],

];
