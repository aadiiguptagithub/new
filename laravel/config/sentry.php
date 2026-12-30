<?php

use App\Support\DevelopmentSentryEvent;

return [
    'dsn' => env('APP_ENV') === 'testing' ? env('ATELIER_SENTRY_DEV_DSN') : null,
    'environment' => 'development-fixtures',
    'default_integrations' => false,
    'send_default_pii' => false,
    'send_client_reports' => false,
    'enable_logs' => false,
    'enable_metrics' => false,
    'traces_sample_rate' => 0.0,
    'profiles_sample_rate' => 0.0,
    'before_send' => [DevelopmentSentryEvent::class, 'scrub'],
    'breadcrumbs' => [
        'logs' => false,
        'cache' => false,
        'livewire' => false,
        'sql_queries' => false,
        'sql_bindings' => false,
        'queue_info' => false,
        'command_info' => false,
        'http_client_requests' => false,
        'notifications' => false,
    ],
    'crons' => ['monitor_scheduled_tasks' => false],
    'tracing' => ['default_integrations' => false],
];
