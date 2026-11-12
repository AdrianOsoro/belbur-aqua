<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use App\Models\MissedReading;
use App\Support\BusinessDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Meters reported faulty, or that agents could not read in several recent months. */
final class MeterAccessProblem extends Check
{
    public function key(): string
    {
        return 'meter_access_problem';
    }

    public function label(): string
    {
        return 'Meters that cannot be read';
    }

    public function description(): string
    {
        return 'Active meters reported broken or missing, or that could not be read in at least two of the last three months. Their bills are estimates until this is fixed.';
    }

    public function guidance(): string
    {
        return 'Replace a broken or missing meter from the customer\'s page. For access problems (locked gate, buried meter, dog) agree access with the customer and note it on their page.';
    }

    public function query(): Builder
    {
        $since = BusinessDate::today()->startOfMonth()->subMonths(2)->toDateString();
        $faults = "'".implode("','", MissedReading::METER_FAULTS)."'";
        $reports = DB::table('missed_readings as mr')
            ->where('mr.billing_period', '>=', $since)
            ->groupBy('mr.meter_installation_id')
            ->select('mr.meter_installation_id')
            ->selectRaw('COUNT(*) AS months')
            ->selectRaw("BOOL_OR(mr.reason IN ({$faults})) AS faulty")
            ->selectRaw('(ARRAY_AGG(mr.reason ORDER BY mr.billing_period DESC))[1] AS latest_reason')
            ->havingRaw("COUNT(*) >= 2 OR BOOL_OR(mr.reason IN ({$faults}))");
        $query = DB::table('meter_installations as i')
            ->joinSub($reports, 'reports', 'reports.meter_installation_id', '=', 'i.id')
            ->join('meters as m', 'm.id', '=', 'i.meter_id')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->whereNull('i.removed_at')->where('c.status', 'ACTIVE');

        return $this->columns($query, 'i.id', "CONCAT(c.connection_number, ' / meter ', m.meter_number)", 'NULL',
            "CASE WHEN reports.faulty THEN 'Reported broken or missing.' ELSE CONCAT('Not read in ', reports.months, ' of the last 3 months.') END",
            "'Read every month'", "INITCAP(REPLACE(reports.latest_reason, '_', ' '))");
    }
}
