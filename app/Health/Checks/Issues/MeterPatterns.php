<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What meter-patterns found in meters' billing histories (MeterPatternService, run nightly before the scan):
 * a reading that reads like two digits swapped, use that fell and stayed low (or fell while its zone did not),
 * use rising month after month, the same use month after month. Patterns over many months, which the one-month
 * checks (UnusualConsumption, ZeroConsumption) cannot see. Most water first.
 */
final class MeterPatterns extends Check
{
    /** The most water first; those that cannot say how much (guessed readings) last. */
    public function order(Builder $findings): Builder
    {
        return $findings->orderByRaw('water_at_stake DESC NULLS LAST')->orderBy('record_id');
    }

    public function ranked(): bool
    {
        return true;
    }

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
        return 'Patterns across a meter\'s months: a reading that reads like two digits swapped (1425 for 1245), use that fell well below usual and stayed there, use that halved while the rest of its zone did not, use rising every month (a leak?), or exactly the same use month after month (readings guessed?). The most water first.';
    }

    public function guidance(): string
    {
        return 'A swapped reading: check the photo or read the dial again, then correct the reading. A drop: have the meter checked for a fault or a bypass, or ask whether the house is empty. A climb: tell the customer they may have a leak. The same use every month: have the meter read by someone else next round.';
    }

    public function query(): Builder
    {
        $query = DB::table('meter_pattern_findings as f')
            ->join('meter_installations as i', 'i.id', '=', 'f.meter_installation_id')
            ->join('meters as m', 'm.id', '=', 'i.meter_id')
            ->join('connections as c', 'c.id', '=', 'f.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->whereNull('i.removed_at')->where('c.status', 'ACTIVE');

        // (The label says how much water: "about 7.6 m³ a month"; for swapped digits, in that one bill.)
        return $this->columns($query, "CONCAT(f.meter_installation_id, ':', f.kind)", "CONCAT(c.connection_number, ' / meter ', m.meter_number)", 'NULL',
            'Found in the billing history by meter-patterns.',
            "CONCAT(CASE f.kind WHEN 'swapped_digits' THEN 'Digits swapped?' WHEN 'sustained_drop' THEN 'Use fell and stayed low'
                WHEN 'steady_climb' THEN 'Use rising every month' WHEN 'fell_behind_zone' THEN 'Use fell; its zone did not'
                WHEN 'guessed_readings' THEN 'Same use every month' END,
                CASE WHEN f.water_at_stake IS NOT NULL THEN CONCAT(' · about ', f.water_at_stake, ' m³', CASE WHEN f.kind = 'swapped_digits' THEN ' in that bill' ELSE ' a month' END) END)",
            'f.detail')->addSelect(DB::raw('f.water_at_stake AS water_at_stake'));
    }
}
