<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ReconnectionFeeOverallocated extends Check
{
    public function key(): string
    {
        return 'reconnection_overallocated';
    }

    public function label(): string
    {
        return 'Overallocated reconnection fees';
    }

    public function description(): string
    {
        return 'Payment allocations exceed reconnection fees.';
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
        $query = DB::table('reconnection_requests as t')
            ->join('customers as customer', 'customer.id', '=', 't.customer_id')
            ->joinSub($this->allocationTotals('reconnection_request_id'), 'allocated', 'allocated.reconnection_request_id', '=', 't.id')
            ->whereRaw('allocated.amount > t.fee_amount');

        return $this->columns($query, 't.id', 't.request_number', 'NULL', 'Allocations exceed the reconnection fee.', 't.fee_amount', 'allocated.amount');
    }
}
