<?php

namespace App\Queries;

use App\Models\SourceMeter;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Where the water went each month, and how the money followed it.
 *
 * Volumes come from the source meters (cumulative readings, so a month's volume is its reading
 * less the previous one) and from customers' bills. The arithmetic matches the workbook's
 * Water_Balance sheet:
 *   transmission loss = extracted − domestic use − bulk supply
 *   distribution loss = bulk supply − billed to households
 *   total loss        = extracted − domestic use − billed to households
 *   non-revenue water = total loss ÷ extracted
 *
 * @phpstan-type Month array{
 *     period: CarbonImmutable,
 *     extracted: string|null, domestic: string|null, bulk: string|null, billed: string,
 *     transmissionLoss: string|null, distributionLoss: string|null, totalLoss: string|null,
 *     nrw: float|null, complete: bool, hasBills: bool, warnings: list<string>
 * }
 */
final class WaterBalance
{
    /** @var list<array{min: int, max: int|null, label: string}> household use per bill, in m³ */
    public const USAGE_BANDS = [
        ['min' => 0, 'max' => 5, 'label' => 'Under 5'],
        ['min' => 5, 'max' => 10, 'label' => '5–10'],
        ['min' => 10, 'max' => 15, 'label' => '10–15'],
        ['min' => 15, 'max' => 20, 'label' => '15–20'],
        ['min' => 20, 'max' => 30, 'label' => '20–30'],
        ['min' => 30, 'max' => null, 'label' => '30 or more'],
    ];

    /** @var array<string, array<string, int>> meter code => [period => months its volume covers, when more than one] */
    private array $gaps = [];

    /** @var array<string, array<string, true>> meter code => [period => true]: a first reading with no opening reading */
    private array $startingPoints = [];

    /**
     * The water balance for each month from $from to $to, oldest first.
     *
     * @return list<Month>
     */
    public function months(CarbonInterface $from, CarbonInterface $to): array
    {
        $from = CarbonImmutable::parse($from->toDateString())->startOfMonth();
        $to = CarbonImmutable::parse($to->toDateString())->startOfMonth();
        $volumes = $this->sourceVolumes($to);
        $billed = DB::table('bills')->where('status', '<>', 'VOID') // as on the finance reports
            ->whereBetween('billing_period', [$from->toDateString(), $to->toDateString()])
            ->groupBy('billing_period')
            ->selectRaw('billing_period, COALESCE(SUM(consumption), 0) AS m3')
            ->pluck('m3', 'billing_period')
            ->mapWithKeys(fn ($m3, $period) => [CarbonImmutable::parse($period)->toDateString() => Decimal::normalize((string) $m3, 4)]);
        // A month with no bills has no billing data at all, which is not the same as zero use.

        // Months whose household water sits in a bill covering several months (missed readings): that bill's
        // water lands in its last month only, so neither month can be set against one month of pumping.
        $spread = [];
        // The span runs from the month after the previous billing reading to the bill's month (months_covered
        // leaves out disconnected months, so it cannot be counted back).
        DB::table('bills as b')->where('b.status', '<>', 'VOID')->where('b.months_covered', '>', 1)
            ->where('b.billing_period', '>=', $from->toDateString())->where('b.billing_period', '<=', $to->addMonths(24)->toDateString())
            ->select('b.billing_period', 'b.months_covered')
            ->selectRaw("(SELECT MAX(r.billing_period) FROM meter_readings r JOIN meter_installations mi ON mi.id = r.meter_installation_id WHERE mi.connection_id = b.connection_id AND r.reading_purpose = 'BILLING' AND r.billing_period < b.billing_period) AS previous")
            ->get()
            ->each(function ($bill) use (&$spread): void {
                $last = CarbonImmutable::parse((string) $bill->billing_period)->startOfMonth();
                $first = $bill->previous !== null ? CarbonImmutable::parse((string) $bill->previous)->startOfMonth()->addMonth() : $last->subMonths((int) $bill->months_covered - 1);
                for ($month = $first; $month->lessThanOrEqualTo($last); $month = $month->addMonth()) {
                    $spread[$month->toDateString()] = true;
                }
            });

        $months = [];
        for ($period = $from; $period->lessThanOrEqualTo($to); $period = $period->addMonth()) {
            $key = $period->toDateString();
            $months[] = $this->balance(
                $period,
                $volumes[SourceMeter::EXTRACTION][$key] ?? null,
                $volumes[SourceMeter::DOMESTIC][$key] ?? null,
                $volumes[SourceMeter::BULK_SUPPLY][$key] ?? null,
                $billed[$key] ?? '0.0000',
                $billed->has($key),
                isset($spread[$key]),
            );
        }

        return $months;
    }

    /** @return Month */
    public function month(CarbonInterface $period): array
    {
        return $this->months($period, $period)[0];
    }

    /**
     * Money billed for a month's water and how much of it has been paid.
     *
     * @return list<array{period: CarbonImmutable, bills: int, paidBills: int, billed: string, paid: string, outstanding: string}>
     */
    public function billing(CarbonInterface $from, CarbonInterface $to): array
    {
        $from = CarbonImmutable::parse($from->toDateString())->startOfMonth();
        $to = CarbonImmutable::parse($to->toDateString())->startOfMonth();
        $perBill = DB::table('bills')
            ->leftJoin('payment_allocations', 'payment_allocations.bill_id', '=', 'bills.id')
            ->where('bills.status', '<>', 'VOID')
            ->whereBetween('bills.billing_period', [$from->toDateString(), $to->toDateString()])
            ->groupBy('bills.id', 'bills.billing_period', 'bills.total_charges')
            ->selectRaw('bills.billing_period, bills.total_charges, LEAST(COALESCE(SUM(payment_allocations.amount), 0), bills.total_charges) AS paid');
        $rows = DB::query()->fromSub($perBill, 'b')
            ->groupBy('billing_period')
            ->selectRaw('billing_period, COUNT(*) AS bills, COUNT(*) FILTER (WHERE paid >= total_charges) AS paid_bills, SUM(total_charges) AS billed, SUM(paid) AS paid')
            ->get()->keyBy(fn ($row) => CarbonImmutable::parse($row->billing_period)->toDateString());

        $months = [];
        for ($period = $from; $period->lessThanOrEqualTo($to); $period = $period->addMonth()) {
            $row = $rows[$period->toDateString()] ?? null;
            $billedAmount = Decimal::normalize((string) ($row->billed ?? '0'));
            $paid = Decimal::normalize((string) ($row->paid ?? '0'));
            $months[] = [
                'period' => $period,
                'bills' => (int) ($row->bills ?? 0),
                'paidBills' => (int) ($row->paid_bills ?? 0),
                'billed' => $billedAmount,
                'paid' => $paid,
                'outstanding' => Decimal::subtract($billedAmount, $paid),
            ];
        }

        return $months;
    }

    /**
     * Water billed in a month by zone, largest first.
     *
     * @return list<array{zone: string, m3: string, connections: int}>
     */
    public function byZone(CarbonInterface $period): array
    {
        return array_values(DB::table('bills')
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->where('bills.status', '<>', 'VOID')
            ->whereDate('bills.billing_period', CarbonImmutable::parse($period->toDateString())->startOfMonth()->toDateString())
            ->groupByRaw("COALESCE(NULLIF(TRIM(connections.zone), ''), 'No zone')")
            ->selectRaw("COALESCE(NULLIF(TRIM(connections.zone), ''), 'No zone') AS zone, SUM(bills.consumption) AS m3, COUNT(DISTINCT bills.connection_id) AS connections")
            ->orderByDesc('m3')
            ->get()
            ->map(fn ($row) => ['zone' => (string) $row->zone, 'm3' => Decimal::normalize((string) $row->m3, 4), 'connections' => (int) $row->connections])
            ->all());
    }

    /**
     * How many households fell into each usage band in a month.
     *
     * @return list<array{label: string, bills: int}>
     */
    public function usageBands(CarbonInterface $period): array
    {
        $consumptions = DB::table('bills')->where('status', '<>', 'VOID')
            ->whereDate('billing_period', CarbonImmutable::parse($period->toDateString())->startOfMonth()->toDateString())
            ->pluck('consumption')
            ->map(fn ($m3) => Decimal::normalize((string) $m3, 4));

        $bands = [];
        foreach (self::USAGE_BANDS as $band) {
            $bands[] = ['label' => $band['label'], 'bills' => $consumptions->filter(fn (string $m3) => Decimal::compare($m3, (string) $band['min'], 4) >= 0
                && ($band['max'] === null || Decimal::compare($m3, (string) $band['max'], 4) < 0))->count()];
        }

        return $bands;
    }

    /**
     * The most recent month with bills or source readings whose reading round is done, so the page opens
     * on complete figures: a month still being read has only some of its bills (one bill made the
     * report open on "Bills paid 0.0%").
     */
    public function latestMonthWithData(): ?CarbonImmutable
    {
        $previous = BusinessDate::today()->startOfMonth()->subMonth();
        $cap = (ReadingRound::isDone($previous) ? $previous : $previous->subMonth())->toDateString();
        $latest = DB::query()->fromSub(
            DB::table('bills')->where('status', '<>', 'VOID')->where('billing_period', '<=', $cap)->selectRaw('MAX(billing_period) AS period')
                ->unionAll(DB::table('source_readings')->where('period', '<=', $cap)->selectRaw('MAX(period) AS period')),
            'latest',
        )->max('period');

        return $latest === null ? null : CarbonImmutable::parse($latest)->startOfMonth();
    }

    /**
     * Each source meter's volume per month: that month's reading less the previous reading
     * (or the opening reading for the first month).
     *
     * @return array<string, array<string, string>> meter code => [period => m³]
     */
    private function sourceVolumes(CarbonImmutable $to): array
    {
        $meters = SourceMeter::query()->with(['readings' => fn ($query) => $query->whereDate('period', '<=', $to->toDateString())->orderBy('period')])->get();
        $volumes = [];
        $this->gaps = [];
        $this->startingPoints = [];
        foreach ($meters as $meter) {
            $previous = (string) $meter->opening_reading;
            $previousPeriod = null;
            // No opening reading was ever set (0, no install date): the first month counts everything the meter
            // ever measured. For the borehole that put its lifetime total into one month (48,250 m³, "98% lost").
            $unknownStart = $meter->installed_on === null && Decimal::compare((string) $meter->opening_reading, '0', 4) === 0;
            foreach ($meter->readings as $reading) {
                if ($unknownStart && $previousPeriod === null) {
                    $this->startingPoints[$meter->code][$reading->period->toDateString()] = true;
                }
                $volumes[$meter->code][$reading->period->toDateString()] = Decimal::subtract((string) $reading->reading_value, $previous, 4);
                // A month without a reading puts its pumping into the next reading's volume: say so.
                // The first reading covers the months since the meter was fitted (its opening reading).
                $span = $previousPeriod === null
                    ? ($meter->installed_on !== null && $meter->installed_on->format('Y-m') < $reading->period->format('Y-m')
                        ? (int) round(CarbonImmutable::parse($meter->installed_on->toDateString())->startOfMonth()->diffInMonths($reading->period->copy()->startOfMonth())) + 1 : 1)
                    : (int) round(CarbonImmutable::parse($previousPeriod)->startOfMonth()->diffInMonths($reading->period->copy()->startOfMonth()));
                if ($span > 1) {
                    $this->gaps[$meter->code][$reading->period->toDateString()] = $span;
                }
                $previous = (string) $reading->reading_value;
                $previousPeriod = $reading->period->toDateString();
            }
        }

        return $volumes;
    }

    /** @return Month */
    private function balance(CarbonImmutable $period, ?string $extracted, ?string $domestic, ?string $bulk, string $billed, bool $hasBills, bool $spread = false): array
    {
        $warnings = [];
        $comparable = ! $spread;
        if ($spread) {
            $warnings[] = 'Some household bills cover several months (missed readings), so this month\'s billed water is not one month\'s use: no loss is worked out.';
        }
        foreach ([SourceMeter::EXTRACTION => 'borehole', SourceMeter::DOMESTIC => 'domestic homestead', SourceMeter::BULK_SUPPLY => 'bulk supply'] as $code => $label) {
            if (isset($this->startingPoints[$code][$period->toDateString()])) {
                $warnings[] = 'The '.$label.' meter has no opening reading, so this first month counts everything it ever measured. Set its opening reading on Source readings.';
            }
            if (($span = $this->gaps[$code][$period->toDateString()] ?? 1) > 1) {
                $warnings[] = 'The '.$label.' meter\'s reading covers '.$span.' months of water (no reading for '.$period->subMonth()->format('F Y').' or since it was fitted), so no loss is worked out for this month.';
            }
        }
        $used = $domestic ?? '0.0000';
        if ($extracted !== null && $domestic === null) {
            $warnings[] = 'The domestic homestead meter was not read, so its use counts as zero.';
        }

        // A meter's first month without an opening reading is its lifetime total: no loss can be worked out from
        // it (it showed thousands of m³ "lost"), and none from a month with no bills issued yet (all of it "lost").
        // Nor from a reading covering several months: that pumping set against one month's bills looked like a loss.
        $unknown = fn (string $code) => isset($this->startingPoints[$code][$period->toDateString()]) || ($this->gaps[$code][$period->toDateString()] ?? 1) > 1;
        $extractedKnown = $extracted !== null && ! $unknown(SourceMeter::EXTRACTION) && ! $unknown(SourceMeter::DOMESTIC);
        $bulkKnown = $bulk !== null && ! $unknown(SourceMeter::BULK_SUPPLY);
        $transmission = $extractedKnown && $bulkKnown ? Decimal::subtract(Decimal::subtract((string) $extracted, $used, 4), (string) $bulk, 4) : null;
        $distribution = $bulkKnown && $hasBills && $comparable ? Decimal::subtract((string) $bulk, $billed, 4) : null;
        $total = $extractedKnown && $hasBills && $comparable ? Decimal::subtract(Decimal::subtract((string) $extracted, $used, 4), $billed, 4) : null;
        $nrw = $extractedKnown && Decimal::compare((string) $extracted, '0', 4) > 0 && $total !== null
            ? round((float) $total / (float) $extracted * 100, 1)   // a display percentage, never money
            : null;

        foreach (['transmission loss' => $transmission, 'distribution loss' => $distribution] as $label => $loss) {
            if ($loss !== null && Decimal::compare($loss, '0', 4) < 0) {
                $warnings[] = "Negative {$label}: check this month's readings.";
            }
        }
        // Without a bulk meter the two losses above are unknown, so check the whole balance too.
        if ($total !== null && Decimal::compare($total, '0', 4) < 0 && ($transmission === null || $distribution === null)) {
            $warnings[] = 'More water was billed than was pumped (after the homestead\'s use): check the borehole and homestead readings, and any estimated bills.';
        }

        return [
            'period' => $period,
            'extracted' => $extracted,
            'domestic' => $domestic,
            'bulk' => $bulk,
            'billed' => $billed,
            'transmissionLoss' => $transmission,
            'distributionLoss' => $distribution,
            'totalLoss' => $total,
            'nrw' => $nrw,
            'complete' => $extracted !== null,
            'hasBills' => $hasBills,
            'warnings' => $warnings,
        ];
    }
}
