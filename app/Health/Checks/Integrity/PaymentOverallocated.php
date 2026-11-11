<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PaymentOverallocated extends Check
{
    public function key(): string
    {
        return 'payment_overallocated';
    }

    public function label(): string
    {
        return 'Overallocated payments';
    }

    public function description(): string
    {
        return 'Charge allocations exceed the payment amount.';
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
        $query = DB::table('payments as p')
            ->join('customers as customer', 'customer.id', '=', 'p.customer_id')
            ->joinSub($this->allocationTotals('payment_id'), 'allocated', 'allocated.payment_id', '=', 'p.id')
            ->whereRaw('allocated.amount > p.amount');

        return $this->columns($query, 'p.id', 'p.payment_number', 'NULL', 'Allocations exceed payment amount.', 'p.amount', 'allocated.amount');
    }
}
