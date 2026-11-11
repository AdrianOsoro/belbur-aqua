<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MonitoringReadingWithBill extends Check
{
    public function key(): string
    {
        return 'monitoring_with_bill';
    }

    public function label(): string
    {
        return 'Monitoring readings with bills';
    }

    public function description(): string
    {
        return 'Monitoring readings must not generate bills.';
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
        $query = DB::table('meter_readings as r')
            ->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')
            ->join('customers as customer', 'customer.id', '=', 'c.customer_id')
            ->join('bills as b', 'b.meter_reading_id', '=', 'r.id')
            ->where('r.reading_purpose', 'MONITORING');

        return $this->columns($query, 'r.id', "CONCAT(c.connection_number, ' / ', r.billing_period)", 'r.id',
            'Monitoring reading has a linked bill.', "'No bill'", 'b.bill_number');
    }
}
