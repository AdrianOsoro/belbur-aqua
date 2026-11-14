<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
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
        $meterHistory = $this->handoverChain($installation);
        $billing = MeterReading::query()->whereIn('meter_installation_id', $meterHistory)->where('reading_purpose', 'BILLING')
            ->where('billing_period', '<', $month->toDateString())
            ->orderByDesc('billing_period')->orderByDesc('id');
        // Counted in months of water, not estimate bills (owner's decision, 13 Nov 2026): one estimate for a
        // four-month gap was "one estimate" and passed a limit of two.
        $streak = 0;
        foreach ((clone $billing)->with('bill:id,meter_reading_id,months_covered')->limit(24)->get(['id', 'is_estimated']) as $reading) {
            if (! $reading->is_estimated) {
                break;
            }
            $streak += max(1, (int) ($reading->bill->months_covered ?? 1));
        }
        $limit = (int) config('billing.estimation.max_consecutive', 2);
        $wouldCover = app(BillingService::class)->monthsCovered($connection, $month);
        if ($streak + $wouldCover > $limit) {
            return ['error' => $streak > 0
                ? "Already estimated {$streak} ".($streak === 1 ? 'month' : 'months').' in a row; this would make '.($streak + $wouldCover).': the meter must be read.'
                : "This estimate would cover {$wouldCover} months without an actual reading (the limit is {$limit}): the meter must be read."];
        }

        $history = max(1, (int) config('billing.estimation.history_bills', 3));
        // Not a bill of a few days (a change of owner's or a close's final bill, the first after a meter was fitted):
        // counted as a month, an 8-day bill cut the average by a quarter, and a 0-day one made it zero.
        $usage = Bill::query()->join('meter_readings as r', 'r.id', '=', 'bills.meter_reading_id')
            ->whereIn('r.meter_installation_id', $meterHistory)->where('r.is_estimated', false)
            ->where('bills.billing_period', '<', $month->toDateString())
            ->orderByDesc('bills.billing_period')->limit($history * 4)
            ->get(['bills.consumption', 'bills.billing_period', 'bills.months_covered', 'r.reading_date', 'r.meter_installation_id'])
            ->filter(fn (Bill $bill) => (int) ($bill->months_covered ?? 1) > 1 || $this->daysRead($bill, $meterHistory) >= self::MIN_DAYS)
            ->take($history)->values();
        if ($usage->isEmpty()) {
            return ['error' => 'No bill from an actual reading yet, so there is nothing to base an estimate on.'];
        }
        // An average per MONTH: a bill after months without a reading covers all of them (40 m³ over five
        // months is 8 a month, not 40). Each bill spans the months since the meter's previous billing reading;
        // a meter's first bill counts as one month (its starting reading may be the last spreadsheet reading,
        // not one taken at installation).
        $total = '0.0000';
        $months = 0;
        foreach ($usage as $bill) {
            $total = Decimal::add($total, (string) $bill->consumption, 4);
            // The months the bill charged for (disconnected months left out), not the calendar gap.
            $months += max(1, (int) ($bill->months_covered ?? 1));
        }
        $average = Decimal::normalize(bcdiv($total, (string) $months, 8), 4);
        $previous = (string) ($billing->value('reading_value') ?? $installation->initial_reading);
        $bills = $usage->count().' '.($usage->count() === 1 ? 'bill' : 'bills');
        // This estimate's bill covers every month since the last billing reading (BillingService::monthsCovered):
        // one month's use for two months billed the band and both standing fees on half the water.
        $covered = app(BillingService::class)->monthsCovered($connection, $month);

        return [
            'installation' => $installation,
            'value' => Decimal::add($previous, Decimal::multiply($average, (string) $covered, 4), 4),
            'basis' => 'Average of the last '.$bills.($months !== $usage->count() ? ' ('.$months.' months)' : '').': '.Decimal::normalize($average, 2).' m³'
                .($months !== $usage->count() || $covered > 1 ? ' a month' : '').($covered > 1 ? ', for the '.$covered.' months this bill covers' : ''),
        ];
    }

    /** A bill read over fewer days than this is too short to average (a final or first bill of a few days). */
    private const MIN_DAYS = 20;

    /**
     * Days between a bill's reading and the reading before it on the same meter (or the meter's fitting).
     *
     * @param  list<int>  $meterHistory
     */
    private function daysRead(Bill $bill, array $meterHistory): int
    {
        // (reading_date and meter_installation_id come from the joined reading.)
        $previous = MeterReading::query()->whereIn('meter_installation_id', $meterHistory)->where('reading_purpose', 'BILLING')
            ->where('billing_period', '<', $bill->billing_period)->orderByDesc('billing_period')->orderByDesc('id')->value('reading_date')
            ?? MeterInstallation::query()->whereKey($bill->getAttribute('meter_installation_id'))->value('installed_at');

        return $previous === null ? self::MIN_DAYS : (int) CarbonImmutable::parse((string) $previous)->diffInDays(CarbonImmutable::parse((string) $bill->getAttribute('reading_date')));
    }

    /**
     * This installation and the ones before it on the same meter through changes of owner: a new owner's first
     * months on a meter reported broken could not be estimated (no bill of their own yet), and the water went
     * unbilled. The same meter at the same premises: its history is the meter's, not the owner's.
     *
     * @return list<int>
     */
    private function handoverChain(MeterInstallation $installation): array
    {
        $ids = [$installation->id];
        $current = $installation;
        while (count($ids) < 12) {
            $previous = MeterInstallation::query()->where('meter_id', $current->meter_id)->whereKeyNot($ids)
                ->whereDate('removed_at', $current->installed_at->toDateString())->where('removal_reason', 'like', 'Change of owner to %')
                ->where('final_reading', $current->initial_reading)->orderByDesc('id')->first();
            if ($previous === null) {
                break;
            }
            $ids[] = $previous->id;
            $current = $previous;
        }

        return $ids;
    }

    public function estimate(Connection $connection, CarbonInterface $month, User $actor): Bill
    {
        Staff::admin($actor);
        $month = CarbonImmutable::parse($month->toDateString())->startOfMonth();
        $preview = $this->preview($connection, $month);
        if (isset($preview['error'])) {
            throw ValidationException::withMessages(['estimate' => $preview['error']]);
        }
        // Calendar dates, not instants: between midnight and 3 am on the 1st, Nairobi's "today" is earlier
        // than the month's last moment in UTC, and the estimate was dated in the next month.
        $readingDate = CarbonImmutable::parse(min($month->endOfMonth()->toDateString(), BusinessDate::today()->toDateString()));
        // Not before a reading already taken (the month before read late, on the 2nd): the estimate was refused.
        $lastDate = $preview['installation']->readings()->where('reading_purpose', 'BILLING')->max('reading_date');
        if ($lastDate !== null && $readingDate->toDateString() < substr((string) $lastDate, 0, 10)) {
            $readingDate = CarbonImmutable::parse(substr((string) $lastDate, 0, 10));
        }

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
