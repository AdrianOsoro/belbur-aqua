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
        return 'Meters last billed on an estimate';
    }

    public function description(): string
    {
        return 'Active meters whose latest bill used an ESTIMATED reading because the meter was not read. The customer is paying an average, not their measured use.';
    }

    public function guidance(): string
    {
        return 'Read these meters on the next round. The actual reading settles the estimate automatically; after two estimates in a row the meter must be read.';
    }

    public function query(): Builder
    {
        $latest = DB::table('meter_readings as r')
            ->select('r.meter_installation_id', 'r.id', 'r.billing_period', 'r.is_estimated', 'r.estimate_basis')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY r.meter_installation_id ORDER BY r.billing_period DESC, r.id DESC) AS position')
            ->where('r.reading_purpose', 'BILLING');
        $query = DB::query()->fromSub($latest, 'x')
            ->join('meter_installations as i', 'i.id', '=', 'x.meter_installation_id')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->where('x.position', 1)->where('x.is_estimated', true)->whereNull('i.removed_at');

        return $this->columns($query, 'x.id', "CONCAT(c.connection_number, ' / ', TO_CHAR(x.billing_period, 'Mon YYYY'))", 'x.id',
            'Latest bill used an estimated reading.', "'An actual reading'", 'x.estimate_basis');
    }

    /** @return array{label: string, url: string} */
    public function link(object $finding): array
    {
        return ['label' => 'Record a reading', 'url' => route('readings.record')];
    }
}
