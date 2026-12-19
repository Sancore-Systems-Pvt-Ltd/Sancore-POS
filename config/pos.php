<?php

return [
    'backup_path' => env('POS_BACKUP_PATH', storage_path('app/backups')),

    // AES-256 password for backup archives (NFR-08). Required outside local/testing. Keep a copy away from the server:
    // without it no backup can be restored.
    'backup_password' => env('POS_BACKUP_PASSWORD', ''),

    // NFR-09: redirect HTTP to HTTPS, send HSTS, generate https:// URLs and mark session cookies Secure. On by default in
    // production. Behind a TLS-terminating proxy or load balancer, list it in TRUSTED_PROXIES (comma-separated, or *).
    'force_https' => (bool) env('POS_FORCE_HTTPS', env('APP_ENV') === 'production'),
    'hsts_max_age' => (int) env('POS_HSTS_MAX_AGE', 31536000),
    'trusted_proxies' => env('TRUSTED_PROXIES', ''),

    // Synthetic availability check at GET /health (NFR-06). Empty token = endpoint disabled.
    'health' => [
        'token' => env('POS_HEALTH_TOKEN', ''),
        'backup_max_age_hours' => (int) env('POS_HEALTH_BACKUP_MAX_AGE_HOURS', 26),
        'queue_max_wait_minutes' => (int) env('POS_HEALTH_QUEUE_MAX_WAIT_MINUTES', 15),
    ],
];
