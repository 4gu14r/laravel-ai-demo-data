<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | AI provider
    |--------------------------------------------------------------------------
    |
    | Supported providers are "faker" and "gemini". Faker works without an
    | external API key. Each Laravel application must provide its own Gemini
    | API key; this package never ships a shared credential.
    |
    */
    'provider' => env('DEMO_DATA_AI_PROVIDER', 'faker'),

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('DEMO_DATA_GEMINI_MODEL', 'gemini-3.8-flash'),
        'base_url' => env('DEMO_DATA_GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => (int) env('DEMO_DATA_GEMINI_TIMEOUT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Generation defaults
    |--------------------------------------------------------------------------
    */
    'generation' => [
        'batch_size' => (int) env('DEMO_DATA_BATCH_SIZE', 10),
        'max_retries' => (int) env('DEMO_DATA_MAX_RETRIES', 2),
        'retry_delay_ms' => (int) env('DEMO_DATA_RETRY_DELAY_MS', 250),
        'max_retry_delay_ms' => (int) env('DEMO_DATA_MAX_RETRY_DELAY_MS', 2000),
        'cache' => env('DEMO_DATA_CACHE', true),
        'cache_store' => env('DEMO_DATA_CACHE_STORE'),
        'cache_prefix' => 'laravel-ai-demo-data',
    ],

    /*
    |--------------------------------------------------------------------------
    | Safety
    |--------------------------------------------------------------------------
    |
    | Generation and cleanup are restricted to local/testing by default.
    | Production execution requires a deliberate application-level opt-in
    | and an explicit command confirmation.
    |
    */
    'safety' => [
        'allowed_environments' => ['local', 'testing'],
        'allow_production' => (bool) env('DEMO_DATA_ALLOW_PRODUCTION', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Profiles
    |--------------------------------------------------------------------------
    */
    'profile' => env('DEMO_DATA_PROFILE', 'demo-data'),
];
