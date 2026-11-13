<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ZeroConsumption extends Check
{
    public function key(): string
    {
        return 'zero_consumption';
    }

    public function label(): string
    {
        return 'Meters showing no use';
    }

    public function description(): string
    {
        return 'Active meters whose recent bills all used almost no water (under 0.1 m³). The meter may be stuck or bypassed, or the readings estimated.';
    }

    public function guidance(): string
    {
        return 'Have the meter checked on the next round. If it is faulty, replace it from the customer\'s page.';
    }

    public function query(): Builder
    {
        $bills = max(2, (int) config('data-health.zero_consumption_bills', 3));
        $recent = DB::table('bills as b')->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
            ->select('r.meter_installation_id', 'b.consumption', 'b.billing_period')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY r.meter_installation_id ORDER BY b.billing_period DESC) AS position');
        $stuck = DB::query()->fromSub($recent, 'x')->where('x.position', '<=', $bills)
            ->select('x.meter_installation_id')->selectRaw('MIN(x.billing_period) AS since')
            // Nearly no water for months is as suspicious as none: a meter reading 0.44, 0.003, 0 was missed.
            ->groupBy('x.meter_installation_id')->havingRaw('COUNT(*) = ? AND MAX(x.consumption) < 0.1', [$bills]);
        $query = DB::table('meter_installations as i')
            ->joinSub($stuck, 'stuck', 'stuck.meter_installation_id', '=', 'i.id')
            ->join('meters as m', 'm.id', '=', 'i.meter_id')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->whereNull('i.removed_at')->where('c.status', 'ACTIVE');

        return $this->columns($query, 'i.id', "CONCAT(c.connection_number, ' / meter ', m.meter_number)", 'NULL',
            "Almost no water (under 0.1 m³) in each of the last {$bills} bills.", "'Some water use'", "CONCAT('Under 0.1 m³ a month since ', TO_CHAR(stuck.since, 'Mon YYYY'))");
    }
}
