<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ServiceFeeOverallocated extends Check
{
    public function key(): string
    {
        return 'service_fee_overallocated';
    }

    public function label(): string
    {
        return 'Overallocated new-service fees';
    }

    public function description(): string
    {
        return 'Payment allocations exceed the new-service fee (standard plus piping).';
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
        $query = DB::table('service_fees as f')
            ->join('connections as c', 'c.id', '=', 'f.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->joinSub($this->allocationTotals('service_fee_id'), 'allocated', 'allocated.service_fee_id', '=', 'f.id')
            ->whereRaw('allocated.amount > f.standard_fee + f.piping_fee');

        return $this->columns($query, 'f.id', "CONCAT('SF-', f.id, ' / ', c.connection_number)", 'NULL',
            'Allocations exceed the new-service fee.', 'f.standard_fee + f.piping_fee', 'allocated.amount');
    }
}
