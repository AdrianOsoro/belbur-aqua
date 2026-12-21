<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bills that bill-checker (belbur-aqua-rust), working every bill out again on its own, says the billing rules
 * would not have made: the months a bill covers, its due date, or the tariff in force; and bills that a reversed
 * reading (ReadingReversalService) should have taken with it, or that still count from one; and reversals whose
 * kept bill or money given back is not right to the cent. Charges are left to
 * BillReadingMismatch, which checks them in SQL, so a wrong charge is not reported twice.
 */
final class BillCheckerFindings extends Check
{
    public function key(): string
    {
        return 'bill_checker';
    }

    public function label(): string
    {
        return 'Bill months, due date, tariff or start off the rules';
    }

    public function description(): string
    {
        return 'An independent check of every bill (bill-checker, run nightly) found the months it covers, its due date, or the tariff it is on different from what the billing rules give, or a bill still in use that goes back to a reversed reading. It also works every reversed bill out again, and checks that exactly what was paid on it was given back.';
    }

    public function guidance(): string
    {
        return 'Usually a software fault: export the findings and send them to support. A tariff finding can also mean the connection changed category after it was billed, and a months finding that a disconnection was recorded later with an earlier date. Anything about a reversed reading is always a fault: send it to support.';
    }

    public function audience(): string
    {
        return self::INTEGRITY;
    }

    public function query(): Builder
    {
        $query = DB::table('bill_check_findings as f')
            ->join('bills as b', 'b.id', '=', 'f.bill_id')
            ->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->whereIn('f.check', ['months_covered', 'due_date', 'tariff', 'no_tariff_in_force', 'reversed_bill_back', 'starts_from_reversed']);

        $bills = $this->columns($query, "CONCAT(f.bill_id, ':', f.check)", 'b.bill_number', 'b.meter_reading_id',
            'Found by bill-checker, which works every bill out again on its own.',
            "CASE f.check WHEN 'months_covered' THEN 'Months covered: ' WHEN 'due_date' THEN 'Due: ' WHEN 'tariff' THEN 'Tariff #' WHEN 'reversed_bill_back' THEN 'No bill: its reading was reversed' WHEN 'starts_from_reversed' THEN 'Not counted from a reversed reading' ELSE 'A tariff in force' END || COALESCE(f.expected, '')",
            "CASE f.check WHEN 'months_covered' THEN 'Months covered: ' WHEN 'due_date' THEN 'Due: ' WHEN 'reversed_bill_back' THEN 'Still a bill' WHEN 'starts_from_reversed' THEN 'Starts from the reversed reading ' ELSE 'Tariff #' END || COALESCE(f.actual, '')");

        $reversals = DB::table('reversal_check_findings as f')
            ->join('reading_reversals as r', 'r.id', '=', 'f.reading_reversal_id')
            ->join('customers as customer', 'customer.id', '=', 'r.customer_id');
        $reversals = $this->columns($reversals, "CONCAT('reversal:', r.id, ':', f.position)", 'r.bill_number', 'CAST(NULL AS BIGINT)',
            'Found by bill-checker, which works every reversed bill out again from the copy kept.',
            "CASE f.check WHEN 'released' THEN 'Given back: ' WHEN 'released_above_bill' THEN 'Given back: ' WHEN 'kept_reading' THEN 'Reversed reading: ' ELSE 'Reversed bill: ' END || f.expected",
            "CASE f.check WHEN 'released' THEN 'Given back: ' WHEN 'released_above_bill' THEN 'Given back: ' WHEN 'kept_reading' THEN 'Kept bill ends at: ' ELSE 'Kept bill: ' END || f.actual");

        return DB::query()->fromSub($bills->unionAll($reversals), 'found')->select('found.*');
    }
}
