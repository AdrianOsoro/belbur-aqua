<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ServiceFee;
use App\Models\User;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-12 12:00:00'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['customer_number' => 'SFP-0001', 'name' => 'Fee Flow Customer', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'SFP-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    $this->fee = ServiceFee::create([
        'connection_id' => $this->connection->id, 'standard_fee' => '100.00', 'piping_fee' => '0.00',
        'assessed_at' => '2026-10-01', 'created_by' => $this->admin->id,
    ]);
});

it('sends fee payments to the one Record payment screen with the fee already chosen', function () {
    $link = route('admin.payments.record', ['customer' => $this->customer->id, 'charge' => 'service_fee_id:'.$this->fee->id]);

    Livewire::test('admin.service-management.new-service-fees')
        ->call('selectConnection', $this->connection->id)
        ->assertSee('Remaining balance')->assertSee('KES 100.00')
        ->assertSeeHtml(e($link));

    Livewire::withQueryParams(['customer' => (string) $this->customer->id, 'charge' => 'service_fee_id:'.$this->fee->id])
        ->test('admin.payments.record-payment')->set('method', 'CASH')
        ->assertSet('selectedServiceFeeId', $this->fee->id)
        ->assertSet('amount', '100.00')
        ->assertSet('allocationReason', 'New service fee payment')
        ->set('amount', '40.00')
        ->call('review')->assertHasNoErrors()->assertDispatched('modal-show', name: 'confirm-payment')
        ->call('recordPayment')->assertHasNoErrors();

    expect($this->fee->payments()->sum('payment_allocations.amount'))->toEqual('40.00');

    Livewire::test('admin.service-management.new-service-fees')
        ->call('selectConnection', $this->connection->id)
        ->assertSee('KES 60.00');
});

it('ignores a charge that does not belong to the customer', function () {
    $other = Customer::create(['customer_number' => 'SFP-0002', 'name' => 'Someone Else', 'status' => 'ACTIVE']);

    Livewire::withQueryParams(['customer' => (string) $other->id, 'charge' => 'service_fee_id:'.$this->fee->id])
        ->test('admin.payments.record-payment')->set('method', 'CASH')
        ->assertSet('selectedCustomerId', $other->id)
        ->assertSet('selectedServiceFeeId', null)
        ->assertSet('allocationReason', '');

    expect(Payment::count())->toBe(0);
});

it('hides the payment action once the fee is paid in full', function () {
    Livewire::withQueryParams(['customer' => (string) $this->customer->id, 'charge' => 'service_fee_id:'.$this->fee->id])
        ->test('admin.payments.record-payment')->set('method', 'CASH')->call('review')->call('recordPayment')->assertHasNoErrors();

    Livewire::test('admin.service-management.new-service-fees')
        ->call('selectConnection', $this->connection->id)
        ->assertDontSee('Record a payment');
});
