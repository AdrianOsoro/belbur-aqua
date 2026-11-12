<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Models\Zone;
use Carbon\Carbon;
use Livewire\Livewire;

// The meter agent works on a phone in the field: the list says where each meter is, the form lets them
// call the customer, and a lost signal is announced instead of failing silently.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 10:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    Zone::create(['name' => 'Hilltop', 'sort_order' => 1]);
    Zone::create(['name' => 'Riverside', 'sort_order' => 2]);
    $this->stop = function (string $suffix, string $zone, ?string $address, string $phone = '0712 345 678'): Connection {
        $customer = Customer::create(['customer_number' => "FD-{$suffix}", 'name' => "Field {$suffix}", 'status' => 'ACTIVE', 'phone' => $phone]);
        $connection = Connection::create(['connection_number' => "FD-CON-{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => $zone, 'address' => $address, 'connected_at' => '2026-01-01']);
        MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "MTR-{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);

        return $connection;
    };
});

it('lists each meter with its address and number, under a heading for each zone', function () {
    ($this->stop)('1', 'Riverside', 'Plot 12, behind the church');
    ($this->stop)('2', 'Hilltop', '0.0');
    ($this->stop)('3', 'Hilltop', 'Next to the posho mill');
    $this->actingAs($this->agent);

    $page = Livewire::test('meter-readings.record-reading');
    $page->assertSeeInOrder(['Hilltop', 'Field 2', 'Meter MTR-2', 'Field 3', 'Next to the posho mill', 'Riverside', 'Field 1', 'Plot 12, behind the church'])
        ->assertSee('in walking order by zone');
    // An import placeholder is not shown as if it were directions.
    expect(substr_count($page->html(), '>0.0<'))->toBe(0);
});

it('shows the address and a call button on the reading form', function () {
    $connection = ($this->stop)('4', 'Hilltop', 'Blue gate, plot 7', '0712 345 678');
    $this->actingAs($this->agent);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $connection->id)
        ->assertSee('Blue gate, plot 7')->assertSee('href="tel:0712345678"', escape: false)->assertSee('Call 0712 345 678');
});

it('labels the agent\'s tabs on a phone and warns when there is no signal', function () {
    $this->actingAs($this->agent);

    $this->get(route('readings.record'))->assertOk()
        ->assertSee('<span class="sm:hidden">Readings</span>', escape: false)
        ->assertSee('<span class="sm:hidden">Source</span>', escape: false)
        ->assertSee('No signal. Nothing is saved until the connection is back', escape: false);
});

it('recognises import placeholders as no address', function (?string $value, ?string $expected) {
    expect(Connection::usableAddress($value))->toBe($expected);
})->with([
    ['0.0', null], ['0', null], ['N/A', null], ['n/a', null], ['oo', null], ['-', null], ['  ', null], [null, null],
    ['Plot 12', 'Plot 12'], ['  Behind the church ', 'Behind the church'], ['0.0 Road', '0.0 Road'],
]);

it('shows who is disconnected on the customer list on a phone', function () {
    $customer = Customer::create(['customer_number' => 'FD-OFF', 'name' => 'Water Off', 'status' => 'ACTIVE', 'phone' => '0700000000']);
    Connection::create(['connection_number' => 'FD-CON-OFF', 'customer_id' => $customer->id, 'status' => 'DISCONNECTED']);
    $this->actingAs($this->admin);

    $html = $this->get(route('admin.customers.index'))->assertOk()->getContent();
    expect($html)->toContain('<span class="mt-1 inline-block sm:hidden">');
});
