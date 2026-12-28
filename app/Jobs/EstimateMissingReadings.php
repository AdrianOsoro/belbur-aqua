<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\BillReviewService;
use App\Services\EstimationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Estimate all" on the billing run, in the background (review item 8): hundreds of meters took longer than a
 * page may (nginx stops waiting at 310 s), and the administrator lost the result. Each meter is its own
 * transaction, so a run that stops part way leaves whole bills, and running it again estimates only what is
 * still missing. The page reads the state from the cache (state()).
 *
 * It works for a minute at a time and then goes to the back of the queue with its result so far: a round of any
 * size stays under the time limit, and receipts and texts that wait behind it (there is one worker) go out between.
 */
class EstimateMissingReadings implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Seconds; below the queue connection's retry_after (config/queue.php). */
    public int $timeout = 900;

    /**
     * @param  list<string>  $estimated  connection numbers done by the earlier parts
     * @param  array<string, string>  $skipped  those that could not be estimated, and why
     */
    public function __construct(public string $month, public int $actorId, public array $estimated = [], public array $skipped = []) {}

    public function handle(EstimationService $estimates): void
    {
        $part = $estimates->estimateMissing(CarbonImmutable::parse($this->month), User::query()->findOrFail($this->actorId),
            (int) config('billing.estimation.part_seconds', 60), array_map(strval(...), array_keys($this->skipped)));
        // Not array_merge for the skipped: it would renumber connection numbers that are all digits.
        $result = ['estimated' => [...$this->estimated, ...$part['estimated']], 'skipped' => $this->skipped + $part['skipped']];
        if ($part['more']) {
            Cache::put(self::key($this->month), ['status' => 'running', 'at' => now()->getTimestamp()], now()->addDay());
            self::dispatch($this->month, $this->actorId, $result['estimated'], $result['skipped']);

            return;
        }
        // The bills just made are ranked now (bill-review, when installed), not at tomorrow morning's run: their texts
        // may be approved today. Only an ordering: a failure is reported, and the estimates stand.
        try {
            app(BillReviewService::class)->runLogged(CarbonImmutable::parse($this->month));
        } catch (Throwable $failed) {
            report($failed);
        }
        Cache::put(self::key($this->month), ['status' => 'finished', 'result' => $result, 'at' => now()->getTimestamp()], now()->addDay());
    }

    public function failed(?Throwable $exception): void
    {
        report($exception);
        Cache::put(self::key($this->month), ['status' => 'failed', 'at' => now()->getTimestamp()], now()->addDay());
    }

    /**
     * Where a month's run is: running, finished (with its result) or failed; null when none ran lately.
     *
     * @return array{status: string, at: int, result?: array{estimated: list<string>, skipped: array<string, string>}}|null
     */
    public static function state(string $month): ?array
    {
        $state = Cache::get(self::key($month));
        if (! is_array($state) || ! is_string($state['status'] ?? null) || ! is_int($state['at'] ?? null)) {
            return null;
        }
        $result = $state['result'] ?? null;
        if (is_array($result) && is_array($result['estimated'] ?? null) && is_array($result['skipped'] ?? null)) {
            $skipped = [];
            foreach ($result['skipped'] as $connection => $why) {
                $skipped[(string) $connection] = is_string($why) ? $why : '';
            }

            return ['status' => $state['status'], 'at' => $state['at'], 'result' => [
                'estimated' => array_values(array_map(fn ($number) => is_string($number) ? $number : '', $result['estimated'])),
                'skipped' => $skipped,
            ]];
        }

        return ['status' => $state['status'], 'at' => $state['at']];
    }

    /** Start a run unless one for the month started in the last 20 minutes is still going. */
    public static function start(string $month, User $actor): bool
    {
        $state = self::state($month);
        if ($state !== null && $state['status'] === 'running' && $state['at'] > now()->subMinutes(20)->getTimestamp()) {
            return false;
        }
        Cache::put(self::key($month), ['status' => 'running', 'at' => now()->getTimestamp()], now()->addDay());
        self::dispatch($month, $actor->id);

        return true;
    }

    private static function key(string $month): string
    {
        return 'estimate-all:'.substr($month, 0, 7);
    }
}
