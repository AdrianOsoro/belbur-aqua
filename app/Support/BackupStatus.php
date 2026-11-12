<?php

namespace App\Support;

use App\Models\BackupReport;

/** Whether backups are happening, from what the backup tool reported (config/backup.php). */
final class BackupStatus
{
    /** What is wrong with the nightly backup, or null when a recent one succeeded (or none is expected). */
    public static function backupProblem(): ?string
    {
        return self::problem(BackupReport::BACKUP, now()->subHours((int) config('backup.max_age_hours', 26)), 'database backup');
    }

    /** What is wrong with the weekly restore check, or null when a recent one passed (or none is expected). */
    public static function restoreCheckProblem(): ?string
    {
        return self::problem(BackupReport::RESTORE_CHECK, now()->subDays((int) config('backup.restore_check_max_age_days', 8)), 'restore check');
    }

    private static function problem(string $kind, \DateTimeInterface $since, string $what): ?string
    {
        if (! (bool) config('backup.expected')) {
            return null;
        }
        $latest = BackupReport::latestOf($kind);
        $lastOk = $latest?->status === BackupReport::OK ? $latest : BackupReport::latestOf($kind, okOnly: true);

        if ($latest?->status === BackupReport::FAILED) {
            return 'The last '.$what.' failed ('.self::when($latest).'): '.str((string) $latest->detail)->limit(160)->toString()
                .($lastOk ? ' Last good one: '.self::when($lastOk).'.' : ' There has never been a good one.');
        }
        if ($lastOk === null) {
            return 'No '.$what.' has ever been reported. Ask your system administrator to set up the nightly backup.';
        }
        if ($lastOk->finished_at->lt($since)) {
            return 'No '.$what.' since '.self::when($lastOk).'. Ask your system administrator to check the backup on the server.';
        }

        return null;
    }

    private static function when(BackupReport $report): string
    {
        return $report->finished_at->timezone(BusinessDate::timezone())->format('j M H:i');
    }
}
