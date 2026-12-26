<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use App\Support\BusinessDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class UnbilledConnection extends Check
{
    public function key(): string
    {
        return 'unbilled_connection';
    }

    public function label(): string
    {
        return 'Active connections not billed';
    }

    public function description(): string
    {
        return 'Active, metered connections of active customers with no water bill in the last completed months, counted from the meter\'s opening reading.';
    }

    public function guidance(): string
    {
        return 'Record the missing billing readings, or disconnect the connection if water is no longer supplied.';
    }

    public function severity(): string
    {
        return self::URGENT;
    }

    public function query(): Builder
    {
        $months = (int) config('data-health.unbilled_months', 2);
        $thisMonth = BusinessDate::today()->startOfMonth();
        $from = $thisMonth->subMonths($months)->toDateString();
        $query = DB::table('connections as c')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->where('c.status', 'ACTIVE')->where('customer.status', 'ACTIVE')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('meter_installations as i')
                ->whereColumn('i.connection_id', 'c.id')->whereNull('i.removed_at')
                // From the meter's opening reading, not when it was fitted: a customer imported at go-live was billed in
                // the Sheet before that (26 Dec 2026: 101 "never billed", every one of them a false alarm).
                ->whereRaw('COALESCE(i.initial_reading_on, i.installed_at) < ?', [$from]))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('bills as b')
                ->whereColumn('b.connection_id', 'c.id')->where('b.billing_period', '>=', $from)->where('b.billing_period', '<', $thisMonth->toDateString()));
        $last = "(SELECT TO_CHAR(MAX(b.billing_period), 'Mon YYYY') FROM bills b WHERE b.connection_id = c.id)";

        return $this->columns($query, 'c.id', 'c.connection_number', 'NULL',
            "No bill in the last {$months} completed months.", "'A bill every month'", "CASE WHEN {$last} IS NULL THEN 'Never billed' ELSE CONCAT('Last bill: ', {$last}) END");
    }
}
