<?php

namespace App\Queries;

use App\Models\ExpenseCategory;
use App\Models\PlantLogEntry;
use App\Models\ServiceInterruption;
use App\Models\WasrebFigure;
use App\Models\WorkOrder;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The yearly performance indicators WASREB (the Water Services Regulatory Board) ranks water providers on, for a
 * Kenyan financial year (1 July to 30 June), worked out from what the app holds and from the few figures an
 * administrator enters (App\Models\WasrebFigure). Nothing is estimated: an indicator the data cannot support says
 * what is missing instead of showing a number.
 *
 * Definitions, formulas and bands are WASREB's IMPACT Report 18 (FY 2024/25, published June 2026): Table 3.3 (the
 * nine ranked KPIs and their bands, the same in IMPACT 16 and 17) and Annexes 1–3 (the formulas). Bands are those
 * for a small provider (under 5,000 connections). See SOURCES and the notes on each indicator where the report is
 * unclear.
 *
 * The figures reuse the app's own reports so they always agree with them: water from WaterBalance (the Water
 * statistics page), billing and collections from FinancialReports (Financial reports), money out from MoneyFlow.
 *
 * @phpstan-type Indicator array{
 *     key: string, name: string, cluster: string, value: string|null, unit: string, formula: string,
 *     source: string, band: string|null, bands: string, notes: list<string>, missing: list<string>
 * }
 * @phpstan-type MonthRow array{
 *     month: CarbonImmutable, extracted: string|null, domestic: string|null, billedM3: string, waterCounted: bool,
 *     waterBilled: string, feesBilled: string, billed: string, collected: string, om: string, staff: string, notOm: string
 * }
 */
final class WasrebReport
{
    public const SOURCES = [
        'WASREB IMPACT Report 18 (FY 2024/25), Table 3.3 and Annexes 1–3: https://wasreb.go.ke/wp-content/uploads/2026/06/Impact-18-Report.pdf',
        'WASREB IMPACT Report 17 (FY 2023/24), Table 3.3 and Annexes 1–3: https://wasreb.go.ke/wp-content/uploads/2025/06/IMPACT-REPORT-17.pdf',
        'WASREB IMPACT Report 16 (FY 2022/23), Table 3.2: https://wasreb.go.ke/wp-content/uploads/2024/06/Impact-Report-16.pdf',
    ];

    /** Jobs that are a customer's complaint, when recorded by staff against a customer (not raised by the app). */
    public const COMPLAINT_TYPES = ['NO_WATER', 'LOW_PRESSURE', 'WATER_QUALITY', 'LEAK', 'METER_FAULT', 'BILLING_QUERY'];

    public const GOOD = 'Good';

    public const SATISFACTORY = 'Satisfactory';

    public const POOR = 'Poor';

    public function __construct(
        private readonly WaterBalance $water,
        private readonly FinancialReports $finance,
        private readonly MoneyFlow $money,
    ) {}

    /** The financial year today is in, by the year it starts: on 4 December 2026, 2026 (2026/27). */
    public static function currentYear(): int
    {
        $today = BusinessDate::today();

        return $today->month >= 7 ? $today->year : $today->year - 1;
    }

    public static function label(int $year): string
    {
        return $year.'/'.substr((string) ($year + 1), 2);
    }

    /** @return list<int> the years that can be chosen, newest first: from the year before go-live to this one */
    public static function years(): array
    {
        $first = WaterBalance::firstBilledMonth();
        $from = $first === null ? self::currentYear() : min(self::currentYear(), ($first->month >= 7 ? $first->year : $first->year - 1));

        return range(self::currentYear(), $from - 1);
    }

    /**
     * Every indicator for the financial year starting 1 July $year.
     *
     * @return array{
     *     year: int, label: string, first: CarbonImmutable|null, last: CarbonImmutable|null, monthsCounted: int,
     *     period: string, notes: list<string>, indicators: list<Indicator>, months: list<MonthRow>,
     *     figures: array<string, WasrebFigure>, categories: list<array{id: int, name: string, class: string|null, amount: string, plant: bool}>
     * }
     */
    public function forYear(int $year): array
    {
        $fyStart = CarbonImmutable::create($year, 7, 1);
        $fyEnd = CarbonImmutable::create($year + 1, 6, 1);
        // Every month as a plain calendar date in one time zone: the last complete month comes in Nairobi time and
        // go-live in UTC, and comparing the two left November out ("1 November" Nairobi is before 1 November UTC).
        $month = fn (CarbonImmutable $m): CarbonImmutable => CarbonImmutable::parse($m->format('Y-m-01'));
        $goLive = ($first = WaterBalance::firstBilledMonth()) !== null ? $month($first) : null;
        $complete = $month(WaterBalance::lastCompleteMonth());
        $first = $goLive === null ? null : ($goLive->greaterThan($fyStart) ? $goLive : $fyStart);
        $last = $complete->lessThan($fyEnd) ? $complete : $fyEnd;
        if ($first === null || $first->greaterThan($last)) {
            $first = $last = null;
        }
        $count = $first === null || $last === null ? 0 : (int) round($first->diffInMonths($last)) + 1;

        $notes = [];
        if ($count === 0) {
            $notes[] = $goLive === null || $goLive->greaterThan($fyEnd)
                ? 'The app holds no bills for '.self::label($year).': it was not in use yet.'
                : 'No month of '.self::label($year).' is complete yet: meters are still being read.';
        } else {
            if ($first->greaterThan($fyStart)) {
                $notes[] = 'The app\'s first bills are for '.$goLive->format('F Y').', so earlier months are not counted.';
            }
            if ($last->lessThan($fyEnd)) {
                $notes[] = 'The year is not over: figures run to the end of '.$last->format('F Y').' and will change.';
            }
            if ($count < 12) {
                $notes[] = 'WASREB needs all 12 months; this covers '.$count.'.';
            }
        }

        $figures = WasrebFigure::query()->with('recorder:id,name')->where('financial_year', $year)->get()->keyBy('figure')->all();
        $months = $count > 0 ? $this->months($first, $last) : [];
        $categories = $this->categories($first, $last);
        $connections = $last !== null ? $this->connectionsAt($last->endOfMonth()) : ['active' => 0, 'metered' => 0, 'zones' => []];
        $period = $count > 0 ? ($count > 1 ? $first->format('F Y').' to '.$last->format('F Y') : $first->format('F Y')).' ('.$count.' of 12 months)' : 'No months yet';

        $indicators = [
            $this->coverage($figures, $connections, $last),
            $this->waterQuality($figures, $first, $last),
            $this->hoursOfSupply($connections, $first, $last),
            $this->personnel($months, $categories),
            $this->omCoverage($months),
            $this->collection($months),
            $this->nrw($months, $count),
            $this->staffProductivity($figures, $connections, $last),
            $this->metering($connections, $last),
            $this->complaints($first, $last),
        ];

        return ['year' => $year, 'label' => self::label($year), 'first' => $first, 'last' => $last, 'monthsCounted' => $count, 'period' => $period,
            'notes' => $notes, 'indicators' => $indicators, 'months' => $months, 'figures' => $figures, 'categories' => $categories];
    }

    /**
     * Water, billing, collections and spending for each month counted.
     *
     * @return list<MonthRow>
     */
    private function months(CarbonImmutable $first, CarbonImmutable $last): array
    {
        $count = (int) round($first->diffInMonths($last)) + 1;
        $balance = collect($this->water->months($first, $last))->keyBy(fn (array $m): string => $m['period']->format('Y-m'));
        $money = collect($this->finance->billingAndCollections($count, $last))->keyBy(fn (array $m): string => $m['month']->format('Y-m'));
        // Water bills by the month they are for (as on Water statistics), not the month they were issued: in the app's
        // records (dev copy, December 2026) every bill for July to October 2026 was issued in November, when billing in the app began, which
        // put a year's billing outside the months it belongs to (collection efficiency read 369.8%). Fees and
        // adjustments by the month they were charged, as on Financial reports.
        $water = collect($this->water->billing($first, $last))->keyBy(fn (array $m): string => $m['period']->format('Y-m'));
        $classes = ExpenseCategory::query()->pluck('wasreb_class', 'id');

        $rows = [];
        for ($month = $first; $month->lessThanOrEqualTo($last); $month = $month->addMonth()) {
            $key = $month->format('Y-m');
            $w = $balance[$key] ?? null;
            $m = $money[$key] ?? null;
            $waterBilled = Decimal::normalize((string) ($water[$key]['billed'] ?? '0'));
            $feesBilled = $m !== null ? Decimal::add($m['fees'], $m['adjustments']) : '0.00';
            $out = ['om' => '0.00', 'staff' => '0.00', 'notOm' => '0.00'];
            foreach ($this->money->month($month)['out'] as $spent) {
                $class = $classes[(int) substr($spent['key'], strlen('category-'))] ?? null;
                if ($class === 'NOT_OM') {
                    $out['notOm'] = Decimal::add($out['notOm'], $spent['amount']);

                    continue;
                }
                $out['om'] = Decimal::add($out['om'], $spent['amount']);
                if ($class === 'STAFF') {
                    $out['staff'] = Decimal::add($out['staff'], $spent['amount']);
                }
            }
            $rows[] = [
                'month' => $month,
                'extracted' => $w['extracted'] ?? null,
                'domestic' => $w['domestic'] ?? null,
                'billedM3' => $w['billed'] ?? '0.0000',
                // Only a month whose loss the water balance could work out (source meters read for it alone, and bills).
                'waterCounted' => $w !== null && $w['totalLoss'] !== null,
                'waterBilled' => $waterBilled,
                'feesBilled' => $feesBilled,
                'billed' => Decimal::add($waterBilled, $feesBilled),
                'collected' => $m['collected'] ?? '0.00',
            ] + $out;
        }

        return $rows;
    }

    /**
     * Each expense category with what was spent in it over the months counted, for choosing how it counts.
     *
     * @return list<array{id: int, name: string, class: string|null, amount: string, plant: bool}>
     */
    private function categories(?CarbonImmutable $first, ?CarbonImmutable $last): array
    {
        $spent = $first === null || $last === null ? collect() : DB::table('expenses')->whereNull('cancelled_at')
            ->where('spent_on', '>=', $first->toDateString())->where('spent_on', '<', $last->addMonth()->toDateString())
            ->groupBy('expense_category_id')->selectRaw('expense_category_id, SUM(amount) AS amount')->pluck('amount', 'expense_category_id');

        return array_values(ExpenseCategory::query()->orderBy('name')->get()->map(fn (ExpenseCategory $c): array => [
            'id' => $c->id, 'name' => $c->name, 'class' => $c->wasreb_class, 'amount' => Decimal::normalize((string) ($spent[$c->id] ?? '0')), 'plant' => $c->plant_measure !== null,
        ])->all());
    }

    /**
     * Connections with water on at the end of a day, and how many of them had a meter fitted, by zone.
     * A connection is on unless its last disconnection or reconnection by then was a disconnection; one shown as
     * disconnected with no such event at all (brought in that way at go-live) counts as off.
     *
     * @return array{active: int, metered: int, zones: array<string, int>}
     */
    private function connectionsAt(CarbonImmutable $day): array
    {
        $date = $day->toDateString();
        $rows = DB::table('connections as c')
            ->where(fn ($q) => $q->whereNull('c.connected_at')->orWhere('c.connected_at', '<=', $date))
            ->whereRaw("COALESCE((SELECT e.event_type FROM connection_status_events e WHERE e.connection_id = c.id AND e.event_type IN ('DISCONNECTION', 'RECONNECTION') AND e.effective_date <= ? ORDER BY e.effective_date DESC, e.id DESC LIMIT 1),"
                ." CASE WHEN c.status = 'DISCONNECTED' AND NOT EXISTS (SELECT 1 FROM connection_status_events e WHERE e.connection_id = c.id AND e.event_type IN ('DISCONNECTION', 'RECONNECTION')) THEN 'DISCONNECTION' END,"
                ." 'RECONNECTION') <> 'DISCONNECTION'", [$date])
            ->groupByRaw('c.zone')
            ->selectRaw('c.zone, COUNT(*) AS active')
            ->selectRaw('COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM meter_installations i WHERE i.connection_id = c.id AND i.installed_at <= ? AND (i.removed_at IS NULL OR i.removed_at > ?))) AS metered', [$date, $date])
            ->get();

        return [
            'active' => (int) $rows->sum('active'),
            'metered' => (int) $rows->sum('metered'),
            'zones' => $rows->mapWithKeys(fn ($row): array => [(string) ($row->zone ?? '') => (int) $row->active])->all(),
        ];
    }

    /**
     * @param  array<string, WasrebFigure>  $figures
     * @param  array{active: int, metered: int, zones: array<string, int>}  $connections
     * @return Indicator
     */
    private function coverage(array $figures, array $connections, ?CarbonImmutable $last): array
    {
        $population = isset($figures['population_service_area']) ? (string) $figures['population_service_area']->value : null;
        $household = isset($figures['household_size']) ? (string) $figures['household_size']->value : null;
        $missing = [];
        if ($population === null) {
            $missing[] = 'Enter people in the service area.';
        }
        if ($household === null) {
            $missing[] = 'Enter people per household.';
        }
        if ($last === null) {
            $missing[] = 'No complete month yet.';
        }
        $value = null;
        $formula = 'People served ÷ people in the service area. People served = active connections × people per household';
        if ($missing === [] && Decimal::compare((string) $population, '0') > 0) {
            $served = Decimal::multiply((string) $connections['active'], (string) $household);
            $value = self::percent($served, (string) $population);
            $formula .= ': '.number_format($connections['active']).' × '.Decimal::quantity((string) $household, 2).' = '.Decimal::quantity($served, 2).' people; '
                .Decimal::quantity($served, 2).' ÷ '.Decimal::quantity((string) $population, 2).' × 100 = '.$value.'%';
        } elseif ($missing === []) {
            $missing[] = 'People in the service area is entered as 0.';
        }

        return self::indicator('coverage', 'Water coverage', 'Quality of service', $value, '%', $formula,
            'Connections with water on at the end of '.($last?->format('F Y') ?? 'the year').', and the figures entered below.',
            $value === null ? null : self::band($value, good: ['>', '90'], satisfactory: ['>=', '80']), 'Good above 90%, poor below 80%',
            ['WASREB also counts people using kiosks, yard taps and shared connections. The app does not: add them by hand.'],
            $missing);
    }

    /**
     * @param  array<string, WasrebFigure>  $figures
     * @return Indicator
     */
    private function waterQuality(array $figures, ?CarbonImmutable $first, ?CarbonImmutable $last): array
    {
        $tests = $first === null || $last === null ? collect() : PlantLogEntry::query()->whereIn('measure', ['CHLORINE_RESIDUAL', 'E_COLI'])
            ->where('logged_on', '>=', $first->toDateString())->where('logged_on', '<', $last->addMonth()->toDateString())->get();
        $parts = [];
        $missing = [];
        $scores = [];
        foreach (['CHLORINE_RESIDUAL' => ['chlorine_tests_planned', 'Chlorine', '0.4'], 'E_COLI' => ['bacteriological_tests_planned', 'E. coli', '0.6']] as $measure => [$figure, $name, $weight]) {
            $label = $name === 'Chlorine' ? 'chlorine' : $name;
            $done = $tests->where('measure', $measure);
            $conducted = $done->count();
            $within = $done->reject(fn (PlantLogEntry $t): bool => $t->outOfRange())->count();
            $planned = isset($figures[$figure]) ? (string) $figures[$figure]->value : null;
            if ($planned === null) {
                $missing[] = 'Enter '.$label.' tests planned.';

                continue;
            }
            if ($conducted === 0) {
                $missing[] = 'No '.$label.' tests in the plant log.';

                continue;
            }
            if (Decimal::compare($planned, '0') <= 0) {
                $missing[] = $name.' tests planned is entered as 0.';

                continue;
            }
            // Conducted ÷ planned is capped at 100%: WASREB's formula does not say, and more tests than planned
            // should not make up for results outside the norm.
            $done = self::percent((string) $conducted, $planned);
            $doneCapped = Decimal::compare($done, '100', 1) > 0 ? '100.0' : $done;
            $norm = self::percent((string) $within, (string) $conducted);
            $score = Decimal::normalize(Decimal::add(Decimal::multiply('0.6', $doneCapped, 4), Decimal::multiply('0.4', $norm, 4), 4), 1);
            $scores[] = [$weight, $score];
            $parts[] = $name.': 0.6 × '.$doneCapped.'% ('.$conducted.' of '.Decimal::quantity($planned, 2).' planned tests done'.($doneCapped !== $done ? ', capped at 100%' : '').') + 0.4 × '.$norm.'% ('.$within.' of '.$conducted.' within limits) = '.$score;
        }
        $value = null;
        if ($missing === [] && count($scores) === 2) {
            $value = Decimal::normalize(Decimal::add(Decimal::multiply($scores[0][0], $scores[0][1], 4), Decimal::multiply($scores[1][0], $scores[1][1], 4), 4), 1);
            $parts[] = '0.4 × '.$scores[0][1].' + 0.6 × '.$scores[1][1].' = '.$value.'%';
        }

        return self::indicator('water_quality', 'Drinking water quality', 'Quality of service', $value, '%',
            '0.4 × chlorine score + 0.6 × E. coli score. Each score = 0.6 × share of planned tests done + 0.4 × share within limits'.($parts !== [] ? '. '.implode('; ', $parts) : ''),
            'Plant log (limits: chlorine '.PlantLogEntry::MEASURES['CHLORINE_RESIDUAL']['min'].'–'.PlantLogEntry::MEASURES['CHLORINE_RESIDUAL']['max'].' mg/L, E. coli 0), and the tests planned entered below.',
            $value === null ? null : self::band($value, good: ['>', '95'], satisfactory: ['>=', '90']), 'Good above 95%, poor below 90%',
            ['Planned tests are for the whole year, so this stays low until the year ends.'],
            $missing);
    }

    /**
     * Average hours of supply a day, weighted by the active connections in each zone: 24 hours a day less the
     * interruptions recorded for the zone (or the whole network), overlapping ones counted once.
     *
     * @param  array{active: int, metered: int, zones: array<string, int>}  $connections
     * @return Indicator
     */
    private function hoursOfSupply(array $connections, ?CarbonImmutable $first, ?CarbonImmutable $last): array
    {
        if ($first === null || $last === null || $connections['active'] === 0) {
            return self::indicator('hours', 'Hours of supply', 'Quality of service', null, 'hours a day', 'Average hours a day with water, counting each zone by its active connections',
                'Water network → Interruptions.', null, self::HOURS_BANDS, [], ['No complete month yet.']);
        }
        $tz = BusinessDate::timezone();
        $start = CarbonImmutable::parse($first->toDateString(), $tz);
        $end = CarbonImmutable::parse($last->addMonth()->toDateString(), $tz);
        $hoursInPeriod = $start->diffInMinutes($end) / 60;
        $interruptions = ServiceInterruption::query()->whereNull('called_off_at')->where('starts_at', '<', BusinessDate::instant($end))->where('starts_at', '<=', BusinessDate::instant(BusinessDate::now()))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', BusinessDate::instant($start)))->orderBy('starts_at')->get();

        $weighted = 0.0;
        $lostTotal = [];
        foreach ($connections['zones'] as $zone => $active) {
            $spans = [];
            foreach ($interruptions as $interruption) {
                if (! $interruption->affects($zone === '' ? null : $zone)) {
                    continue;
                }
                $from = max($interruption->starts_at->getTimestamp(), $start->getTimestamp());
                $to = min(($interruption->ended_at ?? BusinessDate::now())->getTimestamp(), $end->getTimestamp(), BusinessDate::now()->getTimestamp());
                if ($to > $from) {
                    $spans[] = [$from, $to];
                }
            }
            $lost = self::mergedSeconds($spans) / 3600;
            $lostTotal[$zone === '' ? 'No zone' : $zone] = $lost;
            $weighted += 24 * (1 - $lost / $hoursInPeriod) * $active;
        }
        // Hours are a display figure, never money: a float is fine here.
        $value = number_format($weighted / $connections['active'], 1, '.', '');
        $lostText = collect($lostTotal)->filter(fn (float $h): bool => $h > 0)->map(fn (float $h, string $zone): string => $zone.' '.number_format($h, 1).' h')->implode(', ');

        return self::indicator('hours', 'Hours of supply', 'Quality of service', $value, 'hours a day',
            'Average hours a day with water, counting each zone by its active connections. A zone\'s hours = 24 × (1 − hours without water ÷ '.number_format($hoursInPeriod, 0).' hours in these months). '
                .($lostText === '' ? 'No interruptions recorded, so 24 hours a day.' : 'Hours without water: '.$lostText.'. Result: '.$value.' hours a day.'),
            'Water network → Interruptions ('.$interruptions->count().' in these months), and active connections at the end of '.$last->format('F Y').'.',
            self::band($value, good: ['>=', '17'], satisfactory: ['>=', '12']), self::HOURS_BANDS,
            [...($interruptions->isEmpty() && ServiceInterruption::query()->doesntExist() ? ['No interruption has ever been recorded. Check this before reporting 24 hours a day.'] : []),
                'Water cuts and rationing that nobody recorded are counted as hours with water.',
                'Limits are for a provider serving under 100,000 people. Between 16 and 17 hours, where WASREB gives no band, shows as satisfactory.'],
            []);
    }

    private const HOURS_BANDS = 'Good 17 or more, poor below 12';

    /**
     * @param  list<MonthRow>  $months
     * @param  list<array{id: int, name: string, class: string|null, amount: string, plant: bool}>  $categories
     * @return Indicator
     */
    private function personnel(array $months, array $categories): array
    {
        $om = self::sum($months, 'om');
        $staff = self::sum($months, 'staff');
        $staffCategories = array_values(array_filter($categories, fn (array $c): bool => $c['class'] === 'STAFF'));
        $missing = [];
        if ($months === []) {
            $missing[] = 'No complete month yet.';
        } elseif ($staffCategories === []) {
            $missing[] = 'Mark which expenses are staff costs.';
        } elseif (Decimal::compare($om, '0') <= 0) {
            $missing[] = 'No expenses recorded.';
        }
        $value = $missing === [] ? self::percent($staff, $om) : null;

        return self::indicator('personnel', 'Personnel expenditure (share of O&M costs)', 'Economic efficiency', $value, '%',
            'Staff costs ÷ running costs (O&M)'.($value !== null ? ': KES '.Decimal::format($staff).' ÷ KES '.Decimal::format($om).' × 100 = '.$value.'%' : ''),
            'Money flow → Expenses'.($staffCategories !== [] ? '. Staff costs: '.implode(', ', array_column($staffCategories, 'name')) : '').'.',
            $value === null ? null : self::band($value, good: ['<', '40'], satisfactory: ['<=', '45']), 'Good below 40%, poor above 45%',
            ['Staff costs include pay, allowances, pensions, statutory contributions, leave, bonuses, gratuity and training. Only expenses recorded in the app are counted.'],
            $missing);
    }

    /**
     * @param  list<MonthRow>  $months
     * @return Indicator
     */
    private function omCoverage(array $months): array
    {
        $billed = self::sum($months, 'billed');
        $om = self::sum($months, 'om');
        $missing = [];
        if ($months === []) {
            $missing[] = 'No complete month yet.';
        } elseif (Decimal::compare($om, '0') <= 0) {
            $missing[] = 'No expenses recorded.';
        }
        $value = $missing === [] ? self::percent($billed, $om) : null;
        $notOm = self::sum($months, 'notOm');

        return self::indicator('om_coverage', 'O&M cost coverage', 'Economic efficiency', $value, '%',
            'Billed ÷ running costs (O&M)'.($value !== null ? ': KES '.Decimal::format($billed).' ÷ KES '.Decimal::format($om).' × 100 = '.$value.'%' : ''),
            'Water bills, fees and adjustments for these months, and Money flow → Expenses without those marked not O&M'
                .(Decimal::compare($notOm, '0') > 0 ? ' (KES '.Decimal::format($notOm).' left out)' : '').'.',
            $value === null ? null : self::band($value, good: ['>=', '150'], satisfactory: ['>=', '100']), 'Good 150% or more, poor below 100%',
            ['Uses money billed, not money collected. Expenses missing from the app make this look better than it is.'],
            $missing);
    }

    /**
     * @param  list<MonthRow>  $months
     * @return Indicator
     */
    private function collection(array $months): array
    {
        $billed = self::sum($months, 'billed');
        $collected = self::sum($months, 'collected');
        $missing = [];
        if ($months === []) {
            $missing[] = 'No complete month yet.';
        } elseif (Decimal::compare($billed, '0') <= 0) {
            $missing[] = 'Nothing billed.';
        }
        $value = $missing === [] ? self::percent($collected, $billed) : null;
        $notes = ['Billed is water bills, fees and adjustments for these months. Collected is payments received in them, less reversed ones.'];
        if ($value !== null && Decimal::compare($value, '100', 1) > 0) {
            $notes[] = 'Above 100% because some payments were for debts from before the app.';
        }

        return self::indicator('collection', 'Revenue collection efficiency', 'Economic efficiency', $value, '%',
            'Collected ÷ billed'.($value !== null ? ': KES '.Decimal::format($collected).' ÷ KES '.Decimal::format($billed).' × 100 = '.$value.'%' : ''),
            'Water statistics and Financial reports.',
            $value === null ? null : self::band($value, good: ['>', '95'], satisfactory: ['>=', '85']), 'Good above 95%, poor below 85%',
            $notes, $missing);
    }

    /**
     * @param  list<MonthRow>  $months
     * @return Indicator
     */
    private function nrw(array $months, int $count): array
    {
        $counted = array_values(array_filter($months, fn (array $m): bool => $m['waterCounted']));
        $extracted = self::sum($counted, 'extracted', 4);
        $domestic = self::sum($counted, 'domestic', 4);
        $billed = self::sum($counted, 'billedM3', 4);
        $missing = [];
        if ($counted === [] || Decimal::compare($extracted, '0', 4) <= 0) {
            $missing[] = 'No month has both source meter readings and bills.';
        }
        $value = $missing === [] ? self::percent(Decimal::subtract($extracted, $billed, 4), $extracted) : null;
        $notes = [];
        if ($value !== null) {
            $losses = self::percent(Decimal::subtract(Decimal::subtract($extracted, $domestic, 4), $billed, 4), $extracted);
            $notes[] = 'Leaving out the homestead\'s unbilled use, water lost is '.$losses.'%, as on Water statistics. WASREB\'s report describes this indicator both ways: ask which one they want.';
        }
        if ($value !== null && Decimal::compare($value, '0', 1) < 0) {
            $notes[] = 'More water was billed than produced. Check the borehole readings before using this.';
        }
        if ($counted !== [] && count($counted) < $count) {
            $skipped = array_values(array_filter($months, fn (array $m): bool => ! $m['waterCounted']));
            $notes[] = 'Counted '.count($counted).' of '.$count.' months: '.implode(', ', array_map(fn (array $m): string => $m['month']->format('F Y'), $skipped)).' had no source meter readings of its own, or no bills.';
        }

        return self::indicator('nrw', 'Non-revenue water', 'Operational sustainability', $value, '%',
            '(Water produced − water billed) ÷ water produced'.($value !== null ? ': ('.Decimal::quantity($extracted, 2).' − '.Decimal::quantity($billed, 2).') m³ ÷ '.Decimal::quantity($extracted, 2).' m³ × 100 = '.$value.'%' : ''),
            'Water statistics: borehole readings and customers\' bills. The homestead used '.Decimal::quantity($domestic, 2).' m³.',
            // Below zero is more water billed than produced: wrong readings, not a good year.
            $value === null || Decimal::compare($value, '0', 1) < 0 ? null : self::band($value, good: ['<', '20'], satisfactory: ['<=', '25']), 'Good below 20%, poor above 25%',
            $notes, $missing);
    }

    /**
     * @param  array<string, WasrebFigure>  $figures
     * @param  array{active: int, metered: int, zones: array<string, int>}  $connections
     * @return Indicator
     */
    private function staffProductivity(array $figures, array $connections, ?CarbonImmutable $last): array
    {
        $staff = isset($figures['staff']) ? (string) $figures['staff']->value : null;
        $missing = [];
        if ($staff === null) {
            $missing[] = 'Enter number of staff.';
        }
        if ($last === null || $connections['active'] === 0) {
            $missing[] = 'No active connections yet.';
        }
        $value = $missing === [] ? self::percent(Decimal::multiply((string) $staff, '10', 6), (string) $connections['active']) : null; // × 1,000 = × 10 × 100

        return self::indicator('staff', 'Staff productivity', 'Operational sustainability', $value, 'staff per 1,000 connections',
            'Staff ÷ active connections × 1,000'.($value !== null ? ': '.Decimal::quantity((string) $staff, 2).' ÷ '.number_format($connections['active']).' × 1,000 = '.$value : ''),
            'Staff entered below, and active connections at the end of '.($last?->format('F Y') ?? 'the year').'.',
            $value === null ? null : self::band($value, good: ['<', '7'], satisfactory: ['<=', '11']), 'Good below 7, poor above 11',
            ['Limits are for a small provider serving fewer than 3 towns. With 3 or more: good below 9, poor above 14.'],
            $missing);
    }

    /**
     * @param  array{active: int, metered: int, zones: array<string, int>}  $connections
     * @return Indicator
     */
    private function metering(array $connections, ?CarbonImmutable $last): array
    {
        $value = $last !== null && $connections['active'] > 0 ? self::percent((string) $connections['metered'], (string) $connections['active']) : null;

        return self::indicator('metering', 'Metering ratio', 'Operational sustainability', $value, '%',
            'Active connections with a meter ÷ active connections'.($value !== null ? ': '.number_format($connections['metered']).' ÷ '.number_format($connections['active']).' × 100 = '.$value.'%' : ''),
            'Connections with water on at the end of '.($last?->format('F Y') ?? 'the year').'.',
            $value === null ? null : ($connections['metered'] === $connections['active'] ? self::GOOD : self::band($value, good: ['>=', '100'], satisfactory: ['>=', '95'])),
            'Good 100%, poor below 95%',
            ['Connections already disconnected when the app started count as not active.'],
            $value === null ? ['No active connections yet.'] : []);
    }

    /**
     * Complaints are not one of WASREB's nine ranked indicators (complaint handling is part of its governance
     * assessment), but the return asks about them: reported here as counts.
     *
     * @return Indicator
     */
    private function complaints(?CarbonImmutable $first, ?CarbonImmutable $last): array
    {
        $types = implode(', ', array_map(fn (string $t): string => strtolower(WorkOrder::TYPES[$t]), self::COMPLAINT_TYPES));
        if ($first === null || $last === null) {
            return self::indicator('complaints', 'Complaints resolved', 'Reported, not ranked', null, '%', 'Resolved ÷ received',
                'Jobs.', null, 'Not ranked by WASREB', [], ['No complete month yet.']);
        }
        $tz = BusinessDate::timezone();
        // created_at holds UTC without a zone: the months are Nairobi months.
        $from = CarbonImmutable::parse($first->toDateString(), $tz)->utc()->format('Y-m-d H:i:s');
        $to = CarbonImmutable::parse($last->addMonth()->toDateString(), $tz)->utc()->format('Y-m-d H:i:s');
        $row = DB::table('work_orders')->whereIn('type', self::COMPLAINT_TYPES)->whereNull('source')->whereNotNull('customer_id')
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw("COUNT(*) AS received, COUNT(*) FILTER (WHERE status = 'DONE') AS resolved, COUNT(*) FILTER (WHERE status = 'CANCELLED') AS cancelled")
            ->selectRaw("AVG(EXTRACT(EPOCH FROM (completed_at - created_at)) / 86400) FILTER (WHERE status = 'DONE' AND completed_at IS NOT NULL) AS days")
            ->first();
        $received = (int) ($row->received ?? 0);
        $resolved = (int) ($row->resolved ?? 0);
        $value = $received > 0 ? self::percent((string) $resolved, (string) $received) : null;
        $notes = ['Counts jobs staff recorded for a customer: '.$types.'.'];
        if ($received > 0) {
            $notes[] = number_format($received).' received, '.number_format($resolved).' resolved, '.number_format((int) $row->cancelled).' cancelled, '.number_format($received - $resolved - (int) $row->cancelled).' still open'
                .($row->days !== null ? '. Average time to resolve: '.number_format((float) $row->days, 1).' days.' : '.');
        }

        return self::indicator('complaints', 'Complaints resolved', 'Reported, not ranked', $value, '%',
            'Resolved ÷ received'.($value !== null ? ': '.$resolved.' ÷ '.$received.' × 100 = '.$value.'%' : ''),
            'Jobs recorded in these months.', null, 'Not ranked by WASREB',
            $notes, $received === 0 ? ['No complaints recorded.'] : []);
    }

    /**
     * @param  list<string>  $notes
     * @param  list<string>  $missing
     * @return Indicator
     */
    private static function indicator(string $key, string $name, string $cluster, ?string $value, string $unit, string $formula, string $source, ?string $band, string $bands, array $notes, array $missing): array
    {
        return ['key' => $key, 'name' => $name, 'cluster' => $cluster, 'value' => $value, 'unit' => $unit, 'formula' => $formula, 'source' => $source,
            'band' => $band, 'bands' => $bands, 'notes' => $notes, 'missing' => $missing];
    }

    /**
     * WASREB's band for a value: good when it passes $good, satisfactory when it passes $satisfactory, else poor.
     *
     * The operators carry the direction: ['<', '20'] for NRW, where lower is better.
     *
     * @param  array{0: string, 1: string}  $good  [operator, threshold]
     * @param  array{0: string, 1: string}  $satisfactory
     */
    public static function band(string $value, array $good, array $satisfactory): string
    {
        $passes = function (array $rule) use ($value): bool {
            $c = Decimal::compare($value, $rule[1], 4);

            return match ($rule[0]) {
                '>' => $c > 0, '>=' => $c >= 0, '<' => $c < 0, '<=' => $c <= 0,
                default => false,
            };
        };

        return $passes($good) ? self::GOOD : ($passes($satisfactory) ? self::SATISFACTORY : self::POOR);
    }

    /** $part ÷ $whole × 100, to one decimal (rounded half away from zero), in exact decimals. */
    public static function percent(string $part, string $whole): string
    {
        return Decimal::normalize(bcdiv(Decimal::multiply($part, '100', 6), Decimal::normalize($whole, 6), 6), 1);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private static function sum(array $rows, string $field, int $scale = 2): string
    {
        return array_reduce($rows, fn (string $total, array $row): string => Decimal::add($total, (string) ($row[$field] ?? '0'), $scale), Decimal::normalize('0', $scale));
    }

    /**
     * Seconds covered by a set of [from, to] spans, overlaps counted once.
     *
     * @param  list<array{0: int, 1: int}>  $spans
     */
    private static function mergedSeconds(array $spans): int
    {
        usort($spans, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $total = 0;
        $current = null;
        foreach ($spans as [$from, $to]) {
            if ($current !== null && $from <= $current[1]) {
                $current[1] = max($current[1], $to);

                continue;
            }
            if ($current !== null) {
                $total += $current[1] - $current[0];
            }
            $current = [$from, $to];
        }

        return $total + ($current !== null ? $current[1] - $current[0] : 0);
    }
}
