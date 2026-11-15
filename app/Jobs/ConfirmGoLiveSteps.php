<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Models\CutoverEvent;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Services\CutoverService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * "Confirm all that match" on the go-live checklist, in the background: about 600 customers meant some 1,200
 * confirmations inside one page request on go-live day (300-second limit), and a timeout invited a second run.
 * Each step is its own service call and audit event, exactly as the row buttons; a step that fails is reported
 * for the page to list under Needs attention. The page reads the result from the cache (state()).
 */
class ConfirmGoLiveSteps implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Seconds; below the queue connection's retry_after (config/queue.php). */
    public int $timeout = 900;

    private const KEY = 'cutover-bulk';

    /**
     * @param  array<int, array{value: string, customer_id: int}>  $readings  installation id => imported reading
     * @param  array<int, string>  $balances  customer id => imported balance
     */
    public function __construct(public array $readings, public array $balances, public string $asOf, public string $source, public int $actorId) {}

    public function handle(CutoverService $cutover): void
    {
        $actor = User::query()->findOrFail($this->actorId);
        $failures = [];
        // Steps another administrator confirmed while this ran (two bulk confirms at once): done, not failed.
        $byOthers = 0;
        $installations = MeterInstallation::query()->whereKey(array_keys($this->readings))->get()->keyBy('id');
        foreach ($this->readings as $installationId => $reading) {
            try {
                $cutover->verifyOpeningReading($installations[$installationId], $reading['value'], $actor);
            } catch (ValidationException $exception) {
                if (CutoverEvent::query()->where('meter_installation_id', $installationId)->where('type', CutoverEvent::OPENING_READING)->exists()) {
                    $byOthers++;
                } else {
                    $failures[$reading['customer_id']][] = 'Opening reading: '.collect($exception->errors())->flatten()->first();
                }
            }
        }
        $customers = Customer::query()->whereKey(array_keys($this->balances))->get()->keyBy('id');
        $asOf = Carbon::parse($this->asOf);
        foreach ($this->balances as $customerId => $amount) {
            try {
                $cutover->confirmOpeningBalance($customers[$customerId], $amount, $asOf, $actor, $this->source);
            } catch (ValidationException $exception) {
                if (CutoverEvent::query()->where('customer_id', $customerId)->where('type', CutoverEvent::OPENING_BALANCE)->exists()) {
                    $byOthers++;
                } else {
                    $failures[$customerId][] = 'Opening balance: '.collect($exception->errors())->flatten()->first();
                }
            }
        }
        $failedSteps = array_sum(array_map('count', $failures));
        Cache::put(self::KEY, ['status' => 'finished', 'at' => now()->getTimestamp(), 'failures' => $failures, 'byOthers' => $byOthers,
            'done' => count($this->readings) + count($this->balances) - $failedSteps - $byOthers], now()->addDay());
    }

    public function failed(?Throwable $exception): void
    {
        report($exception);
        Cache::put(self::KEY, ['status' => 'failed', 'at' => now()->getTimestamp()], now()->addDay());
    }

    /**
     * Where the last bulk confirmation is: running, finished (with what failed) or failed; null when none ran lately.
     *
     * @return array{status: string, at: int, failures: array<int, list<string>>, byOthers: int, done: int}|null
     */
    public static function state(): ?array
    {
        $state = Cache::get(self::KEY);
        if (! is_array($state) || ! is_string($state['status'] ?? null) || ! is_int($state['at'] ?? null)) {
            return null;
        }
        $failures = [];
        foreach (is_array($state['failures'] ?? null) ? $state['failures'] : [] as $customerId => $messages) {
            $failures[(int) $customerId] = array_values(array_map(fn ($m) => is_string($m) ? $m : '', is_array($messages) ? $messages : []));
        }

        return ['status' => $state['status'], 'at' => $state['at'], 'failures' => $failures,
            'byOthers' => is_int($state['byOthers'] ?? null) ? $state['byOthers'] : 0, 'done' => is_int($state['done'] ?? null) ? $state['done'] : 0];
    }

    /**
     * Start a run unless one started in the last 20 minutes is still going.
     *
     * @param  array<int, array{value: string, customer_id: int}>  $readings
     * @param  array<int, string>  $balances
     */
    public static function start(array $readings, array $balances, string $asOf, string $source, User $actor): bool
    {
        $state = self::state();
        if ($state !== null && $state['status'] === 'running' && $state['at'] > now()->subMinutes(20)->getTimestamp()) {
            return false;
        }
        Cache::put(self::KEY, ['status' => 'running', 'at' => now()->getTimestamp()], now()->addDay());
        self::dispatch($readings, $balances, $asOf, $source, $actor->id);

        return true;
    }
}
