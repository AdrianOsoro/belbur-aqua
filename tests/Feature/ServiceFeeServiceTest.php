<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\ServiceFee;
use App\Models\User;
use App\Services\ServiceFeeService;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function createServiceFeeTestUser(): User
{
    return User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);
}

function createServiceFeeTestConnection(): Connection
{
    $customer = Customer::create([
        'customer_number' => 'TEST-CUST-001',
        'name' => 'Test Customer',
        'phone' => '0700000000',
        'status' => 'ACTIVE',
    ]);

    return Connection::create([
        'connection_number' => 'TEST-CON-001',
        'customer_id' => $customer->id,
        'zone' => 'Test Zone',
        'address' => 'Test Address',
        'connected_at' => '2026-10-01',
        'status' => 'ACTIVE',
    ]);
}

test('it creates a new service fee', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();

    $fee = app(ServiceFeeService::class)->create(
        $connection,
        '28000.00',
        '0.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    expect($fee)
        ->toBeInstanceOf(ServiceFee::class)
        ->and($fee->standard_fee)->toBe('28000.00')
        ->and($fee->piping_fee)->toBe('0.00');

    $this->assertDatabaseHas('service_fees', [
        'connection_id' => $connection->id,
        'standard_fee' => '28000.00',
        'piping_fee' => '0.00',
    ]);
});

test('it includes piping fee in the required amount', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $fee = $service->create(
        $connection,
        '28000.00',
        '5000.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    expect($service->required($fee))
        ->toBe('33000.00');
});

test('a connection cannot have more than one new service fee', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $service->create(
        $connection,
        '28000.00',
        '0.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    expect(fn () => $service->create(
        $connection,
        '28000.00',
        '0.00',
        Carbon::parse('2026-10-04'),
        $user,
    ))->toThrow(ValidationException::class);

    expect(ServiceFee::count())->toBe(1);
});

test('a new service fee begins unpaid', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $fee = $service->create(
        $connection,
        '28000.00',
        '5000.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    expect($service->paid($fee))
        ->toBe('0.00')
        ->and($service->balance($fee))
        ->toBe('33000.00')
        ->and($service->status($fee))
        ->toBe('UNPAID');
});

test('it records an installment payment', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $fee = $service->create(
        $connection,
        '28000.00',
        '5000.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    $payment = $service->recordPayment(
        $fee,
        '10000.00',
        Carbon::parse('2026-10-05'),
        'MPESA',
        $user,
        'QK00000001',
    );

    expect($payment->amount)
        ->toBe('10000.00')
        ->and($service->paid($fee))
        ->toBe('10000.00')
        ->and($service->balance($fee))
        ->toBe('23000.00')
        ->and($service->status($fee))
        ->toBe('PARTIALLY_PAID');

    $this->assertDatabaseHas('payments', [
        'id' => $payment->id,
        'amount' => '10000.00',
        'method' => 'MPESA',
        'transaction_reference' => 'QK00000001',
    ]);
    $this->assertDatabaseHas('payment_allocations', [
        'payment_id' => $payment->id, 'service_fee_id' => $fee->id, 'amount' => '10000.00',
    ]);
});

test('it supports multiple installment payments', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $fee = $service->create(
        $connection,
        '28000.00',
        '5000.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    $service->recordPayment(
        $fee,
        '10000.00',
        Carbon::parse('2026-10-05'),
        'MPESA',
        $user,
        'QK00000011',
    );

    $service->recordPayment(
        $fee,
        '8000.00',
        Carbon::parse('2026-10-10'),
        'CASH',
        $user,
    );

    expect($service->paid($fee))
        ->toBe('18000.00')
        ->and($service->balance($fee))
        ->toBe('15000.00')
        ->and($service->status($fee))
        ->toBe('PARTIALLY_PAID')
        ->and($fee->payments()->count())
        ->toBe(2);
});

test('paying the exact remaining balance marks the fee paid', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $fee = $service->create(
        $connection,
        '28000.00',
        '5000.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    $service->recordPayment(
        $fee,
        '10000.00',
        Carbon::parse('2026-10-05'),
        'MPESA',
        $user,
        'QK00000012',
    );

    $service->recordPayment(
        $fee,
        '23000.00',
        Carbon::parse('2026-10-06'),
        'BANK',
        $user,
        'BANK-SLIP-0001',
    );

    expect($service->paid($fee))
        ->toBe('33000.00')
        ->and($service->balance($fee))
        ->toBe('0.00')
        ->and($service->status($fee))
        ->toBe('PAID');
});

test('it rejects a zero payment', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $fee = $service->create(
        $connection,
        '28000.00',
        '0.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    expect(fn () => $service->recordPayment(
        $fee,
        '0.00',
        Carbon::parse('2026-10-05'),
        'CASH',
        $user,
    ))->toThrow(ValidationException::class);

    expect($fee->payments()->count())->toBe(0);
});

test('it rejects a negative payment', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $fee = $service->create(
        $connection,
        '28000.00',
        '0.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    expect(fn () => $service->recordPayment(
        $fee,
        '-100.00',
        Carbon::parse('2026-10-05'),
        'CASH',
        $user,
    ))->toThrow(ValidationException::class);

    expect($fee->payments()->count())->toBe(0);
});

test('it rejects an overpayment', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $fee = $service->create(
        $connection,
        '28000.00',
        '0.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    expect(fn () => $service->recordPayment(
        $fee,
        '28000.01',
        Carbon::parse('2026-10-05'),
        'MPESA',
        $user,
        'QK00000013',
    ))->toThrow(ValidationException::class);

    expect($service->paid($fee))
        ->toBe('0.00')
        ->and($service->balance($fee))
        ->toBe('28000.00');
});

test('new service fee payments remain separate from water payments', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);

    $fee = $service->create(
        $connection,
        '28000.00',
        '0.00',
        Carbon::parse('2026-10-04'),
        $user,
    );

    $service->recordPayment(
        $fee,
        '5000.00',
        Carbon::parse('2026-10-05'),
        'MPESA',
        $user,
        'QK00000002',
    );

    // The receipt is a normal payment, settling only the fee: never water bills or credit.
    expect(DB::table('payments')->count())->toBe(1)
        ->and(DB::table('payment_allocations')->whereNotNull('service_fee_id')->sum('amount'))->toEqual('5000.00')
        ->and(DB::table('payment_allocations')->whereNull('service_fee_id')->count())->toBe(0);
});
test('service fees round half cents and settle exact fractional balances', function () {
    $user = createServiceFeeTestUser();
    $service = app(ServiceFeeService::class);
    $fee = $service->create(createServiceFeeTestConnection(), '0.295', '0', Carbon::parse('2026-10-04'), $user);
    expect($fee->standard_fee)->toBe('0.30');
    $service->recordPayment($fee, '0.10', Carbon::parse('2026-10-05'), 'CASH', $user);
    expect($service->paid($fee))->toBe('0.10')->and($service->balance($fee))->toBe('0.20');
    $service->recordPayment($fee, '0.20', Carbon::parse('2026-10-06'), 'CASH', $user);
    expect($service->paid($fee))->toBe('0.30')->and($service->balance($fee))->toBe('0.00')->and($service->status($fee))->toBe('PAID');
});

test('service fee validation rejects malformed negative and overflowing amounts', function (string $amount) {
    $user = createServiceFeeTestUser();
    expect(fn () => app(ServiceFeeService::class)->create(createServiceFeeTestConnection(), $amount, '0', Carbon::parse('2026-10-04'), $user))
        ->toThrow(ValidationException::class);
    expect(ServiceFee::count())->toBe(0);
})->with(['1e2', 'bad', '-0.001', '9999999999.995']);

test('service fee mutations lock the customer before connection and fee', function () {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $queries[] = strtolower($query->sql);
        }
    });
    $service = app(ServiceFeeService::class);
    $fee = $service->create($connection, '1', '0', Carbon::parse('2026-10-04'), $user);
    expect($queries[0])->toContain('"customers"')->and($queries[1])->toContain('"connections"');
    $queries = [];
    $service->recordPayment($fee, '0.10', Carbon::parse('2026-10-05'), 'CASH', $user);
    expect($queries[0])->toContain('"customers"')->and($queries[1])->toContain('"connections"')->and($queries[2])->toContain('"service_fees"');
});

test('service fee creation discovers the persisted customer for stale or tampered connections', function (bool $stale) {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $originalCustomerId = $connection->customer_id;
    $otherCustomer = Customer::create(['customer_number' => 'OWNER-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    if ($stale) {
        Connection::whereKey($connection->id)->update(['customer_id' => $otherCustomer->id]);
        $expectedCustomerId = $otherCustomer->id;
    } else {
        $connection->customer_id = $otherCustomer->id;
        $expectedCustomerId = $originalCustomerId;
    }
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = [$query->sql, $query->bindings, DB::connection($query->connectionName)->transactionLevel()];
        }
    });
    $fee = app(ServiceFeeService::class)->create($connection, '1', '0', Carbon::parse('2026-10-04'), $user);
    foreach (['customers', 'connections'] as $index => $table) {
        expect($locks[$index][0])->toContain('"'.$table.'"');
        expect($locks[$index][1])->toBe([[$expectedCustomerId, $connection->id][$index]])
            ->and($locks[$index][2])->toBeGreaterThan(0);
    }
    expect($fee->connection_id)->toBe($connection->id);
})->with([false, true]);

test('service fee payments discover persisted fee parents instead of stale or tampered ids', function (string $change) {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);
    $fee = $service->create($connection, '1', '0', Carbon::parse('2026-10-04'), $user);
    $otherCustomer = Customer::create(['customer_number' => 'OWNER-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    $otherConnection = Connection::create(['connection_number' => 'OWNER-CON-OTHER', 'customer_id' => $otherCustomer->id, 'status' => 'ACTIVE']);
    $expectedConnectionId = $connection->id;
    $expectedCustomerId = $connection->customer_id;
    if ($change === 'tampered') {
        $fee->connection_id = $otherConnection->id;
        $fee->standard_fee = '999';
    } elseif ($change === 'stale fee') {
        ServiceFee::whereKey($fee->id)->update(['connection_id' => $otherConnection->id]);
        $expectedConnectionId = $otherConnection->id;
        $expectedCustomerId = $otherCustomer->id;
    } else {
        Connection::whereKey($connection->id)->update(['customer_id' => $otherCustomer->id]);
        $expectedCustomerId = $otherCustomer->id;
    }
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = [$query->sql, $query->bindings, DB::connection($query->connectionName)->transactionLevel()];
        }
    });
    $payment = $service->recordPayment($fee, '0.10', Carbon::parse('2026-10-05'), 'CASH', $user);
    foreach (['customers', 'connections', 'service_fees'] as $index => $table) {
        expect($locks[$index][0])->toContain('"'.$table.'"');
        expect($locks[$index][1])->toBe([[$expectedCustomerId, $expectedConnectionId, $fee->id][$index]])
            ->and($locks[$index][2])->toBeGreaterThan(0);
    }
    expect($payment->allocations()->sole()->service_fee_id)->toBe($fee->id)
        ->and($fee->fresh()->connection_id)->toBe($expectedConnectionId)
        ->and($service->balance($fee->fresh()))->toBe('0.90');
})->with(['tampered', 'stale fee', 'stale customer']);

test('service fee mutations abort when ownership changes between discovery and locks', function (string $operation, string $parent) {
    $user = createServiceFeeTestUser();
    $connection = createServiceFeeTestConnection();
    $service = app(ServiceFeeService::class);
    $fee = $operation === 'payment' ? $service->create($connection, '1', '0', Carbon::parse('2026-10-04'), $user) : null;
    $otherCustomer = Customer::create(['customer_number' => 'OWNER-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    $otherConnection = Connection::create(['connection_number' => 'OWNER-CON-OTHER', 'customer_id' => $otherCustomer->id, 'status' => 'ACTIVE']);
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed, $parent, $connection, $fee, $otherCustomer, $otherConnection): void {
        if (! $changed && str_contains($query->sql, '"customers"') && str_contains($query->sql, 'for update')) {
            $changed = true;
            if ($parent === 'customer') {
                Connection::whereKey($connection->id)->update(['customer_id' => $otherCustomer->id]);
            } else {
                ServiceFee::whereKey($fee->id)->update(['connection_id' => $otherConnection->id]);
            }
        }
    });
    if ($operation === 'create') {
        expect(fn () => $service->create($connection, '1', '0', Carbon::parse('2026-10-04'), $user))->toThrow(ValidationException::class);
        expect(ServiceFee::count())->toBe(0);
    } else {
        expect(fn () => $service->recordPayment($fee, '0.10', Carbon::parse('2026-10-05'), 'CASH', $user))->toThrow(ValidationException::class);
        expect($service->paid($fee->fresh()))->toBe('0.00');
    }
    expect($changed)->toBeTrue();
})->with([['create', 'customer'], ['payment', 'customer'], ['payment', 'connection']]);
