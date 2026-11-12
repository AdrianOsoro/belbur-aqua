<?php

// Database backups are made outside the app (deploy/backup/, see DEPLOYMENT.md §8), so they keep working
// when the app does not. After each run the backup tool reports to https://<site>/backups/report/<token>,
// and the dashboard warns when a backup or restore check is missing or failed.
return [
    // Secret in the report URL, at least 32 characters. Empty = the report endpoint is off.
    'report_token' => env('BACKUP_REPORT_TOKEN'),

    // Warn on the dashboard when backups are not reporting. On by default in production only, so a
    // development machine without backups is not nagged.
    'expected' => (bool) env('BACKUP_EXPECTED', env('APP_ENV') === 'production'),

    // A nightly backup is overdue after this many hours (one missed night plus a margin).
    'max_age_hours' => (int) env('BACKUP_MAX_AGE_HOURS', 26),

    // A weekly restore check is overdue after this many days.
    'restore_check_max_age_days' => (int) env('BACKUP_RESTORE_CHECK_MAX_AGE_DAYS', 8),
];
