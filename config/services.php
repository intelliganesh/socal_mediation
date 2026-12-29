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

    'converge' => [
        'enabled' => env('CONVERGE_ENABLED', false),
        'payment_sync_enabled' => env('CONVERGE_PAYMENT_SYNC_ENABLED', false),
        'payment_sync_lookback_days' => env('CONVERGE_PAYMENT_SYNC_LOOKBACK_DAYS', 30),
        'payment_sync_batch_size' => env('CONVERGE_PAYMENT_SYNC_BATCH_SIZE', 50),
        'payment_sync_interval_minutes' => env('CONVERGE_PAYMENT_SYNC_INTERVAL_MINUTES', 15),
        'http_timeout_seconds' => env('CONVERGE_HTTP_TIMEOUT_SECONDS', 90),
        'mode' => env('CONVERGE_MODE', 'sandbox'),
        'sandbox_base_url' => env('CONVERGE_SANDBOX_BASE_URL', 'https://api.demo.convergepay.com'),
        'production_base_url' => env('CONVERGE_PRODUCTION_BASE_URL', 'https://api.convergepay.com'),
        'account_id' => env('CONVERGE_ACCOUNT_ID'),
        'user_id' => env('CONVERGE_USER_ID'),
        'pin' => env('CONVERGE_PIN'),
        'xml_account_id' => env('CONVERGE_XML_ACCOUNT_ID', env('CONVERGE_ACCOUNT_ID')),
        'xml_user_id' => env('CONVERGE_XML_USER_ID', env('CONVERGE_USER_ID')),
        'xml_pin' => env('CONVERGE_XML_PIN', env('CONVERGE_PIN')),
        'return_url' => env('CONVERGE_RETURN_URL'),
    ],

    'payment_simulation' => [
        'enabled' => env('PAYMENT_SIMULATION_ENABLED', false),
        'key' => env('PAYMENT_SIMULATION_KEY'),
    ],

    'zoom' => [
        'enabled' => env('ZOOM_MEETINGS_ENABLED', false),
        'account_id' => env('ZOOM_ACCOUNT_ID'),
        'client_id' => env('ZOOM_CLIENT_ID'),
        'client_secret' => env('ZOOM_CLIENT_SECRET'),
        'oauth_base_url' => env('ZOOM_OAUTH_BASE_URL', 'https://zoom.us'),
        'base_url' => env('ZOOM_BASE_URL', 'https://api.zoom.us/v2'),
        'join_base_url' => env('ZOOM_JOIN_BASE_URL', 'https://zoom.us'),
    ],

    'outlook' => [
        'enabled' => env('OUTLOOK_SYNC_ENABLED', false),
        'sync_interval_minutes' => env('OUTLOOK_SYNC_INTERVAL_MINUTES', 15),
        'show_offline_events' => env('OUTLOOK_SHOW_OFFLINE_EVENTS', false),
        // Unique name for this environment, so a sync never deletes events another environment created.
        'sync_owner' => env('OUTLOOK_SYNC_OWNER'),
        'live_connect_timeout_seconds' => env('OUTLOOK_LIVE_CONNECT_TIMEOUT_SECONDS', 2),
        'live_timeout_seconds' => env('OUTLOOK_LIVE_TIMEOUT_SECONDS', 5),
        'sync_connect_timeout_seconds' => env('OUTLOOK_SYNC_CONNECT_TIMEOUT_SECONDS', 10),
        'sync_timeout_seconds' => env('OUTLOOK_SYNC_TIMEOUT_SECONDS', 120),
        'tenant_id' => env('OUTLOOK_TENANT_ID'),
        'client_id' => env('OUTLOOK_CLIENT_ID'),
        'client_secret' => env('OUTLOOK_CLIENT_SECRET'),
        'login_base_url' => env('OUTLOOK_LOGIN_BASE_URL', 'https://login.microsoftonline.com'),
        'mailbox_id' => env('OUTLOOK_MAILBOX_ID'),
        'user_id' => env('OUTLOOK_USER_ID'),
        'calendar_id' => env('OUTLOOK_CALENDAR_ID'),
        'base_url' => env('OUTLOOK_BASE_URL', 'https://graph.microsoft.com/v1.0'),
    ],

];
