<?php

namespace App\Health;

use App\Models\DataHealthFinding;
use App\Models\DataHealthResult;
use App\Models\DataHealthRun;
use App\Models\User;
use App\Services\UrgentJobs;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs every data health check and stores the outcome, so the report opens instantly and can say
 * what is new since the previous scan. Between scans the stored outcome is kept in step with the records
 * (refresh). Read-only towards business data.
 */
final class DataHealthScanner
{
    /** A scan still waiting or running after this long is treated as abandoned. */
    private const STALE_MINUTES = 60;

    public function __construct(private DataHealth $health) {}

    /** Record a new scan, or return the one already waiting or running. */
    public function request(?User $requestedBy = null): DataHealthRun
    {
        DataHealthRun::query()->whereIn('status', [DataHealthRun::QUEUED, DataHealthRun::RUNNING])
            ->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => DataHealthRun::FAILED, 'error' => 'The scan stopped before finishing.', 'finished_at' => now(), 'updated_at' => now()]);

        try {
            // Its own transaction (a savepoint when nested), so a refused duplicate leaves no aborted transaction.
            return DB::transaction(fn (): DataHealthRun => DataHealthRun::query()->create(['status' => DataHealthRun::QUEUED, 'requested_by' => $requestedBy?->id]));
        } catch (UniqueConstraintViolationException) {
            return DataHealthRun::query()->whereIn('status', [DataHealthRun::QUEUED, DataHealthRun::RUNNING])->latest('id')->firstOrFail();
        }
    }

    public function run(DataHealthRun $run): DataHealthRun
    {
        // Claimed in one conditional UPDATE: a worker holding an old copy of a run another worker already
        // finished ran it again (duplicate results, and an aborted transaction).
        $claimed = DataHealthRun::query()->whereKey($run->id)->where('status', DataHealthRun::QUEUED)
            ->update(['status' => DataHealthRun::RUNNING, 'started_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return $run->fresh() ?? $run;
        }
        $run->refresh();
        $previous = DataHealthRun::query()->where('status', DataHealthRun::FINISHED)->where('id', '<', $run->id)->latest('id')->first();
        $limit = $this->limit();

        // Each check is its own savepoint, so one that fails does not abort the others.
        $this->atOneMoment(function () use ($run, $previous, $limit): void {
            foreach ($this->health->all() as $key => $check) {
                $started = hrtime(true);
                try {
                    DB::transaction(fn () => $this->scanCheck($run, $previous, $key, $check, $limit, $started));
                } catch (Throwable $exception) {
                    report($exception);
                    DataHealthResult::query()->updateOrCreate(['run_id' => $run->id, 'check_key' => $key], [
                        'finding_count' => 0, 'new_count' => 0, 'duration_ms' => $this->elapsed($started),
                        'error' => 'This check could not run.',
                    ]);
                }
            }
        });

        $run->update(['status' => DataHealthRun::FINISHED, 'finished_at' => now()]);
        $this->prune();

        return $run;
    }

    /**
     * Bring the latest scan up to date with the records as they are now. 26 Dec 2026: the go-live checklist was
     * finished in the afternoon and Data health went on listing six customers from its 08:05 scan. Only checks whose
     * findings changed are written; first_seen_at is kept, so "new" still means since the last full scan.
     */
    public function refresh(): void
    {
        // One at a time: whoever comes meanwhile reads what is stored.
        Cache::lock('data-health-refresh', 60)->get(function (): void {
            $run = DataHealthRun::latestFinished();
            if ($run === null) {
                return;
            }
            $changed = false;
            try {
                $this->atOneMoment(function () use ($run, &$changed): void {
                    foreach ($this->health->all() as $key => $check) {
                        try {
                            $changed = DB::transaction(fn (): bool => $this->refreshCheck($run, $key, $check)) || $changed;
                        } catch (Throwable $exception) {
                            // What was stored stays; the nightly scan says so if the check still cannot run.
                            report($exception);
                        }
                    }
                });
                if ($changed) {
                    app(UrgentJobs::class)->sync($run);
                    Cache::forget('admin-navigation-badges');
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function refreshCheck(DataHealthRun $run, string $key, Check $check): bool
    {
        $started = hrtime(true);
        [$count, $rows] = $this->look($check);
        $stored = DataHealthFinding::query()->where('run_id', $run->id)->where('check_key', $key)->orderBy('id')->get();
        $result = DataHealthResult::query()->where('run_id', $run->id)->where('check_key', $key)->first();
        $same = fn (\stdClass|DataHealthFinding $f): array => [(string) $f->record_id, $f->reference === null ? null : mb_substr((string) $f->reference, 0, 255), $f->customer_name, $f->details, $f->expected, $f->actual];
        if ($result !== null && $result->error === null && $result->finding_count === $count && $rows->map($same)->all() === $stored->map($same)->all()) {
            return false;
        }

        $seen = $stored->mapWithKeys(fn (DataHealthFinding $f): array => [(string) $f->record_id => $f->first_seen_at]);
        DataHealthFinding::query()->where('run_id', $run->id)->where('check_key', $key)->delete();
        $this->store($run, $key, $rows, $seen);
        DataHealthResult::query()->updateOrCreate(['run_id' => $run->id, 'check_key' => $key], [
            'finding_count' => $count, 'error' => null, 'duration_ms' => $this->elapsed($started),
            'new_count' => DataHealthFinding::query()->where('run_id', $run->id)->where('check_key', $key)->where('first_seen_at', '>=', $run->started_at)->count(),
        ]);

        return true;
    }

    /** @return array{int, Collection<int, \stdClass>} how many the check finds, and the first of them */
    private function look(Check $check): array
    {
        return [
            DB::query()->fromSub($check->query(), 'findings')->count(),
            $check->order(DB::query()->fromSub($check->query(), 'findings'))->limit($this->limit())->get(),
        ];
    }

    private function limit(): int
    {
        return max(1, (int) config('data-health.stored_findings_per_check', 1000));
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @param  Collection<string, mixed>  $seen  when each record was first found
     * @return int how many were not found before
     */
    private function store(DataHealthRun $run, string $key, Collection $rows, Collection $seen): int
    {
        $now = Carbon::now();
        $new = 0;
        $insert = [];
        foreach ($rows as $row) {
            $firstSeen = $seen->get((string) $row->record_id);
            $firstSeen === null && $new++;
            $insert[] = [
                'run_id' => $run->id, 'check_key' => $key, 'record_id' => (string) $row->record_id,
                'reference' => $row->reference !== null ? mb_substr((string) $row->reference, 0, 255) : null,
                'customer_id' => $row->customer_id, 'customer_name' => $row->customer_name, 'reading_id' => $row->reading_id,
                'details' => $row->details, 'expected' => $row->expected, 'actual' => $row->actual,
                'first_seen_at' => $firstSeen ?? $now,
            ];
        }
        foreach (array_chunk($insert, 500) as $chunk) {
            DataHealthFinding::query()->insert($chunk);
        }

        return $new;
    }

    /**
     * Every check reads the same moment (review item 16): one REPEATABLE READ transaction, so a payment made while
     * the checks run cannot leave one counting it and the next not. (Inside a transaction already, as in tests, the
     * isolation level is the caller's.)
     */
    private function atOneMoment(callable $work): void
    {
        if (DB::transactionLevel() !== 0) {
            $work();

            return;
        }
        DB::transaction(function () use ($work): void {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $work();
        });
    }

    private function scanCheck(DataHealthRun $run, ?DataHealthRun $previous, string $key, Check $check, int $limit, int $started): void
    {
        [$count, $rows] = $this->look($check);
        $seen = $previous === null ? collect() : DataHealthFinding::query()->where('run_id', $previous->id)->where('check_key', $key)
            ->whereIn('record_id', $rows->map(fn ($row): string => (string) $row->record_id)->all())
            ->pluck('first_seen_at', 'record_id');

        $new = $this->store($run, $key, $rows, $seen);
        // The previous scan kept only its first findings: one not among them may simply not have been kept, so
        // "new" is at most how many more there are now (fixing a kept finding made an old one look new).
        $before = $previous === null ? null : DataHealthResult::query()->where('run_id', $previous->id)->where('check_key', $key)->value('finding_count');
        if ($before !== null && (int) $before > $limit) {
            $new = min($new, max(0, $count - (int) $before));
        }

        DataHealthResult::query()->create([
            'run_id' => $run->id, 'check_key' => $key, 'finding_count' => $count, 'new_count' => $new,
            'duration_ms' => $this->elapsed($started),
        ]);
    }

    /** Keep the latest finished scans; older scans and their findings are removed. */
    private function prune(): void
    {
        $keep = max(2, (int) config('data-health.keep_scans', 60));
        $cutoff = DataHealthRun::query()->whereIn('status', [DataHealthRun::FINISHED, DataHealthRun::FAILED])
            ->orderByDesc('id')->skip($keep)->value('id');
        if ($cutoff !== null) {
            DataHealthRun::query()->where('id', '<=', $cutoff)->whereIn('status', [DataHealthRun::FINISHED, DataHealthRun::FAILED])->delete();
        }
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1e6);
    }
}
