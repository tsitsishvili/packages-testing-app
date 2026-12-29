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

    /*
    |--------------------------------------------------------------------------
    | Order events
    |--------------------------------------------------------------------------
    |
    | Outbound order notifications sent to API consumers. `webhook_url` receives
    | the `order.shipped` webhook; leave it empty to send none. `callback_hosts`
    | is the comma-separated allow-list of hosts an order's `callback_url` may
    | point at. It is empty by default, which rejects every callback URL, so the
    | server never requests a caller-supplied address the operator did not allow.
    |
    */

    'order_events' => [
        'webhook_url' => env('ORDER_WEBHOOK_URL'),
        'callback_hosts' => array_values(array_filter(
            array_map(trim(...), explode(',', (string) env('ORDER_CALLBACK_HOSTS', ''))),
        )),
    ],

];
