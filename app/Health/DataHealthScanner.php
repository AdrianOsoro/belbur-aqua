<?php

namespace App\Health;

use App\Models\DataHealthFinding;
use App\Models\DataHealthResult;
use App\Models\DataHealthRun;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs every data health check and stores the outcome, so the report opens instantly and can say
 * what is new since the previous scan. Read-only towards business data.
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
        if ($run->status !== DataHealthRun::QUEUED) {
            return $run;
        }
        $run->update(['status' => DataHealthRun::RUNNING, 'started_at' => now()]);
        $previous = DataHealthRun::query()->where('status', DataHealthRun::FINISHED)->where('id', '<', $run->id)->latest('id')->first();
        $limit = max(1, (int) config('data-health.stored_findings_per_check', 1000));

        foreach ($this->health->all() as $key => $check) {
            $started = hrtime(true);
            try {
                $this->scanCheck($run, $previous, $key, $check, $limit, $started);
            } catch (Throwable $exception) {
                report($exception);
                DataHealthResult::query()->updateOrCreate(['run_id' => $run->id, 'check_key' => $key], [
                    'finding_count' => 0, 'new_count' => 0, 'duration_ms' => $this->elapsed($started),
                    'error' => 'This check could not run.',
                ]);
            }
        }

        $run->update(['status' => DataHealthRun::FINISHED, 'finished_at' => now()]);
        $this->prune();

        return $run;
    }

    private function scanCheck(DataHealthRun $run, ?DataHealthRun $previous, string $key, Check $check, int $limit, int $started): void
    {
        $count = DB::query()->fromSub($check->query(), 'findings')->count();
        $rows = DB::query()->fromSub($check->query(), 'findings')->orderBy('record_id')->limit($limit)->get();
        $seen = $previous === null ? collect() : DataHealthFinding::query()->where('run_id', $previous->id)->where('check_key', $key)
            ->whereIn('record_id', $rows->map(fn ($row): string => (string) $row->record_id)->all())
            ->pluck('first_seen_at', 'record_id');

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
