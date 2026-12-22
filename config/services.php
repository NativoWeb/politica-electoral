<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have a
    | conventional file to locate the various service credentials.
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

    'n8n' => [
        'whatsapp_webhook' => env('N8N_WHATSAPP_WEBHOOK'),
        'birthday_token' => env('N8N_BIRTHDAY_TOKEN'),
        'whatsapp_analytics_token' => env('N8N_WHATSAPP_ANALYTICS_TOKEN'),
        // The only WhatsApp Business account whose daily analytics are accepted and shown.
        'whatsapp_waba_id' => env('N8N_WHATSAPP_WABA_ID') ?: '1774484810096337',
        // Recipients of one manual send ("select all that match" over a city is refused above it).
        'whatsapp_max_recipients' => (int) env('N8N_WHATSAPP_MAX_RECIPIENTS', 5000),
        // Birthday range query (admin/whatsapp/birthdays/range): longest range in days and rows returned (above it: truncated).
        'birthday_range_max_days' => (int) env('WHATSAPP_BIRTHDAY_RANGE_MAX_DAYS', 92),
        'birthday_range_limit' => (int) env('WHATSAPP_BIRTHDAY_RANGE_LIMIT', 5000),
    ],

];
