<?php

namespace App\Jobs;

use App\Support\SystemHealth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Queued every few minutes by the scheduler: when it runs, the queue worker is alive. */
class QueueHeartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        SystemHealth::beat('queue');
    }
}
