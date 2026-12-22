<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Estimated readings that estimate-checker (belbur-aqua-rust), working every estimate out again from the meter's
 * history on its own, says the estimation rules would have made differently, or not at all.
 */
final class EstimateCheckerFindings extends Check
{
    public function key(): string
    {
        return 'estimate_checker';
    }

    public function label(): string
    {
        return 'Estimate off the estimation rules';
    }

    public function description(): string
    {
        return 'An independent check of every estimated reading (estimate-checker, run nightly) worked it out again from the meter\'s history as it stood when the estimate was made, and got a different reading, or found that the rules would not have estimated it at all.';
    }

    public function guidance(): string
    {
        return 'Usually a software fault: export the findings and send them to support. Check the bill before its text goes out. A difference can also mean an estimation setting was changed after the estimate was made. The estimate is put right by reading the meter: the actual reading settles it.';
    }

    public function audience(): string
    {
        return self::INTEGRITY;
    }

    public function query(): Builder
    {
        $query = DB::table('estimate_check_findings as f')
            ->join('bills as b', 'b.id', '=', 'f.bill_id')
            ->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id');

        return $this->columns($query, "CONCAT('estimate:', f.meter_reading_id)", 'b.bill_number', 'f.meter_reading_id',
            'Found by estimate-checker, which works every estimate out again on its own.',
            "CASE f.kind WHEN 'refused' THEN 'No estimate: ' ELSE 'Estimate ' || f.checker_value::text || ' m³: ' END || f.detail",
            "'Estimate ' || f.app_value::text || ' m³'");
    }
}
