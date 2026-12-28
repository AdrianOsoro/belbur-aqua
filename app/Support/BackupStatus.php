<?php

namespace App\Support;

use App\Models\BackupReport;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Whether backups are happening, from what the backup tool reported (config/backup.php). */
final class BackupStatus
{
    /** What is wrong with the nightly backup, or null when a recent one succeeded (or none is expected). */
    public static function backupProblem(): ?string
    {
        return self::problem(BackupReport::BACKUP, 'database backup');
    }

    /** What is wrong with the weekly restore check, or null when a recent one passed (or none is expected). */
    public static function restoreCheckProblem(): ?string
    {
        return self::problem(BackupReport::RESTORE_CHECK, 'restore check');
    }

    /**
     * The failed report whose alert can be dismissed, if any: the newest of its kind, while a good one is still recent
     * enough. With no recent good one the alert is about that, and dismissing a failure must not hide it.
     */
    public static function dismissable(string $kind): ?BackupReport
    {
        $latest = (bool) config('backup.expected') ? BackupReport::latestOf($kind) : null;
        if ($latest?->status !== BackupReport::FAILED || $latest->dismissed_at !== null) {
            return null;
        }
        $lastOk = BackupReport::latestOf($kind, okOnly: true);

        return $lastOk !== null && $lastOk->finished_at->gte(self::since($kind)) ? $latest : null;
    }

    /** Stops the alert for this failure only: a later failure, or no good one for too long, alerts again. */
    public static function dismiss(BackupReport $report, ?User $by): bool
    {
        return DB::transaction(function () use ($report, $by): bool {
            $by = Staff::admin($by);
            if (self::dismissable($report->kind)?->id !== $report->id) {
                return false;
            }
            $dismissed = BackupReport::query()->whereKey($report->id)->whereNull('dismissed_at')
                ->update(['dismissed_at' => now(), 'dismissed_by' => $by->id]) === 1;
            if ($dismissed) {
                Cache::forget('admin-navigation-badges');
                ActivityLog::record('dismissed', $report, [], $report->label().' failure of '.self::when($report).' dismissed: '.$report->detail);
            }

            return $dismissed;
        });
    }

    /** A good one older than this is overdue. */
    private static function since(string $kind): \DateTimeInterface
    {
        return $kind === BackupReport::BACKUP
            ? now()->subHours((int) config('backup.max_age_hours', 26))
            : now()->subDays((int) config('backup.restore_check_max_age_days', 8));
    }

    private static function problem(string $kind, string $what): ?string
    {
        if (! (bool) config('backup.expected')) {
            return null;
        }
        $latest = BackupReport::latestOf($kind);
        $lastOk = $latest?->status === BackupReport::OK ? $latest : BackupReport::latestOf($kind, okOnly: true);

        if ($latest?->status === BackupReport::FAILED && $latest->dismissed_at === null) {
            return 'The last '.$what.' failed ('.self::when($latest).'): '.str((string) $latest->detail)->limit(160)->toString()
                .($lastOk ? ' Last good one: '.self::when($lastOk).'.' : ' There has never been a good one.');
        }
        if ($lastOk === null) {
            return $latest !== null ? 'There has never been a good '.$what.'. Ask your system administrator to check the backup on the server.' : 'No '.$what.' has ever been reported. Ask your system administrator to set up the nightly backup.';
        }
        if ($lastOk->finished_at->lt(self::since($kind))) {
            return 'No '.$what.' since '.self::when($lastOk).'. Ask your system administrator to check the backup on the server.';
        }

        return null;
    }

    private static function when(BackupReport $report): string
    {
        return $report->finished_at->timezone(BusinessDate::timezone())->format('j M H:i');
    }
}
