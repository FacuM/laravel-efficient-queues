<?php

return array(
    'replace_queue_work' => (bool) env('EFFICIENT_QUEUES_REPLACE_WORK', false),

    'workers' => (int) env('EFFICIENT_QUEUES_WORKERS', 1),

    'pools' => array(
        'resolver' => null,
        'refresh_seconds' => 5,
    ),

    'fork_safety' => array(
        'strict' => (bool) env('EFFICIENT_QUEUES_STRICT_FORK_SAFETY', true),
        'allowed_socket_targets' => array(),
        'sanitizers' => array(),
        'maximum_parent_private_delta_mb' => 64,
    ),

    'preload' => array(
        'classes' => array(),
        'files' => array(),
        'preloaders' => array(),
    ),

    'process' => array(
        'shutdown_grace_seconds' => 90,
        'observer_restart_delay_seconds' => 1,
        'connection_failure_backoff_seconds' => 1,
        'connection_failure_backoff_max_seconds' => 30,
        'connection_failure_reset_seconds' => 30,
        'memory_sample_interval_seconds' => 2,
        'event_max_bytes' => 16384,
    ),

    'telemetry' => array(
        'enabled' => (bool) env('EFFICIENT_QUEUES_TELEMETRY', true),
        'load_migrations' => true,
        'driver' => env('EFFICIENT_QUEUES_TELEMETRY_DRIVER', 'auto'),
        'connection' => env('EFFICIENT_QUEUES_TELEMETRY_CONNECTION'),
        'retention_days' => 7,
        'flush_interval_milliseconds' => 250,
        'batch_size' => 100,
        'exception_message_limit' => 2048,
        'redactor' => null,
        'table_prefix' => 'efficient_queue_',
    ),

    'dashboard' => array(
        'enabled' => (bool) env('EFFICIENT_QUEUES_DASHBOARD', true),
        'path' => env('EFFICIENT_QUEUES_PATH', 'efficient-queues'),
        'middleware' => array('web'),
        'poll_milliseconds' => 2000,
    ),
);
