<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Queries\BillingRun;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Estimated billing for meters that could not be read. An administrator chooses to estimate; the
 * estimate is the meter's average use over its recent bills from actual readings, and the reading is
 * marked estimated everywhere it appears. The next actual reading trues it up (ReadingService).
 */
class EstimationService
{
    public function __construct(private ReadingService $readings, private BillingRun $run) {}

    /**
     * What an estimate for this connection and month would be, or why there cannot be one.
     *
     * @return array{installation: MeterInstallation, value: string, basis: string}|array{error: string}
     */
    public function preview(Connection $connection, CarbonInterface $month): array
    {
        $month = CarbonImmutable::parse($month->toDateString())->startOfMonth();
        $installation = $connection->meterInstallations()->whereNull('removed_at')->first();
        if ($installation === null) {
            return ['error' => 'No meter is installed.'];
        }
        $billing = $installation->readings()->where('reading_purpose', 'BILLING')
            ->where('billing_period', '<', $month->toDateString())
            ->orderByDesc('billing_period')->orderByDesc('id');
        $streak = 0;
        foreach ((clone $billing)->limit(24)->get(['is_estimated']) as $reading) {
            if (! $reading->is_estimated) {
                break;
            }
            $streak++;
        }
        $limit = (int) config('billing.estimation.max_consecutive', 2);
        if ($streak >= $limit) {
            return ['error' => "Already estimated {$streak} months in a row: the meter must be read."];
        }

        $history = max(1, (int) config('billing.estimation.history_bills', 3));
        $usage = Bill::query()->join('meter_readings as r', 'r.id', '=', 'bills.meter_reading_id')
            ->where('r.meter_installation_id', $installation->id)->where('r.is_estimated', false)
            ->where('bills.billing_period', '<', $month->toDateString())
            ->orderByDesc('bills.billing_period')->limit($history)->pluck('bills.consumption');
        if ($usage->isEmpty()) {
            return ['error' => 'No bill from an actual reading yet, so there is nothing to base an estimate on.'];
        }
        $total = $usage->reduce(fn (string $sum, $used) => Decimal::add($sum, (string) $used, 4), '0.0000');
        $average = Decimal::normalize(bcdiv($total, (string) $usage->count(), 8), 4);
        $previous = (string) ($billing->value('reading_value') ?? $installation->initial_reading);

        return [
            'installation' => $installation,
            'value' => Decimal::add($previous, $average, 4),
            'basis' => 'Average of the last '.$usage->count().' '.($usage->count() === 1 ? 'bill' : 'bills').': '.Decimal::normalize($average, 2).' m³',
        ];
    }

    public function estimate(Connection $connection, CarbonInterface $month, User $actor): Bill
    {
        Staff::admin($actor);
        $month = CarbonImmutable::parse($month->toDateString())->startOfMonth();
        $preview = $this->preview($connection, $month);
        if (isset($preview['error'])) {
            throw ValidationException::withMessages(['estimate' => $preview['error']]);
        }
        $readingDate = min($month->endOfMonth(), BusinessDate::today());

        $bill = $this->readings->record($preview['installation'], $month, $readingDate, $preview['value'], $actor,
            notes: 'Estimated reading. '.$preview['basis'].'.', expectedConnectionId: $connection->id,
            estimateBasis: $preview['basis']);
        if ($bill === null) {
            throw ValidationException::withMessages(['estimate' => 'The estimate did not produce a bill.']);
        }

        return $bill;
    }

    /**
     * Estimate every connection still missing a billing reading for the month. Each is its own
     * transaction; one that cannot be estimated is reported and left for a real reading.
     *
     * @return array{estimated: list<string>, skipped: array<string, string>}
     */
    public function estimateMissing(CarbonInterface $month, User $actor): array
    {
        Staff::admin($actor);
        ReadingRound::assertDone($month, 'estimating all missing readings for');
        $estimated = [];
        $skipped = [];
        $connections = Connection::query()->whereIn('id', $this->run->missingConnectionIds($month))->orderBy('connection_number')->get();
        foreach ($connections as $connection) {
            try {
                DB::transaction(fn () => $this->estimate($connection, $month, $actor));
                $estimated[] = $connection->connection_number;
            } catch (ValidationException $exception) {
                $skipped[$connection->connection_number] = (string) collect($exception->errors())->flatten()->first();
            }
        }

        return ['estimated' => $estimated, 'skipped' => $skipped];
    }
}
