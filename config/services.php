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

        /*
        |--------------------------------------------------------------------------
        | Legacy market resolution settings
        |--------------------------------------------------------------------------
        |
        | Keep these settings until the existing resolution jobs
        | are fully migrated to GeminiBackgroundCoordinator.
        |
        */

        'resolution_poll_interval' => (int) env(
            'GEMINI_RESOLUTION_POLL_INTERVAL',
            60
        ),

        'resolution_max_wait_seconds' => (int) env(
            'GEMINI_RESOLUTION_MAX_WAIT_SECONDS',
            7200
        ),

        /*
        |--------------------------------------------------------------------------
        | Background interactions
        |--------------------------------------------------------------------------
        */

        'background' => [
            'poll_interval' => (int) env(
                'GEMINI_BACKGROUND_POLL_INTERVAL',
                60
            ),

            'max_wait_seconds' => (int) env(
                'GEMINI_BACKGROUND_MAX_WAIT_SECONDS',
                7200
            ),

            'extended_poll_interval' => (int) env(
                'GEMINI_BACKGROUND_EXTENDED_POLL_INTERVAL',
                300
            ),

            'network_retries' => (int) env(
                'GEMINI_BACKGROUND_NETWORK_RETRIES',
                3
            ),

            'reservation_timeout' => (int) env(
                'GEMINI_BACKGROUND_RESERVATION_TIMEOUT',
                300
            ),
        ],

        /*
        |--------------------------------------------------------------------------
        | Global background concurrency limits
        |--------------------------------------------------------------------------
        */

        'concurrency' => [
            'total' => (int) env(
                'GEMINI_CONCURRENCY_TOTAL',
                10
            ),

            'extraction' => (int) env(
                'GEMINI_CONCURRENCY_EXTRACTION',
                1
            ),

            'deduplication' => (int) env(
                'GEMINI_CONCURRENCY_DEDUPLICATION',
                1
            ),

            'generation' => (int) env(
                'GEMINI_CONCURRENCY_GENERATION',
                5
            ),

            'resolution' => (int) env(
                'GEMINI_CONCURRENCY_RESOLUTION',
                3
            ),
        ],

        /*
        |--------------------------------------------------------------------------
        | Adaptive load control
        |--------------------------------------------------------------------------
        */

        'load_control' => [
            'pause_seconds' => (int) env(
                'GEMINI_LOAD_CONTROL_PAUSE_SECONDS',
                60
            ),

            'recovery_success_threshold' => (int) env(
                'GEMINI_LOAD_CONTROL_RECOVERY_SUCCESS_THRESHOLD',
                10
            ),

            'recovery_interval_seconds' => (int) env(
                'GEMINI_LOAD_CONTROL_RECOVERY_INTERVAL_SECONDS',
                60
            ),
        ],

        /*
        |--------------------------------------------------------------------------
        | Event processing batches
        |--------------------------------------------------------------------------
        */

        'batches' => [
            'extraction' => (int) env(
                'GEMINI_EXTRACTION_BATCH_SIZE',
                10
            ),

            'deduplication' => (int) env(
                'GEMINI_DEDUPLICATION_BATCH_SIZE',
                1
            ),
        ],
    ],

    'wrangle' => [
        'url' => env('WRANGLE_API_URL'),

        'import_secret' => env('CONTENT_IMPORT_SECRET'),

        'instance_id' => env('WRANGLE_INSTANCE_ID', 0),

        'resolution_callback_url' => env(
            'WRANGLE_RESOLUTION_CALLBACK_URL'
        ),

        'resolution_callback_max_attempts' => (int) env(
            'WRANGLE_RESOLUTION_CALLBACK_MAX_ATTEMPTS',
            10
        ),
    ],

];
