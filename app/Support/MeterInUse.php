<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** One meter on a connection, as Meter health shows it (App\Queries\MeterHealth). */
final readonly class MeterInUse
{
    /**
     * @param  CarbonImmutable  $since  when it was first fitted, or put in place of another
     * @param  float  $measured  m³ on the dial at its last real reading
     * @param  list<float|null>  $use  m³ in each month shown, oldest first; null: no bill
     * @param  float|null  $average  m³ a month over the months with a bill
     * @param  int  $months  months with a bill among those shown
     * @param  list<string>  $signs  why it may have a fault
     */
    public function __construct(
        public int $installation_id,
        public string $meter_number,
        public string $connection_number,
        public int $customer_id,
        public string $customer_name,
        public ?string $zone,
        public bool $active,
        public CarbonImmutable $since,
        public float $years,
        public float $measured,
        public array $use,
        public ?float $average,
        public int $months,
        public array $signs,
    ) {}
}
