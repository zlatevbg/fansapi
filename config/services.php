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

    'fake_upstream' => [
        'enabled' => (bool) env('FAKE_UPSTREAM_ENABLED', false),
        'url' => env('FAKE_UPSTREAM_URL', 'http://app:8080/fake-upstream'),
    ],

    'onlyfans' => [
        'url' => env('ONLYFANS_URL', 'https://onlyfans.com'),
        // Public request-signing rules, maintained by the community. Cached for an hour.
        'rules_url' => env('ONLYFANS_RULES_URL', 'https://raw.githubusercontent.com/DATAHOARDERS/dynamic-rules/main/onlyfans.json'),
    ],

];
