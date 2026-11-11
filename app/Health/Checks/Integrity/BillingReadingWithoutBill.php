<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class BillingReadingWithoutBill extends Check
{
    public function key(): string
    {
        return 'billing_without_bill';
    }

    public function label(): string
    {
        return 'Billing readings without bills';
    }

    public function description(): string
    {
        return 'Billing readings that have no linked bill.';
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
        $query = $this->readings()->where('r.reading_purpose', 'BILLING')->whereNull('b.id');

        return $this->columns($query, 'r.id', "CONCAT(c.connection_number, ' / ', r.billing_period)", 'r.id',
            'Billing reading has no bill.', "'Linked bill'", 'b.bill_number');
    }

    private function readings(): Builder
    {
        return DB::table('meter_readings as r')
            ->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->leftJoin('bills as b', 'b.meter_reading_id', '=', 'r.id');
    }
}
