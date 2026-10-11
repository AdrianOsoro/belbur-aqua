<?php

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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use RuntimeException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);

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

it('partially pays a bill', function () {
    $payment = createPayment(
        $this->admin,
        $this->customer,
        $this->connection,
        'PAY-001',
        '500.00'
    );

    $service = app(PaymentService::class);

    $service->allocate($payment, $this->bill, '500.00');

    expect($this->bill->fresh()->status)
        ->toBe('PARTIALLY_PAID');

    expect($service->outstanding($this->bill->fresh()))
        ->toBe('940.00');

    $this->assertDatabaseHas('payment_allocations', [
        'payment_id' => $payment->id,
        'bill_id' => $this->bill->id,
        'amount' => '500.00',
    ]);
});

it('fully settles a bill using multiple payments', function () {
    $service = app(PaymentService::class);

    $firstPayment = createPayment(
        $this->admin,
        $this->customer,
        $this->connection,
        'PAY-002',
        '500.00'
    );

    $service->allocate(
        $firstPayment,
        $this->bill,
        '500.00'
    );

    $secondPayment = createPayment(
        $this->admin,
        $this->customer,
        $this->connection,
        'PAY-003',
        '940.00'
    );

    $service->allocate(
        $secondPayment,
        $this->bill,
        '940.00'
    );

    expect($this->bill->fresh()->status)
        ->toBe('PAID');

    expect($service->outstanding($this->bill->fresh()))
        ->toBe('0.00');
});

it('rejects allocating more than the payment contains', function () {
    $payment = createPayment(
        $this->admin,
        $this->customer,
        $this->connection,
        'PAY-004',
        '500.00'
    );

    app(PaymentService::class)
        ->allocate($payment, $this->bill, '600.00');
})->throws(
    RuntimeException::class,
    'Allocation exceeds the remaining payment amount.'
);

it('leaves overpayment money unallocated', function () {
    $payment = createPayment(
        $this->admin,
        $this->customer,
        $this->connection,
        'PAY-005',
        '2000.00'
    );

    $service = app(PaymentService::class);

    $service->allocate(
        $payment,
        $this->bill,
        '1440.00'
    );

    $allocated = $payment->allocations()
        ->sum('amount');

    $unallocated =
        (float) $payment->amount - (float) $allocated;

    expect($this->bill->fresh()->status)
        ->toBe('PAID');

    expect($service->outstanding($this->bill->fresh()))
        ->toBe('0.00');

    expect(number_format($unallocated, 2, '.', ''))
        ->toBe('560.00');
});

it('rejects paying another customers bill', function () {
    $otherCustomer = Customer::create([
        'customer_number' => 'CUST-PAY-002',
        'name' => 'Different Customer',
        'status' => 'ACTIVE',
    ]);

    $otherConnection = Connection::create([
        'connection_number' => 'CON-PAY-002',
        'customer_id' => $otherCustomer->id,
        'status' => 'ACTIVE',
    ]);

    $payment = createPayment(
        $this->admin,
        $otherCustomer,
        $otherConnection,
        'PAY-006',
        '500.00'
    );

    app(PaymentService::class)
        ->allocate($payment, $this->bill, '500.00');
})->throws(
    RuntimeException::class,
    'Payment and bill belong to different customers.'
);

it('uses exact decimals and increments an existing allocation with stale models', function () {
    $this->bill->update(['total_charges' => '0.30']);
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'PAY-DECIMAL', '0.30');
    $service = app(PaymentService::class);
    $service->allocate($payment, $this->bill, '0.10');
    expect($service->outstanding($this->bill->fresh()))->toBe('0.20');
    $payment->amount = '100.00';
    $this->bill->total_charges = '100.00';
    $service->allocate($payment, $this->bill, '0.20', operationKey: 'decimal-top-up');
    expect($payment->allocations()->count())->toBe(1)
        ->and($payment->allocations()->first()->amount)->toBe('0.30')
        ->and($this->bill->fresh()->status)->toBe('PAID');
    expect(fn () => $service->allocate($payment, $this->bill, '0.01', operationKey: 'decimal-over-allocation'))
        ->toThrow(RuntimeException::class, 'Allocation exceeds the remaining payment amount.');
});

it('replays keyed allocations without writes even after an intervening top-up', function () {
    $this->bill->update(['total_charges' => '0.30']);
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'PAY-REPLAY', '0.30');
    $service = app(PaymentService::class);
    $service->allocate($payment, $this->bill, '0.100', operationKey: 'first-allocation');
    $allocation = $payment->allocations()->first();
    $operation = DB::table('payment_allocation_operations')->where('operation_key', 'first-allocation')->first();
    expect($operation->payment_allocation_id)->toBe($allocation->id)
        ->and($operation->amount)->toBe('0.10')
        ->and(strlen($operation->payload_hash))->toBe(64);

    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    $service->allocate($payment, $this->bill, '0.10', operationKey: 'first-allocation');
    expect($writes)->toBe([]);
    $service->allocate($payment, $this->bill, '0.20', operationKey: 'second-allocation');
    $writes = [];
    $service->allocate($payment, $this->bill, '0.10', operationKey: 'first-allocation');
    $service->allocate($payment, $this->bill, '0.200', operationKey: 'second-allocation');
    expect($writes)->toBe([])
        ->and($allocation->fresh()->amount)->toBe('0.30')
        ->and($payment->allocations()->count())->toBe(1)
        ->and(DB::table('payment_allocation_operations')->count())->toBe(2)
        ->and($this->bill->fresh()->status)->toBe('PAID');
});

it('rejects an unkeyed retry or top-up without changing the first allocation', function () {
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'PAY-UNKEYED', '1.00');
    $service = app(PaymentService::class);
    $service->allocate($payment, $this->bill, '0.10');
    $allocation = $payment->allocations()->first();
    $before = $allocation->getAttributes();
    $billBefore = $this->bill->fresh()->getAttributes();
    foreach (['0.10', '0.20'] as $amount) {
        expect(fn () => $service->allocate($payment, $this->bill, $amount))
            ->toThrow(RuntimeException::class, 'An operation key is required for an intentional top-up.');
    }
    expect($allocation->fresh()->getAttributes())->toBe($before)
        ->and($this->bill->fresh()->getAttributes())->toBe($billBefore)
        ->and(DB::table('payment_allocation_operations')->count())->toBe(0);
    $service->allocate($payment, $this->bill, '0.20', operationKey: 'intentional-top-up');
    expect($allocation->fresh()->amount)->toBe('0.30');
});

it('rejects allocation key reuse with a changed payload', function (string $field) {
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'PAY-CONFLICT', '1.00');
    $service = app(PaymentService::class);
    $service->allocate($payment, $this->bill, '0.10', operationKey: 'allocation-conflict');
    $arguments = ['payment' => $payment, 'bill' => $this->bill, 'amount' => '0.10', 'operationKey' => 'allocation-conflict'];
    if ($field === 'amount') {
        $arguments['amount'] = '0.20';
    } elseif ($field === 'payment') {
        $arguments['payment'] = createPayment($this->admin, $this->customer, $this->connection, 'PAY-CONFLICT-OTHER', '1.00');
    } else {
        $reading = $this->reading->replicate();
        $reading->billing_period = '2026-11-01';
        $reading->save();
        $bill = $this->bill->replicate();
        $bill->bill_number = 'BILL-CONFLICT-OTHER';
        $bill->meter_reading_id = $reading->id;
        $bill->billing_period = '2026-11-01';
        $bill->save();
        $arguments['bill'] = $bill;
    }
    expect(fn () => $service->allocate(...$arguments))
        ->toThrow(RuntimeException::class, 'different payment allocation');
    expect($payment->allocations()->first()->amount)->toBe('0.10')
        ->and(DB::table('payment_allocations')->count())->toBe(1)
        ->and(DB::table('payment_allocation_operations')->count())->toBe(1);
})->with(['amount', 'payment', 'bill']);

it('rejects globally reused allocation keys across different customers', function () {
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'PAY-GLOBAL', '1.00');
    $service = app(PaymentService::class);
    $service->allocate($payment, $this->bill, '0.10', operationKey: 'global-allocation');
    $other = Customer::create(['customer_number' => 'GLOBAL-OWNER', 'name' => 'Other', 'status' => 'ACTIVE']);
    Connection::whereKey($this->connection->id)->update(['customer_id' => $other->id]);
    $otherPayment = createPayment($this->admin, $other, $this->connection, 'PAY-GLOBAL-OTHER', '1.00');
    expect(fn () => $service->allocate($otherPayment, $this->bill, '0.10', operationKey: 'global-allocation'))
        ->toThrow(RuntimeException::class, 'different payment allocation');
    expect($otherPayment->allocations()->count())->toBe(0)
        ->and(DB::table('payment_allocation_operations')->count())->toBe(1);
});

it('rolls back a keyed top-up when its ledger insert fails', function () {
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'PAY-LEDGER-ROLLBACK', '1.00');
    $service = app(PaymentService::class);
    $service->allocate($payment, $this->bill, '0.10');
    $allocation = $payment->allocations()->first();
    $before = $allocation->getAttributes();
    $billBefore = $this->bill->fresh()->getAttributes();
    DB::statement('SAVEPOINT before_ledger_failure');
    DB::statement('ALTER TABLE payment_allocation_operations ADD CONSTRAINT test_ledger_failure CHECK (amount > 1)');
    expect(fn () => $service->allocate($payment, $this->bill, '0.20', operationKey: 'ledger-rollback'))
        ->toThrow(QueryException::class);
    expect($allocation->fresh()->getAttributes())->toBe($before)
        ->and($this->bill->fresh()->getAttributes())->toBe($billBefore)
        ->and(DB::table('payment_allocation_operations')->count())->toBe(0);
    DB::statement('ROLLBACK TO SAVEPOINT before_ledger_failure');
    $service->allocate($payment, $this->bill, '0.20', operationKey: 'ledger-rollback');
    expect($allocation->fresh()->amount)->toBe('0.30')
        ->and(DB::table('payment_allocation_operations')->count())->toBe(1);
});

it('validates allocation keys before writing', function (string $key) {
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'PAY-INVALID-KEY', '1.00');
    expect(fn () => app(PaymentService::class)->allocate($payment, $this->bill, '0.10', operationKey: $key))
        ->toThrow(RuntimeException::class, 'Operation key must contain');
    expect($payment->allocations()->count())->toBe(0)
        ->and(DB::table('payment_allocation_operations')->count())->toBe(0);
})->with(['', str_repeat('a', 101), 'invalid key']);

it('locks aggregate parents in order before summing allocations', function () {
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'PAY-LOCKS', '1.00');
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    app(PaymentService::class)->allocate($payment, $this->bill, '0.10');
    $locks = array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'for update')));
    expect($locks[0])->toContain('"customers"')
        ->and($locks[1])->toContain('"connections"')
        ->and($locks[2])->toContain('"bills"')
        ->and($locks[3])->toContain('"payments"');
    $firstSum = array_find_key($queries, fn ($sql) => str_contains($sql, 'sum('));
    $paymentLock = array_find_key($queries, fn ($sql) => str_contains($sql, '"payments"') && str_contains($sql, 'for update'));
    expect($paymentLock)->toBeLessThan($firstSum);
});

it('retries a normalized payment without allocating again and rejects changed payloads', function () {
    $service = app(PaymentService::class);
    $date = now()->startOfSecond();
    $record = fn (string $amount, ?Bill $bill = null, string $key = 'payment-retry') => $service->recordAndAllocate(
        $this->customer, $bill ?? $this->bill, $amount, 'CASH', $date, $this->admin,
        transactionReference: 'LEGACY-REF', notes: 'Receipt', operationKey: $key,
    );
    $first = $record('0.300');
    expect($record('0.30')->id)->toBe($first->id)
        ->and($first->allocations()->count())->toBe(1);
    expect(fn () => $record('0.31'))->toThrow(RuntimeException::class, 'different payment');
    expect(Payment::count())->toBe(1);
    // References are not idempotency keys.
    $record('0.30', key: 'another-payment');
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
    ))->toThrow(RuntimeException::class);
    expect(Payment::count())->toBe(0);
})->with([
    ['0.004', 'CASH', null], ['1e2', 'CASH', null], ['10000000000', 'CASH', null],
    ['1', 'INVALID', null], ['1', 'CASH', ''], ['1', 'CASH', str_repeat('a', 101)],
]);

it('keeps the payment UI key on failure and rotates it only on success', function () {
    $this->actingAs($this->admin);
    $ui = Livewire\Livewire::test('admin.payments.record-payment');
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
        'customer' => $this->customer, 'bill' => $this->bill, 'amount' => '0.30',
        'method' => 'CASH', 'paidAt' => now()->startOfSecond(), 'recordedBy' => $this->admin,
        'transactionReference' => 'REF', 'notes' => 'Notes', 'operationKey' => 'payload-payment',
    ];
    $service = app(PaymentService::class);
    $service->recordAndAllocate(...$arguments);
    $arguments[$field] = match ($field) {
        'customer' => Customer::create(['customer_number' => 'PAYLOAD-CUSTOMER', 'name' => 'Other', 'status' => 'ACTIVE']),
        'bill' => null,
        'recordedBy' => User::factory()->create(),
        'paidAt' => $arguments['paidAt']->copy()->addSecond(),
        'method' => 'BANK',
        'transactionReference' => 'OTHER-REF',
        'notes' => 'Other notes',
    };
    expect(fn () => $service->recordAndAllocate(...$arguments))->toThrow(RuntimeException::class, 'different payment');
    expect(Payment::count())->toBe(1);
})->with(['customer', 'bill', 'recordedBy', 'paidAt', 'method', 'transactionReference', 'notes']);

it('rejects stale bill ownership and stale charge totals', function () {
    $service = app(PaymentService::class);
    $payment = createPayment($this->admin, $this->customer, $this->connection, 'PAY-STALE-BILL', '1.00');
    Bill::whereKey($this->bill->id)->update(['total_charges' => '0.10']);
    expect(fn () => $service->allocate($payment, $this->bill, '0.20'))
        ->toThrow(RuntimeException::class, 'bill outstanding balance');
    $other = Customer::create(['customer_number' => 'STALE-OWNER', 'name' => 'Other', 'status' => 'ACTIVE']);
    Connection::whereKey($this->connection->id)->update(['customer_id' => $other->id]);
    $this->bill->setRelation('connection', $this->connection);
    expect(fn () => $service->allocate($payment, $this->bill, '0.10'))
        ->toThrow(RuntimeException::class, 'different customers');
    expect($payment->allocations()->count())->toBe(0);
});

it('hides payment database errors and retains the retry key', function () {
    $this->actingAs($this->admin);
    $this->partialMock(PaymentService::class, function ($mock) {
        $mock->shouldReceive('recordAndAllocate')->once()->andThrow(new QueryException(
            'pgsql', 'secret database query', [], new Exception('private database detail'),
        ));
    });
    $ui = Livewire\Livewire::test('admin.payments.record-payment');
    $key = $ui->get('operationKey');
    $ui->set('selectedCustomerId', $this->customer->id)->set('amount', '0.30')->call('recordPayment')
        ->assertHasErrors('amount')->assertSee('Unable to record payment. Please try again.')
        ->assertDontSee('private database detail')->assertDontSee('secret database query')
        ->assertSet('operationKey', $key);
});

it('locks the payment UI operation key against browser changes', function () {
    Livewire\Livewire::test('admin.payments.record-payment')->set('operationKey', 'tampered');
})->throws(CannotUpdateLockedPropertyException::class);
