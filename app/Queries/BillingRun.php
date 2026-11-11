<?php

namespace App\Queries;

use App\Models\BillingPeriod;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What a billing month looks like: bills issued and connections still awaiting their billing reading. */
final class BillingRun
{
    /**
     * @return array{period: string, status: string, bills: int, total_charges: string, billed_connections: int, missing_readings: int, billing_period: BillingPeriod|null}
     */
    public function summary(CarbonInterface $month): array
    {
        $period = $this->period($month);
        $bills = DB::table('bills')->whereDate('billing_period', $period->toDateString())
            ->selectRaw('COUNT(*) AS bills, COALESCE(SUM(total_charges), 0) AS total, COUNT(DISTINCT connection_id) AS connections')
            ->first();
        $billingPeriod = BillingPeriod::query()->whereDate('period', $period->toDateString())->first();

        return [
            'period' => $period->toDateString(),
            'status' => $billingPeriod->status ?? 'OPEN',
            'bills' => (int) $bills->bills,
            'total_charges' => Decimal::normalize((string) $bills->total),
            'billed_connections' => (int) $bills->connections,
            'missing_readings' => $this->missingReadingsQuery($period)->count(),
            'billing_period' => $billingPeriod,
        ];
    }

    /** @return LengthAwarePaginator<int, object> */
    public function missingReadings(CarbonInterface $month, int $perPage = 25, string $pageName = 'missingPage'): LengthAwarePaginator
    {
        return $this->missingReadingsQuery($this->period($month))
            ->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->select('connections.id', 'connections.connection_number', 'connections.zone', 'customers.id as customer_id', 'customers.name as customer_name', 'customers.customer_number')
            ->orderBy('connections.zone')->orderBy('connections.connection_number')
            ->paginate($perPage, pageName: $pageName);
    }

    /**
     * Active connections of active customers that had a meter installed during the month but have
     * neither a billing reading nor a bill for it.
     */
    private function missingReadingsQuery(CarbonImmutable $period): Builder
    {
        $start = $period->toDateString();
        $end = $period->endOfMonth()->toDateString();

        return DB::table('connections')
            ->where('connections.status', 'ACTIVE')
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('customers')
                ->whereColumn('customers.id', 'connections.customer_id')->where('customers.status', 'ACTIVE'))
            ->where(fn (Builder $query) => $query->whereNull('connections.connected_at')->orWhereDate('connections.connected_at', '<=', $end))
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
                ->whereDate('bills.billing_period', $start));
    }

    private function period(CarbonInterface $month): CarbonImmutable
    {
        return CarbonImmutable::parse($month->toDateString())->startOfMonth();
    }
}
