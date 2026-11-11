<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;

final class BillOverallocated extends Check
{
    public function key(): string
    {
        return 'bill_overallocated';
    }

    public function label(): string
    {
        return 'Overallocated bills';
    }

    public function description(): string
    {
        return 'Payment allocations exceed bill charges.';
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
        $query = $this->bills()->joinSub($this->allocationTotals('bill_id'), 'allocated', 'allocated.bill_id', '=', 'b.id')
            ->whereRaw('allocated.amount > b.total_charges');

        return $this->columns($query, 'b.id', 'b.bill_number', 'r.id', 'Allocations exceed bill charges.', 'b.total_charges', 'allocated.amount');
    }
}
