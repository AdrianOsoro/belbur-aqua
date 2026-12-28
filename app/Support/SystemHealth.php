<?php

namespace App\Support;

use App\Kcb\KcbSignature;
use App\Models\ErrorReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Knowing when something breaks, without reading log files on the server: server errors are recorded
 * (one row per kind of error), failed background jobs are counted, and the queue worker and scheduler
 * leave a heartbeat every few minutes. Problems show on the dashboard and the System health page, and
 * are texted to the staff alert phones (system:alert).
 */
final class SystemHealth
{
    /** Record a server error. Never throws: reporting must not turn one error into two. */
    public static function record(Throwable $exception): void
    {
        try {
            $location = Str::after($exception->getFile(), base_path().DIRECTORY_SEPARATOR).':'.$exception->getLine();
            // A page request has a route; anything else is background work (queue, scheduler, commands).
            $request = request();
            $where = $request->route() !== null
                ? $request->method().' /'.self::pathWithoutSecret($request)
                : 'Background: '.Str::limit(implode(' ', array_slice((array) ($_SERVER['argv'] ?? []), 1)), 200);
            $now = now();
            self::connection()->statement(
                'INSERT INTO error_reports (fingerprint, exception, message, location, url, occurrences, first_seen_at, last_seen_at)
                 VALUES (?, ?, ?, ?, ?, 1, ?, ?)
                 ON CONFLICT (fingerprint) DO UPDATE SET occurrences = error_reports.occurrences + 1, message = EXCLUDED.message,
                     url = EXCLUDED.url, last_seen_at = EXCLUDED.last_seen_at, resolved_at = NULL',
                [hash('sha256', $exception::class.'|'.$location), Str::limit($exception::class, 250, ''),
                    Str::limit($exception->getMessage() !== '' ? $exception->getMessage() : '(no message)', 1000), Str::limit($location, 250, ''),
                    Str::limit($where, 490, ''), $now, $now],
            );
        } catch (Throwable) {
            // The database itself may be what failed; the error is still in the log file.
        }
    }

    /** The path, with the secret of a private link or callback left out: administrators and backups see these. */
    private static function pathWithoutSecret(Request $request): string
    {
        $token = $request->route()?->originalParameter('token');

        return is_string($token) && $token !== ''
            ? str_replace([$token, rawurlencode($token)], '{token}', ltrim($request->path(), '/'))
            : ltrim($request->path(), '/');
    }

    /** The queue worker or scheduler showing it is alive. */
    public static function beat(string $what): void
    {
        Cache::forever('health:'.$what, now()->getTimestamp());
    }

    public static function lastBeat(string $what): ?CarbonImmutable
    {
        $at = Cache::get('health:'.$what);

        return is_int($at) ? CarbonImmutable::createFromTimestamp($at) : null;
    }

    /**
     * The /up check an outside monitor calls (DEPLOYMENT.md, UptimeRobot): throws, so /up answers 500, when the
     * database cannot be reached, the scheduler has stopped (when expected), or the disk is nearly full. These
     * are the failures the staff alert text cannot report, since it needs all three. The queue worker is left
     * out: one long import can legitimately keep it quiet for 15 minutes.
     */
    public static function diagnose(): void
    {
        DB::select('select 1');
        if ((bool) config('monitoring.expected')) {
            $beat = self::lastBeat('scheduler');
            if ($beat === null || $beat->lt(now()->subMinutes(max(5, (int) config('monitoring.heartbeat_minutes', 15))))) {
                throw new RuntimeException('The scheduler has not run '.($beat ? 'since '.$beat->toIso8601String() : 'yet').'.');
            }
        }
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        $minimum = (float) config('monitoring.min_free_disk_percent', 10);
        if ($free !== false && $total !== false && $total > 0 && $free / $total * 100 < $minimum) {
            throw new RuntimeException('Less than '.$minimum.'% of the disk is free.');
        }
    }

    /**
     * Whether emails really leave the server: not on a server still on the log mailer (production, where
     * monitoring is expected), so "Forgot password?" says what to do instead of promising an email.
     */
    public static function emailWorks(): bool
    {
        return ! ((bool) config('monitoring.expected') && in_array(config('mail.default'), ['log', 'array'], true));
    }

    /**
     * What needs attention, by key, in plain words. Empty when all is well.
     *
     * @return array<string, string>
     */
    public static function problems(): array
    {
        $problems = [];
        $errors = ErrorReport::query()->whereNull('resolved_at')->where('last_seen_at', '>=', now()->subDays(7));
        $count = (int) (clone $errors)->sum('occurrences');
        if ($count > 0) {
            $latest = (clone $errors)->latest('last_seen_at')->first();
            $problems['errors'] = $count.' server '.Str::plural('error', $count).' in the last 7 days, the latest at '
                .$latest?->last_seen_at->timezone(BusinessDate::timezone())->format('j M H:i').'.';
        }
        $failed = DB::table('failed_jobs')->count();
        if ($failed > 0) {
            $problems['failed-jobs'] = $failed.' background '.Str::plural('task', $failed).' failed (texts, imports or billing work) and did not finish.';
        }
        // Staff reset forgotten passwords by email (Fortify): with the log mailer the link only lands in the log file.
        if (! self::emailWorks()) {
            $problems['mail'] = 'Emails are not being sent (MAIL_MAILER is '.config('mail.default').'), so "Forgot password" cannot work. Set up email: DEPLOYMENT.md, section 16.';
        }
        if ((bool) config('monitoring.expected')) {
            $limit = now()->subMinutes(max(5, (int) config('monitoring.heartbeat_minutes', 15)));
            foreach (['scheduler' => 'The scheduler (daily reminders, backups check, data health scan)', 'queue' => 'The queue worker (texts, imports, receipts)'] as $what => $label) {
                $beat = self::lastBeat($what);
                if ($beat === null || $beat->lt($limit)) {
                    $problems[$what] = $label.' has not run '.($beat ? 'since '.$beat->timezone(BusinessDate::timezone())->format('j M H:i') : 'yet').'.';
                }
            }
        }

        // Reported by the backup tool: a failed or missing backup is texted too, not only shown to whoever signs in.
        $problems += array_filter(['backup' => BackupStatus::backupProblem(), 'restore-check' => BackupStatus::restoreCheckProblem()]);

        // KCB's payment notifications are switched on but every one would be refused.
        if (config('kcb.enabled') && ($missing = KcbSignature::problem()) !== null) {
            $problems['kcb'] = 'KCB payments are switched on but cannot be received: '.$missing.' (DEPLOYMENT.md, section 12).';
        }

        // Automations that failed, or stopped running (Settings → Automation).
        return $problems + Automation::problems();
    }

    /**
     * Errors are written on their own connection, so they are kept even when the work that failed is
     * rolled back (and are not lost to a database transaction already aborted by the error). Tests use
     * the normal connection, so nothing outlives a test.
     */
    private static function connection(): ConnectionInterface
    {
        if (app()->runningUnitTests()) {
            return DB::connection();
        }
        $default = (string) config('database.default');
        if (config('database.connections.monitoring') === null) {
            config(['database.connections.monitoring' => config('database.connections.'.$default)]);
        }

        return DB::connection('monitoring');
    }
}
