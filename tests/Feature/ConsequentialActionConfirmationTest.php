<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));
    $customer = Customer::create(['customer_number' => 'CUS-CONF001', 'name' => 'Otieno Achieng', 'phone' => '0700111222', 'status' => 'ACTIVE']);
    $this->connection = Connection::create([
        'connection_number' => 'CON-CONF001', 'customer_id' => $customer->id, 'zone' => 'Belbur',
        'address' => 'Plot 1', 'connected_at' => '2026-01-01', 'status' => 'ACTIVE',
    ]);
});

it('reviews a disconnection before changing anything, then disconnects on confirmation', function () {
    $ui = Livewire::test('admin.service-management.disconnections')
        ->call('selectConnection', $this->connection->id)
        ->set('effectiveDate', '2026-11-01')->set('reason', 'Non-payment of bills');

    $ui->call('review')->assertHasNoErrors()->assertDispatched('modal-show', name: 'confirm-disconnect')
        ->assertSee('Disconnect this connection?')->assertSee('Otieno Achieng');
    expect($this->connection->fresh()->status)->toBe('ACTIVE');

    $ui->call('disconnect')->assertHasNoErrors()->assertDispatched('modal-close', name: 'confirm-disconnect');
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED');
});

it('does not open the disconnection dialog when the form is invalid', function () {
    Livewire::test('admin.service-management.disconnections')
        ->call('selectConnection', $this->connection->id)
        ->set('effectiveDate', '')->set('reason', '')
        ->call('review')->assertHasErrors(['effectiveDate', 'reason'])->assertNotDispatched('modal-show');
});

it('does not open the correction dialog until the correction is valid', function () {
    Livewire::test('admin.readings.correct-reading')
        ->call('review')->assertHasErrors(['readingId', 'correctedValue', 'reason'])->assertNotDispatched('modal-show');
});
