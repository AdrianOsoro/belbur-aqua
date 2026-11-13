<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReferenceAccountService;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create([
        'role' => 'ADMIN',
    ]);

    $this->customer = Customer::create([
        'customer_number' => 'ACC-001',
        'name' => 'Account Test Customer',
        'phone' => '0712345678',
        'status' => 'ACTIVE',
    ]);

    $this->connection = Connection::create([
        'connection_number' => 'ACC-CON-001',
        'customer_id' => $this->customer->id,
        'zone' => 'Test Zone',
        'address' => 'Test Address',
        'connected_at' => '2026-01-01',
        'status' => 'ACTIVE',
    ]);

    $this->meter = Meter::create([
        'meter_number' => 'ACC-METER-001',
        'status' => 'INSTALLED',
    ]);

    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id,
        'meter_id' => $this->meter->id,
        'installed_at' => '2026-01-01',
        'initial_reading' => '0.0000',
        'created_by' => $this->user->id,
    ]);

    $this->tariff = TariffSchedule::create([
        'name' => 'Account Test Tariff',
        'effective_from' => '2026-01-01',
        'standing_fee' => '200.00',
        'due_days' => 15,
        'created_by' => $this->user->id,
    ]);

    $this->service = app(ReferenceAccountService::class);
});

function createAccountTestBill(
    $test,
    string $period,
    string $total,
    string $status = 'UNPAID'
): Bill {
    $reading = MeterReading::create([
        'meter_installation_id' => $test->installation->id,

        'billing_period' => $period,

        'reading_date' => $period,

        'reading_value' => '10.0000',

        'recorded_by' => $test->user->id,
    ]);

    // Issued on the 1st of its month, 08:00 in Nairobi (statements date a bill by the day it was issued).
    $bill = new Bill;
    $bill->forceFill(['created_at' => $period.' 05:00:00', 'updated_at' => $period.' 05:00:00']);

    $bill->fill([
        'bill_number' => 'TEST-BILL-'.
            str_replace('-', '', $period),

        'connection_id' => $test->connection->id,

        'meter_reading_id' => $reading->id,

        'tariff_schedule_id' => $test->tariff->id,

        'billing_period' => $period,

        'previous_reading' => '0.0000',

        'current_reading' => '10.0000',

        'consumption' => '10.0000',

        'rate_per_m3' => '100.00',

        'consumption_charge' => '1000.00',

        'standing_fee' => '200.00',

        'total_charges' => $total,

        'due_date' => '2026-12-31',

        'status' => $status,
    ])->save();

    return $bill;
}

function createAccountTestPayment(
    $test,
    string $number,
    string $amount
): Payment {
    return Payment::create([
        'payment_number' => $number,

        'customer_id' => $test->customer->id,

        'connection_id' => $test->connection->id,

        'amount' => $amount,

        'method' => 'MPESA',

        'transaction_reference' => $number,

        'paid_at' => now(),

        'recorded_by' => $test->user->id,
    ]);
}

test(
    'customer with no bills or payments has zero account totals',
    function () {
        $summary =
            $this->service->summary(
                $this->customer
            );

        expect($summary['total_billed'])
            ->toBe('0.00')
            ->and(
                $summary[
                    'total_payments_received'
                ]
            )
            ->toBe('0.00')
            ->and($summary['total_allocated'])
            ->toBe('0.00')
            ->and($summary['unallocated_credit'])
            ->toBe('0.00')
            ->and($summary['total_outstanding'])
            ->toBe('0.00');
    }
);

test(
    'unpaid bill is fully outstanding',
    function () {
        $bill = createAccountTestBill(
            $this,
            '2026-01-01',
            '1200.00'
        );

        $bill->load('paymentAllocations');

        expect(
            $this->service->billPaid($bill)
        )
            ->toBe('0.00')
            ->and(
                $this->service
                    ->billOutstanding($bill)
            )
            ->toBe('1200.00');
    }
);

test(
    'partial payment reduces bill outstanding',
    function () {
        $bill = createAccountTestBill(
            $this,
            '2026-02-01',
            '1200.00',
            'PARTIALLY_PAID'
        );

        $payment = createAccountTestPayment(
            $this,
            'PAY-PARTIAL',
            '500.00'
        );

        PaymentAllocation::create([
            'payment_id' => $payment->id,

            'bill_id' => $bill->id,

            'amount' => '500.00',
        ]);

        $bill->load('paymentAllocations');

        expect(
            $this->service->billPaid($bill)
        )
            ->toBe('500.00')
            ->and(
                $this->service
                    ->billOutstanding($bill)
            )
            ->toBe('700.00');
    }
);

test(
    'fully allocated bill has zero outstanding',
    function () {
        $bill = createAccountTestBill(
            $this,
            '2026-03-01',
            '1200.00',
            'PAID'
        );

        $payment = createAccountTestPayment(
            $this,
            'PAY-FULL',
            '1200.00'
        );

        PaymentAllocation::create([
            'payment_id' => $payment->id,

            'bill_id' => $bill->id,

            'amount' => '1200.00',
        ]);

        $bill->load('paymentAllocations');

        expect(
            $this->service->billPaid($bill)
        )
            ->toBe('1200.00')
            ->and(
                $this->service
                    ->billOutstanding($bill)
            )
            ->toBe('0.00');
    }
);

test(
    'overpayment remains as unallocated customer credit',
    function () {
        $bill = createAccountTestBill(
            $this,
            '2026-04-01',
            '1500.00',
            'PAID'
        );

        $payment = createAccountTestPayment(
            $this,
            'PAY-OVER',
            '2000.00'
        );

        PaymentAllocation::create([
            'payment_id' => $payment->id,

            'bill_id' => $bill->id,

            'amount' => '1500.00',
        ]);

        $summary =
            $this->service->summary(
                $this->customer
            );

        expect($summary['total_billed'])
            ->toBe('1500.00')

            ->and(
                $summary[
                    'total_payments_received'
                ]
            )
            ->toBe('2000.00')

            ->and($summary['total_allocated'])
            ->toBe('1500.00')

            ->and($summary['unallocated_credit'])
            ->toBe('500.00')

            ->and($summary['total_outstanding'])
            ->toBe('0.00');
    }
);

test(
    'account summary handles multiple bills and unallocated credit',
    function () {
        $billOne = createAccountTestBill(
            $this,
            '2026-05-01',
            '1500.00',
            'PAID'
        );

        $billTwo = createAccountTestBill(
            $this,
            '2026-06-01',
            '1500.00',
            'PARTIALLY_PAID'
        );

        $payment = createAccountTestPayment(
            $this,
            'PAY-MULTI',
            '2500.00'
        );

        PaymentAllocation::create([
            'payment_id' => $payment->id,

            'bill_id' => $billOne->id,

            'amount' => '1500.00',
        ]);

        PaymentAllocation::create([
            'payment_id' => $payment->id,

            'bill_id' => $billTwo->id,

            'amount' => '500.00',
        ]);

        $summary =
            $this->service->summary(
                $this->customer
            );

        expect($summary['total_billed'])
            ->toBe('3000.00')

            ->and(
                $summary[
                    'total_payments_received'
                ]
            )
            ->toBe('2500.00')

            ->and($summary['total_allocated'])
            ->toBe('2000.00')

            ->and($summary['unallocated_credit'])
            ->toBe('500.00')

            ->and($summary['total_outstanding'])
            ->toBe('1000.00');
    }
);

test(
    'account history queries return independent paginated results',
    function () {
        $bill = createAccountTestBill(
            $this,
            '2026-06-01',
            '1200.00'
        );

        $payment = createAccountTestPayment(
            $this,
            'PAY-PAGINATED',
            '500.00'
        );

        $payment->update([
            'paid_at' => '2026-06-20 10:00:00',
        ]);

        PaymentAllocation::create([
            'payment_id' => $payment->id,
            'bill_id' => $bill->id,
            'amount' => '500.00',
        ]);

        $bills = $this->service->paginatedBills(
            $this->customer,
            perPage: 10
        );
        $payments = $this->service->paginatedPayments(
            $this->customer,
            perPage: 10
        );
        $ledger = $this->service->paginatedLedger(
            $this->customer,
            perPage: 10
        );

        expect($bills->total())
            ->toBe(1)
            ->and(Decimal::normalize((string) $bills->first()->allocated_amount))
            ->toBe('500.00')
            ->and($payments->total())
            ->toBe(1)
            ->and($ledger->total())
            ->toBe(2)
            ->and($ledger->items()[0]['type'])
            ->toBe('BILL')
            ->and($ledger->items()[0]['balance'])
            ->toBe('1200.00')
            ->and($ledger->items()[1]['type'])
            ->toBe('PAYMENT')
            ->and($ledger->items()[1]['balance'])
            ->toBe('700.00');
    }
);

test(
    'ledger combines bills and payments in chronological order',
    function () {
        $billOne = createAccountTestBill(
            $this,
            '2026-07-01',
            '1440.00'
        );

        $paymentOne = createAccountTestPayment(
            $this,
            'PAY-LEDGER-001',
            '500.00'
        );

        $paymentOne->update([
            'paid_at' => '2026-07-08 10:00:00',
        ]);

        $billTwo = createAccountTestBill(
            $this,
            '2026-08-01',
            '1130.00'
        );

        $paymentTwo = createAccountTestPayment(
            $this,
            'PAY-LEDGER-002',
            '1500.00'
        );

        $paymentTwo->update([
            'paid_at' => '2026-08-14 10:00:00',
        ]);

        $ledger =
            $this->service->ledger(
                $this->customer
            );

        expect($ledger)
            ->toHaveCount(4);

        expect($ledger[0]['type'])
            ->toBe('BILL')
            ->and($ledger[0]['debit'])
            ->toBe('1440.00')
            ->and($ledger[0]['credit'])
            ->toBe('0.00')
            ->and($ledger[0]['balance'])
            ->toBe('1440.00');

        expect($ledger[1]['type'])
            ->toBe('PAYMENT')
            ->and($ledger[1]['debit'])
            ->toBe('0.00')
            ->and($ledger[1]['credit'])
            ->toBe('500.00')
            ->and($ledger[1]['balance'])
            ->toBe('940.00');

        expect($ledger[2]['type'])
            ->toBe('BILL')
            ->and($ledger[2]['debit'])
            ->toBe('1130.00')
            ->and($ledger[2]['balance'])
            ->toBe('2070.00');

        expect($ledger[3]['type'])
            ->toBe('PAYMENT')
            ->and($ledger[3]['credit'])
            ->toBe('1500.00')
            ->and($ledger[3]['balance'])
            ->toBe('570.00');
    }
);

test('account totals and both ledgers preserve exact fractional balances', function () {
    $bill = createAccountTestBill($this, '2026-01-01', '0.30');
    $payment = createAccountTestPayment($this, 'PAY-DECIMAL', '0.10');
    $payment->update(['paid_at' => '2026-01-02 10:00:00']);
    PaymentAllocation::create(['payment_id' => $payment->id, 'bill_id' => $bill->id, 'amount' => '0.10']);
    expect($this->service->billOutstanding($bill))->toBe('0.20')
        ->and($this->service->summary($this->customer)['total_outstanding'])->toBe('0.20')
        ->and($this->service->summary($this->customer)['account_balance'])->toBe('0.20')
        ->and($this->service->accountBalance($this->customer))->toBe('0.20')
        ->and($this->service->ledger($this->customer)->last()['balance'])->toBe('0.20')
        ->and($this->service->paginatedLedger($this->customer)->items()[1]['balance'])->toBe('0.20')
        ->and($this->service->totalBilled($this->service->bills($this->customer)))->toBe('0.30')
        ->and($this->service->totalPaymentsReceived($this->service->payments($this->customer)))->toBe('0.10')
        ->and($this->service->totalAllocated($this->service->payments($this->customer)))->toBe('0.10')
        ->and($this->service->unallocatedCredit($this->service->payments($this->customer)))->toBe('0.00')
        ->and($this->service->totalOutstanding($this->service->bills($this->customer)))->toBe('0.20');
});
