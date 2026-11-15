<?php

use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Services\ReadingService;
use Carbon\Carbon;

/*
 * The factories most billing tests can start from, instead of building customer, connection, meter, installation
 * and tariff by hand (about 400 times across the suite).
 */
it('gives a meter ready to read and a tariff ready to bill with', function () {
    TariffSchedule::factory()->flatRate('50')->standingFee('100')->create();
    $installation = MeterInstallation::factory()->create();

    $bill = app(ReadingService::class)->record($installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-28'), '10', $installation->createdBy);

    expect($installation->connection->status)->toBe('ACTIVE')
        ->and($installation->connection->customer)->not->toBeNull()
        ->and((string) $bill->total_charges)->toBe('600.00'); // 10 m³ × 50 + 100 standing
});
