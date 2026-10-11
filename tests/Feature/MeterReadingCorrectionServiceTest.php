<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\TariffBracket;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\MeterReadingCorrectionService;
use Carbon\Carbon;
use RuntimeException;

beforeEach(function () {
    $this->service = app(
        MeterReadingCorrectionService::class
    );

    $this->admin = User::factory()->create([
        'role' => 'ADMIN',
    ]);

    $this->customer = Customer::create([
        'customer_number' => 'CORR-CUST-001',
        'name' => 'Correction Test Customer',
        'phone' => '0700000001',
        'status' => 'ACTIVE',
    ]);

    $this->connection = Connection::create([
        'connection_number' => 'CORR-CON-001',
        'customer_id' => $this->customer->id,
        'zone' => 'Test Zone',
        'status' => 'ACTIVE',
    ]);

    $this->meter = Meter::create([
        'meter_number' => 'CORR-METER-001',
        'status' => 'INSTALLED',
    ]);

    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id,
        'meter_id' => $this->meter->id,
        'installed_at' => Carbon::parse('2026-09-01'),
        'initial_reading' => '100.0000',
        'created_by' => $this->admin->id,
    ]);

    $this->tariff = TariffSchedule::create([
        'name' => 'Correction Test Tariff',
        'effective_from' => Carbon::parse('2026-01-01'),
        'effective_to' => null,
        'standing_fee' => '200.00',
        'due_days' => 15,
        'created_by' => $this->admin->id,
    ]);

    TariffBracket::create([
        'tariff_schedule_id' => $this->tariff->id,
        'min_consumption' => '0.0000',
        'max_consumption' => '3.9999',
        'rate_per_m3' => '95.00',
    ]);

    TariffBracket::create([
        'tariff_schedule_id' => $this->tariff->id,
        'min_consumption' => '4.0000',
        'max_consumption' => '6.9999',
        'rate_per_m3' => '125.00',
    ]);

    TariffBracket::create([
        'tariff_schedule_id' => $this->tariff->id,
        'min_consumption' => '7.0000',
        'max_consumption' => '10.9999',
        'rate_per_m3' => '155.00',
    ]);

    TariffBracket::create([
        'tariff_schedule_id' => $this->tariff->id,
        'min_consumption' => '11.0000',
        'max_consumption' => '15.9999',
        'rate_per_m3' => '175.00',
    ]);

    TariffBracket::create([
        'tariff_schedule_id' => $this->tariff->id,
        'min_consumption' => '16.0000',
        'max_consumption' => '20.9999',
        'rate_per_m3' => '195.00',
    ]);

    TariffBracket::create([
        'tariff_schedule_id' => $this->tariff->id,
        'min_consumption' => '21.0000',
        'max_consumption' => null,
        'rate_per_m3' => '225.00',
    ]);

    /*
     * Initial reading = 100.
     *
     * Agent records 120:
     *
     * consumption = 20
     * rate        = 195
     *
     * 20 x 195 = 3900
     * standing  = 200
     *
     * total = 4100
     */
    $this->reading = MeterReading::create([
        'meter_installation_id' =>
            $this->installation->id,

        'billing_period' =>
            Carbon::parse('2026-10-01'),

        'reading_date' =>
            Carbon::parse('2026-10-04'),

        'reading_value' =>
            '120.0000',

        'recorded_by' =>
            $this->admin->id,

        'notes' =>
            'Incorrect test reading',
    ]);

    $this->bill = Bill::create([
        'bill_number' =>
            'CORR-BILL-001',

        'connection_id' =>
            $this->connection->id,

        'meter_reading_id' =>
            $this->reading->id,

        'tariff_schedule_id' =>
            $this->tariff->id,

        'billing_period' =>
            Carbon::parse('2026-10-01'),

        'previous_reading' =>
            '100.0000',

        'current_reading' =>
            '120.0000',

        'consumption' =>
            '20.0000',

        'rate_per_m3' =>
            '195.00',

        'consumption_charge' =>
            '3900.00',

        'standing_fee' =>
            '200.00',

        'total_charges' =>
            '4100.00',

        'due_date' =>
            Carbon::parse('2026-10-16'),

        'status' =>
            'UNPAID',
    ]);
});


it('audits monitoring corrections without changing bills or payment allocations', function () {
    $monitoring = MeterReading::create([
        'meter_installation_id' => $this->installation->id,
        'billing_period' => '2026-10-01',
        'reading_date' => '2026-10-10',
        'reading_value' => '125.0000',
        'reading_purpose' => 'MONITORING',
        'recorded_by' => $this->admin->id,
        'notes' => 'Spot check',
    ]);
    $payment = Payment::create([
        'payment_number' => 'CORR-MONITORING-PAY-001',
        'customer_id' => $this->customer->id,
        'connection_id' => $this->connection->id,
        'amount' => '4100.00',
        'method' => 'MPESA',
        'transaction_reference' => 'CORR-MONITORING-MPESA-001',
        'paid_at' => now(),
        'recorded_by' => $this->admin->id,
    ]);
    $allocation = PaymentAllocation::create([
        'payment_id' => $payment->id,
        'bill_id' => $this->bill->id,
        'amount' => '4100.00',
    ]);
    $this->bill->update(['status' => 'PAID']);
    $originalBill = $this->bill->fresh()->getAttributes();
    $originalBillingReading = $this->reading->fresh()->getAttributes();
    $originalPayment = $payment->fresh()->getAttributes();
    $originalAllocation = $allocation->fresh()->getAttributes();

    $correction = $this->service->correct(
        $monitoring,
        '108.0000',
        $this->admin,
        '  Correct the monitoring transcription.  ',
    );

    $this->assertDatabaseHas('meter_reading_corrections', [
        'id' => $correction->id,
        'meter_reading_id' => $monitoring->id,
        'previous_value' => '125.0000',
        'corrected_value' => '108.0000',
        'corrected_by' => $this->admin->id,
        'reason' => 'Correct the monitoring transcription.',
    ]);
    expect($monitoring->fresh()->reading_value)->toBe('108.0000')
        ->and($monitoring->fresh()->reading_purpose)->toBe('MONITORING')
        ->and($monitoring->bill()->exists())->toBeFalse()
        ->and($this->bill->fresh()->getAttributes())->toBe($originalBill)
        ->and($this->reading->fresh()->getAttributes())->toBe($originalBillingReading)
        ->and($payment->fresh()->getAttributes())->toBe($originalPayment)
        ->and($allocation->fresh()->getAttributes())->toBe($originalAllocation);
    $this->assertDatabaseCount('bills', 1);
    $this->assertDatabaseCount('meter_reading_corrections', 1);
    $this->assertDatabaseCount('payment_allocation_adjustments', 0);
});

it('ignores monitoring readings when choosing the installation baseline for a billing correction', function () {
    MeterReading::create([
        'meter_installation_id' => $this->installation->id,
        'billing_period' => '2026-09-01',
        'reading_date' => '2026-09-10',
        'reading_value' => '119.0000',
        'reading_purpose' => 'MONITORING',
        'recorded_by' => $this->admin->id,
    ]);

    $this->service->correct($this->reading, '108.0000', $this->admin, 'Use the installation baseline.');

    expect($this->bill->fresh()->previous_reading)->toBe('100.0000')
        ->and($this->bill->fresh()->consumption)->toBe('8.0000')
        ->and($this->bill->fresh()->total_charges)->toBe('1440.00');
});

it('uses only billing readings for correction previous and next bounds', function (
    string $previousMonitoring,
    string $nextMonitoring,
    string $correctedValue,
    ?string $error,
) {
    foreach ([
        ['2026-08-01', '110.0000', 'BILLING'],
        ['2026-09-01', $previousMonitoring, 'MONITORING'],
        ['2026-11-01', $nextMonitoring, 'MONITORING'],
        ['2026-12-01', '130.0000', 'BILLING'],
    ] as [$period, $value, $purpose]) {
        MeterReading::create([
            'meter_installation_id' => $this->installation->id,
            'billing_period' => $period,
            'reading_date' => Carbon::parse($period)->addDays(3),
            'reading_value' => $value,
            'reading_purpose' => $purpose,
            'recorded_by' => $this->admin->id,
        ]);
    }
    $originalBill = $this->bill->fresh()->getAttributes();
    $originalReadings = MeterReading::orderBy('id')->get()->map->getAttributes()->all();
    $correct = fn () => $this->service->correct($this->reading, $correctedValue, $this->admin, 'Billing-only bounds.');

    if ($error !== null) {
        expect($correct)->toThrow(RuntimeException::class, $error);
        expect($this->bill->fresh()->getAttributes())->toBe($originalBill)
            ->and(MeterReading::orderBy('id')->get()->map->getAttributes()->all())->toBe($originalReadings);
        $this->assertDatabaseCount('meter_reading_corrections', 0);

        return;
    }

    $correction = $correct();
    expect($this->reading->fresh()->reading_value)->toBe($correctedValue)
        ->and($this->bill->fresh()->previous_reading)->toBe('110.0000')
        ->and($this->bill->fresh()->consumption)->toBe(number_format((float) $correctedValue - 110, 4, '.', ''))
        ->and($correction->meter_reading_id)->toBe($this->reading->id);
    $this->assertDatabaseCount('meter_reading_corrections', 1);
    $this->assertDatabaseCount('bills', 1);
})->with([
    'monitoring cannot raise the previous bound' => ['119.0000', '129.0000', '115.0000', null],
    'monitoring cannot lower the next bound' => ['111.0000', '121.0000', '125.0000', null],
    'monitoring cannot relax the previous billing bound' => ['90.0000', '129.0000', '105.0000', 'Corrected reading cannot be lower than the previous reading.'],
    'monitoring cannot relax the next billing bound' => ['111.0000', '999.0000', '135.0000', 'Corrected reading cannot be higher than the next reading.'],
]);

it('corrects a meter reading and recalculates its bill', function () {
    $correction = $this->service->correct(
        reading: $this->reading,
        correctedValue: '108.0000',
        correctedBy: $this->admin,
        reason: 'Meter agent entered 120 instead of 108.',
    );

    $this->reading->refresh();
    $this->bill->refresh();

    expect(
        (float) $this->reading->reading_value
    )->toBe(108.0);

    expect(
        (float) $correction->previous_value
    )->toBe(120.0);

    expect(
        (float) $correction->corrected_value
    )->toBe(108.0);

    expect($correction->reason)
        ->toBe(
            'Meter agent entered 120 instead of 108.'
        );

    expect($correction->corrected_by)
        ->toBe($this->admin->id);

    /*
     * 108 - 100 = 8 m3
     */
    expect(
        (float) $this->bill->previous_reading
    )->toBe(100.0);

    expect(
        (float) $this->bill->current_reading
    )->toBe(108.0);

    expect(
        (float) $this->bill->consumption
    )->toBe(8.0);

    /*
     * 8 m3 = KES 155/m3.
     */
    expect(
        (float) $this->bill->rate_per_m3
    )->toBe(155.0);

    expect(
        (float) $this->bill->consumption_charge
    )->toBe(1240.0);

    expect(
        (float) $this->bill->standing_fee
    )->toBe(200.0);

    expect(
        (float) $this->bill->total_charges
    )->toBe(1440.0);

    expect($this->bill->status)
        ->toBe('UNPAID');

    $this->assertDatabaseHas(
        'meter_reading_corrections',
        [
            'meter_reading_id' =>
                $this->reading->id,

            'corrected_by' =>
                $this->admin->id,
        ]
    );
});


it('preserves multiple corrections in chronological history', function () {
    $first = $this->service->correct(
        reading: $this->reading,
        correctedValue: '108.0000',
        correctedBy: $this->admin,
        reason: 'First correction.',
    );

    $this->reading->refresh();

    $second = $this->service->correct(
        reading: $this->reading,
        correctedValue: '109.0000',
        correctedBy: $this->admin,
        reason: 'Second correction.',
    );

    expect(
        (float) $first->previous_value
    )->toBe(120.0);

    expect(
        (float) $first->corrected_value
    )->toBe(108.0);

    expect(
        (float) $second->previous_value
    )->toBe(108.0);

    expect(
        (float) $second->corrected_value
    )->toBe(109.0);

    expect(
        $this->reading
            ->corrections()
            ->count()
    )->toBe(2);

    $this->reading->refresh();
    $this->bill->refresh();

    expect(
        (float) $this->reading->reading_value
    )->toBe(109.0);

    expect(
        (float) $this->bill->consumption
    )->toBe(9.0);

    expect(
        (float) $this->bill->rate_per_m3
    )->toBe(155.0);

    /*
     * 9 x 155 = 1395
     * + 200 = 1595
     */
    expect(
        (float) $this->bill->total_charges
    )->toBe(1595.0);
});


it('rejects a negative corrected reading', function () {
    expect(
        fn () => $this->service->correct(
            reading: $this->reading,
            correctedValue: '-1.0000',
            correctedBy: $this->admin,
            reason: 'Negative test.',
        )
    )->toThrow(
        RuntimeException::class,
        'Corrected reading cannot be negative.'
    );

    $this->reading->refresh();
    $this->bill->refresh();

    expect(
        (float) $this->reading->reading_value
    )->toBe(120.0);

    expect(
        (float) $this->bill->total_charges
    )->toBe(4100.0);

    $this->assertDatabaseCount(
        'meter_reading_corrections',
        0
    );
});


it('rejects a correction equal to the current reading', function () {
    expect(
        fn () => $this->service->correct(
            reading: $this->reading,
            correctedValue: '120.0000',
            correctedBy: $this->admin,
            reason: 'Same reading test.',
        )
    )->toThrow(
        RuntimeException::class,
        'Corrected reading must be different from the current reading.'
    );

    $this->assertDatabaseCount(
        'meter_reading_corrections',
        0
    );
});


it('requires a correction reason', function () {
    expect(
        fn () => $this->service->correct(
            reading: $this->reading,
            correctedValue: '108.0000',
            correctedBy: $this->admin,
            reason: '   ',
        )
    )->toThrow(
        RuntimeException::class,
        'A correction reason is required.'
    );

    $this->assertDatabaseCount(
        'meter_reading_corrections',
        0
    );
});


it('rejects a corrected value below the previous reading', function () {
    expect(
        fn () => $this->service->correct(
            reading: $this->reading,
            correctedValue: '99.0000',
            correctedBy: $this->admin,
            reason: 'Below previous reading test.',
        )
    )->toThrow(
        RuntimeException::class,
        'Corrected reading cannot be lower than the previous reading.'
    );

    $this->reading->refresh();
    $this->bill->refresh();

    expect(
        (float) $this->reading->reading_value
    )->toBe(120.0);

    expect(
        (float) $this->bill->total_charges
    )->toBe(4100.0);

    $this->assertDatabaseCount(
        'meter_reading_corrections',
        0
    );
});


it('rejects a corrected value above the next reading', function () {
    MeterReading::create([
        'meter_installation_id' =>
            $this->installation->id,

        'billing_period' =>
            Carbon::parse('2026-11-01'),

        'reading_date' =>
            Carbon::parse('2026-11-04'),

        'reading_value' =>
            '130.0000',

        'recorded_by' =>
            $this->admin->id,
    ]);

    expect(
        fn () => $this->service->correct(
            reading: $this->reading,
            correctedValue: '131.0000',
            correctedBy: $this->admin,
            reason: 'Above next reading test.',
        )
    )->toThrow(
        RuntimeException::class,
        'Corrected reading cannot be higher than the next reading.'
    );

    $this->assertDatabaseCount(
        'meter_reading_corrections',
        0
    );
});


it('allows a corrected value equal to the previous reading', function () {
    $this->service->correct(
        reading: $this->reading,
        correctedValue: '100.0000',
        correctedBy: $this->admin,
        reason: 'No consumption during this period.',
    );

    $this->reading->refresh();
    $this->bill->refresh();

    expect(
        (float) $this->reading->reading_value
    )->toBe(100.0);

    expect(
        (float) $this->bill->consumption
    )->toBe(0.0);

    expect(
        (float) $this->bill->rate_per_m3
    )->toBe(95.0);

    expect(
        (float) $this->bill->consumption_charge
    )->toBe(0.0);

    expect(
        (float) $this->bill->total_charges
    )->toBe(200.0);
});


it('allows a corrected value equal to the next reading', function () {
    MeterReading::create([
        'meter_installation_id' =>
            $this->installation->id,

        'billing_period' =>
            Carbon::parse('2026-11-01'),

        'reading_date' =>
            Carbon::parse('2026-11-04'),

        'reading_value' =>
            '130.0000',

        'recorded_by' =>
            $this->admin->id,
    ]);

    $this->service->correct(
        reading: $this->reading,
        correctedValue: '130.0000',
        correctedBy: $this->admin,
        reason: 'Correct reading matches next month.',
    );

    $this->reading->refresh();

    expect(
        (float) $this->reading->reading_value
    )->toBe(130.0);
});


it('turns excess payment allocation into customer credit when a paid bill is corrected downward', function () {
    $payment = Payment::create([
        'payment_number' =>
            'CORR-PAY-001',

        'customer_id' =>
            $this->customer->id,

        'connection_id' =>
            $this->connection->id,

        'amount' =>
            '4100.00',

        'method' =>
            'MPESA',

        'transaction_reference' =>
            'TEST-MPESA-001',

        'paid_at' =>
            now(),

        'recorded_by' =>
            $this->admin->id,

        'notes' =>
            'Fully paid incorrect bill',
    ]);

    $allocation = PaymentAllocation::create([
        'payment_id' =>
            $payment->id,

        'bill_id' =>
            $this->bill->id,

        'amount' =>
            '4100.00',
    ]);

    $this->bill->update([
        'status' => 'PAID',
    ]);

    /*
     * Before:
     *
     * Bill       = 4100
     * Paid       = 4100
     * Allocation = 4100
     *
     * Correct reading:
     *
     * 120 -> 108
     *
     * New bill = 1440
     *
     * Therefore:
     *
     * allocation = 1440
     * credit     = 2660
     */
    $this->service->correct(
        reading: $this->reading,
        correctedValue: '108.0000',
        correctedBy: $this->admin,
        reason: 'Correct paid bill downward.',
    );

    $this->reading->refresh();
    $this->bill->refresh();
    $payment->refresh();
    $allocation->refresh();

    expect(
        (float) $this->bill->total_charges
    )->toBe(1440.0);

    /*
     * Payment must NEVER be changed.
     */
    expect(
        (float) $payment->amount
    )->toBe(4100.0);

    /*
     * Only the allocation is reduced.
     */
    expect(
        (float) $allocation->amount
    )->toBe(1440.0);

    /*
     * 4100 - 1440 = 2660 customer credit.
     */
    expect(
        (float) $payment->amount
        - (float) $allocation->amount
    )->toBe(2660.0);

    expect($this->bill->status)
        ->toBe('PAID');

    /*
     * Allocation change must be auditable.
     */
    $this->assertDatabaseHas(
        'payment_allocation_adjustments',
        [
            'payment_allocation_id' =>
                $allocation->id,

            'previous_amount' =>
                '4100.00',

            'new_amount' =>
                '1440.00',

            'adjusted_by' =>
                $this->admin->id,
        ]
    );
});


it('keeps a partial allocation unchanged when it remains below the corrected bill total', function () {
    $payment = Payment::create([
        'payment_number' =>
            'CORR-PAY-002',

        'customer_id' =>
            $this->customer->id,

        'connection_id' =>
            $this->connection->id,

        'amount' =>
            '1000.00',

        'method' =>
            'MPESA',

        'transaction_reference' =>
            'TEST-MPESA-002',

        'paid_at' =>
            now(),

        'recorded_by' =>
            $this->admin->id,
    ]);

    $allocation = PaymentAllocation::create([
        'payment_id' =>
            $payment->id,

        'bill_id' =>
            $this->bill->id,

        'amount' =>
            '1000.00',
    ]);

    $this->bill->update([
        'status' => 'PARTIALLY_PAID',
    ]);

    /*
     * Corrected bill = 1440.
     *
     * Allocation = 1000.
     *
     * Since 1000 < 1440, nothing is released.
     */
    $this->service->correct(
        reading: $this->reading,
        correctedValue: '108.0000',
        correctedBy: $this->admin,
        reason: 'Correct partially paid bill.',
    );

    $this->bill->refresh();
    $payment->refresh();
    $allocation->refresh();

    expect(
        (float) $this->bill->total_charges
    )->toBe(1440.0);

    expect(
        (float) $payment->amount
    )->toBe(1000.0);

    expect(
        (float) $allocation->amount
    )->toBe(1000.0);

    expect($this->bill->status)
        ->toBe('PARTIALLY_PAID');

    $this->assertDatabaseCount(
        'payment_allocation_adjustments',
        0
    );
});


it('releases only the excess from a partial payment when the corrected bill becomes smaller', function () {
    $payment = Payment::create([
        'payment_number' =>
            'CORR-PAY-003',

        'customer_id' =>
            $this->customer->id,

        'connection_id' =>
            $this->connection->id,

        'amount' =>
            '2000.00',

        'method' =>
            'MPESA',

        'transaction_reference' =>
            'TEST-MPESA-003',

        'paid_at' =>
            now(),

        'recorded_by' =>
            $this->admin->id,
    ]);

    $allocation = PaymentAllocation::create([
        'payment_id' =>
            $payment->id,

        'bill_id' =>
            $this->bill->id,

        'amount' =>
            '2000.00',
    ]);

    $this->bill->update([
        'status' => 'PARTIALLY_PAID',
    ]);

    /*
     * New bill = 1440.
     *
     * Existing allocation = 2000.
     *
     * Release:
     *
     * 2000 - 1440 = 560
     *
     * The payment remains 2000.
     */
    $this->service->correct(
        reading: $this->reading,
        correctedValue: '108.0000',
        correctedBy: $this->admin,
        reason: 'Release excess partial payment.',
    );

    $this->bill->refresh();
    $payment->refresh();
    $allocation->refresh();

    expect(
        (float) $this->bill->total_charges
    )->toBe(1440.0);

    expect(
        (float) $payment->amount
    )->toBe(2000.0);

    expect(
        (float) $allocation->amount
    )->toBe(1440.0);

    expect(
        (float) $payment->amount
        - (float) $allocation->amount
    )->toBe(560.0);

    expect($this->bill->status)
        ->toBe('PAID');

    $this->assertDatabaseHas(
        'payment_allocation_adjustments',
        [
            'payment_allocation_id' =>
                $allocation->id,

            'previous_amount' =>
                '2000.00',

            'new_amount' =>
                '1440.00',

            'adjusted_by' =>
                $this->admin->id,
        ]
    );
});


it('keeps existing allocation when correction increases the bill', function () {
    /*
     * Change the starting state:
     *
     * reading = 108
     * bill    = 1440
     * paid    = 1440
     */
    $this->reading->update([
        'reading_value' => '108.0000',
    ]);

    $this->bill->update([
        'current_reading' =>
            '108.0000',

        'consumption' =>
            '8.0000',

        'rate_per_m3' =>
            '155.00',

        'consumption_charge' =>
            '1240.00',

        'total_charges' =>
            '1440.00',

        'status' =>
            'PAID',
    ]);

    $payment = Payment::create([
        'payment_number' =>
            'CORR-PAY-004',

        'customer_id' =>
            $this->customer->id,

        'connection_id' =>
            $this->connection->id,

        'amount' =>
            '1440.00',

        'method' =>
            'MPESA',

        'transaction_reference' =>
            'TEST-MPESA-004',

        'paid_at' =>
            now(),

        'recorded_by' =>
            $this->admin->id,
    ]);

    $allocation = PaymentAllocation::create([
        'payment_id' =>
            $payment->id,

        'bill_id' =>
            $this->bill->id,

        'amount' =>
            '1440.00',
    ]);

    /*
     * Correct:
     *
     * 108 -> 109
     *
     * New consumption = 9
     *
     * 9 x 155 = 1395
     * + 200 = 1595
     *
     * Existing payment remains 1440.
     *
     * Outstanding = 155.
     */
    $this->service->correct(
        reading: $this->reading,
        correctedValue: '109.0000',
        correctedBy: $this->admin,
        reason: 'Correct paid bill upward.',
    );

    $this->bill->refresh();
    $payment->refresh();
    $allocation->refresh();

    expect(
        (float) $this->bill->total_charges
    )->toBe(1595.0);

    expect(
        (float) $payment->amount
    )->toBe(1440.0);

    expect(
        (float) $allocation->amount
    )->toBe(1440.0);

    expect(
        (float) $this->bill->total_charges
        - (float) $allocation->amount
    )->toBe(155.0);

    expect($this->bill->status)
        ->toBe('PARTIALLY_PAID');

    /*
     * No allocation was reduced, so there should
     * be no allocation adjustment record.
     */
    $this->assertDatabaseCount(
        'payment_allocation_adjustments',
        0
    );
});


it('releases multiple allocations newest first when a corrected bill becomes smaller', function () {
    /*
     * Original bill = 4100.
     *
     * Three separate payments:
     *
     * Payment A = 1500
     * Payment B = 1500
     * Payment C = 1100
     *
     * Total = 4100.
     *
     * Corrected bill = 1440.
     *
     * Need to release:
     *
     * 4100 - 1440 = 2660.
     *
     * Newest-first:
     *
     * C: 1100 -> 0
     * B: 1500 -> 0
     * A: 1500 -> 1440
     *
     * Total allocated = 1440.
     */

    $paymentA = Payment::create([
        'payment_number' =>
            'CORR-MULTI-PAY-A',

        'customer_id' =>
            $this->customer->id,

        'connection_id' =>
            $this->connection->id,

        'amount' =>
            '1500.00',

        'method' =>
            'MPESA',

        'transaction_reference' =>
            'MULTI-A',

        'paid_at' =>
            Carbon::parse(
                '2026-10-05 10:00:00'
            ),

        'recorded_by' =>
            $this->admin->id,
    ]);

    $allocationA = PaymentAllocation::create([
        'payment_id' =>
            $paymentA->id,

        'bill_id' =>
            $this->bill->id,

        'amount' =>
            '1500.00',
    ]);


    $paymentB = Payment::create([
        'payment_number' =>
            'CORR-MULTI-PAY-B',

        'customer_id' =>
            $this->customer->id,

        'connection_id' =>
            $this->connection->id,

        'amount' =>
            '1500.00',

        'method' =>
            'MPESA',

        'transaction_reference' =>
            'MULTI-B',

        'paid_at' =>
            Carbon::parse(
                '2026-10-06 10:00:00'
            ),

        'recorded_by' =>
            $this->admin->id,
    ]);

    $allocationB = PaymentAllocation::create([
        'payment_id' =>
            $paymentB->id,

        'bill_id' =>
            $this->bill->id,

        'amount' =>
            '1500.00',
    ]);


    $paymentC = Payment::create([
        'payment_number' =>
            'CORR-MULTI-PAY-C',

        'customer_id' =>
            $this->customer->id,

        'connection_id' =>
            $this->connection->id,

        'amount' =>
            '1100.00',

        'method' =>
            'MPESA',

        'transaction_reference' =>
            'MULTI-C',

        'paid_at' =>
            Carbon::parse(
                '2026-10-07 10:00:00'
            ),

        'recorded_by' =>
            $this->admin->id,
    ]);

    $allocationC = PaymentAllocation::create([
        'payment_id' =>
            $paymentC->id,

        'bill_id' =>
            $this->bill->id,

        'amount' =>
            '1100.00',
    ]);

    $this->bill->update([
        'status' => 'PAID',
    ]);


    $this->service->correct(
        reading: $this->reading,
        correctedValue: '108.0000',
        correctedBy: $this->admin,
        reason: 'Multiple payment correction test.',
    );


    $this->bill->refresh();

    $allocationA->refresh();
    $allocationB->refresh();
    $allocationC->refresh();


    expect(
        (float) $this->bill->total_charges
    )->toBe(1440.0);


    /*
     * Newest allocation C released first.
     */
    expect(
        (float) $allocationC->amount
    )->toBe(0.0);


    /*
     * Then B.
     */
    expect(
        (float) $allocationB->amount
    )->toBe(0.0);


    /*
     * Only 60 more needed to be released
     * from A:
     *
     * 1500 -> 1440.
     */
    expect(
        (float) $allocationA->amount
    )->toBe(1440.0);


    $finalAllocated =
        (float) $allocationA->amount
        + (float) $allocationB->amount
        + (float) $allocationC->amount;


    expect($finalAllocated)
        ->toBe(1440.0);


    /*
     * Total payments remain 4100.
     *
     * Therefore:
     *
     * 4100 - 1440 = 2660 credit.
     */
    $totalPayments =
        (float) $paymentA->amount
        + (float) $paymentB->amount
        + (float) $paymentC->amount;


    expect(
        $totalPayments - $finalAllocated
    )->toBe(2660.0);


    expect($this->bill->status)
        ->toBe('PAID');


    /*
     * Three allocations were changed:
     *
     * C: 1100 -> 0
     * B: 1500 -> 0
     * A: 1500 -> 1440
     */
    $this->assertDatabaseCount(
        'payment_allocation_adjustments',
        3
    );


    $this->assertDatabaseHas(
        'payment_allocation_adjustments',
        [
            'payment_allocation_id' =>
                $allocationC->id,

            'previous_amount' =>
                '1100.00',

            'new_amount' =>
                '0.00',
        ]
    );


    $this->assertDatabaseHas(
        'payment_allocation_adjustments',
        [
            'payment_allocation_id' =>
                $allocationB->id,

            'previous_amount' =>
                '1500.00',

            'new_amount' =>
                '0.00',
        ]
    );


    $this->assertDatabaseHas(
        'payment_allocation_adjustments',
        [
            'payment_allocation_id' =>
                $allocationA->id,

            'previous_amount' =>
                '1500.00',

            'new_amount' =>
                '1440.00',
        ]
    );
});