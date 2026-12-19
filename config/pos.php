<?php

return [
    'backup_path' => env('POS_BACKUP_PATH', storage_path('app/backups')),

    // Synthetic availability check at GET /health (NFR-06). Empty token = endpoint disabled.
    'health' => [
        'token' => env('POS_HEALTH_TOKEN', ''),
        'backup_max_age_hours' => (int) env('POS_HEALTH_BACKUP_MAX_AGE_HOURS', 26),
        'queue_max_wait_minutes' => (int) env('POS_HEALTH_QUEUE_MAX_WAIT_MINUTES', 15),
    ],
];
