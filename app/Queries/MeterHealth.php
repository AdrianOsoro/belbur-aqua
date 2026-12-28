<?php

namespace App\Queries;

use App\Enums\BillStatus;
use App\Models\MissedReading;
use App\Models\WorkOrder;
use App\Support\BusinessDate;
use App\Support\MeterInUse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every meter on a connection, for Water network → Meter health: how long it has been in use, the water it has
 * measured, its customer's use over the last months, and any sign of a fault. Age is only shown, never a reason to
 * act: a meter is replaced when it has a fault. Reads only.
 */
final class MeterHealth
{
    /**
     * The day the meter on an installation (i, not removed) came into use: its first installation anywhere, or the day
     * it replaced another before the app. (The import dated that meter from the start of the connection.)
     */
    public const SINCE = "COALESCE(
        (SELECT MAX(e.happened_on) FROM sheet_events e JOIN connections ec ON ec.customer_id = e.customer_id WHERE ec.id = i.connection_id AND e.kind = 'meter' AND e.happened_on >= i.installed_at),
        (SELECT MIN(f.installed_at) FROM meter_installations f WHERE f.meter_id = i.meter_id))";

    /** Months of use shown for each meter. */
    public const MONTHS = 6;

    /** Months in a row without water before a meter is worth a look: one can be a customer away from home. */
    public const DRY_MONTHS = 2;

    /** Age bands in whole months: from, up to (not including), label. */
    private const AGES = [[0, 6, 'Under 6 months'], [6, 12, '6–12 months'], [12, 24, '1–2 years'], [24, 36, '2–3 years'], [36, 60, '3–5 years'], [60, 120, '5–10 years'], [120, null, 'Over 10 years']];

    private const JOBS = ['METER_FAULT', 'METER_CHECK', 'TAMPERING'];

    private const UNREADABLE = [...MissedReading::METER_FAULTS, 'DIAL_UNREADABLE'];

    /** What meter-health (belbur-aqua-rust, optional) adds to the signs found here. */
    private const SCORED_SIGNS = ['fell_against_zone', 'swapped_digit_questions'];

    /** @return list<CarbonImmutable> the months of use shown, oldest first: up to the latest month with a bill */
    public function months(): array
    {
        $latest = DB::query()->fromSub(
            DB::table('bills')->where('status', '<>', BillStatus::Void->value)->selectRaw('MAX(billing_period) AS period')
                ->unionAll(DB::table('sheet_bills')->selectRaw('MAX(billing_period) AS period')), 'latest')->max('period');
        $last = $latest === null ? BusinessDate::today()->startOfMonth() : CarbonImmutable::parse((string) $latest)->startOfMonth();

        return array_map(fn (int $back): CarbonImmutable => $last->subMonths($back), range(self::MONTHS - 1, 0));
    }

    /** @return Collection<int, MeterInUse> by meter number */
    public function meters(): Collection
    {
        $rows = DB::table('meter_installations as i')->whereNull('i.removed_at')
            ->join('meters as m', 'm.id', '=', 'i.meter_id')->join('connections as c', 'c.id', '=', 'i.connection_id')->join('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->orderBy('m.meter_number')->orderBy('i.id')
            ->select('i.id', 'i.connection_id', 'i.installed_at', 'i.initial_reading', 'm.meter_number', 'c.connection_number', 'c.zone', 'c.status', 'cu.id as customer_id', 'cu.name')
            ->selectRaw(self::SINCE.' AS since')
            ->selectRaw('(SELECT r.reading_value FROM meter_readings r WHERE r.meter_installation_id = i.id AND NOT r.is_estimated ORDER BY r.reading_date DESC, r.id DESC LIMIT 1) AS dial')
            ->get();
        $months = $this->months();
        $use = $this->use($months[0]);
        $jobs = $this->jobs();
        $missed = $this->missed();
        $scored = $this->scored();
        $today = BusinessDate::today();

        return $rows->map(function (\stdClass $row) use ($months, $use, $jobs, $missed, $scored, $today): MeterInUse {
            $since = CarbonImmutable::parse((string) $row->since)->startOfDay();
            // Bills from before this meter was fitted belong to the one before it.
            $from = $since->format('Y-m');
            $own = array_filter($use[(int) $row->connection_id] ?? [], fn (string $month): bool => $month >= $from, ARRAY_FILTER_USE_KEY);
            $shown = array_map(fn (CarbonImmutable $month): ?float => $own[$month->format('Y-m')]['m3'] ?? null, $months);
            $known = array_values(array_filter($shown, fn (?float $m3): bool => $m3 !== null));
            $active = $row->status === 'ACTIVE';

            return new MeterInUse(
                installation_id: (int) $row->id, meter_number: (string) $row->meter_number, connection_number: (string) $row->connection_number,
                customer_id: (int) $row->customer_id, customer_name: (string) $row->name, zone: filled($row->zone) ? (string) $row->zone : null, active: $active,
                since: $since, years: max(0.0, $since->diffInDays($today, false) / 365.25),
                measured: $row->dial === null ? (float) $row->initial_reading : (float) $row->dial,
                use: $shown, average: $known === [] ? null : array_sum($known) / count($known), months: count($known),
                signs: array_values(array_filter([
                    ...($jobs[(int) $row->connection_id] ?? []), $missed[(int) $row->id] ?? null,
                    $active ? $this->dry($own) : null, ...($scored[(int) $row->id] ?? []),
                ])),
            );
        });
    }

    /**
     * How many meters are in each age band, up to the oldest band with any (at least the first four).
     *
     * @param  Collection<int, MeterInUse>  $meters
     * @return array<string, int>
     */
    public static function ages(Collection $meters): array
    {
        $today = BusinessDate::today();
        $months = $meters->map(fn (MeterInUse $m): int => max(0, (int) $m->since->diffInMonths($today)));
        $bands = [];
        foreach (self::AGES as [$from, $to, $label]) {
            $bands[$label] = $months->filter(fn (int $n): bool => $n >= $from && ($to === null || $n < $to))->count();
        }
        $last = array_key_last(array_filter(array_values($bands)));

        return array_slice($bands, 0, max(4, (int) $last + 1), true);
    }

    /** "5 months", "1.6 years" */
    public static function age(float $years): string
    {
        $months = (int) floor($years * 12 + 0.02);

        return match (true) {
            $months < 1 => 'Under a month',
            $months < 12 => $months.($months === 1 ? ' month' : ' months'),
            default => rtrim(rtrim(number_format($years, 1), '0'), '.').(number_format($years, 1) === '1.0' ? ' year' : ' years'),
        };
    }

    /**
     * The months shown, from this one. Older months only say since when a meter has measured nothing, so they are read
     * just for the connections with no water in the months shown: every bill ever made was read on each search.
     *
     * @return array<int, array<string, array{m3: float, estimated: bool}>> connection → month → water a month, oldest first
     */
    private function use(CarbonImmutable $from): array
    {
        $use = $this->bills(fn (Builder $q, string $month, string $connection): Builder => $q->where($month, '>=', $from->toDateString()));
        $wet = array_keys(array_filter($use, fn (array $months): bool => array_filter($months, fn (array $bill): bool => $bill['m3'] > 0 || $bill['estimated']) !== []));
        $dry = DB::table('meter_installations as i')->join('connections as c', 'c.id', '=', 'i.connection_id')->whereNull('i.removed_at')->where('c.status', 'ACTIVE')
            ->pluck('i.connection_id')->map(fn (mixed $id): int => (int) $id)->diff($wet)->values()->all();
        foreach (array_chunk($dry, 1000) as $connections) {
            $use = array_replace($use, $this->bills(fn (Builder $q, string $month, string $connection): Builder => $q->whereIn($connection, $connections)));
        }

        return $use;
    }

    /**
     * @param  \Closure(Builder, string, string): Builder  $only  narrows the Sheet's bills and the app's, given their month and connection columns
     * @return array<int, array<string, array{m3: float, estimated: bool}>>
     */
    private function bills(\Closure $only): array
    {
        $use = [];
        foreach ($only(SheetHistory::usage(), 'h.billing_period', 'h.connection_id')->orderBy('h.billing_period')->get(['h.connection_id', 'h.billing_period', 'h.consumption']) as $bill) {
            /** @var \stdClass $bill */
            $use[(int) $bill->connection_id][substr((string) $bill->billing_period, 0, 7)] = ['m3' => (float) $bill->consumption, 'estimated' => false];
        }
        $bills = $only(DB::table('bills as b')->leftJoin('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')->where('b.status', '<>', BillStatus::Void->value), 'b.billing_period', 'b.connection_id')
            ->orderBy('b.billing_period')->orderBy('b.id')->get(['b.connection_id', 'b.billing_period', 'b.consumption', 'b.months_covered', 'r.is_estimated']);
        foreach ($bills as $bill) {
            // One bill for several months not read: its water is shared out, so it does not look like a busy month.
            $use[(int) $bill->connection_id][substr((string) $bill->billing_period, 0, 7)] = [
                'm3' => (float) $bill->consumption / max(1, (int) $bill->months_covered), 'estimated' => (bool) $bill->is_estimated,
            ];
        }

        return array_map(function (array $months): array {
            ksort($months);

            return $months;
        }, $use);
    }

    /** @param  array<string, array{m3: float, estimated: bool}>  $use  oldest first */
    private function dry(array $use): ?string
    {
        $dry = [];
        foreach (array_reverse($use, true) as $month => $bill) {
            if ($bill['m3'] > 0 || $bill['estimated']) {
                break;
            }
            $dry[] = $month;
        }
        if (count($dry) < self::DRY_MONTHS) {
            return null;
        }

        return 'No water measured since '.CarbonImmutable::parse(end($dry).'-01')->format('F Y').'. Stopped meter, or nobody using water?';
    }

    /** @return array<int, list<string>> connection → its open meter jobs */
    private function jobs(): array
    {
        return DB::table('work_orders')->whereIn('type', self::JOBS)->whereIn('status', WorkOrder::OPEN_STATUSES)->whereNotNull('connection_id')
            // A re-read the app asks for itself checks an unusual bill, not the meter.
            ->where(fn ($q) => $q->where('type', '<>', 'METER_CHECK')->orWhereNull('source'))->orderBy('id')
            ->get(['id', 'connection_id', 'type'])->groupBy('connection_id')
            ->map(fn (Collection $jobs): array => array_values($jobs->map(fn (\stdClass $job): string => 'Open job: '.mb_strtolower(WorkOrder::TYPES[$job->type]).' (JOB-'.str_pad((string) $job->id, 5, '0', STR_PAD_LEFT).').')->all()))->all();
    }

    /** @return array<int, string> installation → why it could not be read, when no real reading has been taken since */
    private function missed(): array
    {
        return DB::table('missed_readings as x')->whereIn('x.reason', self::UNREADABLE)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('meter_readings as r')->whereColumn('r.meter_installation_id', 'x.meter_installation_id')
                ->where('r.is_estimated', false)->whereColumn('r.billing_period', '>=', 'x.billing_period'))
            ->orderBy('x.billing_period')->get(['x.meter_installation_id', 'x.billing_period', 'x.reason'])
            ->mapWithKeys(fn (\stdClass $x): array => [(int) $x->meter_installation_id => MissedReading::REASONS[$x->reason].' ('.CarbonImmutable::parse((string) $x->billing_period)->format('F Y').').'])->all();
    }

    /** @return array<int, list<string>> installation → signs only meter-health can see (use falling while the zone's did not) */
    private function scored(): array
    {
        return DB::table('meter_health_scores')->get(['meter_installation_id', 'reasons'])->mapWithKeys(fn (\stdClass $score): array => [
            (int) $score->meter_installation_id => array_values(array_map(fn (array $r): string => (string) $r['detail'],
                array_filter(json_decode((string) $score->reasons, true) ?: [], fn (array $r): bool => in_array($r['kind'], self::SCORED_SIGNS, true)))),
        ])->all();
    }
}
