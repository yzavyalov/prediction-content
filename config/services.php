<?php

return [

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

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),

        'base_url' => env(
            'GEMINI_BASE_URL',
            'https://generativelanguage.googleapis.com/v1beta'
        ),

        'models' => [
            'discovery' => env(
                'GEMINI_MODEL_DISCOVERY',
                'gemini-3.8-flash'
            ),

            'extraction' => env(
                'GEMINI_MODEL_EXTRACTION',
                'gemini-3.8-flash'
            ),

            'deduplication' => env(
                'GEMINI_MODEL_DEDUPLICATION',
                'gemini-3.8-flash'
            ),

            'marketability' => env(
                'GEMINI_MODEL_MARKETABILITY',
                'gemini-3.8-flash'
            ),

            'generation' => env(
                'GEMINI_MODEL_GENERATION',
                'gemini-3.8-flash'
            ),

            'validation' => env(
                'GEMINI_MODEL_VALIDATION',
                'gemini-3.8-flash'
            ),

            'translation' => env(
                'GEMINI_MODEL_TRANSLATION',
                'gemini-3.5-flash-lite'
            ),

            'resolution' => env(
                'GEMINI_MODEL_RESOLUTION',
                'gemini-3.8-flash'
            ),
        ],

        'resolution_poll_interval' => (int) env(
            'GEMINI_RESOLUTION_POLL_INTERVAL',
            60
        ),

        'resolution_max_wait_seconds' => (int) env(
            'GEMINI_RESOLUTION_MAX_WAIT_SECONDS',
            7200
        ),
    ],

    'wrangle' => [
        'url' => env('WRANGLE_API_URL'),

        'import_secret' => env('CONTENT_IMPORT_SECRET'),

        'resolution_callback_url' => env(
            'WRANGLE_RESOLUTION_CALLBACK_URL'
        ),

        'resolution_callback_max_attempts' => (int) env(
            'WRANGLE_RESOLUTION_CALLBACK_MAX_ATTEMPTS',
            10
        ),
    ],

];
