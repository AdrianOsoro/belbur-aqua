<?php

namespace App\Queries;

use App\Enums\BillStatus;
use App\Models\SourceMeter;
use App\Models\TariffSchedule;
use App\Services\BillingService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Where the water went each month, and how the money followed it.
 *
 * Volumes come from the source meters (cumulative readings, so a month's volume is its reading
 * less the previous one) and from customers' bills. The arithmetic matches the workbook's
 * Water_Balance sheet:
 *   transmission loss = extracted − domestic use − bulk supply (the bulk meters in use, added up)
 *   distribution loss = bulk supply − billed to households
 *   total loss        = extracted − domestic use − billed to households
 *   non-revenue water = total loss ÷ extracted
 *
 * Household water is counted by the month it was used, not the month it was billed: a catch-up bill covering
 * several missed months is shared out evenly over them (labelled as shared). Each month then says how far it
 * can be trusted: firm (nearly every connection billed for it from real readings), provisional (with the
 * reasons), or not worked out at all when the source meters were not read for that month alone.
 *
 * @phpstan-type Month array{
 *     period: CarbonImmutable,
 *     extracted: string|null, domestic: string|null, bulk: string|null, billed: string,
 *     transmissionLoss: string|null, distributionLoss: string|null, totalLoss: string|null,
 *     nrw: float|null, nrw3: float|null, complete: bool, hasBills: bool, warnings: list<string>,
 *     billedMeasured: string, billedEstimated: string, billedShared: string,
 *     connectionsBilled: int, connectionsExpected: int, coverage: float|null,
 *     confidence: 'firm'|'provisional'|null, reasons: list<string>
 * }
 */
final class WaterBalance
{
    /** A month is firm with at least this share (%) of connections billed for it... */
    public const FIRM_COVERAGE = 95;

    /** ...and at most this share (%) of its billed water estimated, or shared out from catch-up bills. */
    public const FIRM_ESTIMATED = 10;

    public const FIRM_SHARED = 10;

    /** @var list<array{min: int, max: int|null}> household use per bill, in m³ */
    public const USAGE_BANDS = [
        ['min' => 0, 'max' => 5],
        ['min' => 5, 'max' => 10],
        ['min' => 10, 'max' => 15],
        ['min' => 15, 'max' => 20],
        ['min' => 20, 'max' => 30],
        ['min' => 30, 'max' => null],
    ];

    /** Also count the Google Sheet's bills for the months before the app: withEarlier(). */
    private bool $earlier = false;

    /** @var array<string, array<string, int>> meter code => [period => months its volume covers, when more than one] */
    private array $gaps = [];

    /** @var array<string, array<string, true>> meter code => [period => true]: a first reading with no opening reading */
    private array $startingPoints = [];

    /** @var array<string, string|null> bulk meter code => the first month it was in use; null when never read or fitted */
    private array $inUseFrom = [];

    /** @var array<string, string> meter code => its name inside a sentence */
    private array $names = [];

    /**
     * The same figures with the Google Sheet's bills for the months before the app (SheetHistory), for the app's own
     * charts. Off by default: the regulator's report counts only bills the app issued.
     */
    public function withEarlier(): self
    {
        $with = clone $this;
        $with->earlier = true;

        return $with;
    }

    /**
     * The water balance for each month from $from to $to, oldest first.
     *
     * @return list<Month>
     */
    public function months(CarbonInterface $from, CarbonInterface $to): array
    {
        $from = CarbonImmutable::parse($from->toDateString())->startOfMonth();
        $to = CarbonImmutable::parse($to->toDateString())->startOfMonth();
        // Two months more at the start, for the first months' 3-month figure.
        $start = $from->subMonths(2);
        $volumes = $this->sourceVolumes($to);
        $use = $this->useByMonth($start, $to);
        $expected = $this->connectionsWithWater($start, $to);

        $months = [];
        for ($period = $start; $period->lessThanOrEqualTo($to); $period = $period->addMonth()) {
            $key = $period->toDateString();
            $months[] = $this->balance(
                $period,
                $volumes[SourceMeter::EXTRACTION][$key] ?? null,
                $volumes[SourceMeter::DOMESTIC][$key] ?? null,
                $this->bulk($volumes, $key),
                $use[$key] ?? null,
                $expected[$key] ?? 0,
            );
        }
        // Over three months the dates source meters and customers' meters are read on matter much less.
        foreach ($months as $i => $month) {
            $window = array_slice($months, max(0, $i - 2), 3);
            $known = count($window) === 3 && collect($window)->every(fn ($m) => $m['totalLoss'] !== null && $m['extracted'] !== null);
            $extracted = $known ? collect($window)->reduce(fn ($sum, $m) => Decimal::add($sum, (string) $m['extracted'], 4), '0') : '0';
            $months[$i]['nrw3'] = $known && Decimal::compare($extracted, '0', 4) > 0
                ? round((float) collect($window)->reduce(fn ($sum, $m) => Decimal::add($sum, (string) $m['totalLoss'], 4), '0') / (float) $extracted * 100, 1)
                : null;
        }

        return array_slice($months, 2);
    }

    /**
     * Household water by the month it was used: each bill's water spread evenly over the months it covers
     * (months_covered, ending at its billing month), split into measured and estimated, and how much of it was
     * shared out from a bill covering several months. Bills up to two years later can still cover these months.
     */
    private function householdUse(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        // Nothing is shared back before the first month billed (go-live): the first bills cover the months since
        // the opening readings, and spreading them made months before go-live look billed, with a few m³ set
        // against all the water pumped ("Last 3 months: 49.6%" lost, when it was about 20%).
        $firstBilled = (string) (DB::table('bills')->where('status', '<>', BillStatus::Void->value)->min('billing_period') ?? '1900-01-01');
        $shares = DB::table('bills as b')->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->crossJoin(DB::raw("LATERAL generate_series(CAST(b.billing_period AS DATE) - make_interval(months => GREATEST(b.months_covered, 1) - 1), CAST(b.billing_period AS DATE), interval '1 month') AS gs(month)"))
            ->where('b.status', '<>', BillStatus::Void->value) // as on the finance reports
            ->whereBetween('b.billing_period', [$from->toDateString(), $to->addMonths(24)->toDateString()])
            ->selectRaw('GREATEST(CAST(gs.month AS DATE), CAST(? AS DATE)) AS month, b.connection_id, r.is_estimated, b.months_covered > 1 AND CAST(gs.month AS DATE) > CAST(? AS DATE) AS shared, b.consumption / GREATEST(b.months_covered, 1) AS m3, c.zone', [$firstBilled, $firstBilled]);
        if ($this->earlier) {
            $shares->unionAll(SheetHistory::bills()->whereBetween('h.billing_period', [$from->toDateString(), $to->toDateString()])
                ->selectRaw('h.billing_period AS month, '.SheetHistory::PLACE.', false AS is_estimated, false AS shared, h.consumption AS m3, c.zone'));
        }

        return DB::query()->fromSub($shares, 's')
            ->whereBetween('s.month', [$from->toDateString(), $to->toDateString()]);
    }

    /**
     * Household water by the month it was used (householdUse), added up for each month.
     *
     * @return array<string, array{m3: string, estimated: string, shared: string, connections: int}>
     */
    private function useByMonth(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->householdUse($from, $to)
            ->groupBy('s.month')
            ->selectRaw('s.month, SUM(s.m3) AS m3, COALESCE(SUM(s.m3) FILTER (WHERE s.is_estimated), 0) AS estimated, COALESCE(SUM(s.m3) FILTER (WHERE s.shared), 0) AS shared, COUNT(DISTINCT s.connection_id) AS connections')
            ->get()
            ->mapWithKeys(fn ($row) => [CarbonImmutable::parse((string) $row->month)->toDateString() => [
                'm3' => Decimal::normalize((string) $row->m3, 4), 'estimated' => Decimal::normalize((string) $row->estimated, 4),
                'shared' => Decimal::normalize((string) $row->shared, 4), 'connections' => (int) $row->connections,
            ]])->all();
    }

    /**
     * How many connections had a meter fitted and water on in each month (not disconnected all month): what
     * each month's household water should come from.
     *
     * @return array<string, int>
     */
    private function connectionsWithWater(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $disconnectedAllMonth = "(SELECT e.event_type FROM connection_status_events e WHERE e.connection_id = i.connection_id AND e.event_type IN ('DISCONNECTION', 'RECONNECTION')"
            ." AND CAST(e.effective_date AS DATE) <= CAST(gs.month AS DATE) ORDER BY e.effective_date DESC, e.id DESC LIMIT 1) = 'DISCONNECTION'"
            ." AND NOT EXISTS (SELECT 1 FROM connection_status_events e2 WHERE e2.connection_id = i.connection_id AND e2.event_type = 'RECONNECTION'"
            ." AND CAST(e2.effective_date AS DATE) > CAST(gs.month AS DATE) AND CAST(e2.effective_date AS DATE) < CAST(gs.month AS DATE) + interval '1 month')";

        return DB::query()->fromRaw("generate_series(CAST(? AS DATE), CAST(? AS DATE), interval '1 month') AS gs(month)", [$from->toDateString(), $to->toDateString()])
            ->join('meter_installations as i', fn ($join) => $join->whereRaw("CAST(i.installed_at AS DATE) < CAST(gs.month AS DATE) + interval '1 month'")
                ->whereRaw('(i.removed_at IS NULL OR CAST(i.removed_at AS DATE) >= CAST(gs.month AS DATE))'))
            ->whereRaw("NOT COALESCE(({$disconnectedAllMonth}), false)")
            ->groupBy('gs.month')
            ->selectRaw('CAST(gs.month AS DATE) AS month, COUNT(DISTINCT i.connection_id) AS connections')
            ->pluck('connections', 'month')
            ->mapWithKeys(fn ($count, $month) => [CarbonImmutable::parse((string) $month)->toDateString() => (int) $count])->all();
    }

    /** @return Month */
    public function month(CarbonInterface $period): array
    {
        return $this->months($period, $period)[0];
    }

    /**
     * Money billed for a month's water and how much of it has been paid.
     *
     * @return list<array{period: CarbonImmutable, bills: int, paidBills: int, billed: string, paid: string, outstanding: string, dueBy: CarbonImmutable|null, due: bool, chargePerM3: float|null}>
     */
    public function billing(CarbonInterface $from, CarbonInterface $to): array
    {
        $from = CarbonImmutable::parse($from->toDateString())->startOfMonth();
        $to = CarbonImmutable::parse($to->toDateString())->startOfMonth();
        $perBill = DB::table('bills')
            ->leftJoin('payment_allocations', 'payment_allocations.bill_id', '=', 'bills.id')
            ->where('bills.status', '<>', BillStatus::Void->value)
            ->whereBetween('bills.billing_period', [$from->toDateString(), $to->toDateString()])
            ->groupBy('bills.id', 'bills.billing_period', 'bills.total_charges', 'bills.due_date', 'bills.consumption_charge', 'bills.consumption')
            ->selectRaw('bills.billing_period, bills.total_charges, bills.due_date, bills.consumption_charge, bills.consumption, LEAST(COALESCE(SUM(payment_allocations.amount), 0), bills.total_charges) AS paid');
        if ($this->earlier) {
            $perBill->unionAll(SheetHistory::bills()->whereBetween('h.billing_period', [$from->toDateString(), $to->toDateString()])
                ->selectRaw('h.billing_period, h.total_charges, COALESCE(h.due_on, h.billed_on) AS due_date, h.consumption_charge, h.consumption, h.total_charges - h.unpaid AS paid'));
        }
        $rows = DB::query()->fromSub($perBill, 'b')
            ->groupBy('billing_period')
            ->selectRaw('billing_period, COUNT(*) AS bills, COUNT(*) FILTER (WHERE paid >= total_charges) AS paid_bills, SUM(total_charges) AS billed, SUM(paid) AS paid, MAX(due_date) AS due_by, SUM(consumption_charge) AS water_charge, SUM(consumption) AS m3')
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
                // The last due date of the month's bills: until it has passed, "paid so far" is not a collection rate.
                'dueBy' => $dueBy = ($row?->due_by !== null ? CarbonImmutable::parse((string) $row->due_by) : null),
                // Every bill of the month past its due date: only then is "paid" a collection rate (one rule,
                // used by the tile, the collection chart and the "so far" line).
                'due' => $row !== null && (int) $row->bills > 0 && $dueBy !== null && $dueBy->lt(BusinessDate::today()),
                // The water charge (no standing fees) per m³ billed: what a lost m³ would have earned this month.
                'chargePerM3' => ($row !== null && (float) $row->m3 > 0) ? round((float) $row->water_charge / (float) $row->m3, 2) : null,
            ];
        }

        return $months;
    }

    /**
     * Water billed in a month by zone, largest first.
     *
     * Each zone also gets its use per connection billed: totals alone hid a zone using four times as much per
     * household as another (live data, October 2026).
     *
     * @return list<array{zone: string, m3: string, connections: int, perConnection: float}>
     */
    public function byZone(CarbonInterface $period): array
    {
        $month = CarbonImmutable::parse($period->toDateString())->startOfMonth()->toDateString();
        $bills = DB::table('bills')
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->where('bills.status', '<>', BillStatus::Void->value)
            ->whereDate('bills.billing_period', $month)
            ->select('connections.zone', 'bills.consumption', 'bills.connection_id');
        if ($this->earlier) {
            $bills->unionAll(SheetHistory::bills()->where('h.billing_period', $month)->selectRaw('c.zone, h.consumption, '.SheetHistory::PLACE));
        }

        return array_values(DB::query()->fromSub($bills, 'b')
            ->groupByRaw("COALESCE(NULLIF(TRIM(b.zone), ''), 'No zone')")
            ->selectRaw("COALESCE(NULLIF(TRIM(b.zone), ''), 'No zone') AS zone, SUM(b.consumption) AS m3, COUNT(DISTINCT b.connection_id) AS connections")
            ->orderByDesc('m3')
            ->get()
            ->map(fn ($row) => ['zone' => (string) $row->zone, 'm3' => Decimal::normalize((string) $row->m3, 4), 'connections' => (int) $row->connections,
                'perConnection' => (int) $row->connections > 0 ? round((float) $row->m3 / (int) $row->connections, 1) : 0.0])
            ->all());
    }

    /**
     * How many households fell into each usage band in a month. The bands are the domestic tariff's own brackets,
     * counted over the bills charged under that tariff (so other categories' bills are not called "households at
     * the domestic rate"), with the same inclusive bracket rule as billing; the chart then also says how many
     * households paid each rate. With no such tariff, or one with fewer than three rates, fixed bands are used.
     *
     * @return list<array{label: string, title: string, bills: int, rate: string|null}>
     */
    public function usageBands(CarbonInterface $period): array
    {
        $month = CarbonImmutable::parse($period->toDateString())->startOfMonth();
        try {
            $tariff = app(BillingService::class)->findTariff($month, 'DOMESTIC')->load(['brackets' => fn ($q) => $q->orderBy('min_consumption')]);
        } catch (ValidationException) {
            $tariff = null;
        }
        // (The Sheet's bills carry no tariff, so a month of them is shown in the fixed bands.)
        $sheet = $this->earlier ? SheetHistory::bills()->where('h.billing_period', $month->toDateString())->pluck('h.consumption') : collect();
        $byTariff = $sheet->isEmpty() && $tariff !== null && $tariff->brackets->count() >= 3;
        $consumptions = DB::table('bills')->where('status', '<>', BillStatus::Void->value)
            ->whereDate('billing_period', $month->toDateString())
            ->when($byTariff, fn ($q) => $q->where('tariff_schedule_id', $tariff->id))
            ->pluck('consumption')->merge($sheet)
            ->map(fn ($m3) => Decimal::normalize((string) $m3, 4));

        if (! $byTariff) {
            return array_map(fn (array $band) => [
                'label' => Decimal::quantity((string) $band['min']).($band['max'] === null ? '+' : '–'.Decimal::quantity((string) $band['max'])),
                'title' => $band['max'] === null ? $band['min'].' m³ or more' : ($band['min'] === 0 ? 'Under '.$band['max'].' m³' : $band['min'].' to under '.$band['max'].' m³'),
                'bills' => $consumptions->filter(fn (string $m3) => Decimal::compare($m3, (string) $band['min'], 4) >= 0
                    && ($band['max'] === null || Decimal::compare($m3, (string) $band['max'], 4) < 0))->count(),
                'rate' => null,
            ], self::USAGE_BANDS);
        }

        return array_values($tariff->brackets->map(function ($bracket) use ($consumptions) {
            $min = Decimal::normalize((string) $bracket->min_consumption, 4);
            $max = $bracket->max_consumption === null ? null : Decimal::normalize((string) $bracket->max_consumption, 4);
            $from = Decimal::quantity($min);
            // A bracket ending at 3.9999 reads "0–4" (under 4); one ending at 5 reads "0–5" (up to 5).
            $to = $max === null ? null : Decimal::quantity(str_ends_with($max, '.9999') ? Decimal::add($max, '0.0001', 4) : $max);
            $limit = $max === null ? null : TariffSchedule::bandLimit($max);
            $rate = Decimal::normalize((string) $bracket->rate_per_m3);
            // Whole shillings print without ".00"; a rate such as 162.50 keeps its cents.
            $rateText = str_ends_with($rate, '.00') ? Decimal::format($rate, 0) : Decimal::format($rate);

            return [
                'label' => $to === null ? $from.'+' : $from.'–'.$to,
                'title' => ($limit === null ? $from.' m³ or more' : (Decimal::compare($min, '0', 4) === 0 ? ucfirst($limit) : $from.' to '.$limit)).' (KES '.$rateText.' per m³)',
                'bills' => $consumptions->filter(fn (string $m3) => Decimal::compare($m3, $min, 4) >= 0 && ($max === null || Decimal::compare($m3, $max, 4) <= 0))->count(),
                'rate' => $rate,
            ];
        })->all());
    }

    /**
     * The most recent month with bills or source readings whose reading round is done, so the page opens
     * on complete figures: a month still being read has only some of its bills (one bill made the
     * report open on "Bills paid 0.0%").
     */
    public function latestMonthWithData(): ?CarbonImmutable
    {
        $cap = self::lastCompleteMonth()->toDateString();
        $periods = DB::table('bills')->where('status', '<>', BillStatus::Void->value)->where('billing_period', '<=', $cap)->selectRaw('MAX(billing_period) AS period')
            ->unionAll(DB::table('source_readings')->where('period', '<=', $cap)->selectRaw('MAX(period) AS period'));
        if ($this->earlier) {
            $periods->unionAll(DB::table('sheet_bills')->where('billing_period', '<=', $cap)->selectRaw('MAX(billing_period) AS period'));
        }
        $latest = DB::query()->fromSub($periods, 'latest')->max('period');

        return $latest === null ? null : CarbonImmutable::parse($latest)->startOfMonth();
    }

    /** The last month whose reading round is done: later months have only some of their bills. */
    public static function lastCompleteMonth(): CarbonImmutable
    {
        $previous = BusinessDate::today()->startOfMonth()->subMonth();

        return ReadingRound::isDone($previous) ? $previous : $previous->subMonth();
    }

    /** The first month anything was billed for: go-live. Null before any bill. */
    public static function firstBilledMonth(): ?CarbonImmutable
    {
        $first = DB::table('bills')->where('status', '<>', BillStatus::Void->value)->min('billing_period');

        return $first === null ? null : CarbonImmutable::parse((string) $first)->startOfMonth();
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
        $this->inUseFrom = [];
        $this->names = [];
        foreach ($meters as $meter) {
            $this->names[$meter->code] = Str::lcfirst($meter->name);
            if (in_array($meter->code, SourceMeter::BULK, true)) {
                $this->inUseFrom[$meter->code] = $meter->installed_on?->copy()->startOfMonth()->toDateString() ?? $meter->readings->first()?->period->toDateString();
            }
            $previous = (string) $meter->opening_reading;
            $previousPeriod = null;
            // No opening reading was ever set (0, no install date): the first month counts everything the meter
            // ever measured. For the borehole that put its lifetime total into one month (48,250 m³, "98% lost").
            $unknownStart = $meter->installed_on === null && Decimal::compare((string) $meter->opening_reading, '0', 4) === 0;
            foreach ($meter->readings as $reading) {
                // ... so that first reading is the meter's starting point: water is counted from the month after
                // it (the borehole's first reading, 14,544 in June 2026, showed as June's pumping).
                if ($unknownStart && $previousPeriod === null) {
                    $this->startingPoints[$meter->code][$reading->period->toDateString()] = true;
                    $previous = (string) $reading->reading_value;
                    $previousPeriod = $reading->period->toDateString();

                    continue;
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

    /** Whether a volume says nothing about this month alone: a first reading with no opening one, or several months' water. */
    private function unknownVolume(string $code, string $month): bool
    {
        return isset($this->startingPoints[$code][$month]) || ($this->gaps[$code][$month] ?? 1) > 1;
    }

    /** @return list<string> the bulk supply meters in use in a month: before the second was fitted, the first carried it all */
    private function bulkInUse(string $month): array
    {
        return array_keys(array_filter($this->inUseFrom, fn (?string $from): bool => $from !== null && $from <= $month));
    }

    /**
     * What all the bulk supply meters in use passed in a month; null when one of them has no volume for it (half the
     * water against everyone's bills would look like a gain, not a loss).
     *
     * @param  array<string, array<string, string>>  $volumes
     */
    private function bulk(array $volumes, string $month): ?string
    {
        $total = null;
        foreach ($this->bulkInUse($month) as $code) {
            if (! isset($volumes[$code][$month])) {
                return null;
            }
            $total = Decimal::add($total ?? '0', $volumes[$code][$month], 4);
        }

        return $total;
    }

    /**
     * Each bulk supply line in a month: what left the tanks on it, what its zones were billed, and what was lost on the
     * way. Empty until every line's meter measured that month alone: before that, one meter carried other zones' water.
     *
     * @return list<array{name: string, supplied: string, billed: string, loss: string, percent: float|null}>
     */
    public function lines(CarbonInterface $period): array
    {
        $period = CarbonImmutable::parse($period->toDateString())->startOfMonth();
        $month = $period->toDateString();
        $volumes = $this->sourceVolumes($period);
        $meters = SourceMeter::query()->whereIn('code', SourceMeter::BULK)->whereNotNull('zones')->orderBy('sort_order')->get();
        if ($meters->isEmpty() || $meters->contains(fn (SourceMeter $m): bool => ! isset($volumes[$m->code][$month]) || $this->unknownVolume($m->code, $month))) {
            return [];
        }
        // By letters only, so "Ngondu" and "Ng'ondu" are one zone.
        $key = fn (?string $zone): string => (string) preg_replace('/[^a-z]/', '', Str::lower((string) $zone));
        $billed = [];
        foreach ($this->householdUse($period, $period)->groupBy('s.zone')->selectRaw('s.zone, SUM(s.m3) AS m3')->get() as $row) {
            $billed[$key($row->zone)] = Decimal::add($billed[$key($row->zone)] ?? '0', Decimal::normalize((string) $row->m3, 4), 4);
        }
        if ($billed === []) {
            return [];
        }

        return array_values($meters->map(function (SourceMeter $meter) use ($volumes, $month, $billed, $key): array {
            $supplied = $volumes[$meter->code][$month];
            $use = array_reduce($meter->zones ?? [], fn (string $sum, string $zone): string => Decimal::add($sum, $billed[$key($zone)] ?? '0', 4), '0');
            $loss = Decimal::subtract($supplied, $use, 4);

            return [
                'name' => implode(' / ', $meter->zones ?? []), 'supplied' => $supplied, 'billed' => Decimal::normalize($use, 4), 'loss' => $loss,
                'percent' => Decimal::compare($supplied, '0', 4) > 0 ? round((float) $loss / (float) $supplied * 100, 1) : null,
            ];
        })->all());
    }

    /**
     * @param  array{m3: string, estimated: string, shared: string, connections: int}|null  $use
     * @return Month
     */
    private function balance(CarbonImmutable $period, ?string $extracted, ?string $domestic, ?string $bulk, ?array $use, int $expected): array
    {
        $warnings = [];
        $hasBills = $use !== null;
        $billed = $use['m3'] ?? '0.0000';
        $key = $period->toDateString();
        $bulkMeters = $this->bulkInUse($key);
        foreach ([SourceMeter::EXTRACTION, SourceMeter::DOMESTIC, ...$bulkMeters] as $code) {
            $label = $this->names[$code] ?? Str::lower($code);
            if (isset($this->startingPoints[$code][$key])) {
                $warnings[] = 'This is the '.$label.' meter\'s first reading, its starting point: its water is counted from next month.';
            }
            if (($span = $this->gaps[$code][$key] ?? 1) > 1) {
                $warnings[] = 'The '.$label.' meter\'s reading covers '.$span.' months of water (no reading for '.$period->subMonth()->format('F Y').' or since it was fitted), so no loss is worked out for this month.';
            }
        }
        $used = $domestic ?? '0.0000';
        if ($extracted !== null && $domestic === null) {
            $warnings[] = 'The domestic homestead meter was not read, so its use counts as zero.';
        }

        // A meter's first month without an opening reading is its lifetime total: no loss can be worked out from
        // it (it showed thousands of m³ "lost"), and none from a month with no bills issued yet (all of it "lost").
        // Nor from a source reading covering several months: that pumping set against one month's bills looked
        // like a loss. (Household bills covering several months are shared out by month of use instead.)
        $unknown = fn (string $code): bool => $this->unknownVolume($code, $key);
        $extractedKnown = $extracted !== null && ! $unknown(SourceMeter::EXTRACTION) && ! $unknown(SourceMeter::DOMESTIC);
        $bulkKnown = $bulk !== null && ! collect($bulkMeters)->contains($unknown);
        // One bulk meter never read while the other is: said, or its line's water would count as lost before the tanks.
        foreach ($bulk !== null ? array_keys($this->inUseFrom, null, true) : [] as $code) {
            $warnings[] = 'The '.$this->names[$code].' meter has never been read, so its water is not counted.';
        }
        $transmission = $extractedKnown && $bulkKnown ? Decimal::subtract(Decimal::subtract((string) $extracted, $used, 4), (string) $bulk, 4) : null;
        $distribution = $bulkKnown && $hasBills ? Decimal::subtract((string) $bulk, $billed, 4) : null;
        $total = $extractedKnown && $hasBills ? Decimal::subtract(Decimal::subtract((string) $extracted, $used, 4), $billed, 4) : null;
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

        // How far the month can be trusted (only asked when a loss was worked out at all).
        $reasons = [];
        $coverage = $expected > 0 ? round(($use['connections'] ?? 0) / $expected * 100, 1) : null;
        if ($hasBills && $coverage !== null && $coverage < self::FIRM_COVERAGE) {
            $reasons[] = number_format($use['connections']).' of '.number_format($expected).' connections billed for this month so far.';
        }
        $share = fn (string $part) => Decimal::compare($billed, '0', 4) > 0 ? round((float) $part / (float) $billed * 100, 1) : 0.0;
        if ($hasBills && $share($use['estimated']) > self::FIRM_ESTIMATED) {
            $reasons[] = $share($use['estimated']).'% of the billed water is estimated, not read.';
        }
        if ($hasBills && $share($use['shared']) > self::FIRM_SHARED) {
            $reasons[] = $share($use['shared']).'% of the billed water is shared out from bills covering several months (missed readings), assuming even use.';
        }
        $confidence = $total === null ? null : ($reasons === [] ? 'firm' : 'provisional');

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
            'nrw3' => null,
            'complete' => $extracted !== null,
            'hasBills' => $hasBills,
            'warnings' => $warnings,
            'billedMeasured' => Decimal::subtract($billed, $use['estimated'] ?? '0', 4),
            'billedEstimated' => $use['estimated'] ?? '0.0000',
            'billedShared' => $use['shared'] ?? '0.0000',
            'connectionsBilled' => $use['connections'] ?? 0,
            'connectionsExpected' => $expected,
            'coverage' => $coverage,
            'confidence' => $confidence,
            'reasons' => $reasons,
        ];
    }
}
