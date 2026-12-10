<?php

return [
    'enabled' => env('CRONITOR_ENABLED', true),
    'api_key' => env('CRONITOR_API_KEY'),
    'api_version' => env('CRONITOR_API_VERSION'),
    'environment' => env('CRONITOR_ENVIRONMENT'),
    'ingest_key' => env('CRONITOR_INGEST_KEY'),
    'ingest_url' => env('CRONITOR_INGEST_URL'),
    'release' => env('CRONITOR_RELEASE'),
    'capture_exceptions' => env('CRONITOR_CAPTURE_EXCEPTIONS', true),

    // Queue and scheduler monitoring pings and monitor sync. Null enables them only when the
    // cronitor/laravel package is installed; set true to opt in or false to opt out.
    'monitoring' => null,

    // Include PII fields (cookies, parsed request body, client IPs, user email) on captured error events.
    'send_default_pii' => env('CRONITOR_SEND_DEFAULT_PII', false),

    // Include reflected call arguments on stack frames when PHP records them. Only the name of a
    // parameter is checked for secrets: a value such as an e-mail address is sent as it is.
    'capture_frame_vars' => env('CRONITOR_CAPTURE_FRAME_VARS', false),

    // Maximum number of breadcrumbs retained per scope.
    'max_breadcrumbs' => (int) env('CRONITOR_MAX_BREADCRUMBS', 100),

    // Optional callable(array $event): ?array invoked before an error event is sent. Return null to drop.
    'before_send' => null,

    // Automatic breadcrumb collection toggles.
    'breadcrumbs' => [
        'sql' => true,
        'cache' => true,
        'logs' => true,
        'queue' => true,
        'commands' => true,
    ],

    // Applied to monitors created by `cronitor:sync`.
    'monitor_defaults' => [],

    // Ignore queue telemetry for matching raw names or resolved keys.
    'ignored_jobs' => [],

    // Ignore schedule sync + telemetry for matching task summaries or keys.
    'ignored_tasks' => [],
];
