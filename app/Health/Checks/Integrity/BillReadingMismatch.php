<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;

final class BillReadingMismatch extends Check
{
    public function key(): string
    {
        return 'bill_reading_mismatch';
    }

    public function label(): string
    {
        return 'Bill reading or arithmetic mismatch';
    }

    public function description(): string
    {
        return 'Bill ownership, period, readings, consumption, rate or charges disagree with the linked reading or original tariff. The stored standing fee is preserved.';
    }

    public function guidance(): string
    {
        return 'This is a software fault, not a data-entry mistake. Export the findings and send them to support; do not edit the records by hand.';
    }

    public function audience(): string
    {
        return self::INTEGRITY;
    }

    public function query(): Builder
    {
        // PostgreSQL numeric arithmetic and ROUND match Decimal's half-away-from-zero rounding.
        // Pick the whole-consumption bracket from the bill's original schedule, not today's tariff.
        $consumption = '(b.current_reading - b.previous_reading)';
        // A bill covering several months takes its band from the average use per month (BillingService).
        $monthly = "TRUNC({$consumption} / GREATEST(b.months_covered, 1), 4)"; // as BillingService: truncated
        $rate = "(SELECT bracket.rate_per_m3 FROM tariff_brackets bracket
            WHERE bracket.tariff_schedule_id = b.tariff_schedule_id
              AND bracket.min_consumption <= {$monthly}
              AND (bracket.max_consumption IS NULL OR bracket.max_consumption >= {$monthly})
            ORDER BY bracket.min_consumption, bracket.id LIMIT 1)";
        $charge = "ROUND({$consumption} * {$rate}, 2)";
        // A step-by-step tariff's bill keeps its bands: they must hold all the water and add up to the water charge.
        $bandsM3 = "(SELECT COALESCE(SUM((band->>'m3')::numeric), 0) FROM jsonb_array_elements(b.water_bands) band)";
        $bandsCharge = "(SELECT COALESCE(SUM((band->>'charge')::numeric), 0) FROM jsonb_array_elements(b.water_bands) band)";
        // The minimum charge tops a bill up to the minimum for its months, never more (BillingService).
        $topUp = 'GREATEST(0, COALESCE(tariff.minimum_charge, 0) * GREATEST(b.months_covered, 1) - (b.consumption_charge + b.standing_fee))';
        // Levies: each its percentage of the water charge to the cent, adding up to levies_total, and exactly as many
        // as the tariff has (a levy left off, or charged twice, is a fault).
        $levyWrong = "(SELECT COUNT(*) FROM jsonb_array_elements(COALESCE(b.levies, '[]'::jsonb)) levy
            WHERE (levy->>'amount')::numeric <> ROUND(b.consumption_charge * (levy->>'percent')::numeric / 100, 2))";
        $leviesSum = "(SELECT COALESCE(SUM((levy->>'amount')::numeric), 0) FROM jsonb_array_elements(COALESCE(b.levies, '[]'::jsonb)) levy)";
        $leviesCount = "jsonb_array_length(COALESCE(b.levies, '[]'::jsonb))";
        $tariffLevies = '(SELECT COUNT(*) FROM tariff_levies tl WHERE tl.tariff_schedule_id = b.tariff_schedule_id)';
        $query = $this->bills()->join('tariff_schedules as tariff', 'tariff.id', '=', 'b.tariff_schedule_id')
            ->whereRaw("(b.current_reading <> r.reading_value
            OR b.connection_id <> i.connection_id OR b.billing_period <> r.billing_period
            OR b.consumption <> {$consumption}
            OR b.total_charges <> b.consumption_charge + b.standing_fee + b.minimum_top_up + b.levies_total
            OR b.minimum_top_up <> {$topUp}
            OR {$levyWrong} > 0 OR {$leviesSum} <> b.levies_total OR {$leviesCount} <> {$tariffLevies}
            OR (tariff.band_mode = 'WHOLE' AND (b.water_bands IS NOT NULL OR {$rate} IS NULL
                OR b.rate_per_m3 <> {$rate} OR b.consumption_charge <> {$charge}
                OR b.consumption_charge <> ROUND(b.consumption * b.rate_per_m3, 2)))
            OR (tariff.band_mode = 'STEPPED' AND (b.water_bands IS NULL
                OR {$bandsM3} <> b.consumption OR {$bandsCharge} <> b.consumption_charge)))");

        return $this->columns($query, 'b.id', 'b.bill_number', 'r.id', 'Linked reading, ownership, period, consumption or original-tariff bill arithmetic differs.',
            "CONCAT('connection=', i.connection_id, '; period=', r.billing_period, '; current=', r.reading_value, '; consumption=', {$consumption}, '; bands=', tariff.band_mode, '; rate=', {$rate}, '; charge=', CASE WHEN tariff.band_mode = 'STEPPED' THEN {$bandsCharge} ELSE {$charge} END, '; minimum top-up=', {$topUp})",
            "CONCAT('connection=', b.connection_id, '; period=', b.billing_period, '; current=', b.current_reading, '; consumption=', b.consumption, '; rate=', b.rate_per_m3, '; charge=', b.consumption_charge, '; minimum top-up=', b.minimum_top_up, '; levies=', b.levies_total, '; total=', b.total_charges)");
    }
}
