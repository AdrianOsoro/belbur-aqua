<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;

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