<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use App\Support\BusinessDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class UnusualConsumption extends Check
{
    public function key(): string
    {
        return 'reading_spike';
    }

    public function label(): string
    {
        return 'Unusually high water use';
    }

    public function description(): string
    {
        return 'Recent bills using several times more water than the meter\'s recent average. Often a misread or a leak.';
    }

    public function guidance(): string
    {
        return 'Check the reading against the meter (or a photo). If it was misread, correct it in Reading corrections; if it is a leak, let the customer know.';
    }

    public function query(): Builder
    {
        $history = max(1, (int) config('data-health.spike_history', 3));
        $factor = (float) config('data-health.spike_factor', 3);
        $minimum = (float) config('data-health.spike_min_increase', 10);
        $since = BusinessDate::today()->startOfMonth()->subMonths((int) config('data-health.recent_months', 3))->toDateString();
        $window = 'OVER (PARTITION BY r.meter_installation_id ORDER BY b.billing_period ROWS BETWEEN CAST(? AS INTEGER) PRECEDING AND 1 PRECEDING)';
        $bills = DB::table('bills as b')->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
            ->select('b.id', 'b.bill_number', 'b.billing_period', 'b.connection_id', 'r.id as reading_id')
            // Per month: a bill for two missed months is not a spike for having twice the water.
            ->selectRaw('b.consumption / GREATEST(b.months_covered, 1) AS consumption')
            ->selectRaw("AVG(b.consumption / GREATEST(b.months_covered, 1)) {$window} AS average, COUNT(*) {$window} AS history", [$history, $history]);
        $query = DB::query()->fromSub($bills, 'x')
            ->join('connections as c', 'c.id', '=', 'x.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->where('x.billing_period', '>=', $since)->where('x.history', $history)->where('x.average', '>', 0)
            ->whereRaw('x.consumption >= x.average * ? AND x.consumption - x.average >= ?', [$factor, $minimum]);

        return $this->columns($query, 'x.id', 'x.bill_number', 'x.reading_id', 'Water use far above this meter\'s recent average.',
            "CONCAT('About ', ROUND(x.average, 1), ' m³ (recent average)')", "CONCAT(ROUND(x.consumption, 1), ' m³ a month')");
    }
}
