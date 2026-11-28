<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use Carbon\Carbon;
use Livewire\Livewire;

// The meter agent only records this month's billing reading, read today: one mis-tap in the field
// must not save a check-only reading (no bill) or bill the wrong month.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 10:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Agent', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $customer = Customer::create(['customer_number' => 'AG-1', 'name' => 'Field Customer', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'AG-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    MeterInstallation::create(['connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'AG-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id]);
});

it('shows the agent the month and date instead of letting them change them', function () {
    $this->actingAs($this->agent);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->assertSeeText('Monthly bill for October 2026')->assertSeeText('read today, 12 Nov')
        ->assertDontSee('Check only (no bill)')->assertDontSee('Billing month')->assertDontSee('Date read');
});

it('always saves an agent\'s reading as the bill for the month being read, read today, whatever the browser sends', function () {
    $this->actingAs($this->agent);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->set('readingPurpose', 'MONITORING')->set('billingPeriod', '2026-09-01')->set('readingDate', '2026-09-05')
        ->set('currentReading', '112')->call('recordReading')->assertHasNoErrors();

    $reading = MeterReading::query()->sole();
    expect($reading->reading_purpose)->toBe('BILLING')
        // On 12 Nov the open month is October: meters are read early in the following month.
        ->and($reading->billing_period->toDateString())->toBe('2026-10-01')
        ->and($reading->reading_date->toDateString())->toBe('2026-11-12')
        ->and(Bill::query()->whereDate('billing_period', '2026-10-01')->count())->toBe(1);
});

it('still lets an administrator record a check reading or another month', function () {
    $this->actingAs($this->admin);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->assertSee('Check only (no bill)')
        ->set('readingPurpose', 'MONITORING')->set('readingDate', '2026-11-10')
        ->set('currentReading', '105')->call('recordReading')->assertHasNoErrors();

    expect(MeterReading::query()->sole()->reading_purpose)->toBe('MONITORING')->and(Bill::count())->toBe(0);
});

it('tells the agent, just above Save, that a reading without a photo holds the bill text for the office', function () {
    config(['sms.bill_review' => true]);
    $this->actingAs($this->agent);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->assertSeeInOrder(['Photo of the meter (recommended)', 'No photo yet: the customer\'s bill text will wait for the office to check this reading.', 'Save reading and create bill']);

    // Not said to an administrator, whose readings do not wait for a photo.
    $this->actingAs($this->admin);
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)->assertDontSee('No photo yet');
});
