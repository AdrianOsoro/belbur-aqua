<?php

use App\Models\Bill;
use App\Models\Connection;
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

    $this->customer = \App\Models\Customer::create([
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
     * Agent incorrectly recorded 120.
     *
     * Initial reading = 100
     * Consumption = 20
     * Rate = 195
     *
     * 20 × 195 = 3900
     * + 200 standing fee
     * = 4100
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
        'bill_number' => 'CORR-BILL-001',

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


it('corrects a meter reading and recalculates its bill', function () {
    $correction = $this->service->correct(
        reading: $this->reading,
        correctedValue: '108.0000',
        correctedBy: $this->admin,
        reason: 'Meter agent entered 120 instead of 108.',
    );

    $this->reading->refresh();
    $this->bill->refresh();

    /*
     * Effective reading is now 108.
     */
    expect(
        (float) $this->reading->reading_value
    )->toBe(108.0);

    /*
     * Correction history remembers:
     *
     * 120 -> 108
     */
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
     * Corrected consumption:
     *
     * 108 - 100 = 8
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
     * 8 m3 uses KES 155/m3.
     */
    expect(
        (float) $this->bill->rate_per_m3
    )->toBe(155.0);

    /*
     * 8 × 155 = 1240.
     */
    expect(
        (float) $this->bill->consumption_charge
    )->toBe(1240.0);

    /*
     * 1240 + 200 = 1440.
     */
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


it('blocks correction when the bill has a payment allocation', function () {
    $payment = Payment::create([
        'payment_number' =>
            'CORR-PAY-001',

        'customer_id' =>
            $this->customer->id,

        'connection_id' =>
            $this->connection->id,

        'amount' =>
            '500.00',

        'method' =>
            'MPESA',

        'transaction_reference' =>
            'TEST-MPESA-001',

        'paid_at' =>
            now(),

        'recorded_by' =>
            $this->admin->id,

        'notes' =>
            'Correction payment test',
    ]);

    PaymentAllocation::create([
        'payment_id' =>
            $payment->id,

        'bill_id' =>
            $this->bill->id,

        'amount' =>
            '500.00',
    ]);

    expect(
        fn () => $this->service->correct(
            reading: $this->reading,
            correctedValue: '108.0000',
            correctedBy: $this->admin,
            reason: 'Attempt to correct paid bill.',
        )
    )->toThrow(
        RuntimeException::class,
        'This reading cannot be corrected because its bill already has payment allocations.'
    );

    /*
     * Transaction must leave everything untouched.
     */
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