<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use Illuminate\Database\Query\Builder;

final class BillingBaselineMismatch extends Check
{
    public function key(): string
    {
        return 'billing_baseline_mismatch';
    }

    public function label(): string
    {
        return 'Billing baseline mismatch';
    }

    public function description(): string
    {
        return 'The previous reading differs from the preceding billing-period reading on the same installation, or its initial reading. Monitoring is excluded.';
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
        // Same ordering as ReadingService: earlier billing periods, never monitoring or another installation.
        $baseline = "COALESCE((SELECT prior.reading_value FROM meter_readings prior
            WHERE prior.meter_installation_id = r.meter_installation_id
              AND prior.reading_purpose = 'BILLING' AND prior.billing_period < r.billing_period
            ORDER BY prior.billing_period DESC, prior.id DESC LIMIT 1), i.initial_reading)";
        $query = $this->bills()->where('r.reading_purpose', 'BILLING')->whereRaw("b.previous_reading <> {$baseline}");

        return $this->columns($query, 'b.id', 'b.bill_number', 'r.id', 'Previous reading differs from the installation billing baseline.', $baseline, 'b.previous_reading');
    }
}
