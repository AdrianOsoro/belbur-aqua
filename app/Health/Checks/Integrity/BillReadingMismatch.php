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
        $query = $this->bills()->whereRaw("(b.current_reading <> r.reading_value
            OR b.connection_id <> i.connection_id OR b.billing_period <> r.billing_period
            OR b.consumption <> {$consumption} OR {$rate} IS NULL
            OR b.rate_per_m3 <> {$rate} OR b.consumption_charge <> {$charge}
            OR b.consumption_charge <> ROUND(b.consumption * b.rate_per_m3, 2)
            OR b.total_charges <> b.consumption_charge + b.standing_fee
            OR b.total_charges <> {$charge} + b.standing_fee)");

        return $this->columns($query, 'b.id', 'b.bill_number', 'r.id', 'Linked reading, ownership, period, consumption or original-tariff bill arithmetic differs.',
            "CONCAT('connection=', i.connection_id, '; period=', r.billing_period, '; current=', r.reading_value, '; consumption=', {$consumption}, '; rate=', {$rate}, '; charge=', {$charge}, '; total=', {$charge} + b.standing_fee)",
            "CONCAT('connection=', b.connection_id, '; period=', b.billing_period, '; current=', b.current_reading, '; consumption=', b.consumption, '; rate=', b.rate_per_m3, '; charge=', b.consumption_charge, '; total=', b.total_charges)");
    }
}
