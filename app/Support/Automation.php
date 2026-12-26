<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The routine work the system does by itself, in one place: what each automation is, whether it is switched on,
 * what it did each time it ran, and whether it has stopped working.
 *
 * Every automation follows the same contract, so the administrator only sees exceptions:
 * - a clear trigger (a schedule, or a payment) and an eligibility rule;
 * - a final check against current records inside the domain service before it acts (a customer who paid
 *   meanwhile is not warned, a reconnection whose money was reversed is not approved);
 * - duplicate protection (an idempotency key, a unique subject or source) so a rerun never acts twice;
 * - a visible history: the activity log for each thing done, and a run log here for each run;
 * - an exception queue for what it could not finish (Today list, Needs attention, the customer flags).
 * Consequential decisions with judgement (a disconnection in the field, a disputed adjustment, an uncertain
 * payment match) stay with staff; automation prepares, checks and follows through around them.
 */
final class Automation
{
    /**
     * Each automation: label, what it does, when it runs, how many hours may pass between runs before it is
     * reported as stopped, the setting that switches it on (null: always on), and where its exceptions go.
     *
     * @return array<string, array{label: string, does: string, runs: string, max_hours: int, enabled: (callable(): bool)|null, exceptions: string}>
     */
    public static function definitions(): array
    {
        return [
            'collections:review-plans' => ['label' => 'Payment plans and promises', 'does' => 'Closes plans and promises once paid, marks missed ones broken, reminds customers of instalments due, closes field jobs for customers who paid, withdraws reconnection approvals that no longer qualify.',
                'runs' => 'Daily 08:30', 'max_hours' => 26, 'enabled' => null, 'exceptions' => 'Broken plans and promises on the Today list.'],
            'sms:collections' => ['label' => 'Reminders and disconnection warnings', 'does' => 'Texts overdue reminders and disconnection warnings. Each is checked again just before it is sent: a customer who paid, or is on a plan, promise or hold, is not texted.',
                'runs' => 'Daily 09:00', 'max_hours' => 26, 'enabled' => null, 'exceptions' => 'Customers with no working phone number (Customers → No working phone).'],
            'sms:retry-failed' => ['label' => 'Failed texts tried again', 'does' => 'Each morning, tries again texts that failed for a reason worth retrying (no SMS credit, a gateway fault). Never a number refused for good, nor one that may already have reached the customer.',
                'runs' => 'Daily 08:45', 'max_hours' => 26, 'enabled' => null, 'exceptions' => 'Messages → Failed; numbers refused for good go to Customers → No working phone.'],
            'sms:recover' => ['label' => 'Stuck texts', 'does' => 'Queues again any text, interruption notice, data health scan or customer import whose job was lost (the server stopped at the wrong moment). Each is still done at most once.',
                'runs' => 'Every 15 minutes', 'max_hours' => 2, 'enabled' => null, 'exceptions' => 'Messages.'],
            'collections:field-list' => ['label' => 'Disconnection field list', 'does' => 'Puts customers still due for disconnection on the field list a set number of days after their warning was sent. While warning texts are off, the days count from when the debt became due. The crew still records each disconnection.',
                'runs' => 'Daily 09:30', 'max_hours' => 26, 'enabled' => fn () => (int) config('billing.collections.auto_field_after_days', 0) > 0, 'exceptions' => 'Disconnection jobs on the Jobs page.'],
            'reconnections:advance' => ['label' => 'Reconnections', 'does' => 'When a customer disconnected for unpaid bills has paid the overdue water, requests the reconnection (charging the fee); once the fee is paid, approves it and raises an urgent job.',
                'runs' => 'After each payment, and every 10 minutes', 'max_hours' => 2, 'enabled' => fn () => (bool) config('billing.reconnection_automatic', false), 'exceptions' => 'Reconnection jobs to record once the water is on.'],
            'billing:month-end' => ['label' => 'Month-end', 'does' => 'Estimates meters still unread, then closes the finished month once every meter is billed and every bill text is sent.',
                'runs' => 'Daily 06:00', 'max_hours' => 26, 'enabled' => fn () => (int) config('billing.estimation.auto_after_days', 0) > 0 || (int) config('billing.auto_close_after_days', 0) > 0, 'exceptions' => 'Billing run: meters that could not be estimated, bill texts waiting.'],
            'jobs:recurring' => ['label' => 'Recurring maintenance', 'does' => 'Raises each repeating maintenance job on its due date.',
                'runs' => 'Daily 06:30', 'max_hours' => 26, 'enabled' => null, 'exceptions' => 'Jobs page.'],
            'admin:digest' => ['label' => 'Morning summary text', 'does' => 'Texts the staff phones a short summary of what needs attention today.',
                'runs' => 'Daily 07:30', 'max_hours' => 26, 'enabled' => fn () => trim((string) config('monitoring.digest_phones', '')) !== '', 'exceptions' => 'The Today list.'],
            'data-health:scan' => ['label' => 'Data health scan', 'does' => 'Checks every account for inconsistencies (credit not applied, duplicate references, and more).',
                'runs' => 'Daily 02:00', 'max_hours' => 26, 'enabled' => null, 'exceptions' => 'Reports → Data health.'],
        ];
    }

    public static function enabled(string $name): bool
    {
        $enabled = self::definitions()[$name]['enabled'] ?? null;

        return $enabled === null || (bool) $enabled();
    }

    /**
     * Run an automation and log the run: its summary (what the callback returns) or the error it stopped with,
     * which is rethrown so the scheduler and error reports still see it.
     *
     * @template T
     *
     * @param  callable(): T  $work  returns a one-line summary, or anything (summarised as "Done.")
     * @return T
     */
    public static function run(string $name, callable $work): mixed
    {
        $id = DB::table('automation_runs')->insertGetId(['automation' => $name, 'started_at' => now()]);
        try {
            $result = self::asSystem($work);
        } catch (Throwable $e) {
            DB::table('automation_runs')->where('id', $id)->update(['finished_at' => now(), 'failed' => true, 'summary' => mb_substr('Stopped: '.$e->getMessage(), 0, 500)]);
            throw $e;
        }
        DB::table('automation_runs')->where('id', $id)->update(['finished_at' => now(), 'summary' => mb_substr(is_string($result) ? $result : 'Done.', 0, 500)]);
        // Kept for 90 days: enough history to see a pattern, without growing for ever (one row every 10 minutes).
        DB::table('automation_runs')->where('started_at', '<', now()->subDays(90))->delete();

        return $result;
    }

    /**
     * Do work as the automatic account when nobody is signed in (the scheduler, a queued job), so the activity log
     * names "Automatic (system)" instead of nobody. Inside a staff member's request, it stays theirs.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function asSystem(callable $work): mixed
    {
        return Auth::check() ? $work() : self::actingAs(Staff::automatic(), $work);
    }

    /**
     * Do queued work in the name of the staff member who asked for it (a customer import), so the activity log
     * names them instead of nobody. Inside a request, whoever is signed in stays the actor.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function actingAs(User $user, callable $work): mixed
    {
        if (Auth::check()) {
            return $work();
        }
        Auth::setUser($user);
        try {
            return $work();
        } finally {
            Auth::forgetUser();
        }
    }

    /** @return object{started_at: CarbonImmutable, finished_at: ?CarbonImmutable, failed: bool, summary: ?string}|null */
    public static function lastRun(string $name): ?object
    {
        $row = DB::table('automation_runs')->where('automation', $name)->orderByDesc('id')->first();

        return $row === null ? null : self::runFromRow($row);
    }

    /**
     * The last run of every automation, in one query.
     *
     * @return array<string, object{started_at: CarbonImmutable, finished_at: ?CarbonImmutable, failed: bool, summary: ?string}>
     */
    public static function lastRuns(): array
    {
        $rows = DB::table('automation_runs')->selectRaw('DISTINCT ON (automation) automation, started_at, finished_at, failed, summary')
            ->orderBy('automation')->orderByDesc('id')->get();
        $runs = [];
        foreach ($rows as $row) {
            $runs[(string) $row->automation] = self::runFromRow($row);
        }

        return $runs;
    }

    /** @return object{started_at: CarbonImmutable, finished_at: ?CarbonImmutable, failed: bool, summary: ?string} */
    private static function runFromRow(\stdClass $row): object
    {
        return (object) [
            'started_at' => CarbonImmutable::parse($row->started_at, 'UTC'),
            'finished_at' => $row->finished_at ? CarbonImmutable::parse($row->finished_at, 'UTC') : null,
            'failed' => (bool) $row->failed,
            'summary' => $row->summary,
        ];
    }

    /**
     * Automations switched on that failed on their last run, or (where the scheduler is expected to run) have not
     * run in time. For System health, the Today list and the staff alert texts.
     *
     * @return array<string, string>
     */
    public static function problems(): array
    {
        $problems = [];
        // Runs logged since: right after an upgrade nothing has run yet, which is not a problem until each has had time to.
        $logSince = ($first = DB::table('automation_runs')->min('started_at')) !== null ? CarbonImmutable::parse($first, 'UTC') : null;
        $lastRuns = self::lastRuns();
        foreach (self::definitions() as $name => $definition) {
            if (! self::enabled($name)) {
                continue;
            }
            $last = $lastRuns[$name] ?? null;
            if ($last?->failed) {
                $problems['automation-'.$name] = $definition['label'].' (automatic) failed at '.$last->started_at->timezone(BusinessDate::timezone())->format('j M H:i').': '.$last->summary;
            } elseif ((bool) config('monitoring.expected') && $logSince !== null && $logSince->lt(now()->subHours($definition['max_hours']))
                && ($last === null || $last->started_at->lt(now()->subHours($definition['max_hours'])))) {
                $problems['automation-'.$name] = $definition['label'].' (automatic) has not run '.($last ? 'since '.$last->started_at->timezone(BusinessDate::timezone())->format('j M H:i') : 'yet').'.';
            }
        }

        return $problems;
    }
}
