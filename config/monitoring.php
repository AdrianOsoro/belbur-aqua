<?php

// Knowing when something breaks (App\Support\SystemHealth, the System health page and staff alert texts).
return [
    // Whether the queue worker and scheduler must be running, so that silence from them is a problem.
    // On by default in production only: on a development machine they are often not started.
    'expected' => (bool) env('MONITORING_EXPECTED', env('APP_ENV') === 'production'),

    // Minutes without a sign of life before the queue worker or scheduler is reported as stopped.
    'heartbeat_minutes' => (int) env('MONITORING_HEARTBEAT_MINUTES', 15),

    // /up (the outside uptime check) fails when less than this share of the server's disk is free.
    'min_free_disk_percent' => (float) env('MONITORING_MIN_FREE_DISK_PERCENT', 10),

    // Staff phones that get a text when something needs attention (Settings → Text messages).
    'alert_phones' => (string) env('MONITORING_ALERT_PHONES', ''),
    // Staff phones texted a short summary of the Today list every morning (admin:digest). Empty: no summary.
    'digest_phones' => (string) env('MONITORING_DIGEST_PHONES', ''),
];
