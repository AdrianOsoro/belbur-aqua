<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AllocationCustomerMismatch extends Check
{
    public function key(): string
    {
        return 'allocation_customer_mismatch';
    }

    public function label(): string
    {
        return 'Allocation customer mismatch';
    }

    public function description(): string
    {
        return 'The payment customer differs from the customer owning the allocated charge.';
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
        $owner = 'COALESCE(c.customer_id, fee.customer_id, adjustment.customer_id, fee_connection.customer_id)';
        $query = DB::table('payment_allocations as a')
            ->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->leftJoin('bills as b', 'b.id', '=', 'a.bill_id')
            ->leftJoin('connections as c', 'c.id', '=', 'b.connection_id')
            ->leftJoin('reconnection_requests as fee', 'fee.id', '=', 'a.reconnection_request_id')
            ->leftJoin('account_adjustments as adjustment', 'adjustment.id', '=', 'a.account_adjustment_id')
            ->leftJoin('service_fees as service_fee', 'service_fee.id', '=', 'a.service_fee_id')
            ->leftJoin('connections as fee_connection', 'fee_connection.id', '=', 'service_fee.connection_id')
            ->join('customers as customer', fn ($join) => $join->whereRaw("customer.id = {$owner}"))
            ->whereRaw("p.customer_id <> {$owner}");

        return $this->columns($query, 'a.id', "CONCAT(p.payment_number, ' / ', COALESCE(b.bill_number, fee.request_number, adjustment.reference, CONCAT('ADJ-', adjustment.id), CONCAT('SF-', service_fee.id)))", 'b.meter_reading_id',
            'Payment and charge belong to different customers. Customer link identifies the charge owner.', $owner, 'p.customer_id');
    }
}
