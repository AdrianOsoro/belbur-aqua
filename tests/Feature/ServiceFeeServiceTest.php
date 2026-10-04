<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\ServiceFee;
use App\Models\User;
use App\Services\ServiceFeeService;
use Carbon\Carbon;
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
        'TEST-MPESA-001',
    );

    expect($payment->amount)
        ->toBe('10000.00')
        ->and($service->paid($fee))
        ->toBe('10000.00')
        ->and($service->balance($fee))
        ->toBe('23000.00')
        ->and($service->status($fee))
        ->toBe('PARTIALLY_PAID');

    $this->assertDatabaseHas('service_fee_payments', [
        'service_fee_id' => $fee->id,
        'amount' => '10000.00',
        'method' => 'MPESA',
        'transaction_reference' => 'TEST-MPESA-001',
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
    );

    $service->recordPayment(
        $fee,
        '23000.00',
        Carbon::parse('2026-10-06'),
        'BANK',
        $user,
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
        'TEST-MPESA-002',
    );

    expect(
        DB::table('payments')->count()
    )->toBe(0);

    expect(
        DB::table('service_fee_payments')->count()
    )->toBe(1);
});