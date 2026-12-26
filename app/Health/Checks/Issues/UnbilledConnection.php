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
        return 'Active, metered connections of active customers with no water bill in the last completed months, counted from the meter\'s opening reading. When most of them have none, the round itself was not billed: that is one line, not one for every customer.';
    }

    public function guidance(): string
    {
        return 'Record the missing billing readings, or disconnect the connection if water is no longer supplied. If those months were billed outside the app on purpose, mark this as OK.';
    }

    /** Fewer than this are listed one by one, even when they are most of the connections. */
    private const ROUND_AT_LEAST = 10;

    public function severity(): string
    {
        return self::URGENT;
    }

    public function query(): Builder
    {
        $months = (int) config('data-health.unbilled_months', 2);
        $thisMonth = BusinessDate::today()->startOfMonth();
        $from = $thisMonth->subMonths($months)->toDateString();
        $due = DB::table('connections as c')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->where('c.status', 'ACTIVE')->where('customer.status', 'ACTIVE')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('meter_installations as i')
                ->whereColumn('i.connection_id', 'c.id')->whereNull('i.removed_at')
                // From the meter's opening reading, not when it was fitted: a customer imported at go-live was billed in
                // the Sheet before that (26 Dec 2026: 101 "never billed", every one of them a false alarm).
                ->whereRaw('COALESCE(i.initial_reading_on, i.installed_at) < ?', [$from]));
        $query = (clone $due)->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('bills as b')
            ->whereColumn('b.connection_id', 'c.id')->where('b.billing_period', '>=', $from)->where('b.billing_period', '<', $thisMonth->toDateString()));

        // Most of them, and more than a handful: nobody billed the round, which is one thing to put right.
        $unbilled = (clone $query)->count();
        if ($unbilled >= self::ROUND_AT_LEAST && $unbilled * 2 > $due->count()) {
            $round = DB::query()->fromSub($query->selectRaw('COUNT(*) AS connections')->selectRaw('CAST(? AS DATE) AS last_month', [$thisMonth->subMonth()->toDateString()]), 'missed');

            // (The month is part of the record, so "OK" is asked again for the next one.)
            return $this->columns($round, "CONCAT('round:', TO_CHAR(missed.last_month, 'YYYY-MM'))", "CONCAT('Up to ', TO_CHAR(missed.last_month, 'FMMonth YYYY'))", 'NULL',
                "Most customers have no bill in the app for the last {$months} completed months.", "'A bill every month'", "CONCAT(missed.connections, ' active connections not billed')", 'NULL', 'NULL');
        }

        $last = "(SELECT TO_CHAR(MAX(b.billing_period), 'Mon YYYY') FROM bills b WHERE b.connection_id = c.id)";

        return $this->columns($query, 'c.id', 'c.connection_number', 'NULL',
            "No bill in the last {$months} completed months.", "'A bill every month'", "CASE WHEN {$last} IS NULL THEN 'Never billed' ELSE CONCAT('Last bill: ', {$last}) END");
    }

    public function link(object $finding): ?array
    {
        $record = (string) data_get($finding, 'record_id');

        return str_starts_with($record, 'round:')
            ? ['label' => 'Billing run', 'url' => route('admin.billing.run', ['month' => substr($record, 6)])]
            : parent::link($finding);
    }
}
