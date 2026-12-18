<?php

declare(strict_types=1);

return [
    'provider' => env('DEMO_DATA_AI_PROVIDER', 'faker'),

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('DEMO_DATA_GEMINI_MODEL', 'gemini-3.8-flash'),
        'base_url' => env('DEMO_DATA_GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => (int) env('DEMO_DATA_GEMINI_TIMEOUT', 60),
    ],

    'faker' => [
        'locale' => env('DEMO_DATA_FAKER_LOCALE', 'pt_BR'),
        'seed' => env('DEMO_DATA_FAKER_SEED'),
    ],

    'generation' => [
        'batch_size' => (int) env('DEMO_DATA_BATCH_SIZE', 10),
        'max_retries' => (int) env('DEMO_DATA_MAX_RETRIES', 2),
        'retry_delay_ms' => (int) env('DEMO_DATA_RETRY_DELAY_MS', 250),
        'max_retry_delay_ms' => (int) env('DEMO_DATA_MAX_RETRY_DELAY_MS', 2000),
        'cache' => env('DEMO_DATA_CACHE', true),
        'cache_store' => env('DEMO_DATA_CACHE_STORE', 'file'),
        'cache_ttl' => (int) env('DEMO_DATA_CACHE_TTL', 86400),
        'cache_prefix' => 'laravel-ai-demo-data',
    ],

    'safety' => [
        'allowed_environments' => ['local', 'testing'],
        'allow_production' => (bool) env('DEMO_DATA_ALLOW_PRODUCTION', false),
    ],

    'discovery' => [
        'model_path' => env('DEMO_DATA_MODEL_PATH', 'app/Models'),
        'model_namespace' => env('DEMO_DATA_MODEL_NAMESPACE', 'App\\Models'),
    ],

    'profile_path' => env('DEMO_DATA_PROFILE_PATH', 'config/demo-data-profile.php'),
];
