<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What meter-patterns found in meters' billing histories (MeterPatternService, run nightly before the scan):
 * a reading that reads like two digits swapped, use that fell and stayed low, use rising month after month.
 * Patterns over many months, which the one-month checks (UnusualConsumption, ZeroConsumption) cannot see.
 */
final class MeterPatterns extends Check
{
    public function key(): string
    {
        return 'meter_patterns';
    }

    public function label(): string
    {
        return 'Meter histories worth a look';
    }

    public function description(): string
    {
        return 'Patterns across a meter\'s months: a reading that reads like two digits swapped (1425 for 1245), use that fell well below usual and stayed there, or use rising every month (a leak?).';
    }

    public function guidance(): string
    {
        return 'A swapped reading: check the photo or read the dial again, then correct the reading. A drop: have the meter checked for a fault or a bypass, or ask whether the house is empty. A climb: tell the customer they may have a leak.';
    }

    public function query(): Builder
    {
        $query = DB::table('meter_pattern_findings as f')
            ->join('meter_installations as i', 'i.id', '=', 'f.meter_installation_id')
            ->join('meters as m', 'm.id', '=', 'i.meter_id')
            ->join('connections as c', 'c.id', '=', 'f.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->whereNull('i.removed_at')->where('c.status', 'ACTIVE');

        return $this->columns($query, "CONCAT(f.meter_installation_id, ':', f.kind)", "CONCAT(c.connection_number, ' / meter ', m.meter_number)", 'NULL',
            'Found in the billing history by meter-patterns.',
            "CASE f.kind WHEN 'swapped_digits' THEN 'Digits swapped?' WHEN 'sustained_drop' THEN 'Use fell and stayed low' WHEN 'steady_climb' THEN 'Use rising every month' END",
            'f.detail');
    }
}
