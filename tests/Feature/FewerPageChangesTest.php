<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\WorkOrderService;
use App\Support\Staff;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2027-01-03 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id])
        ->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = Customer::create(['customer_number' => 'FP-1', 'name' => 'Fewer Pages', 'status' => 'ACTIVE', 'phone' => '0712000999']);
    $this->connection = Connection::create(['connection_number' => 'FP-CON', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-12-01']);
    MeterInstallation::create(['connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'FP-M', 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-12-01', 'initial_reading' => '10', 'created_by' => $this->admin->id]);
    $this->job = fn (string $source, string $type, bool $onConnection = true) => app(WorkOrderService::class)->raise($source, ['type' => $type, 'title' => 'Job', 'description' => 'Why',
        'customer_id' => $this->customer->id] + ($onConnection ? ['connection_id' => $this->connection->id] : []), Staff::automatic());
    $this->window = fn ($job) => Livewire::test('admin.jobs.jobs')->call('open', $job->id);
});

it('goes from a job straight to where it is done', function () {
    ($this->window)(($this->job)('read-required:'.$this->connection->id.':2026-12', 'METER_CHECK'))
        ->assertSee('Record reading')->assertSeeHtml(e(route('readings.record', ['connection' => $this->connection->id])));
    ($this->window)(($this->job)('health:duplicate_payment_reference:abc', 'BILLING_QUERY', false))
        ->assertSee('Open their payments')->assertSeeHtml(e(route('admin.billing.accounts.show', ['customer' => $this->customer->id, 'tab' => 'payments'])));
    ($this->window)(($this->job)('health:integrity', 'OTHER', false))->assertSee('Open Data health');
    ($this->window)(($this->job)('read-round:2026-12', 'METER_CHECK', false))->assertSee('Record readings');
});

it('opens a meter to read again from its job as a check, not a second bill', function () {
    ($this->job)('reread:bill:999', 'METER_CHECK');
    Livewire::withQueryParams(['connection' => (string) $this->connection->id])->test('meter-readings.record-reading')
        ->assertSet('readingPurpose', 'MONITORING')->assertSee('Read this meter again');
});

it('opens any other meter from its job for its monthly bill', function () {
    ($this->job)('read-required:'.$this->connection->id.':2026-12', 'METER_CHECK');
    Livewire::withQueryParams(['connection' => (string) $this->connection->id])->test('meter-readings.record-reading')
        ->assertSet('readingPurpose', 'BILLING')->assertSet('billingPeriod', '2026-12-01');
});

it('offers the bills once the last meter is read', function () {
    Livewire::withQueryParams(['start' => '1'])->test('meter-readings.record-reading')
        ->assertDontSee('Check and send the bills')
        ->set('currentReading', '15')->call('recordReading')->assertHasNoErrors()
        ->assertSee('All done')->assertSee('Check and send the bills');
});
