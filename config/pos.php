<?php

return [
    'backup_path' => env('POS_BACKUP_PATH', storage_path('app/backups')),

    // AES-256 password for backup archives (NFR-08). Required outside local/testing. Keep a copy away from the server:
    // without it no backup can be restored.
    'backup_password' => env('POS_BACKUP_PASSWORD', ''),

    // Daily archives kept by pos:backup-daily (NFR-08: at least 30 daily restore points, so lower values are raised to 30).
    'backup_retention_days' => max(30, (int) env('POS_BACKUP_RETENTION_DAYS', 30)),

    // NFR-09: redirect HTTP to HTTPS, send HSTS, generate https:// URLs and mark session cookies Secure. On by default in
    // production. Behind a TLS-terminating proxy or load balancer, list it in TRUSTED_PROXIES (comma-separated, or *).
    'force_https' => (bool) env('POS_FORCE_HTTPS', env('APP_ENV') === 'production'),
    'hsts_max_age' => (int) env('POS_HSTS_MAX_AGE', 31536000),
    'trusted_proxies' => env('TRUSTED_PROXIES', ''),

    // NFR-18: business rules that mean a posting clashed with other activity or with ledger integrity, rather than a
    // data-entry mistake. A write request rejected by one of these is recorded in posting_conflicts and shown to
    // administrators until resolved (database deadlocks and lock timeouts are recorded as well).
    'posting_conflicts' => [
        'idempotency' => ['pos_request_conflict'],
        'stock' => ['insufficient_stock', 'serial_unavailable', 'receipt_stock_unavailable', 'receipt_serial_unavailable',
            'supplier_return_stock_unavailable'],
        'costing' => ['insufficient_cost_layers', 'return_cost_layer_missing', 'receipt_cost_consumed'],
        'period' => ['closed_period_posting', 'later_period_closed'],
    ],

    // Synthetic availability check at GET /health (NFR-06). Empty token = endpoint disabled.
    'health' => [
        'token' => env('POS_HEALTH_TOKEN', ''),
        'backup_max_age_hours' => (int) env('POS_HEALTH_BACKUP_MAX_AGE_HOURS', 26),
        'queue_max_wait_minutes' => (int) env('POS_HEALTH_QUEUE_MAX_WAIT_MINUTES', 15),
        // Unresolved posting conflicts older than this turn the health check to "degraded".
        'conflict_max_age_hours' => (int) env('POS_HEALTH_CONFLICT_MAX_AGE_HOURS', 24),
    ],
];
