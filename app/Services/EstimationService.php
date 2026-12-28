<?php

namespace App\Services;

use App\Enums\BillStatus;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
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
 * estimate is the meter's average use over its recent bills from actual readings, adjusted by how the meters read
 * in its zone this month compare with their usual use (ZoneAdjustment), and the reading is
 * marked estimated everywhere it appears. The next actual reading trues it up (ReadingService).
 */
class EstimationService
{
    public function __construct(private ReadingService $readings, private BillingRun $run, private ZoneAdjustment $zones) {}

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
        // (A month before the meter on now was fitted: the preview offered an estimate, then saving refused it with
        // "the reading date cannot be before the meter installation date".)
        if ($month->format('Y-m') < $installation->installed_at->format('Y-m')) {
            return ['error' => 'The meter fitted now went on in '.$installation->installed_at->format('F Y').': '.$month->format('F Y').' is billed with its first reading.'];
        }
        // The premises: every meter on this connection and on the connections it took over by a change of owner,
        // whatever was replaced or handed over in which order (a replacement next to a handover lost the history,
        // and a new owner was estimated at zero for two months).
        $premises = $this->premises($connection);
        // (The meter's own last value for where the estimate starts.)
        $billing = MeterReading::query()->whereIn('meter_installation_id', $this->handoverChain($installation))->where('reading_purpose', 'BILLING')
            ->where('billing_period', '<', $month->toDateString())
            ->orderByDesc('billing_period')->orderByDesc('id');
        // Counted in months of water, not estimate bills (owner's decision, 13 Nov 2026): one estimate for a
        // four-month gap was "one estimate" and passed a limit of two. (Over the premises: a meter replaced with
        // its estimate as the final reading started the count again, and four months went unread.)
        $streak = 0;
        foreach (MeterReading::query()->whereIn('meter_installation_id', $premises)->where('reading_purpose', 'BILLING')
            ->where('billing_period', '<', $month->toDateString())->orderByDesc('billing_period')->orderByDesc('id')
            ->with('bill:id,meter_reading_id,months_covered')->limit(24)->get(['id', 'is_estimated']) as $reading) {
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
        // Bills up to the last actual reading, estimates before it included: once read, an estimate (lowered or
        // not) and the bill that settled it together hold the real water. Left out, the settling bill's leftover
        // (often 0) counted as a month and the next estimate ran a third low. Estimates since are left out.
        $lastActual = Bill::query()->join('meter_readings as r', 'r.id', '=', 'bills.meter_reading_id')
            ->whereIn('r.meter_installation_id', $premises)->where('r.is_estimated', false)
            ->where('bills.billing_period', '<', $month->toDateString())->max('bills.billing_period');
        $usage = $lastActual === null ? collect() : Bill::query()->join('meter_readings as r', 'r.id', '=', 'bills.meter_reading_id')
            ->whereIn('r.meter_installation_id', $premises)->where('bills.status', '!=', BillStatus::Void->value)
            ->where('bills.billing_period', '<=', $lastActual)
            ->orderByDesc('bills.billing_period')->orderByDesc('bills.id')->limit($history)
            ->get(['bills.consumption', 'bills.billing_period', 'bills.months_covered', 'bills.connection_id', 'r.reading_date', 'r.meter_installation_id']);
        // ... and never cut through a run of estimates: while the oldest bill followed an estimate, that estimate
        // comes in too, so a run and the actual bill that settled it are always averaged together (cut through,
        // the settling bill's leftover counted as a month and the next estimates ran a third low or high).
        for ($i = 0; $i < 24 && $usage->isNotEmpty(); $i++) {
            $before = MeterReading::query()->whereIn('meter_installation_id', $premises)->where('reading_purpose', 'BILLING')
                ->where('billing_period', '<', $usage->last()->billing_period)->orderByDesc('billing_period')->orderByDesc('id')->first(['id', 'is_estimated']);
            $estimateBill = $before?->is_estimated ? Bill::query()->join('meter_readings as r', 'r.id', '=', 'bills.meter_reading_id')->where('bills.meter_reading_id', $before->id)
                ->where('bills.status', '!=', BillStatus::Void->value)->first(['bills.consumption', 'bills.billing_period', 'bills.months_covered', 'bills.connection_id', 'r.reading_date', 'r.meter_installation_id']) : null;
            if ($estimateBill === null) {
                break;
            }
            $usage->push($estimateBill);
        }
        if ($usage->isEmpty()) {
            return ['error' => 'No bill from an actual reading yet, so there is nothing to base an estimate on.'];
        }
        // An average per MONTH by the days each bill was read over: an 8-day final bill counted as a month cut the
        // average by a quarter (and a 0-day one made it zero), and a 49-day bill counted as one month raised it.
        // A meter's very first bill counts as the months it charged (its starting reading may be the last
        // spreadsheet reading, not one taken at fitting).
        // (A bill read over a normal span counts as the months it charged, as before; only one read over clearly
        // fewer or more days, under 20 or over 45 a month, counts by its days.)
        $total = '0.0000';
        $span = 0.0;
        foreach ($usage as $bill) {
            $total = Decimal::add($total, (string) $bill->consumption, 4);
            $charged = max(1, (int) ($bill->months_covered ?? 1));
            $days = $this->daysRead($bill, $premises);
            // Days the water was off in the span (disconnected, including a disconnection already in force when it
            // began): a bill after a reconnection counts the days supplied. Counted whole, or with the months off,
            // the first estimate after a reconnection came out at half the true rate and the next actual bill
            // was then charged at a higher band.
            $off = $days === null ? 0 : $this->daysOff((int) $bill->connection_id, CarbonImmutable::parse((string) $bill->getAttribute('reading_date'))->subDays((int) $days), CarbonImmutable::parse((string) $bill->getAttribute('reading_date')));
            $span += match (true) {
                $days === null => $charged,
                $off > 0 => max(0, $days - $off) / self::DAYS_PER_MONTH,
                $days >= self::MIN_DAYS * $charged && $days <= self::MAX_DAYS * $charged => $charged,
                default => $days / self::DAYS_PER_MONTH,
            };
        }
        if ($span * self::DAYS_PER_MONTH < self::MIN_DAYS) {
            return ['error' => 'Only '.(int) round($span * self::DAYS_PER_MONTH).' days of readings since the meter was fitted: too few to estimate from. The meter must be read.'];
        }
        // To 0.01 m³, as meters are read: 9.725 m³ billed KES 1,707.38 while the basis and the text said 9.73 m³.
        $average = Decimal::normalize(bcdiv($total, number_format($span, 8, '.', ''), 8), 2);
        // (Shown to one decimal when not whole: rounded, 2.56 months printed as no months at all.)
        $months = round($span, 1);
        $monthsShown = ((float) $months === (float) (int) $months) ? (int) $months : $months;
        $previous = (string) ($billing->value('reading_value') ?? $installation->initial_reading);
        $bills = $usage->count().' '.($usage->count() === 1 ? 'bill' : 'bills');
        // This estimate's bill covers every month since the last billing reading (BillingService::monthsCovered):
        // one month's use for two months billed the band and both standing fees on half the water.
        $covered = app(BillingService::class)->monthsCovered($connection, $month);
        $basis = 'Average of the last '.$bills.($monthsShown !== $usage->count() ? ' ('.$monthsShown.' '.($monthsShown === 1 ? 'month' : 'months').')' : '').': '.Decimal::normalize($average, 2).' m³'
            .($monthsShown !== $usage->count() || $covered > 1 ? ' a month' : '');
        // This month in the zone (ZoneAdjustment): the meters read there used more or less than usual.
        $zone = $this->zones->for($connection->zone, $month);
        if ($zone !== null) {
            $percent = (int) round(($zone['factor'] - 1) * 100);
            $average = Decimal::normalize(bcmul($average, number_format($zone['factor'], 2, '.', ''), 8), 2);
            $basis .= ', '.($percent > 0 ? '+' : '−').abs($percent).'% as the '.$zone['meters'].' meters read in '.$connection->zone
                .' this month used '.abs($percent).'% '.($percent > 0 ? 'more' : 'less').' than usual: '.$average.' m³'.($covered > 1 ? ' a month' : '');
        }

        return [
            'installation' => $installation,
            'value' => Decimal::add($previous, Decimal::multiply($average, (string) $covered, 4), 4),
            'basis' => $basis.($covered > 1 ? ', for the '.$covered.' months this bill covers' : ''),
        ];
    }

    /** Days in [$from, $to) the connection was disconnected, from its status events. */
    private function daysOff(int $connectionId, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $events = ConnectionStatusEvent::query()->where('connection_id', $connectionId)->whereIn('event_type', ['DISCONNECTION', 'RECONNECTION'])
            ->where('effective_date', '<', $to->toDateString())->orderBy('effective_date')->orderBy('id')->get(['event_type', 'effective_date']);
        $off = 0;
        $offSince = null;
        foreach ($events as $event) {
            $date = CarbonImmutable::parse((string) $event->effective_date->toDateString());
            if ($event->event_type === 'DISCONNECTION') {
                $offSince ??= $date;
            } elseif ($offSince !== null) {
                $start = $offSince->max($from);
                $off += $date->gt($start) ? (int) $start->diffInDays($date) : 0;
                $offSince = null;
            }
        }
        if ($offSince !== null) {
            $start = $offSince->max($from);
            $off += $to->gt($start) ? (int) $start->diffInDays($to) : 0;
        }

        return $off;
    }

    /** Fewer days of readings than this are too few to estimate from. */
    private const MIN_DAYS = 20;

    private const MAX_DAYS = 45;

    private const DAYS_PER_MONTH = 30.4375;

    /**
     * Days between a bill's reading and the billing reading before it at the premises; null for the first one.
     *
     * @param  list<int>  $premises
     */
    private function daysRead(Bill $bill, array $premises): ?float
    {
        // (reading_date comes from the joined reading.)
        $previous = MeterReading::query()->whereIn('meter_installation_id', $premises)->where('reading_purpose', 'BILLING')
            ->where('billing_period', '<', $bill->billing_period)->orderByDesc('billing_period')->orderByDesc('id')->value('reading_date');

        return $previous === null ? null : (float) CarbonImmutable::parse((string) $previous)->diffInDays(CarbonImmutable::parse((string) $bill->getAttribute('reading_date')));
    }

    /**
     * Every installation at the premises: this connection's, and those of the connections it took over by a change
     * of owner (found through each installation's handover predecessor), until nothing new is found.
     *
     * @return list<int>
     */
    public function premises(Connection $connection): array
    {
        $connections = [$connection->id];
        $installations = [];
        for ($i = 0; $i < 12; $i++) {
            $installations = MeterInstallation::query()->whereIn('connection_id', $connections)->get();
            $before = $installations->map(fn (MeterInstallation $installation) => MeterInstallation::query()->where('meter_id', $installation->meter_id)
                ->whereDate('removed_at', $installation->installed_at->toDateString())->where('removal_reason', 'like', 'Change of owner to %')
                ->where('final_reading', $installation->initial_reading)->whereNotIn('connection_id', $connections)->value('connection_id'))
                ->filter()->unique()->values()->all();
            if ($before === []) {
                break;
            }
            $connections = [...$connections, ...$before];
        }

        return array_values(array_map('intval', $installations->modelKeys()));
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
     * With $seconds it stops after that long, at least one connection further on; 'more' then says some are left.
     * $except: connection numbers not to try again (an earlier part could not estimate them).
     *
     * @param  list<string>  $except
     * @return array{estimated: list<string>, skipped: array<string, string>, more: bool}
     */
    public function estimateMissing(CarbonInterface $month, User $actor, ?int $seconds = null, array $except = []): array
    {
        Staff::admin($actor);
        ReadingRound::assertDone($month, 'estimating all missing readings for');
        $estimated = [];
        $skipped = [];
        $connections = Connection::query()->whereIn('id', $this->run->missingConnectionIds($month))->whereNotIn('connection_number', $except)->orderBy('connection_number')->get();
        $started = hrtime(true);
        foreach ($connections as $connection) {
            if ($seconds !== null && $estimated + $skipped !== [] && hrtime(true) - $started >= $seconds * 1_000_000_000) {
                return ['estimated' => $estimated, 'skipped' => $skipped, 'more' => true];
            }
            try {
                DB::transaction(fn () => $this->estimate($connection, $month, $actor));
                $estimated[] = $connection->connection_number;
            } catch (ValidationException $exception) {
                $skipped[$connection->connection_number] = (string) collect($exception->errors())->flatten()->first();
            }
        }

        return ['estimated' => $estimated, 'skipped' => $skipped, 'more' => false];
    }
}
