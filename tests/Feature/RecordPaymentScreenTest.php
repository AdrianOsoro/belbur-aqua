<?php

use App\Models\AccountAdjustment;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['customer_number' => 'CUS-PAYUI001', 'name' => 'Wanjiru Kamau', 'phone' => '0712000111', 'status' => 'ACTIVE']);
    AccountAdjustment::create([
        'customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '1500.00',
        'adjustment_date' => '2026-10-01', 'reason' => 'Opening', 'created_by' => $this->admin->id,
    ]);
    $this->actingAs($this->admin);
});

it('enters payment times on the Nairobi clock and stores them as the correct instant', function () {
    // 21:30 UTC on 1 Nov is 00:30 on 2 Nov in Nairobi.
    $this->travelTo(Carbon::parse('2026-11-01 21:30:00', 'UTC'));

    $ui = Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->assertSet('paidAt', '2026-11-02T00:30');
    $ui->call('selectCustomer', $this->customer->id)->set('amount', '100')->call('recordPayment')->assertHasNoErrors();

    expect(Payment::sole()->paid_at->utc()->toDateTimeString())->toBe('2026-11-01 21:30:00');
});

it('shows the balance, amounts due and the balance after the payment before anything is saved', function () {
    Livewire::test('admin.payments.record-payment')->set('method', 'CASH')
        ->set('search', 'Wanjiru')
        ->assertSee('KES 1,500.00')->assertSee('owed')
        ->call('selectCustomer', $this->customer->id)
        ->assertSee('Account balance')->assertSee('Reconnection and service fees due')->assertSee('Credit available')
        ->set('amount', '400')
        ->assertSee('Balance after this payment')->assertSee('KES 1,100.00');

    expect(Payment::count())->toBe(0);
});

it('counts an imported opening balance as water owed, not as a fee', function () {
    Livewire::test('admin.payments.record-payment')->set('method', 'CASH')
        ->call('selectCustomer', $this->customer->id)
        ->assertViewHas('waterAdjustmentsTotal', '1500.00')
        ->assertViewHas('feesTotal', '0.00')
        ->assertSee('Includes KES 1,500.00 opening balance or adjustments')
        ->assertSee('Opening balance (water)');
});

it('validates, then asks for confirmation before recording', function () {
    $ui = Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $this->customer->id);

    $ui->call('review')->assertHasErrors('amount')->assertNotDispatched('modal-show');
    $ui->set('amount', '250.00')->call('review')->assertHasNoErrors()->assertDispatched('modal-show', name: 'confirm-payment');
    expect(Payment::count())->toBe(0);

    $ui->call('recordPayment')->assertHasNoErrors()->assertSee('Payment of KES 250.00 recorded for Wanjiru Kamau.')->assertSee('Print receipt');
    expect(Payment::sole()->amount)->toBe('250.00');
});

it('asks why when a specific charge is paid first', function () {
    $adjustment = AccountAdjustment::sole();

    Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->call('selectCustomer', $this->customer->id)
        ->call('selectCharge', 'account_adjustment_id', $adjustment->id)
        ->assertSet('amount', '1500.00')
        ->call('review')->assertHasErrors(['allocationReason' => 'Say why this charge should be paid first.']);
});

it('starts with the customer selected when opened from their account page', function () {
    $this->get(route('admin.payments.record', ['customer' => $this->customer->id]))
        ->assertOk()->assertSee('Wanjiru Kamau')->assertSee('Account balance');

    $this->get(route('admin.payments.record', ['customer' => 'abc']))->assertOk()->assertDontSee('Account balance');
});
