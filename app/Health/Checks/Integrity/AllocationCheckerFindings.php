<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What allocation-checker (belbur-aqua-rust), replaying each customer's payments on its own, found: an allocation
 * whose logged history does not add up, a payment or charge that held more than it should, or an oldest-first step
 * the order would not have made (a bill paid while an older one was open, a newer payment used while an older one
 * had money). The over-allocation checks in SQL see only today's totals; this sees every moment.
 */
final class AllocationCheckerFindings extends Check
{
    public function key(): string
    {
        return 'allocation_checker';
    }

    public function label(): string
    {
        return 'Payment spread off the oldest-first rules';
    }

    public function description(): string
    {
        return 'An independent replay of every customer\'s payments (allocation-checker, run nightly) found money spread over the charges in a way the app\'s own steps would not have done: a bill paid while an older one was still open, a newer payment used while an older one had money left, more paid on something than it holds, or an allocation whose recorded history does not add up.';
    }

    public function guidance(): string
    {
        return 'Usually a software fault: export the findings and send them to support before changing anything. Check the customer\'s statement: a bill shown unpaid here may really be paid. A history finding means money was moved outside the app\'s own steps, for example straight in the database.';
    }

    public function audience(): string
    {
        return self::INTEGRITY;
    }

    public function query(): Builder
    {
        $query = DB::table('allocation_check_findings as f')
            ->join('customers as customer', 'customer.id', '=', 'f.customer_id')
            ->leftJoin('payments as p', 'p.id', '=', 'f.payment_id');

        return $this->columns($query, "CONCAT('allocation:', f.id)", 'COALESCE(p.payment_number, customer.customer_number)', 'CAST(NULL AS BIGINT)',
            'Found by allocation-checker, which replays every customer\'s payments on its own.',
            "CASE f.kind WHEN 'history' THEN 'History that adds up' WHEN 'over_allocated' THEN 'No more than it holds' ELSE 'Oldest first' END",
            'f.detail');
    }
}
