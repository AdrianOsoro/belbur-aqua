<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);

    $tariff = TariffSchedule::create([
        'name' => 'Test Belbur Tariff',
        'effective_from' => '2026-01-01',
        'standing_fee' => 200,
        'due_days' => 15,
        'created_by' => $this->admin->id,
    ]);

    $tariff->brackets()->createMany([
        ['min_consumption' => 0,  'max_consumption' => 3.9999,  'rate_per_m3' => 95],
        ['min_consumption' => 4,  'max_consumption' => 6.9999,  'rate_per_m3' => 125],
        ['min_consumption' => 7,  'max_consumption' => 10.9999, 'rate_per_m3' => 155],
        ['min_consumption' => 11, 'max_consumption' => 15.9999, 'rate_per_m3' => 175],
        ['min_consumption' => 16, 'max_consumption' => 20.9999, 'rate_per_m3' => 195],
        ['min_consumption' => 21, 'max_consumption' => null, 'rate_per_m3' => 225],
    ]);

    $customer = Customer::create([
        'customer_number' => 'CUST-001',
        'name' => 'Test Customer',
        'status' => 'ACTIVE',
    ]);

    $this->connection = Connection::create([
        'connection_number' => 'CON-001',
        'customer_id' => $customer->id,
        'status' => 'ACTIVE',
    ]);

    $meter = Meter::create([
        'meter_number' => 'METER-001',
        'status' => 'INSTALLED',
    ]);

    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id,
        'meter_id' => $meter->id,
        'installed_at' => '2026-01-01',
        'initial_reading' => '100.0000',
        'created_by' => $this->admin->id,
    ]);
});

it('uses the installation initial reading for the first bill', function () {
    $bill = app(ReadingService::class)->record(
        $this->installation,
        Carbon::parse('2026-09-01'),
        Carbon::parse('2026-09-03'),
        '108.0000',
        $this->admin
    );

    expect($bill->previous_reading)->toBe('100.0000')
        ->and($bill->current_reading)->toBe('108.0000')
        ->and($bill->consumption)->toBe('8.0000')
        ->and($bill->total_charges)->toBe('1440.00');
});

it('automatically uses the previous month reading for the next bill', function () {
    $service = app(ReadingService::class);

    $septemberBill = $service->record(
        $this->installation,
        Carbon::parse('2026-09-01'),
        Carbon::parse('2026-09-03'),
        '108.0000',
        $this->admin
    );

    $octoberBill = $service->record(
        $this->installation,
        Carbon::parse('2026-10-01'),
        Carbon::parse('2026-10-03'),
        '113.0000',
        $this->admin
    );

    expect($septemberBill->previous_reading)->toBe('100.0000')
        ->and($septemberBill->current_reading)->toBe('108.0000')
        ->and($octoberBill->previous_reading)->toBe('108.0000')
        ->and($octoberBill->current_reading)->toBe('113.0000')
        ->and($octoberBill->consumption)->toBe('5.0000')
        ->and($octoberBill->rate_per_m3)->toBe('125.00')
        ->and($octoberBill->total_charges)->toBe('825.00');
});