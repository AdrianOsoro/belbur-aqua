<?php

namespace App\Services;

use App\Health\Check;
use App\Health\DataHealth;
use App\Models\Connection;
use App\Models\DataHealthFinding;
use App\Models\DataHealthResult;
use App\Models\DataHealthRun;
use App\Models\User;
use App\Models\WorkOrder;
use App\Queries\BillingRun;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A job for each urgent problem the data health checks find (owner, 26 Dec 2026: the automatic "Read this meter" job was
 * the useful one), and only for urgent ones: everything else stays on Data health. One job a problem, closed again
 * when the problem is gone. A job a person closed is not raised again for the same finding. Changes jobs only.
 */
final class UrgentJobs
{
    /** More problems than this from one check are one job, not a page of them. */
    public const MOST_PER_CHECK = 5;

    /** A meter without an actual reading for this long is urgent. */
    public const UNREAD_MONTHS = 3;

    private const OFF = 'The connection is no longer active.';

    /** The outcome of a reading job closed by the reading. (Reversed later, the meter is asked for again.) */
    public const READ = 'The meter was read.';

    private const PREFIX = 'health:';

    public function __construct(private DataHealth $health, private WorkOrderService $jobs, private BillingRun $billingRun) {}

    public function sync(DataHealthRun $run): void
    {
        if ($run->status !== DataHealthRun::FINISHED || ! (bool) config('data-health.urgent_jobs', true)) {
            return;
        }
        $system = Staff::automatic();
        $this->closeSettledReadings($system);
        $this->markLongUnread();

        $failed = DataHealthResult::query()->where('run_id', $run->id)->whereNotNull('error')->get()
            ->map(fn (DataHealthResult $result): string => (string) $result->check_key)->values()->all();
        $findings = DataHealthFinding::query()->from('data_health_findings as f')
            ->leftJoin('data_health_acknowledgements as a', fn (JoinClause $join) => $join->on('a.check_key', '=', 'f.check_key')->on('a.record_id', '=', 'f.record_id'))
            ->where('f.run_id', $run->id)->whereNull('a.id')->orderBy('f.id')->select('f.*')->get()->groupBy('check_key');

        $wanted = [];
        $integrity = collect();
        foreach ($this->health->all() as $key => $check) {
            $found = $findings->get($key) ?? collect();
            if ($found->isEmpty()) {
                continue;
            }
            if ($check->audience() === Check::INTEGRITY) {
                $integrity = $integrity->concat($found);
            } elseif ($check->severity() === Check::URGENT) {
                $wanted += $this->forCheck($check, $found);
            }
        }
        if ($integrity->isNotEmpty()) {
            $wanted[self::PREFIX.'integrity'] = [
                'type' => 'OTHER', 'title' => 'Bills or payments that do not add up: tell support',
                'description' => $integrity->count().' '.Str::plural('record', $integrity->count()).' broke a rule the app keeps itself. Do not edit them by hand: open Data health, export the findings and send them to support.',
                'since' => $integrity->max('first_seen_at'),
            ];
        }

        foreach ($wanted as $source => $job) {
            // (Raised since this was first found: still open, or closed by someone who has dealt with it.)
            if (WorkOrder::query()->where('source', $source)->where(fn ($q) => $q->whereIn('status', WorkOrder::OPEN_STATUSES)->orWhere('created_at', '>=', $job['since']))->doesntExist()) {
                unset($job['since']);
                $this->jobs->raise($source, $job + ['priority' => 'URGENT'], $system);
            }
        }
        // Not for a check that could not run: finding nothing says nothing then.
        WorkOrder::query()->open()->where('source', 'like', self::PREFIX.'%')->whereNotIn('source', array_keys($wanted))->get()
            ->reject(fn (WorkOrder $job): bool => $this->couldNotTell((string) $job->source, $failed))
            ->each(fn (WorkOrder $job) => $this->close($job, 'DONE', 'Closed by itself: the check no longer finds this, or it was marked as OK.', $system));
    }

    /** The meter was read for billing: its "Read this meter" jobs are done. */
    public function meterRead(int $connectionId, User $actor): void
    {
        WorkOrder::query()->open()->where('source', 'like', 'read-required:'.$connectionId.':%')->get()
            ->each(fn (WorkOrder $job) => $this->close($job, 'DONE', self::READ, $actor));
    }

    /** The water is off, or the connection closed: nobody is to read its meter for a bill (it waited for the nightly check). */
    public function connectionOff(int $connectionId, User $actor): void
    {
        WorkOrder::query()->open()->where('source', 'like', 'read-required:'.$connectionId.':%')->get()
            ->each(fn (WorkOrder $job) => $this->close($job, 'CANCELLED', self::OFF, $actor));
    }

    /** When the connection's meter was last actually read for billing; its starting reading when never. */
    public static function lastRead(int $connectionId): ?CarbonImmutable
    {
        $date = DB::table('meter_readings as r')->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
            ->where('i.connection_id', $connectionId)->where('r.reading_purpose', 'BILLING')->where('r.is_estimated', false)->max('r.reading_date')
            ?? DB::table('meter_installations')->where('connection_id', $connectionId)->whereNull('removed_at')->orderByDesc('id')->selectRaw('COALESCE(initial_reading_on, installed_at::date) AS day')->value('day');

        return $date === null ? null : CarbonImmutable::parse(substr((string) $date, 0, 10), BusinessDate::timezone());
    }

    public static function longUnread(?CarbonImmutable $lastRead): bool
    {
        return $lastRead !== null && $lastRead->toDateString() <= BusinessDate::today()->subMonthsNoOverflow(self::UNREAD_MONTHS)->toDateString();
    }

    /**
     * @param  Collection<int, DataHealthFinding>  $found
     * @return array<string, array{type: string, title: string, description: string, since: mixed, customer_id?: int|null, connection_id?: int|null}>
     */
    private function forCheck(Check $check, Collection $found): array
    {
        $key = $check->key();
        if ($key === 'unbilled_connection') {
            // Month-end asks for these itself: one meter, or the whole round. (Closed ones too: a job someone closed
            // came back under this name.)
            $asked = WorkOrder::query()->where(fn ($q) => $q->where('source', 'like', 'read-required:%')->orWhere('source', 'like', 'read-round:%'))->pluck('source');
            $found = $found->reject(fn (DataHealthFinding $f): bool => str_starts_with((string) $f->record_id, 'round:')
                ? $asked->contains('read-'.$f->record_id)
                : $asked->contains(fn (string $source): bool => str_starts_with($source, 'read-required:'.$f->record_id.':')));
        }
        // Both payments under one receipt are one thing to put right.
        $problems = $found->groupBy(fn (DataHealthFinding $f): string => $key === 'duplicate_payment_reference'
            ? Str::upper(trim(Str::after((string) $f->reference, ' / '))) : (string) $f->record_id);
        if ($problems->count() > self::MOST_PER_CHECK) {
            return [self::source($key, 'many') => [
                'type' => 'OTHER', 'title' => $check->label().': '.$problems->count().' to look at',
                'description' => $check->guidance().' They are listed on Data health.', 'since' => $problems->flatten()->max('first_seen_at'),
            ]];
        }

        $jobs = [];
        foreach ($problems as $id => $group) {
            $first = $group->firstOrFail();
            $connection = $key === 'unbilled_connection' && ctype_digit((string) $id) ? (int) $id : null;
            $jobs[self::source($key, (string) $id)] = [
                'type' => $key === 'unbilled_connection' ? 'METER_CHECK' : ($key === 'tariff_gap' ? 'OTHER' : 'BILLING_QUERY'),
                'title' => Str::limit($check->label().': '.$first->reference, 190, ''),
                'description' => trim($first->details.' '.$first->actual).'. '.$check->guidance(),
                'customer_id' => $first->customer_id, 'connection_id' => $connection, 'since' => $group->max('first_seen_at'),
            ];
        }

        return $jobs;
    }

    /** "Read this meter" jobs whose connection is off, and "Read the meters" ones whose month is complete. */
    private function closeSettledReadings(User $system): void
    {
        WorkOrder::query()->open()->where('source', 'like', 'read-required:%')
            ->whereIn('connection_id', Connection::query()->where('status', '!=', 'ACTIVE')->select('id'))->get()
            ->each(fn (WorkOrder $job) => $this->close($job, 'CANCELLED', self::OFF, $system));
        WorkOrder::query()->open()->where('source', 'like', 'read-round:%')->get()
            ->filter(fn (WorkOrder $job): bool => $this->billingRun->missingConnectionIds(CarbonImmutable::parse(Str::after((string) $job->source, 'read-round:').'-01')) === [])
            ->each(fn (WorkOrder $job) => $this->close($job, 'DONE', 'Every meter for the month was read or estimated.', $system));
    }

    /** Only a job nobody has changed: a priority someone chose stays. */
    private function markLongUnread(): void
    {
        WorkOrder::query()->open()->where('source', 'like', 'read-required:%')->where('priority', 'NORMAL')->whereColumn('updated_at', 'created_at')->get()
            ->filter(fn (WorkOrder $job): bool => $job->connection_id !== null && self::longUnread(self::lastRead($job->connection_id)))
            ->each(fn (WorkOrder $job) => $job->update(['priority' => 'URGENT', 'due_on' => $job->due_on ?? BusinessDate::today()->toDateString()]));
    }

    /** @param  array<int, string>  $failed */
    private function couldNotTell(string $source, array $failed): bool
    {
        if ($source === self::PREFIX.'integrity') {
            return array_intersect($failed, array_keys($this->health->audience(Check::INTEGRITY))) !== [];
        }

        return in_array(Str::between($source, self::PREFIX, ':'), $failed, true);
    }

    private function close(WorkOrder $job, string $status, string $outcome, User $actor): void
    {
        $job->update(['status' => $status, 'outcome' => $outcome, 'completed_at' => now(), 'completed_by' => $actor->id]);
        ActivityLog::record($status === 'DONE' ? 'completed' : 'cancelled', $job, [], $job->number().($status === 'DONE' ? ' done: ' : ' cancelled: ').$outcome);
    }

    /** (Hashed: a work order's source holds 60 characters.) */
    private static function source(string $check, string $id): string
    {
        return self::PREFIX.$check.':'.substr(hash('sha256', $id), 0, 16);
    }
}
