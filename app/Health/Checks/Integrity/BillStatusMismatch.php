<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;

final class BillStatusMismatch extends Check
{
    public function key(): string
    {
        return 'bill_status_mismatch';
    }

    public function label(): string
    {
        return 'Bill status mismatch';
    }

    public function description(): string
    {
        return 'Bill status disagrees with total charges and current allocations: zero-total or fully allocated bills are PAID, unallocated bills UNPAID, and others PARTIALLY_PAID.';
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
        $amount = 'COALESCE(allocated.amount, 0)';
        $status = "CASE WHEN b.total_charges = 0 OR {$amount} >= b.total_charges THEN 'PAID'
            WHEN {$amount} = 0 THEN 'UNPAID' ELSE 'PARTIALLY_PAID' END";
        $query = $this->bills()->leftJoinSub($this->allocationTotals('bill_id'), 'allocated', 'allocated.bill_id', '=', 'b.id')
            ->whereRaw("b.status <> ({$status})");

        return $this->columns($query, 'b.id', 'b.bill_number', 'r.id', 'Stored bill status differs from charges and allocations.', $status, 'b.status');
    }
}
