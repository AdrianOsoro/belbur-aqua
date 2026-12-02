<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bills that bill-checker (belbur-aqua-rust), working every bill out again on its own, says the billing rules
 * would not have made: the months a bill covers, its due date, or the tariff in force. Charges are left to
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
        return 'Bill months, due date or tariff off the rules';
    }

    public function description(): string
    {
        return 'An independent check of every bill (bill-checker, run nightly) found the months it covers, its due date, or the tariff it is on different from what the billing rules give.';
    }

    public function guidance(): string
    {
        return 'Usually a software fault: export the findings and send them to support. A tariff finding can also mean the connection changed category after it was billed, and a months finding that a disconnection was recorded later with an earlier date.';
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
            ->whereIn('f.check', ['months_covered', 'due_date', 'tariff', 'no_tariff_in_force']);

        return $this->columns($query, "CONCAT(f.bill_id, ':', f.check)", 'b.bill_number', 'b.meter_reading_id',
            'Found by bill-checker, which works every bill out again on its own.',
            "CASE f.check WHEN 'months_covered' THEN 'Months covered: ' WHEN 'due_date' THEN 'Due: ' WHEN 'tariff' THEN 'Tariff #' ELSE 'A tariff in force' END || COALESCE(f.expected, '')",
            "CASE f.check WHEN 'months_covered' THEN 'Months covered: ' WHEN 'due_date' THEN 'Due: ' WHEN 'tariff' THEN 'Tariff #' ELSE 'Tariff #' END || COALESCE(f.actual, '')");
    }
}
