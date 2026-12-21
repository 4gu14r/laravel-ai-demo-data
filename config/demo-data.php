<?php

declare(strict_types=1);

return [
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('DEMO_DATA_GEMINI_MODEL', 'gemini-3.8-flash'),
        'base_url' => env('DEMO_DATA_GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => (int) env('DEMO_DATA_GEMINI_TIMEOUT', 60),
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
        // Static source discovery is always enabled for profile understanding.
        // This flag controls only whether verified application operations are
        // planned and invoked instead of using the default Factory-first path.
        'domain_workflows' => (bool) env('DEMO_DATA_DOMAIN_WORKFLOWS', false),
        'aggregate_min_items' => (int) env('DEMO_DATA_AGGREGATE_MIN_ITEMS', 1),
        'aggregate_max_items' => (int) env('DEMO_DATA_AGGREGATE_MAX_ITEMS', 5),
        'aggregate_balance_retries' => (int) env('DEMO_DATA_AGGREGATE_BALANCE_RETRIES', 1),
        'aggregate_reference_retries' => (int) env('DEMO_DATA_AGGREGATE_REFERENCE_RETRIES', 2),
        'aggregate_price_sanity_ratio' => (float) env('DEMO_DATA_AGGREGATE_PRICE_SANITY_RATIO', 10),
    ],

    'context' => [
        // Only bounded, selected Markdown documentation is used for domain context.
        'max_documents' => (int) env('DEMO_DATA_CONTEXT_MAX_DOCUMENTS', 8),
        'max_file_chars' => (int) env('DEMO_DATA_CONTEXT_MAX_FILE_CHARS', 10000),
        'max_total_chars' => (int) env('DEMO_DATA_CONTEXT_MAX_TOTAL_CHARS', 24000),
    ],

    'seeding' => [
        'enabled' => (bool) env('DEMO_DATA_SEEDING_ENABLED', false),
    ],

    'safety' => [
        'allowed_environments' => ['local', 'testing'],
        'allow_production' => (bool) env('DEMO_DATA_ALLOW_PRODUCTION', false),
        'max_snapshot_rows' => (int) env('DEMO_DATA_MAX_SNAPSHOT_ROWS', 5000),
    ],

    'discovery' => [
        'model_path' => env('DEMO_DATA_MODEL_PATH', 'app/Models'),
        'model_namespace' => env('DEMO_DATA_MODEL_NAMESPACE', 'App\\Models'),
    ],

    'analysis' => [
        // Configuration analysis uses smaller, independently retried requests.
        'model_batch_size' => (int) env('DEMO_DATA_ANALYSIS_MODEL_BATCH_SIZE', 4),
        'max_retries' => (int) env('DEMO_DATA_ANALYSIS_MAX_RETRIES', 1),
        'max_evidence_methods' => (int) env('DEMO_DATA_MAX_EVIDENCE_METHODS', 32),
        'max_method_chars' => (int) env('DEMO_DATA_MAX_METHOD_CHARS', 2400),
        'max_total_chars' => (int) env('DEMO_DATA_MAX_TOTAL_EVIDENCE_CHARS', 36000),
    ],

    'profile_path' => env('DEMO_DATA_PROFILE_PATH', 'config/demo-data-profile.php'),
];
