<?php

namespace App\Jobs;

use App\Health\DataHealthScanner;
use App\Models\DataHealthRun;
use App\Services\UrgentJobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** A data health scan requested from the report page. The nightly scan runs from the scheduler. */
class RunDataHealthScan implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Seconds; below the queue connection's retry_after (config/queue.php). */
    public int $timeout = 900;

    public function __construct(public int $runId) {}

    public function handle(DataHealthScanner $scanner): void
    {
        $run = DataHealthRun::query()->find($this->runId);
        if ($run !== null) {
            app(UrgentJobs::class)->sync($scanner->run($run)->refresh());
        }
    }

    public function failed(?Throwable $exception): void
    {
        report($exception);
        DataHealthRun::query()->whereKey($this->runId)->whereIn('status', [DataHealthRun::QUEUED, DataHealthRun::RUNNING])
            ->update(['status' => DataHealthRun::FAILED, 'error' => 'The scan stopped before finishing.', 'finished_at' => now()]);
    }
}
