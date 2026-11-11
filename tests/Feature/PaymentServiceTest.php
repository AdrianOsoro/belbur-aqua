<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\ReconnectionService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);
    $this->actingAs($this->admin);

    $this->customer = Customer::create([
        'customer_number' => 'CUST-PAY-001',
        'name' => 'Payment Test Customer',
        'status' => 'ACTIVE',
    ]);

    $this->connection = Connection::create([
        'connection_number' => 'CON-PAY-001',
        'customer_id' => $this->customer->id,
        'status' => 'ACTIVE',
    ]);

    $this->meter = Meter::create([
        'meter_number' => 'METER-PAY-001',
        'status' => 'INSTALLED',
    ]);

    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id,
        'meter_id' => $this->meter->id,
        'installed_at' => '2026-01-01',
        'initial_reading' => '100.0000',
        'created_by' => $this->admin->id,
    ]);

    $this->reading = MeterReading::create([
        'meter_installation_id' => $this->installation->id,
        'billing_period' => '2026-10-01',
        'reading_date' => '2026-10-04',
        'reading_value' => '108.0000',
        'recorded_by' => $this->admin->id,
    ]);

    $this->tariff = TariffSchedule::create([
        'name' => 'Payment Test Tariff',
        'effective_from' => '2026-01-01',
        'standing_fee' => '200.00',
        'due_days' => 15,
        'created_by' => $this->admin->id,
    ]);

    /*
     * PaymentService itself does not care how this bill was calculated.
     * We create a fixed KES 1,440 bill so these tests focus only on
     * payment/allocation behaviour.
     */
    $this->bill = Bill::create([
        'bill_number' => 'BILL-PAY-001',
        'connection_id' => $this->connection->id,
        'meter_reading_id' => $this->reading->id,
        'tariff_schedule_id' => $this->tariff->id,
        'billing_period' => '2026-10-01',
        'previous_reading' => '100.0000',
        'current_reading' => '108.0000',
        'consumption' => '8.0000',
        'rate_per_m3' => '155.00',
        'consumption_charge' => '1240.00',
        'standing_fee' => '200.00',
        'total_charges' => '1440.00',
        'due_date' => '2026-10-16',
        'status' => 'UNPAID',
    ]);
});

function createPayment(
    User $admin,
    Customer $customer,
    Connection $connection,
    string $number,
    string $amount
): Payment {
    return Payment::create([
        'payment_number' => $number,
        'customer_id' => $customer->id,
        'connection_id' => $connection->id,
        'amount' => $amount,
        'method' => 'MPESA',
        'transaction_reference' => 'TEST-'.$number,
        'paid_at' => now(),
        'recorded_by' => $admin->id,
    ]);
}

it('rejects void bill targets without changing receipts allocations or audit history', function () {
    $this->bill->update(['status' => 'VOID']);
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'VOID-GUARD', '500.00');
    $service = app(PaymentService::class);

    expect(fn () => $service->recordAndAllocate(
        $this->customer, $this->bill, '100.00', 'CASH', Carbon::today(), $this->admin,
    ))->toThrow(ValidationException::class, 'Void bills');
    expect($this->bill->fresh()->status)->toBe('VOID')
        ->and(Payment::count())->toBe(1)
        ->and($payment->allocations()->count())->toBe(0)
        ->and(DB::table('payment_allocation_operations')->count())->toBe(0);
});

it('rejects new and replayed unassigned receipts from a persistently inactive recorder', function (bool $replay) {
    $service = app(PaymentService::class);
    if ($replay) {
        $service->recordAndAllocate(
            $this->customer, null, '100.00', 'CASH', Carbon::today(), $this->admin, operationKey: 'active-recorder',
        );
    }
    $payments = Payment::count();
    $allocations = DB::table('payment_allocations')->count();
    $operations = DB::table('payment_allocation_operations')->count();
    User::whereKey($this->admin->id)->update(['active' => false]);

    expect(fn () => $service->recordAndAllocate(
        $this->customer, null, '100.00', 'CASH', Carbon::today(), $this->admin, operationKey: 'active-recorder',
    ))->toThrow(AuthorizationException::class, 'Only active administrators');
    expect(Payment::count())->toBe($payments)
        ->and(DB::table('payment_allocations')->count())->toBe($allocations)
        ->and(DB::table('payment_allocation_operations')->count())->toBe($operations);
})->with([false, true]);

it('settles mixed water adjustment and reconnection charges with deterministic type ties', function () {
    $this->connection->update(['status' => 'DISCONNECTED']);
    $request = app(ReconnectionService::class)->request($this->connection, $this->admin);
    $request->update(['assessed_at' => '2026-10-01']);
    $debit = AccountAdjustment::create([
        'customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '100.00',
        'adjustment_date' => '2026-10-01', 'reason' => 'Opening arrears', 'created_by' => $this->admin->id,
    ]);
    $payment = app(PaymentService::class)->recordAndAllocate(
        $this->customer, null, '2000.00', 'CASH', Carbon::today(), $this->admin,
    );
    expect($payment->allocations()->where('account_adjustment_id', $debit->id)->sole()->amount)->toBe('100.00')
        ->and($this->bill->paymentAllocations()->sole()->amount)->toBe('1440.00')
        ->and($this->bill->fresh()->status)->toBe('PAID')
        ->and($request->paymentAllocations()->sole()->amount)->toBe('460.00')
        ->and(app(ReconnectionService::class)->feeOutstanding($request))->toBe('540.00');
    $targets = $payment->allocations()->orderBy('id')->get();
    expect($targets[0]->account_adjustment_id)->toBe($debit->id)
        ->and($targets[1]->bill_id)->toBe($this->bill->id)
        ->and($targets[2]->reconnection_request_id)->toBe($request->id);
});

it('targets a fee while old water remains and applies its excess to the water bill', function () {
    $this->connection->update(['status' => 'DISCONNECTED']);
    $request = app(ReconnectionService::class)->request($this->connection, $this->admin);
    $payment = app(PaymentService::class)->recordAndAllocate(
        $this->customer, null, '1500.00', 'CASH', Carbon::today(), $this->admin,
        reconnectionRequest: $request, allocationReason: 'Pay fee first',
    );
    expect($request->paymentAllocations()->sole()->amount)->toBe('1000.00')
        ->and($this->bill->paymentAllocations()->sole()->amount)->toBe('500.00')
        ->and(app(PaymentService::class)->outstanding($this->bill))->toBe('940.00')
        ->and($payment->allocations()->sum('amount'))->toBe('1500.00');
    app(PaymentService::class)->applyAvailableCredit($this->bill);
    expect(app(PaymentService::class)->outstanding($this->bill))->toBe('940.00');
});

it('lets only active administrators record payments; meter agents only record readings', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $service = app(PaymentService::class);
    expect(fn () => $service->recordAndAllocate($this->customer, null, '100.00', 'CASH', Carbon::today(), $agent))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $service->recordAndAllocate($this->customer, $this->bill, '100.00', 'CASH', Carbon::today(), $agent))
        ->toThrow(AuthorizationException::class);
    $this->admin->update(['active' => false]);
    expect(fn () => $service->recordAndAllocate($this->customer, $this->bill, '100.00', 'CASH', Carbon::today(), $this->admin))
        ->toThrow(AuthorizationException::class)
        ->and(Payment::count())->toBe(0);
});

it('targets opening or debit adjustments and rejects credit adjustment targets atomically', function () {
    $debit = AccountAdjustment::create([
        'customer_id' => $this->customer->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '100.00',
        'adjustment_date' => '2026-11-01', 'reason' => 'Debit correction', 'created_by' => $this->admin->id,
    ]);
    $service = app(PaymentService::class);
    $payment = $service->recordAndAllocate(
        $this->customer, null, '150.00', 'CASH', Carbon::today(), $this->admin,
        allocationReason: 'Settle debit correction first', accountAdjustment: $debit,
    );
    expect($payment->allocations()->where('account_adjustment_id', $debit->id)->sole()->amount)->toBe('100.00')
        ->and($this->bill->paymentAllocations()->sole()->amount)->toBe('50.00');
    $credit = $debit->replicate();
    $credit->type = 'CREDIT_ADJUSTMENT';
    $credit->save();
    expect(fn () => $service->recordAndAllocate(
        $this->customer, null, '100.00', 'CASH', Carbon::today(), $this->admin,
        accountAdjustment: $credit,
    ))->toThrow(ValidationException::class);
    expect(Payment::count())->toBe(1)
        ->and(DB::table('payment_allocations')->where('account_adjustment_id', $credit->id)->count())->toBe(0);
});

it('partially pays a bill', function () {
    $service = app(PaymentService::class);
    $payment = $service->recordAndAllocate($this->customer, $this->bill, '500.00', 'MPESA', Carbon::today(), $this->admin, 'QK00000101');

    expect($this->bill->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and($service->outstanding($this->bill->fresh()))->toBe('940.00');
    $this->assertDatabaseHas('payment_allocations', [
        'payment_id' => $payment->id, 'bill_id' => $this->bill->id, 'amount' => '500.00',
    ]);
});

it('fully settles a bill using multiple payments', function () {
    $service = app(PaymentService::class);
    $service->recordAndAllocate($this->customer, $this->bill, '500.00', 'MPESA', Carbon::today(), $this->admin, 'QK00000102');
    $service->recordAndAllocate($this->customer, $this->bill, '940.00', 'MPESA', Carbon::today(), $this->admin, 'QK00000103');

    expect($this->bill->fresh()->status)->toBe('PAID')
        ->and($service->outstanding($this->bill->fresh()))->toBe('0.00');
});

it('leaves overpayment money unallocated', function () {
    $service = app(PaymentService::class);
    $payment = $service->recordAndAllocate($this->customer, $this->bill, '2000.00', 'MPESA', Carbon::today(), $this->admin, 'QK00000104');

    expect($this->bill->fresh()->status)->toBe('PAID')
        ->and($service->outstanding($this->bill->fresh()))->toBe('0.00')
        ->and((string) $payment->allocations()->sum('amount'))->toBe('1440.00');
});

it('rejects paying another customers bill', function () {
    $otherCustomer = Customer::create(['customer_number' => 'CUST-PAY-002', 'name' => 'Different Customer', 'status' => 'ACTIVE']);

    expect(fn () => app(PaymentService::class)->recordAndAllocate($otherCustomer, $this->bill, '500.00', 'MPESA', Carbon::today(), $this->admin, 'QK00000105'))
        ->toThrow(ValidationException::class, 'The selected bill does not belong to this customer.');
    expect(Payment::count())->toBe(0);
});

it('retries a normalized payment without allocating again and rejects changed payloads', function () {
    $service = app(PaymentService::class);
    $date = now()->startOfSecond();
    $record = fn (string $amount, ?Bill $bill = null, string $key = 'payment-retry', bool $repeat = false) => $service->recordAndAllocate(
        $this->customer, $bill ?? $this->bill, $amount, 'CASH', $date, $this->admin,
        transactionReference: 'LEGACY-REF', notes: 'Receipt', operationKey: $key, allowRepeatedReference: $repeat,
    );
    $first = $record('0.300');
    expect($record('0.30')->id)->toBe($first->id)
        ->and($first->allocations()->count())->toBe(1);
    expect(fn () => $record('0.31'))->toThrow(ValidationException::class, 'already used for a different request');
    expect(Payment::count())->toBe(1);
    // References are not idempotency keys: a new key is a new payment, but repeating the reference
    // needs the administrator's confirmation that it really is a different payment.
    expect(fn () => $record('0.30', key: 'another-payment'))->toThrow(ValidationException::class, 'already used');
    $record('0.30', key: 'another-payment', repeat: true);
    expect(Payment::count())->toBe(2);
});

it('marks a zero charge bill paid and leaves the payment as credit', function () {
    $this->bill->update(['total_charges' => '0.00']);
    $payment = app(PaymentService::class)->recordAndAllocate(
        $this->customer, $this->bill, '0.30', 'CASH', now(), $this->admin,
    );
    expect($payment->allocations()->count())->toBe(0)
        ->and($this->bill->fresh()->status)->toBe('PAID');
});

it('rolls back a payment and its operation key when allocation fails', function () {
    $date = now();
    $service = app(PaymentService::class);
    $record = fn () => $service->recordAndAllocate($this->customer, $this->bill, '0.30', 'CASH', $date, $this->admin, operationKey: 'rollback-payment');
    DB::statement('SAVEPOINT before_failure');
    DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT test_allocation_failure CHECK (amount > 1)');
    expect($record)->toThrow(QueryException::class);
    expect(Payment::where('operation_key', 'rollback-payment')->exists())->toBeFalse();
    DB::statement('ROLLBACK TO SAVEPOINT before_failure');
    expect($record()->operation_key)->toBe('rollback-payment');
});

it('validates payment amounts methods and keys before writing', function (string $amount, string $method, ?string $key) {
    expect(fn () => app(PaymentService::class)->recordAndAllocate(
        $this->customer, null, $amount, $method, now(), $this->admin, operationKey: $key,
    ))->toThrow(ValidationException::class);
    expect(Payment::count())->toBe(0);
})->with([
    ['0.004', 'CASH', null], ['1e2', 'CASH', null], ['10000000000', 'CASH', null],
    ['1', 'INVALID', null], ['1', 'CASH', ''], ['1', 'CASH', str_repeat('a', 101)],
]);

it('keeps the payment UI key on failure and rotates it only on success', function () {
    $this->actingAs($this->admin);
    $ui = Livewire\Livewire::test('admin.payments.record-payment')->set('method', 'CASH');
    $key = $ui->get('operationKey');
    expect(Str::isUuid($key))->toBeTrue();
    $ui->call('clearSelection')->assertSet('operationKey', $key)
        ->set('selectedCustomerId', $this->customer->id)
        ->set('amount', '0')->call('recordPayment')->assertHasErrors('amount')
        ->assertSet('operationKey', $key);
    $ui->set('amount', '0.30')->call('recordPayment')->assertHasNoErrors();
    expect($ui->get('operationKey'))->not->toBe($key);
    expect(Payment::where('operation_key', $key)->count())->toBe(1);
});

it('fingerprints every payment input rather than only its value', function (string $field) {
    $arguments = [
        'customer' => $this->customer, 'bill' => null, 'amount' => '0.30',
        'method' => 'CASH', 'paidAt' => now()->startOfSecond(), 'recordedBy' => $this->admin,
        'transactionReference' => 'REF', 'notes' => 'Notes', 'operationKey' => 'payload-payment',
    ];
    $service = app(PaymentService::class);
    $service->recordAndAllocate(...$arguments);
    $arguments[$field] = match ($field) {
        'customer' => Customer::create(['customer_number' => 'PAYLOAD-CUSTOMER', 'name' => 'Other', 'status' => 'ACTIVE']),
        'bill' => $this->bill,
        'recordedBy' => User::factory()->create(['role' => 'ADMIN', 'active' => true]),
        'paidAt' => $arguments['paidAt']->copy()->addSecond(),
        'method' => 'BANK',
        'transactionReference' => 'OTHER-REF',
        'notes' => 'Other notes',
    };
    expect(fn () => $service->recordAndAllocate(...$arguments))->toThrow(ValidationException::class, 'already used for a different request');
    expect(Payment::count())->toBe(1);
})->with(['customer', 'bill', 'recordedBy', 'paidAt', 'method', 'transactionReference', 'notes']);

it('rejects stale bill ownership', function () {
    $other = Customer::create(['customer_number' => 'STALE-OWNER', 'name' => 'Other', 'status' => 'ACTIVE']);
    Connection::whereKey($this->connection->id)->update(['customer_id' => $other->id]);
    $this->bill->setRelation('connection', $this->connection);

    expect(fn () => app(PaymentService::class)->recordAndAllocate($this->customer, $this->bill, '0.10', 'CASH', Carbon::today(), $this->admin))
        ->toThrow(ValidationException::class, 'does not belong to this customer');
    expect(Payment::count())->toBe(0);
});

it('hides payment database errors and retains the retry key', function () {
    $this->actingAs($this->admin);
    $this->partialMock(PaymentService::class, function ($mock) {
        $mock->shouldReceive('recordAndAllocate')->once()->andThrow(new QueryException(
            'pgsql', 'secret database query', [], new Exception('private database detail'),
        ));
    });
    $ui = Livewire\Livewire::test('admin.payments.record-payment')->set('method', 'CASH');
    $key = $ui->get('operationKey');
    $ui->set('selectedCustomerId', $this->customer->id)->set('amount', '0.30')->call('recordPayment')
        ->assertHasErrors('amount')->assertSee('Unable to record payment. Please try again.')
        ->assertDontSee('private database detail')->assertDontSee('secret database query')
        ->assertSet('operationKey', $key);
});

it('locks the payment UI operation key against browser changes', function () {
    Livewire\Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->set('operationKey', 'tampered');
})->throws(CannotUpdateLockedPropertyException::class);
