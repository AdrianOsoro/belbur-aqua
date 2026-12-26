<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class EstimatedReading extends Check
{
    public function key(): string
    {
        return 'estimated_reading';
    }

    public function label(): string
    {
        return 'Meters that must be read next';
    }

    public function description(): string
    {
        return 'Active meters billed on estimates for as many months in a row as Settings allows. They cannot be estimated again, so without a reading they will not be billed.';
    }

    public function guidance(): string
    {
        return 'Read these meters on the next round. The actual reading settles the estimates automatically.';
    }

    public function query(): Builder
    {
        // One estimate is ordinary (month-end makes them, and the next reading settles them): only a meter at the
        // limit needs someone. Counted in months of water, as EstimationService does.
        $limit = max(1, (int) config('billing.estimation.max_consecutive', 2));
        $estimates = DB::table('meter_readings as r')
            ->leftJoin('bills as b', 'b.meter_reading_id', '=', 'r.id')
            ->where('r.reading_purpose', 'BILLING')->where('r.is_estimated', true)
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('meter_readings as read')
                ->whereColumn('read.meter_installation_id', 'r.meter_installation_id')->where('read.reading_purpose', 'BILLING')
                ->where('read.is_estimated', false)->whereColumn('read.billing_period', '>', 'r.billing_period'))
            ->groupBy('r.meter_installation_id')
            ->select('r.meter_installation_id')
            ->selectRaw('MAX(r.id) AS id, MAX(r.billing_period) AS billing_period, SUM(GREATEST(COALESCE(b.months_covered, 1), 1)) AS months')
            ->havingRaw('SUM(GREATEST(COALESCE(b.months_covered, 1), 1)) >= ?', [$limit]);
        $query = DB::query()->fromSub($estimates, 'x')
            ->join('meter_installations as i', 'i.id', '=', 'x.meter_installation_id')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->where('c.status', 'ACTIVE')->whereNull('i.removed_at');

        return $this->columns($query, 'x.id', "CONCAT(c.connection_number, ' / ', TO_CHAR(x.billing_period, 'Mon YYYY'))", 'x.id',
            'Billed on estimates for as long as allowed.', "'An actual reading'", "CONCAT(x.months, CASE WHEN x.months = 1 THEN ' month' ELSE ' months' END, ' estimated in a row')");
    }

    /** @return array{label: string, url: string} */
    public function link(object $finding): array
    {
        return ['label' => 'Record a reading', 'url' => route('readings.record')];
    }
}
