<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AdjustmentOverallocated extends Check
{
    public function key(): string
    {
        return 'adjustment_overallocated';
    }

    public function label(): string
    {
        return 'Invalid adjustment allocations';
    }

    public function description(): string
    {
        return 'Allocations exceed debit adjustments, or target an accounting credit.';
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
        $amount = "CASE WHEN t.type = 'CREDIT_ADJUSTMENT' THEN 0 ELSE t.amount END";
        $query = DB::table('account_adjustments as t')
            ->join('customers as customer', 'customer.id', '=', 't.customer_id')
            ->joinSub($this->allocationTotals('account_adjustment_id'), 'allocated', 'allocated.account_adjustment_id', '=', 't.id')
            ->whereRaw("allocated.amount > ({$amount})");

        return $this->columns($query, 't.id', "COALESCE(t.reference, CONCAT('ADJ-', t.id))", 'NULL',
            'Allocations exceed eligible charge amount; accounting credits cannot receive allocations.', $amount, 'allocated.amount');
    }
}
