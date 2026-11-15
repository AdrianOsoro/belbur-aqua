<?php

namespace App\Jobs;

use App\Imports\Customers\CustomerImporter;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportTask;
use App\Models\User;
use App\Support\Automation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Runs a requested customer import in the background, so a 5,000-row file does not hold a web
 * request open. Each row is still its own transaction (see CustomerImporter), and a re-run of the
 * same file skips rows that were already imported, so a failed run is safe to start again.
 */
class RunCustomerImport implements ShouldQueue
{
    use Queueable;

    /** Never retried automatically: an administrator starts a new run instead. */
    public int $tries = 1;

    /** Seconds; must stay below the queue connection's retry_after (config/queue.php). */
    public int $timeout = 900;

    public function __construct(public string $taskId) {}

    public function handle(CustomerImporter $importer): void
    {
        // Claimed in one conditional UPDATE: two copies of this job that both read QUEUED ran the import twice.
        $claimed = CustomerImportTask::query()->whereKey($this->taskId)->where('status', CustomerImportTask::QUEUED)
            ->update(['status' => CustomerImportTask::RUNNING, 'started_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        $task = CustomerImportTask::query()->findOrFail($this->taskId);

        try {
            $requester = User::query()->findOrFail($task->requested_by);
            // The activity log names the administrator who started the import, not nobody.
            $result = Automation::actingAs($requester, fn (): array => $importer->import(
                CustomerImportBatch::query()->findOrFail($task->batch_id),
                $requester,
                runId: $task->id,
            ));
        } catch (ValidationException $exception) {
            // An expected refusal (upload unreadable, another run holds the file, actor no longer an admin).
            $this->finishAsFailed($task, collect($exception->errors())->flatten()->first() ?? 'The import could not start.');

            return;
        } catch (AuthorizationException) {
            $this->finishAsFailed($task, 'The administrator who started this import can no longer import. Start it again.');

            return;
        }

        $task->update([
            'status' => CustomerImportTask::FINISHED,
            'finished_at' => now(),
            'counts' => [
                'created' => $result['created'],
                'service_added' => $result['service_added'],
                'skipped' => $result['skipped'],
                'failed' => $result['failed'],
            ],
        ]);
    }

    /** Called by the queue for an unexpected exception or a timeout. */
    public function failed(?Throwable $exception): void
    {
        Log::error('Customer import task failed.', ['task' => $this->taskId, 'exception' => $exception]);
        $task = CustomerImportTask::query()->find($this->taskId);
        if ($task !== null && $task->isActive()) {
            $this->finishAsFailed($task, 'The import stopped unexpectedly. Rows already imported are kept; start the import again to finish the rest.');
        }
    }

    private function finishAsFailed(CustomerImportTask $task, string $message): void
    {
        $task->update(['status' => CustomerImportTask::FAILED, 'finished_at' => now(), 'error' => $message]);
    }
}
