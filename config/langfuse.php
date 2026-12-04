<?php

declare(strict_types=1);

return [
    'public_key' => env('LANGFUSE_PUBLIC_KEY', ''),
    'secret_key' => env('LANGFUSE_SECRET_KEY', ''),
    'base_url' => env('LANGFUSE_BASE_URL', 'https://cloud.langfuse.com'),
    'enabled' => env('LANGFUSE_ENABLED', true),
    'flush_at' => env('LANGFUSE_FLUSH_AT', 10),
    'request_timeout' => env('LANGFUSE_REQUEST_TIMEOUT', 15),
    'prompt_cache_ttl' => env('LANGFUSE_PROMPT_CACHE_TTL', 60),
    'prism_enabled' => env('LANGFUSE_PRISM_ENABLED', false),
    'laravel_ai_enabled' => env('LANGFUSE_LARAVEL_AI_ENABLED', false),
    'neuron_ai_enabled' => env('LANGFUSE_NEURON_AI_ENABLED', false),
    'queue' => env('LANGFUSE_QUEUE', null),
    'environment' => env('LANGFUSE_TRACING_ENVIRONMENT', null),
    'user_tracing' => env('LANGFUSE_USER_TRACING', true),
    'session_tracing' => env('LANGFUSE_SESSION_TRACING', true),
    'service_name' => env('LANGFUSE_SERVICE_NAME', env('APP_NAME', 'laravel')),
    'compression' => env('LANGFUSE_COMPRESSION', false),
    'release' => env('LANGFUSE_RELEASE', null),
    'queue_max_payload_bytes' => env('LANGFUSE_QUEUE_MAX_PAYLOAD_BYTES', 900 * 1024),
    'tracing' => [
        'sample_rate' => env('LANGFUSE_SAMPLE_RATE', 1.0),
        'max_request_bytes' => env('LANGFUSE_OTLP_MAX_REQUEST_BYTES', 4 * 1024 * 1024),
        'export_scope_prefixes' => env('LANGFUSE_EXPORT_SCOPE_PREFIXES', ''),
    ],

    // Further Langfuse projects, keyed by name. The keys above are the `default`
    // project. Each entry needs public_key, secret_key and base_url: base_url is
    // required and never taken from the top level. Every other setting is shared.
    'projects' => [
        // 'team-eu' => [
        //     'public_key' => env('LANGFUSE_TEAM_EU_PUBLIC_KEY', ''),
        //     'secret_key' => env('LANGFUSE_TEAM_EU_SECRET_KEY', ''),
        //     'base_url' => env('LANGFUSE_TEAM_EU_BASE_URL', 'https://cloud.langfuse.com'),
        // ],
    ],
];
