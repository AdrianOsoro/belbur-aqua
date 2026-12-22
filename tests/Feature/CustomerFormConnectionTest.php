<?php

use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Models\Zone;
use App\Support\BusinessDate;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    Zone::ensure('Kiambu Road');
});

it('adds a customer with their zone, meter and first reading in one form', function () {
    $component = Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->assertSet('newConnection.connectedAt', BusinessDate::today()->toDateString())
        ->assertSee('Water connection')->assertSee('Kiambu Road')
        ->set('name', 'Mary Wanjiru')->set('phone', '0712 345 678')
        ->set('newConnection.zone', 'Kiambu Road')->set('newConnection.meterNumber', ' 25061608 ')
        ->set('newConnection.initialReading', '27.99')->set('newConnection.address', 'Blue gate opposite the church')
        ->call('saveCustomer')->assertHasNoErrors();

    $customer = Customer::query()->where('name', 'Mary Wanjiru')->sole();
    $connection = $customer->connections()->sole();
    expect($connection->zone)->toBe('Kiambu Road')
        ->and($connection->address)->toBe('Blue gate opposite the church')
        ->and($connection->status)->toBe('ACTIVE');
    $installation = MeterInstallation::query()->where('connection_id', $connection->id)->sole();
    expect(Meter::query()->find($installation->meter_id)->meter_number)->toBe('25061608')
        ->and((float) $installation->initial_reading)->toBe(27.99);
    // Already set up: the customer's page, not the add-connection form again.
    $component->assertRedirect(route('admin.billing.accounts.show', ['customer' => $customer->id, 'tab' => 'connections']));
});

it('still adds a customer without a connection, to set up on their page afterwards', function () {
    $component = Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->set('name', 'Peter Otieno')->call('saveCustomer')->assertHasNoErrors();

    $customer = Customer::query()->where('name', 'Peter Otieno')->sole();
    expect($customer->connections()->exists())->toBeFalse();
    $component->assertRedirect(route('admin.billing.accounts.show', ['customer' => $customer->id, 'tab' => 'connections', 'add' => 'connection', 'new' => 1]));
});

it('asks for the meter number when a zone is chosen, and adds nobody until it is given', function () {
    Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->set('name', 'Jane Akinyi')->set('newConnection.zone', 'Kiambu Road')
        ->call('saveCustomer')->assertHasErrors(['newConnection.meterNumber' => 'required']);

    expect(Customer::query()->where('name', 'Jane Akinyi')->exists())->toBeFalse();
});

it('adds nobody when the meter is already installed elsewhere', function () {
    Meter::create(['meter_number' => 'M-IN-USE', 'status' => 'INSTALLED']);

    Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->set('name', 'John Kamau')->set('newConnection.meterNumber', 'M-IN-USE')
        ->call('saveCustomer')->assertHasErrors('newConnection.meterNumber');

    expect(Customer::query()->where('name', 'John Kamau')->exists())->toBeFalse();
});

it('shows a refused connection date under the form field and keeps the customer out too', function () {
    Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->set('name', 'Grace Muthoni')->set('newConnection.meterNumber', 'M-NEW-1')
        ->set('newConnection.connectedAt', BusinessDate::today()->addDays(3)->toDateString())
        ->call('saveCustomer')->assertHasErrors('newConnection.connectedAt');

    expect(Customer::query()->where('name', 'Grace Muthoni')->exists())->toBeFalse()
        ->and(Meter::query()->where('meter_number', 'M-NEW-1')->exists())->toBeFalse();
});

it('asks for status only when editing, and the connection only when adding', function () {
    $customer = Customer::create(['name' => 'Existing One', 'status' => 'ACTIVE']);

    Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->assertSee('Water connection')->assertDontSeeHtml('wire:model="status"');
    Livewire::test('admin.customers.manage-customers')->call('editCustomer', $customer->id)
        ->assertDontSee('Water connection')->assertSeeHtml('wire:model="status"');
});

it('names the water filter for what it does', function () {
    Livewire::test('admin.customers.manage-customers')
        ->assertSee('Water supply')->assertSee('On (connected)')->assertSee('Off (disconnected)')->assertSee('Waiting to be connected');
});
