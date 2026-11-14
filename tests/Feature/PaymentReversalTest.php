<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\PaymentAllocationAdjustment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $this->admin->id]);

    $this->makeCustomer = function (string $suffix, string $billAmount = '1000.00'): array {
        $customer = Customer::create(['customer_number' => 'CUS-'.$suffix, 'name' => 'Customer '.$suffix, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => 'CON-'.$suffix, 'customer_id' => $customer->id, 'status' => 'ACTIVE']);
        $meter = Meter::create(['meter_number' => 'M-'.$suffix, 'status' => 'INSTALLED']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => $meter->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        $reading = MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-10-01', 'reading_date' => '2026-10-04', 'reading_value' => '10', 'recorded_by' => $this->admin->id]);
        $bill = Bill::create([
            'bill_number' => 'BILL-'.$suffix, 'connection_id' => $connection->id, 'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $this->tariff->id,
            'billing_period' => '2026-10-01', 'previous_reading' => '0', 'current_reading' => '10', 'consumption' => '10', 'rate_per_m3' => '100.00',
            'consumption_charge' => $billAmount, 'standing_fee' => '0.00', 'total_charges' => $billAmount, 'due_date' => '2026-10-16', 'status' => 'UNPAID',
        ]);
        // Issued the day it was read, before the payments below (statements date a bill by its issue day).
        $bill->forceFill(['created_at' => '2026-10-04 06:00:00'])->saveQuietly();

        return [$customer, $bill];
    };

    $this->pay = fn (Customer $customer, string $amount, string $reference = 'QK12AB34CD', string $method = 'MPESA') => app(PaymentService::class)
        ->recordAndAllocate($customer, null, $amount, $method, CarbonImmutable::parse('2026-10-10 09:00', 'UTC'), $this->admin, $reference);
});

it('reverses a payment: the bill reopens, the balance returns, and the history stays', function () {
    [$customer, $bill] = ($this->makeCustomer)('A');
    $payment = ($this->pay)($customer, '1000.00');
    expect($bill->fresh()->status)->toBe('PAID');
    expect(app(AccountService::class)->accountBalance($customer))->toBe('0.00');

    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Entered twice by mistake');

    $payment->refresh();
    expect($payment->reversed_at)->not->toBeNull()
        ->and($payment->reversal_reason)->toBe('Entered twice by mistake')
        ->and((string) $payment->allocations()->sum('amount'))->toBe('0.00')
        ->and($bill->fresh()->status)->toBe('UNPAID')
        ->and(app(AccountService::class)->accountBalance($customer))->toBe('1000.00')
        ->and(PaymentAllocationAdjustment::query()->count())->toBe(1);

    $summary = app(AccountService::class)->summary($customer);
    expect($summary['total_payments_received'])->toBe('0.00')->and($summary['unallocated_credit'])->toBe('0.00');
    expect(app(AccountService::class)->chargeBreakdown($customer)['payments'])->toBe('0.00');

    // The statement shows the payment and its reversal, ending where it started.
    $ledger = collect(app(AccountService::class)->paginatedLedger($customer)->items());
    expect($ledger->pluck('type')->all())->toBe(['BILL', 'PAYMENT', 'PAYMENT_REVERSAL'])
        ->and($ledger->last()['balance'])->toBe('1000.00');
});

it('does not let a reversed payment be used as credit later', function () {
    [$customer] = ($this->makeCustomer)('A');
    $payment = ($this->pay)($customer, '1000.00');
    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Cheque bounced');
    app(PaymentService::class)->applyCustomerCredit($customer);

    expect((string) $payment->allocations()->sum('amount'))->toBe('0.00');
});

it('applies other credit to the charges a reversal reopens', function () {
    [$customer, $bill] = ($this->makeCustomer)('A');
    $first = ($this->pay)($customer, '1000.00', 'QK12AB34CD');
    ($this->pay)($customer, '400.00', 'QK12AB34CE'); // all credit

    app(PaymentReversalService::class)->reverse($first, $this->admin, 'Duplicate entry');

    expect($bill->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and(app(AccountService::class)->accountBalance($customer))->toBe('600.00');
});

it('refuses to reverse twice, or without a reason', function () {
    [$customer] = ($this->makeCustomer)('A');
    $payment = ($this->pay)($customer, '1000.00');

    expect(fn () => app(PaymentReversalService::class)->reverse($payment, $this->admin, ' '))->toThrow(ValidationException::class);
    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Duplicate entry');
    expect(fn () => app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Duplicate entry'))->toThrow(ValidationException::class);
});

it('only lets administrators reverse payments', function () {
    [$customer] = ($this->makeCustomer)('A');
    $payment = ($this->pay)($customer, '1000.00');
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    expect(fn () => app(PaymentReversalService::class)->reverse($payment, $agent, 'Duplicate entry'))->toThrow(AuthorizationException::class);
    expect($payment->fresh()->reversed_at)->toBeNull();
});

it('moves a payment to the right customer with the same amount, reference and date', function () {
    [$wrong, $wrongBill] = ($this->makeCustomer)('A');
    [$right, $rightBill] = ($this->makeCustomer)('B', '700.00');
    $payment = ($this->pay)($wrong, '1000.00');

    $moved = app(PaymentReversalService::class)->transfer($payment, $right, $this->admin, 'Customer typed the neighbour\'s account');

    $payment->refresh();
    expect($moved->customer_id)->toBe($right->id)
        ->and((string) $moved->amount)->toBe('1000.00')
        ->and($moved->transaction_reference)->toBe('QK12AB34CD')
        ->and($moved->paid_at->equalTo($payment->paid_at))->toBeTrue()
        ->and($moved->transferred_from_payment_id)->toBe($payment->id)
        ->and($payment->transferred_to_payment_id)->toBe($moved->id)
        ->and($wrongBill->fresh()->status)->toBe('UNPAID')
        ->and($rightBill->fresh()->status)->toBe('PAID')
        ->and(app(AccountService::class)->accountBalance($wrong))->toBe('1000.00')
        ->and(app(AccountService::class)->accountBalance($right))->toBe('-300.00');

    $ledger = collect(app(AccountService::class)->paginatedLedger($wrong)->items());
    expect($ledger->last()['type'])->toBe('PAYMENT_TRANSFER');

    // The money was collected once, not twice.
    expect((string) Payment::query()->counted()->sum('amount'))->toBe('1000.00');
});

it('refuses to move a payment to the same customer or an inactive one', function () {
    [$customer] = ($this->makeCustomer)('A');
    [$inactive] = ($this->makeCustomer)('B');
    $inactive->update(['status' => 'INACTIVE']);
    $payment = ($this->pay)($customer, '1000.00');

    expect(fn () => app(PaymentReversalService::class)->transfer($payment, $customer, $this->admin, 'Testing a move'))->toThrow(ValidationException::class);
    expect(fn () => app(PaymentReversalService::class)->transfer($payment, $inactive, $this->admin, 'Testing a move'))->toThrow(ValidationException::class);
    expect($payment->fresh()->reversed_at)->toBeNull();
});

it('lets the money be recorded again after a wrong entry is reversed', function () {
    [$customer] = ($this->makeCustomer)('A');
    $payment = ($this->pay)($customer, '100.00');
    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Wrong amount typed');

    $again = ($this->pay)($customer, '1000.00');

    expect($again->id)->not->toBe($payment->id)
        ->and(app(AccountService::class)->accountBalance($customer))->toBe('0.00');
});

it('sends a reversed M-Pesa receipt back for review, and follows a moved one', function () {
    [$customer] = ($this->makeCustomer)('A');
    [$other] = ($this->makeCustomer)('B');
    $first = ($this->pay)($customer, '1000.00', 'QK12AB34CD');
    $second = ($this->pay)($customer, '500.00', 'QK12AB34CE');
    $reversedTx = MpesaTransaction::query()->create(['source' => 'C2B', 'trans_id' => 'QK12AB34CD', 'amount' => '1000.00', 'paid_at' => now(), 'status' => MpesaTransaction::RECORDED, 'customer_id' => $customer->id, 'payment_id' => $first->id]);
    $movedTx = MpesaTransaction::query()->create(['source' => 'C2B', 'trans_id' => 'QK12AB34CE', 'amount' => '500.00', 'paid_at' => now(), 'status' => MpesaTransaction::RECORDED, 'customer_id' => $customer->id, 'payment_id' => $second->id]);

    app(PaymentReversalService::class)->reverse($first, $this->admin, 'Not this customer\'s money');
    $moved = app(PaymentReversalService::class)->transfer($second, $other, $this->admin, 'Wrong account number');

    expect($reversedTx->fresh())->status->toBe(MpesaTransaction::NEEDS_REVIEW)->payment_id->toBeNull();
    expect($movedTx->fresh())->status->toBe(MpesaTransaction::RECORDED)->payment_id->toBe($moved->id)->customer_id->toBe($other->id);
});

it('reverses and moves payments from the customer page', function () {
    [$customer, $bill] = ($this->makeCustomer)('A');
    [$right] = ($this->makeCustomer)('B');
    $payment = ($this->pay)($customer, '1000.00');

    Livewire::test('admin.billing.account-payments', ['customerId' => $customer->id])
        ->call('start', $payment->id, 'move')
        ->set('reason', 'Wrong account')
        ->call('save')
        ->assertHasErrors('transferToId')
        ->set('customerSearch', 'Customer B')
        ->assertSee('CUS-B')
        ->call('chooseCustomer', $right->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Moved to CUS-B');

    expect($payment->fresh()->transferred_to_payment_id)->not->toBeNull();
    $this->get(route('admin.payments.receipt', $payment))->assertOk()->assertSee('REVERSED')->assertSee('CUS-B');
});
