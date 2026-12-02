<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Tedallal WhatsApp Gateway Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for the self-hosted multi-tenant WhatsApp microservice
    | powered by Baileys, running locally on port 8082.
    |
    */

    'driver' => env('WHATSAPP_DRIVER', 'qr'),

    'gateway_url' => env('WHATSAPP_GATEWAY_URL', 'http://127.0.0.1:8082'),

    'gateway_secret' => env('WHATSAPP_GATEWAY_SECRET')
        ?: (env('APP_ENV', 'production') !== 'production' ? 'tedallal_wa_dev_only_key' : null),

    'timeout' => (int) env('WHATSAPP_TIMEOUT', 15),

    'drivers' => [
        'qr' => [
            'gateway_url' => env('WHATSAPP_GATEWAY_URL', 'http://127.0.0.1:8082'),
            'timeout' => (int) env('WHATSAPP_TIMEOUT', 15),
        ],
        'cloud_api' => [
            'base_url' => env('WHATSAPP_CLOUD_API_BASE_URL', 'https://graph.facebook.com'),
            'version' => env('WHATSAPP_CLOUD_API_VERSION', 'v21.0'),
            'phone_number_id' => env('WHATSAPP_CLOUD_PHONE_NUMBER_ID'),
            'access_token' => env('WHATSAPP_CLOUD_ACCESS_TOKEN'),
            'timeout' => (int) env('WHATSAPP_CLOUD_TIMEOUT', 15),
        ],
    ],

    'queues' => [
        'transactional' => env('WHATSAPP_QUEUE_TRANSACTIONAL', 'wa-transactional'),
        'marketing' => env('WHATSAPP_QUEUE_MARKETING', 'wa-marketing'),
    ],

    'governance' => [
        'tenant_min_interval_seconds' => max(8, min(15, (int) env('WHATSAPP_TENANT_INTERVAL_SECONDS', 10))),
        'marketing_min_interval_seconds' => max(30, min(60, (int) env('WHATSAPP_MARKETING_INTERVAL_SECONDS', 45))),
        'jitter_min_seconds' => max(1, (int) env('WHATSAPP_JITTER_MIN_SECONDS', 3)),
        'jitter_max_seconds' => max(3, (int) env('WHATSAPP_JITTER_MAX_SECONDS', 12)),
        'presence_ms_per_char' => 45,
        'presence_min_ms' => 1200,
        'presence_max_ms' => 4000,
        'circuit_breaker_threshold' => max(1, (int) env('WHATSAPP_CIRCUIT_BREAKER_THRESHOLD', 3)),
        'circuit_breaker_ttl_minutes' => max(1, (int) env('WHATSAPP_CIRCUIT_BREAKER_TTL_MINUTES', 15)),
        'number_validation_cache_hours' => 168,
        'warmup_quotas' => [
            1 => 50,
            2 => 100,
            3 => 150,
            4 => 250,
            5 => 400,
            6 => 600,
            7 => 1000,
        ],
    ],

    'anti_ban' => [
        'min_delay_seconds' => (int) env('WHATSAPP_MIN_DELAY_SECONDS', 5),
        'max_delay_seconds' => (int) env('WHATSAPP_MAX_DELAY_SECONDS', 12),
        'simulate_typing' => (bool) env('WHATSAPP_SIMULATE_TYPING', true),
    ],

    'heartbeat' => [
        'enabled' => (bool) env('WHATSAPP_SYNC_HEARTBEAT_ENABLED', true),
        'interval_hours' => max(1, (int) env('WHATSAPP_SYNC_HEARTBEAT_HOURS', 12)),
    ],
];

