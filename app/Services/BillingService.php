<?php

namespace App\Services;

use App\Enums\BillStatus;
use App\Events\BillIssued;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffBracket;
use App\Models\TariffSchedule;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class BillingService
{
    public function __construct(
        private PaymentService $paymentService,
        private BillingPeriodService $periods,
    ) {}

    public function findTariff(
        CarbonInterface $billingPeriod,
        string $category = 'DOMESTIC',
    ): TariffSchedule {
        $query = TariffSchedule::query()
            ->where('category', $category)
            ->whereDate('effective_from', '<=', $billingPeriod)
            ->where(function ($query) use ($billingPeriod) {
                $query
                    ->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $billingPeriod);
            })
            ->orderByDesc('effective_from');
        // A share lock: bill writers for different customers read the same tariff side by side (an exclusive
        // lock queued every bill behind the last one); a supersession (FOR UPDATE) still waits for them.
        if (DB::transactionLevel() > 0) {
            $query->sharedLock();
        }
        $tariff = $query->first();
        // READ COMMITTED may recheck a closed predecessor after a lock wait;
        // a fresh statement sees its newly committed successor.
        if (! $tariff && DB::transactionLevel() > 0) {
            $tariff = $query->first();
        }

        if (! $tariff) {
            throw ValidationException::withMessages(['billingPeriod' => $category === 'DOMESTIC'
                ? 'No tariff schedule exists for this billing period.'
                : 'No '.strtolower(TariffSchedule::CATEGORIES[$category] ?? $category).' tariff exists for this billing period. Add one in Billing → Tariffs.']);
        }

        return $tariff;
    }

    public function findBracket(
        TariffSchedule $tariff,
        string $consumption
    ): TariffBracket {
        $bracket = $tariff->brackets()
            ->where('min_consumption', '<=', $consumption)
            ->where(function ($query) use ($consumption) {
                $query
                    ->whereNull('max_consumption')
                    ->orWhere('max_consumption', '>=', $consumption);
            })
            ->orderBy('min_consumption')
            ->first();

        if (! $bracket) {
            throw ValidationException::withMessages(['currentReading' => 'No tariff bracket exists for this consumption.']);
        }

        return $bracket;
    }

    /** @return array{tariff_schedule_id: int, previous_reading: numeric-string, current_reading: numeric-string, consumption: numeric-string, rate_per_m3: numeric-string, consumption_charge: numeric-string, standing_fee: numeric-string, total_charges: numeric-string, months_covered: int, water_bands: list<array{from: numeric-string, to: numeric-string|null, m3: numeric-string, rate: numeric-string, charge: numeric-string}>|null, minimum_top_up: numeric-string, levies: list<array{name: string, percent: numeric-string, amount: numeric-string}>|null, levies_total: numeric-string, early_discount_amount: numeric-string|null, due_date: string, early_discount_by: string|null} */
    public function calculate(
        CarbonInterface $billingPeriod,
        string $previousReading,
        string $currentReading,
        string $category = 'DOMESTIC',
        int $months = 1,
    ): array {
        $tariff = $this->findTariff($billingPeriod, $category);

        // Due the tariff's days after the bill is issued (decided 2026-11-13). Counting from the 1st of the
        // billing month made a bill issued on the 26th already overdue the day it was made.
        return $this->calculateForTariff($tariff, $previousReading, $currentReading, null, $months) + [
            'due_date' => BusinessDate::today()->addDays($tariff->due_days)->toDateString(),
            // Paid in full by the end of this day earns the discount: so many days after the bill is issued.
            'early_discount_by' => $tariff->early_discount_days !== null ? BusinessDate::today()->addDays($tariff->early_discount_days)->toDateString() : null,
        ];
    }

    /**
     * The charges for water used between two readings. When the readings are more than a month apart (a
     * missed reading), the rate band comes from the average use per month and a standing fee is charged for
     * each month (owner's decision, 13 Nov 2026): the customer pays what monthly bills would have charged,
     * not the top band for two months' water at once (about 40% more).
     *
     * @param  string|null  $standingFee  the standing fee per month (default: the tariff's)
     * @return array{tariff_schedule_id: int, previous_reading: numeric-string, current_reading: numeric-string, consumption: numeric-string, rate_per_m3: numeric-string, consumption_charge: numeric-string, standing_fee: numeric-string, total_charges: numeric-string, months_covered: int, water_bands: list<array{from: numeric-string, to: numeric-string|null, m3: numeric-string, rate: numeric-string, charge: numeric-string}>|null, minimum_top_up: numeric-string, levies: list<array{name: string, percent: numeric-string, amount: numeric-string}>|null, levies_total: numeric-string, early_discount_amount: numeric-string|null}
     */
    public function calculateForTariff(
        TariffSchedule $tariff,
        string $previous,
        string $current,
        ?string $standingFee = null,
        int $months = 1,
    ): array {
        $months = max(1, $months);
        $previousReading = $this->nonNegativeDecimal($previous, 4);
        $currentReading = $this->nonNegativeDecimal($current, 4);

        if (Decimal::compare($currentReading, $previousReading, 4) < 0) {
            throw ValidationException::withMessages(['currentReading' => 'Current reading cannot be lower than previous reading.']);
        }

        $consumption = Decimal::subtract($currentReading, $previousReading, 4);
        $standingFee = $this->nonNegativeDecimal(Decimal::multiply($this->nonNegativeDecimal($standingFee ?? (string) $tariff->standing_fee, 2), (string) $months), 2);
        $bands = null;
        if ($tariff->band_mode === TariffSchedule::STEPPED) {
            // Each band charges only its own part (owner's choice, 3 Dec 2026), each part rounded to the cent so
            // the lines printed on the bill add up to its total. Over several months each band is that many
            // months wide, as the whole-band rule takes the band of the average month.
            $bands = $this->steppedBands($tariff, $consumption, $months);
            $consumptionCharge = '0.00';
            foreach ($bands as $band) {
                $consumptionCharge = Decimal::add($consumptionCharge, $band['charge']);
            }
            $consumptionCharge = $this->nonNegativeDecimal($consumptionCharge, 2);
            // The rate of the highest band reached (what reports showing one rate per bill read).
            $rate = $bands === [] ? $this->nonNegativeDecimal((string) $tariff->brackets()->orderBy('min_consumption')->value('rate_per_m3'), 2) : end($bands)['rate'];
        } else {
            // Truncated, not rounded: 27.9999 m³ over two months is 13.99995 a month, inside the band ending at 13.9999.
            $bracket = $this->findBracket($tariff, $months > 1 ? bcdiv($consumption, (string) $months, 4) : $consumption);
            $rate = $this->nonNegativeDecimal((string) $bracket->rate_per_m3, 2);
            $consumptionCharge = $this->nonNegativeDecimal(Decimal::multiply($consumption, $rate), 2);
        }
        // A minimum charge a month (owner's choice, 3 Dec 2026): a bill for less water and standing fee than the
        // minimum for its months is topped up to it, as its own line.
        $charged = Decimal::add($consumptionCharge, $standingFee);
        $minimum = $tariff->minimum_charge !== null ? Decimal::multiply((string) $tariff->minimum_charge, (string) $months) : '0.00';
        $topUp = Decimal::compare($minimum, $charged) > 0 ? Decimal::subtract($minimum, $charged) : '0.00';
        // Levies (owner's choice, 3 Dec 2026): each a percentage of the water charge only (not the standing fee or a
        // minimum top-up), to the cent, halves away from zero, as its own line.
        $levies = [];
        $leviesTotal = '0.00';
        foreach ($tariff->levies as $levy) {
            $amount = Decimal::normalize(bcdiv(bcmul($consumptionCharge, (string) $levy->percent, 6), '100', 8), 2);
            $levies[] = ['name' => (string) $levy->name, 'percent' => Decimal::normalize((string) $levy->percent, 4), 'amount' => $amount];
            $leviesTotal = Decimal::add($leviesTotal, $amount);
        }
        $totalCharges = $this->nonNegativeDecimal(Decimal::add(Decimal::add($charged, $topUp), $leviesTotal), 2);
        // The early payment discount it offers (owner's choices, 3 Dec 2026): a percentage of the water charge only,
        // to the cent, given back as a credit if the bill is paid in full in time (EarlyPaymentDiscounts).
        $discount = $tariff->early_discount_percent !== null
            ? Decimal::normalize(bcdiv(bcmul($consumptionCharge, (string) $tariff->early_discount_percent, 6), '100', 8), 2) : null;

        return [
            'tariff_schedule_id' => $tariff->id,
            'previous_reading' => $previousReading,
            'current_reading' => $currentReading,
            'consumption' => $consumption,
            'rate_per_m3' => $rate,
            'consumption_charge' => $consumptionCharge,
            'standing_fee' => $standingFee,
            'total_charges' => $totalCharges,
            'months_covered' => $months,
            'water_bands' => $bands,
            'minimum_top_up' => $this->nonNegativeDecimal($topUp, 2),
            'levies' => $levies === [] ? null : $levies,
            'levies_total' => $this->nonNegativeDecimal($leviesTotal, 2),
            'early_discount_amount' => $discount,
        ];
    }

    /**
     * A stepped tariff's bands for this much water: each band from its own lower limit to the next band's (the
     * limits times the months covered), with the water in it and its charge to the cent. Bands with no water are
     * left out. Bands join at 0.0001 m³ (3.9999 then 4.0000), so a band ends where the next begins.
     *
     * @return list<array{from: numeric-string, to: numeric-string|null, m3: numeric-string, rate: numeric-string, charge: numeric-string}>
     */
    private function steppedBands(TariffSchedule $tariff, string $consumption, int $months): array
    {
        $brackets = $tariff->brackets()->orderBy('min_consumption')->get()->values();
        if ($brackets->isEmpty() || Decimal::compare((string) $brackets[0]->min_consumption, '0', 4) !== 0) {
            throw ValidationException::withMessages(['currentReading' => 'A step-by-step tariff must have bands starting at 0 m³.']);
        }
        $bands = [];
        foreach ($brackets as $i => $bracket) {
            $from = Decimal::multiply((string) $bracket->min_consumption, (string) $months, 4);
            $next = $brackets[$i + 1] ?? null;
            $to = $next !== null ? Decimal::multiply((string) $next->min_consumption, (string) $months, 4) : null;
            if (Decimal::compare($consumption, $from, 4) <= 0) {
                break;
            }
            $upper = $to === null || Decimal::compare($consumption, $to, 4) < 0 ? $consumption : $to;
            $m3 = Decimal::subtract($upper, $from, 4);
            $rate = $this->nonNegativeDecimal((string) $bracket->rate_per_m3, 2);
            $bands[] = ['from' => $from, 'to' => $to, 'm3' => $m3, 'rate' => $rate, 'charge' => $this->nonNegativeDecimal(Decimal::multiply($m3, $rate), 2)];
        }

        return $bands;
    }

    /**
     * The months a new bill for this reading covers: from the month after the connection's previous billing
     * reading (on any of its meters) to this one, counting only months in which the connection was connected
     * for at least part of the month (no standing fee while disconnected). A first bill covers one month.
     */
    public function monthsCovered(Connection $connection, CarbonInterface $billingPeriod): int
    {
        return $this->monthsCoveredMany(collect([$connection]), $billingPeriod)[$connection->id];
    }

    /**
     * monthsCovered() for many connections at once, in three queries whatever their number (the phone's round
     * download asked one at a time: four queries a meter). monthsCovered() uses this too, so the rule is written
     * once.
     *
     * @param  Collection<int, Connection>  $connections
     * @return array<int, int> connection id => months
     */
    public function monthsCoveredMany(Collection $connections, CarbonInterface $billingPeriod): array
    {
        $period = CarbonImmutable::parse($billingPeriod->toDateString())->startOfMonth();
        $ids = $connections->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        // The previous billing reading's month, on any of each connection's meters.
        $previous = MeterReading::query()->join('meter_installations', 'meter_installations.id', '=', 'meter_readings.meter_installation_id')
            ->whereIn('meter_installations.connection_id', $ids)->where('meter_readings.reading_purpose', 'BILLING')
            ->where('meter_readings.billing_period', '<', $period->toDateString())
            ->groupBy('meter_installations.connection_id')->selectRaw('meter_installations.connection_id, MAX(meter_readings.billing_period) AS previous')
            ->pluck('previous', 'connection_id');
        // Each connection's first meter (by installation date), for a first bill (firstBillableMonth).
        $firstMeters = MeterInstallation::query()->whereIn('connection_id', $ids)->orderBy('installed_at')->orderBy('id')
            ->get(['connection_id', 'installed_at', 'created_at', 'initial_reading_on'])->unique('connection_id')->keyBy('connection_id');
        // The status history once, not once per month (a long gap ran a query for every month).
        $events = DB::table('connection_status_events')->whereIn('connection_id', $ids)
            ->whereIn('event_type', ['DISCONNECTION', 'RECONNECTION'])->whereDate('effective_date', '<=', $period->endOfMonth()->toDateString())
            ->orderBy('effective_date')->orderBy('id')->get(['connection_id', 'event_type', 'effective_date'])->groupBy('connection_id');

        $months = [];
        foreach ($connections as $connection) {
            $before = $previous[$connection->id] ?? null;
            $from = $before !== null ? CarbonImmutable::parse((string) $before)->startOfMonth()->addMonth()
                : $this->firstBillableMonthOf($connection, $firstMeters->get($connection->id));
            if ($from === null) {
                $months[$connection->id] = 1;

                continue;
            }
            $history = $events->get($connection->id) ?? collect();
            $count = 0;
            for ($month = $from; $month->lessThanOrEqualTo($period); $month = $month->addMonth()) {
                $this->disconnectedAllMonth($connection, $month, $history) || $count++;
            }
            $months[$connection->id] = max(1, $count);
        }

        return $months;
    }

    /**
     * The first month a connection's first bill covers: from when its meter's starting reading was taken in
     * the app (fitted, or entered), never before the connection's billing start. A new meter missed on its
     * first round was billed as one month at the band for all its water, and the missed month stayed
     * "missing" for good. Null when there is no meter.
     */
    public function firstBillableMonth(Connection $connection): ?CarbonImmutable
    {
        return $this->firstBillableMonthOf($connection, MeterInstallation::query()->where('connection_id', $connection->id)
            ->orderBy('installed_at')->orderBy('id')->first(['installed_at', 'created_at', 'initial_reading_on']));
    }

    /** firstBillableMonth() for a connection whose first meter is already loaded. */
    private function firstBillableMonthOf(Connection $connection, ?MeterInstallation $installation): ?CarbonImmutable
    {
        if ($installation === null) {
            return null;
        }
        $months = array_filter([
            $installation->installed_at->format('Y-m'),
            // The starting reading is the one entered then (a connection added by hand for an existing customer
            // starts from the reading entered that day). An imported one dated in the file is that reading's round:
            // its first bill is for the round after (2 November's reading is October's, billed in the sheet), and a
            // meter last read in August is billed from September, every month since in its first bill.
            $installation->initial_reading_on !== null
                ? ReadingRound::roundOf($installation->initial_reading_on)->addMonth()->format('Y-m')
                : $installation->created_at?->timezone(BusinessDate::timezone())->format('Y-m'),
            $connection->connected_at !== null ? CarbonImmutable::parse((string) $connection->connected_at)->format('Y-m') : null,
        ]);

        return CarbonImmutable::createFromFormat('!Y-m', max($months)) ?: null;
    }

    /** @return Collection<int, \stdClass> */
    private function statusEvents(Connection $connection, CarbonInterface $until): Collection
    {
        return DB::table('connection_status_events')->where('connection_id', $connection->id)
            ->whereIn('event_type', ['DISCONNECTION', 'RECONNECTION'])->whereDate('effective_date', '<=', CarbonImmutable::parse($until->toDateString())->endOfMonth()->toDateString())
            ->orderBy('effective_date')->orderBy('id')->get(['event_type', 'effective_date']);
    }

    /**
     * Whether the connection had no supply for the whole month: disconnected on or before the 1st and not
     * reconnected during it. Such a month has no water and no standing fee to bill.
     *
     * @param  Collection<int, \stdClass>|null  $events  the connection's status history, when already loaded
     */
    public function disconnectedAllMonth(Connection $connection, CarbonInterface $month, ?Collection $events = null): bool
    {
        $start = CarbonImmutable::parse($month->toDateString())->startOfMonth();
        $events = ($events ?? $this->statusEvents($connection, $start))
            ->filter(fn ($e) => substr((string) $e->effective_date, 0, 10) <= $start->endOfMonth()->toDateString());
        // A disconnection that takes effect on the 1st leaves the whole month without water.
        $before = $events->filter(fn ($e) => substr((string) $e->effective_date, 0, 10) <= $start->toDateString())->last();

        return $before !== null && $before->event_type === 'DISCONNECTION'
            && $events->filter(fn ($e) => $e->event_type === 'RECONNECTION' && substr((string) $e->effective_date, 0, 10) > $start->toDateString())->isEmpty();
    }

    /** @return numeric-string */
    private function nonNegativeDecimal(string $value, int $scale): string
    {
        try {
            return Decimal::nonNegative($value, $scale);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['currentReading' => 'The reading or charge is outside the database decimal range.']);
        }
    }

    public function createBill(
        MeterReading $reading,
        string $previousReading
    ): Bill {
        return DB::transaction(function () use ($reading, $previousReading) {
            $storedReading = MeterReading::query()->whereKey($reading->id)->firstOrFail();
            $storedInstallation = MeterInstallation::query()->whereKey($storedReading->meter_installation_id)->firstOrFail();
            $storedConnection = Connection::query()->whereKey($storedInstallation->connection_id)->firstOrFail();
            $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $installation = MeterInstallation::query()->whereKey($storedInstallation->id)->lockForUpdate()->firstOrFail();
            $reading = MeterReading::query()->whereKey($storedReading->id)->lockForUpdate()->firstOrFail();

            if ($connection->customer_id !== $customer->id
                || $installation->connection_id !== $connection->id
                || $reading->meter_installation_id !== $installation->id) {
                throw ValidationException::withMessages(['currentReading' => 'Meter reading ownership changed while creating the bill. Please retry.']);
            }
            if (($reading->reading_purpose ?? 'BILLING') !== 'BILLING') {
                throw ValidationException::withMessages(['currentReading' => 'Monitoring readings cannot generate bills.']);
            }

            if ($installation->readings()->where('reading_purpose', 'BILLING')
                ->where('billing_period', '>', $reading->billing_period->toDateString())->exists()) {
                throw ValidationException::withMessages(['currentReading' => 'A later billing reading exists. Use Reading Corrections instead of backdated billing.']);
            }
            $baseline = $installation->readings()->where('reading_purpose', 'BILLING')
                ->where('billing_period', '<', $reading->billing_period->toDateString())
                ->orderByDesc('billing_period')->orderByDesc('id')->lockForUpdate()->first();
            $persistedPrevious = (string) ($baseline->reading_value ?? $installation->initial_reading);
            if (Decimal::compare($this->nonNegativeDecimal($previousReading, 4), $persistedPrevious, 4) !== 0) {
                throw ValidationException::withMessages(['currentReading' => 'Previous reading does not match the persisted billing baseline. Please retry.']);
            }

            $this->periods->assertOpen($reading->billing_period);

            $result = $this->calculate(
                $reading->billing_period,
                $persistedPrevious,
                $reading->reading_value,
                (string) ($connection->tariff_category ?? 'DOMESTIC'),
                $this->monthsCovered($connection, $reading->billing_period),
            );

            $bill = Bill::create([
                'bill_number' => 'BILL-'.$reading->billing_period->format('Ym').'-'.$connection->id,

                'connection_id' => $connection->id,
                'meter_reading_id' => $reading->id,
                'tariff_schedule_id' => $result['tariff_schedule_id'],

                'billing_period' => $reading->billing_period,

                'previous_reading' => $result['previous_reading'],
                'current_reading' => $result['current_reading'],
                'consumption' => $result['consumption'],

                'rate_per_m3' => $result['rate_per_m3'],
                'consumption_charge' => $result['consumption_charge'],
                'standing_fee' => $result['standing_fee'],
                'total_charges' => $result['total_charges'],
                'months_covered' => $result['months_covered'],
                'water_bands' => $result['water_bands'],
                'minimum_top_up' => $result['minimum_top_up'],
                'levies' => $result['levies'],
                'levies_total' => $result['levies_total'],
                'early_discount_amount' => $result['early_discount_amount'],
                'early_discount_by' => $result['early_discount_by'],

                'due_date' => $result['due_date'],
                'status' => Decimal::compare($result['total_charges'], '0.00') === 0 ? 'PAID' : BillStatus::Unpaid->value,
            ]);

            $this->paymentService->applyAvailableCredit($bill);
            $bill->refresh();
            // The bill text and anything else that follows: App\Reactions.
            event(new BillIssued($bill));

            return $bill;
        });
    }
}
