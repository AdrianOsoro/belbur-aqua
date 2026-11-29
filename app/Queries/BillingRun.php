<?php

namespace App\Queries;

use App\Enums\BillStatus;
use App\Models\BillingPeriod;
use App\Services\WalkingRouteService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What a billing month looks like: bills issued and connections still awaiting their billing reading. */
final class BillingRun
{
    /**
     * Months with bills, not yet closed, whose reading round is over: they wait to be estimated and closed.
     * The page used to open the new month on its reading day (no bills, every meter "missing") and say nothing
     * of last month, ready to close.
     *
     * @return list<CarbonImmutable> oldest first
     */
    public function readyToClose(): array
    {
        return array_values(DB::table('bills')->where('bills.status', '!=', BillStatus::Void->value)
            ->leftJoin('billing_periods', fn ($join) => $join->whereColumn('billing_periods.period', 'bills.billing_period'))
            ->where(fn ($q) => $q->whereNull('billing_periods.status')->orWhere('billing_periods.status', '!=', 'CLOSED'))
            ->where('bills.billing_period', '>=', BusinessDate::today()->startOfMonth()->subMonthsNoOverflow(12)->toDateString())
            ->distinct()->orderBy('bills.billing_period')->pluck('bills.billing_period')
            ->map(fn ($period) => CarbonImmutable::parse(substr((string) $period, 0, 10), BusinessDate::timezone())->startOfMonth())
            ->filter(fn (CarbonImmutable $month) => ReadingRound::isDone($month))->all());
    }

    /**
     * Bill texts waiting for approval, by bill month, with the earliest due date among them (a text not sent by
     * its bill's due date is dropped).
     *
     * @return Collection<int, \stdClass> period, texts and first_due
     */
    public function heldTextsByMonth(): Collection
    {
        return DB::table('sms_messages')->join('bills', 'bills.id', '=', 'sms_messages.subject_id')
            ->where('sms_messages.kind', 'bill_issued')->where('sms_messages.status', 'HELD')->where('sms_messages.subject_type', 'bill')
            ->groupBy('bills.billing_period')->orderBy('bills.billing_period')
            ->selectRaw('bills.billing_period AS period, COUNT(*) AS texts, MIN(bills.due_date) AS first_due')->get();
    }

    /**
     * @return array{period: string, status: string, bills: int, total_charges: string, billed_connections: int, missing_readings: int, estimated: int, billing_period: BillingPeriod|null}
     */
    public function summary(CarbonInterface $month, bool $includeDisconnected = true): array
    {
        $period = $this->period($month);
        $bills = DB::table('bills')->join('meter_readings as r', 'r.id', '=', 'bills.meter_reading_id')
            ->whereDate('bills.billing_period', $period->toDateString())
            ->selectRaw('COUNT(*) AS bills, COALESCE(SUM(bills.total_charges), 0) AS total, COUNT(DISTINCT bills.connection_id) AS connections')
            ->selectRaw('COUNT(*) FILTER (WHERE r.is_estimated) AS estimated')
            ->first();
        $billingPeriod = BillingPeriod::query()->whereDate('period', $period->toDateString())->first();

        return [
            'period' => $period->toDateString(),
            'status' => $billingPeriod->status ?? 'OPEN',
            'bills' => (int) $bills->bills,
            'total_charges' => Decimal::normalize((string) $bills->total),
            'billed_connections' => (int) $bills->connections,
            'missing_readings' => $this->missingReadingsQuery($period, $includeDisconnected)->count(),
            'estimated' => (int) $bills->estimated,
            'billing_period' => $billingPeriod,
        ];
    }

    /**
     * The month's bills issued on estimated readings.
     *
     * @return LengthAwarePaginator<int, object>
     */
    public function estimatedBills(CarbonInterface $month, int $perPage = 25, string $pageName = 'estimatedPage'): LengthAwarePaginator
    {
        return DB::table('bills')->join('meter_readings as r', 'r.id', '=', 'bills.meter_reading_id')
            ->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->where('r.is_estimated', true)->whereDate('bills.billing_period', $this->period($month)->toDateString())
            ->select('bills.id', 'bills.bill_number', 'bills.consumption', 'bills.total_charges', 'r.estimate_basis', 'connections.connection_number', 'customers.id as customer_id', 'customers.name as customer_name')
            ->orderBy('connections.connection_number')
            ->paginate($perPage, pageName: $pageName);
    }

    /**
     * @param  bool  $includeDisconnected  also connections disconnected during or after the month (billing run only: the agent does not read them)
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function missingReadings(CarbonInterface $month, int $perPage = 25, string $pageName = 'missingPage', bool $includeDisconnected = false): LengthAwarePaginator
    {
        return $this->missingReadingsRows($month, $includeDisconnected)->paginate($perPage, pageName: $pageName);
    }

    /**
     * The first unread meters in walk-list order, without counting them all (the caller has the count from
     * summary()): what the dashboard lists.
     *
     * @return Collection<int, \stdClass>
     */
    public function firstMissingReadings(CarbonInterface $month, int $limit): Collection
    {
        return $this->missingReadingsRows($month)->limit($limit)->get();
    }

    /**
     * The connections still to read for $month, in walk-list order: where "save and open the next meter" goes.
     *
     * @return list<int>
     */
    public function walkListIds(CarbonInterface $month, int $limit = 500): array
    {
        return array_values($this->firstMissingReadings($month, $limit)->map(fn ($row) => (int) $row->id)->all());
    }

    /** The unread meters with what the walk list shows for each, in walk-list order. */
    private function missingReadingsRows(CarbonInterface $month, bool $includeDisconnected = false): Builder
    {
        $period = $this->period($month);
        // Why the meter was not read, when an agent reported it from the walk list.
        $missed = DB::table('missed_readings')->whereColumn('missed_readings.connection_id', 'connections.id')
            ->whereDate('missed_readings.billing_period', $period->toDateString())->latest('missed_readings.id')->limit(1);

        return $this->missingReadingsQuery($period, $includeDisconnected)
            ->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->select('connections.id', 'connections.connection_number', 'connections.status as connection_status', 'connections.zone', 'connections.address', 'customers.id as customer_id', 'customers.name as customer_name', 'customers.customer_number')
            // The installed meter's number: what the agent finds on the plot.
            ->selectSub(DB::table('meter_installations')->join('meters', 'meters.id', '=', 'meter_installations.meter_id')
                ->whereColumn('meter_installations.connection_id', 'connections.id')->whereNull('meter_installations.removed_at')
                ->orderByDesc('meter_installations.id')->limit(1)->select('meters.meter_number'), 'meter_number')
            ->selectSub((clone $missed)->select('missed_readings.reason'), 'missed_reason')
            ->selectSub((clone $missed)->select('missed_readings.notes'), 'missed_notes')
            ->leftJoin('zones', 'zones.name', '=', 'connections.zone')
            // Zone by zone, then the walk inside the zone (WalkingRouteService). The connection number used to
            // decide that, and it is random: "walking order" sent the agent to houses in no order at all.
            ->orderByRaw('zones.sort_order NULLS LAST')->orderBy('connections.zone')
            ->tap(fn (Builder $query) => WalkingRouteService::walkingOrder($query));
    }

    /** @return array<int, int> every connection still missing its billing reading for the month */
    public function missingConnectionIds(CarbonInterface $month): array
    {
        return $this->missingReadingsQuery($this->period($month))->orderBy('connections.id')->pluck('connections.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Active connections of active customers that had a meter installed during the month but have
     * neither a billing reading nor a bill for it.
     */
    private function missingReadingsQuery(CarbonImmutable $period, bool $includeDisconnected = false): Builder
    {
        $start = $period->toDateString();
        $end = $period->endOfMonth()->toDateString();

        return DB::table('connections')
            // A connection disconnected during or after the month still used water in it: it needs a final bill
            // (it used to drop off this list, so that water was never billed).
            ->where(fn (Builder $query) => $query->where('connections.status', 'ACTIVE')
                ->when($includeDisconnected, fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query->where('connections.status', 'DISCONNECTED')
                    ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('connection_status_events as e')
                        ->whereColumn('e.connection_id', 'connections.id')->where('e.event_type', 'DISCONNECTION')->whereDate('e.effective_date', '>', $start)
                        ->whereRaw('e.id = (SELECT MAX(e2.id) FROM connection_status_events e2 WHERE e2.connection_id = connections.id)')))))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('customers')
                ->whereColumn('customers.id', 'connections.customer_id')->where('customers.status', 'ACTIVE'))
            // Not a month it spent disconnected from the 1st to the end (reconnected later): there is nothing to
            // read or estimate for it, and an estimate used to bill water and a standing fee for it.
            ->whereNot(fn (Builder $query) => $query->whereRaw(
                "COALESCE((SELECT e.event_type FROM connection_status_events e WHERE e.connection_id = connections.id AND e.event_type IN ('DISCONNECTION', 'RECONNECTION')"
                ." AND e.effective_date <= ? ORDER BY e.effective_date DESC, e.id DESC LIMIT 1), '') = 'DISCONNECTION'"
                ." AND NOT EXISTS (SELECT 1 FROM connection_status_events r WHERE r.connection_id = connections.id AND r.event_type = 'RECONNECTION' AND r.effective_date > ? AND r.effective_date <= ?)",
                [$start, $start, $end]))
            ->where(fn (Builder $query) => $query->whereNull('connections.connected_at')->orWhereDate('connections.connected_at', '<=', $end))
            // Not a month before the round an imported connection's starting reading was imported in, while it has no
            // billing reading yet:
            // an imported meter's reading already counts that water, and the list led staff to enter readings that
            // billed it again (ReadingService refuses them now).
            ->where(fn (Builder $query) => $query->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('customer_import_results as ir')->whereColumn('ir.connection_id', 'connections.id'))
                ->orWhereExists(fn (Builder $query) => $query->selectRaw('1')->from('meter_readings as fr')
                    ->join('meter_installations as fmi', 'fmi.id', '=', 'fr.meter_installation_id')
                    ->whereColumn('fmi.connection_id', 'connections.id')->where('fr.reading_purpose', 'BILLING'))
                // Dated in the import file: due from the round after that reading's (read before this month's
                // reading day: 2 November's reading is October's, so October is not due again). Undated: from the
                // round it was imported in.
                ->orWhereRaw('COALESCE((SELECT smi.initial_reading_on < ? FROM meter_installations smi WHERE smi.connection_id = connections.id ORDER BY smi.created_at, smi.id LIMIT 1),'
                    .' (SELECT MIN(smi.created_at) FROM meter_installations smi WHERE smi.connection_id = connections.id) < ?)',
                    [ReadingRound::startsOn($period)->toDateString(), BusinessDate::instant(CarbonImmutable::parse($start, BusinessDate::timezone())->addMonth()->addDays(ReadingRound::cutoffDay() - 1))]))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('meter_installations')
                ->whereColumn('meter_installations.connection_id', 'connections.id')
                ->whereDate('meter_installations.installed_at', '<=', $end)
                ->where(fn (Builder $query) => $query->whereNull('meter_installations.removed_at')->orWhereDate('meter_installations.removed_at', '>=', $start)))
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('meter_readings')
                ->join('meter_installations', 'meter_installations.id', '=', 'meter_readings.meter_installation_id')
                ->whereColumn('meter_installations.connection_id', 'connections.id')
                ->where('meter_readings.reading_purpose', 'BILLING')
                ->whereDate('meter_readings.billing_period', $start))
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('bills')
                ->whereColumn('bills.connection_id', 'connections.id')
                ->whereDate('bills.billing_period', $start))
            // Nor a month a later bill already covers (October not read, November's reading billed both): there is
            // no billing reading from this month up to that bill, and the bill's span starts by this month (after
            // an earlier reading, or the meter's first billable month). months_covered leaves out disconnected
            // months, so it cannot be counted back as a span.
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('bills')
                ->whereColumn('bills.connection_id', 'connections.id')->where('bills.status', '<>', BillStatus::Void->value)
                ->whereDate('bills.billing_period', '>', $start)
                ->whereRaw("NOT EXISTS (SELECT 1 FROM meter_readings r JOIN meter_installations mi ON mi.id = r.meter_installation_id WHERE mi.connection_id = connections.id AND r.reading_purpose = 'BILLING' AND r.billing_period >= ? AND r.billing_period < bills.billing_period)", [$start])
                ->whereRaw("(EXISTS (SELECT 1 FROM meter_readings r JOIN meter_installations mi ON mi.id = r.meter_installation_id WHERE mi.connection_id = connections.id AND r.reading_purpose = 'BILLING' AND r.billing_period < ?)"
                    // A first bill covers the months since the meter was fitted (imported meters billed from the
                    // import still clear the months before it: they could never be read or estimated now).
                    ." OR (SELECT GREATEST(date_trunc('month', mi.installed_at), date_trunc('month', COALESCE(connections.connected_at, mi.installed_at)))"
                    .' FROM meter_installations mi WHERE mi.connection_id = connections.id ORDER BY mi.installed_at, mi.id LIMIT 1) <= CAST(? AS DATE))',
                    [$start, $start]));
    }

    private function period(CarbonInterface $month): CarbonImmutable
    {
        return CarbonImmutable::parse($month->toDateString())->startOfMonth();
    }
}
