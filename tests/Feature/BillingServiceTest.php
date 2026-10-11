<?php

use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $admin = User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);

    $tariff = TariffSchedule::create([
        'name' => 'Test Belbur Tariff',
        'effective_from' => '2026-01-01',
        'standing_fee' => 200,
        'due_days' => 15,
        'created_by' => $admin->id,
    ]);

    $tariff->brackets()->createMany([
        ['min_consumption' => 0,  'max_consumption' => 3.9999,  'rate_per_m3' => 95],
        ['min_consumption' => 4,  'max_consumption' => 6.9999,  'rate_per_m3' => 125],
        ['min_consumption' => 7,  'max_consumption' => 10.9999, 'rate_per_m3' => 155],
        ['min_consumption' => 11, 'max_consumption' => 15.9999, 'rate_per_m3' => 175],
        ['min_consumption' => 16, 'max_consumption' => 20.9999, 'rate_per_m3' => 195],
        ['min_consumption' => 21, 'max_consumption' => null,    'rate_per_m3' => 225],
    ]);
});

it('calculates a Belbur bill using the whole consumption bracket', function () {
    $result = app(BillingService::class)->calculate(
        Carbon::parse('2026-10-01'),
        '100.0000',
        '108.0000'
    );

    expect($result)
        ->consumption->toBe('8.0000')
        ->rate_per_m3->toBe('155.00')
        ->consumption_charge->toBe('1240.00')
        ->standing_fee->toBe('200.00')
        ->total_charges->toBe('1440.00');
});

it('selects the correct rate for each tariff bracket', function (
    string $consumption,
    string $expectedRate
) {
    $service = app(BillingService::class);

    $result = $service->calculate(
        Carbon::parse('2026-10-01'),
        '100.0000',
        (string) (100 + (float) $consumption)
    );

    expect($result['rate_per_m3'])->toBe($expectedRate);
})->with([
    'first bracket'  => ['3.0000', '95.00'],
    'second bracket' => ['5.0000', '125.00'],
    'third bracket'  => ['8.0000', '155.00'],
    'fourth bracket' => ['12.0000', '175.00'],
    'fifth bracket'  => ['18.0000', '195.00'],
    'sixth bracket'  => ['25.0000', '225.00'],
]);

it('rejects a reading lower than the previous reading', function () {
    app(BillingService::class)->calculate(
        Carbon::parse('2026-10-01'),
        '108.0000',
        '100.0000'
    );
})->throws(
    RuntimeException::class,
    'Current reading cannot be lower than previous reading.'
);

it('only creates bills for billing readings through the complete Belbur domain', function (string $purpose) {
    $admin = User::where('role', 'ADMIN')->firstOrFail();

    $customer = \App\Models\Customer::create([
        'customer_number' => 'CUST-TEST-001',
        'name' => 'Integration Test Customer',
        'phone' => '0712345678',
        'status' => 'ACTIVE',
    ]);

    $connection = $customer->connections()->create([
        'connection_number' => 'CON-TEST-001',
        'zone' => 'Test Zone',
        'address' => 'Test Address',
        'connected_at' => '2026-01-01',
        'status' => 'ACTIVE',
    ]);

    $meter = \App\Models\Meter::create([
        'meter_number' => 'METER-TEST-001',
        'status' => 'INSTALLED',
    ]);

    $installation = \App\Models\MeterInstallation::create([
        'connection_id' => $connection->id,
        'meter_id' => $meter->id,
        'installed_at' => '2026-01-01',
        'initial_reading' => '100.0000',
        'created_by' => $admin->id,
    ]);

    $reading = \App\Models\MeterReading::create([
        'meter_installation_id' => $installation->id,
        'billing_period' => '2026-10-01',
        'reading_date' => '2026-10-03',
        'reading_value' => '108.0000',
        'recorded_by' => $admin->id,
        'reading_purpose' => $purpose,
    ]);

    if ($purpose === 'MONITORING') {
        $originalReading = $reading->fresh()->getAttributes();
        expect(fn () => app(BillingService::class)->createBill($reading, '100.0000'))
            ->toThrow(RuntimeException::class, 'Monitoring readings cannot generate bills.');

        expect($reading->fresh()->getAttributes())->toBe($originalReading)
            ->and($reading->bill()->exists())->toBeFalse();
        $this->assertDatabaseCount('bills', 0);
        $this->assertDatabaseCount('meter_readings', 1);

        return;
    }

    $bill = app(BillingService::class)->createBill(
        $reading,
        '100.0000'
    );

    expect($bill)
        ->toBeInstanceOf(\App\Models\Bill::class)
        ->connection_id->toBe($connection->id)
        ->meter_reading_id->toBe($reading->id)
        ->previous_reading->toBe('100.0000')
        ->current_reading->toBe('108.0000')
        ->consumption->toBe('8.0000')
        ->rate_per_m3->toBe('155.00')
        ->consumption_charge->toBe('1240.00')
        ->standing_fee->toBe('200.00')
        ->total_charges->toBe('1440.00')
        ->status->toBe('UNPAID');

    expect($reading->bill->id)->toBe($bill->id);

    $this->assertDatabaseHas('bills', [
        'id' => $bill->id,
        'connection_id' => $connection->id,
        'meter_reading_id' => $reading->id,
        'status' => 'UNPAID',
    ]);
})->with(['BILLING', 'MONITORING']);