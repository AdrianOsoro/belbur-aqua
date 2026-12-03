<?php

use App\Models\Bill;
use App\Models\BillRevision;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\MeterReadingCorrection;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\TariffBracket;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountService;
use App\Services\BillingService;
use App\Services\MeterReadingCorrectionService;
use App\Services\ReadingService;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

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
        'meter_installation_id' => $this->installation->id,

        'billing_period' => Carbon::parse('2026-10-01'),

        'reading_date' => Carbon::parse('2026-10-04'),

        'reading_value' => '120.0000',

        'recorded_by' => $this->admin->id,

        'notes' => 'Incorrect test reading',
    ]);

    $this->bill = Bill::create([
        'bill_number' => 'CORR-BILL-001',

        'connection_id' => $this->connection->id,

        'meter_reading_id' => $this->reading->id,

        'tariff_schedule_id' => $this->tariff->id,

        'billing_period' => Carbon::parse('2026-10-01'),

        'previous_reading' => '100.0000',

        'current_reading' => '120.0000',

        'consumption' => '20.0000',

        'rate_per_m3' => '195.00',

        'consumption_charge' => '3900.00',

        'standing_fee' => '200.00',

        'total_charges' => '4100.00',

        'due_date' => Carbon::parse('2026-10-16'),

        'status' => 'UNPAID',
    ]);
});

beforeEach(function () {
    $this->followingBill = function (string $value = '130.0000', string $period = '2026-11-01', string $previous = '120.0000'): Bill {
        $reading = MeterReading::create([
            'meter_installation_id' => $this->installation->id,
            'billing_period' => $period,
            'reading_date' => Carbon::parse($period)->addDays(3),
            'reading_value' => $value,
            'reading_purpose' => 'BILLING',
            'recorded_by' => $this->admin->id,
        ]);

        return app(BillingService::class)->createBill($reading, $previous);
    };
    $this->payBill = function (Bill $bill): array {
        $payment = Payment::create([
            'payment_number' => 'CORR-DEPENDENT-PAY-'.$bill->id,
            'customer_id' => $this->customer->id,
            'connection_id' => $this->connection->id,
            'amount' => $bill->total_charges,
            'method' => 'MPESA',
            'transaction_reference' => 'CORR-DEPENDENT-MPESA-'.$bill->id,
            'paid_at' => now(),
            'recorded_by' => $this->admin->id,
        ]);
        $allocation = PaymentAllocation::create([
            'payment_id' => $payment->id,
            'bill_id' => $bill->id,
            'amount' => $bill->total_charges,
        ]);
        $bill->update(['status' => 'PAID']);

        return [$payment, $allocation];
    };
    // As stored (a bill made in the test lacks the columns the database defaults, such as minimum_top_up).
    $this->billSnapshot = fn (Bill $bill): array => json_decode(json_encode(($bill->fresh() ?? $bill)->only([
        'bill_number', 'tariff_schedule_id', 'billing_period', 'previous_reading', 'current_reading',
        // (As MeterReadingCorrectionService::snapshot: the billing engine's bands and minimum top-up too.)
        'consumption', 'rate_per_m3', 'consumption_charge', 'standing_fee', 'minimum_top_up', 'water_bands', 'levies', 'levies_total', 'early_discount_amount', 'total_charges', 'due_date', 'status',
    ]), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
});

it('renders both affected bills and their revisions when selecting a corrected reading', function (
    string $corrected, string $currentTotal, string $currentConsumption, string $nextTotal, string $nextConsumption,
) {
    $nextBill = ($this->followingBill)();
    $correction = $this->service->correct($this->reading, $corrected, $this->admin, 'Review both affected bills.');

    expect($this->bill->fresh()->revisions()->count())->toBe(1)
        ->and($nextBill->fresh()->revisions()->count())->toBe(1)
        ->and($correction->fresh()->billRevisions()->count())->toBe(2)
        ->and($correction->fresh()->billRevisions->pluck('bill_id')->sort()->values()->all())
        ->toBe(collect([$this->bill->id, $nextBill->id])->sort()->values()->all());
    foreach ([$this->bill, $nextBill] as $bill) {
        expect($bill->fresh()->revisions->sole()->meter_reading_correction_id)->toBe($correction->id);
    }

    $this->actingAs($this->admin);
    $component = Livewire::test('admin.readings.correct-reading')
        ->call('selectReading', $this->reading->id)
        ->assertHasNoErrors()
        ->assertSet('readingId', $this->reading->id)
        ->assertSee('Affected bills')
        ->assertSee('Review both affected bills.')
        ->assertSee($this->bill->bill_number)
        ->assertSee($nextBill->bill_number)
        // (Amounts formatted, as everywhere else: "1121178.04" was shown raw.)
        ->assertSee('KES 4,100.00 → '.Decimal::format($currentTotal))
        ->assertSee('KES 1,750.00 → '.Decimal::format($nextTotal))
        ->assertSee('Water used: 20 → '.Decimal::quantity((string) $currentConsumption).' m³')
        ->assertSee('Water used: 10 → '.Decimal::quantity((string) $nextConsumption).' m³')
        ->assertDontSee('No bill revisions recorded');

    $history = $component->viewData('selectedReading')->corrections->sole();
    expect($history->id)->toBe($correction->id)
        ->and($history->relationLoaded('billRevisions'))->toBeTrue()
        ->and($history->billRevisions)->toHaveCount(2);
})->with([
    'following bill grows' => ['108.0000', '1440.00', '8.0000', '5150.00', '22.0000'],
    'following bill shrinks' => ['125.0000', '5825.00', '25.0000', '825.00', '5.0000'],
]);

it('safely renders legacy correction history without bill revisions', function () {
    $correction = MeterReadingCorrection::create([
        'meter_reading_id' => $this->reading->id,
        'previous_value' => '125.0000',
        'corrected_value' => '120.0000',
        'reason' => 'Legacy correction predating bill revisions.',
        'corrected_by' => $this->admin->id,
    ]);

    expect($correction->fresh()->billRevisions()->count())->toBe(0)
        ->and($this->bill->fresh()->revisions()->count())->toBe(0);

    $this->actingAs($this->admin);
    $component = Livewire::test('admin.readings.correct-reading')
        ->call('selectReading', $this->reading->id)
        ->assertHasNoErrors()
        ->assertSet('readingId', $this->reading->id)
        ->assertSee('Affected bills')
        ->assertSee('Legacy correction predating bill revisions.')
        ->assertSeeInOrder(['Correction history', '125', '120', 'Legacy correction predating bill revisions.'])
        ->assertSee('No bill revisions recorded');

    $history = $component->viewData('selectedReading')->corrections->sole();
    expect($history->id)->toBe($correction->id)
        ->and($history->relationLoaded('billRevisions'))->toBeTrue()
        ->and($history->billRevisions)->toBeEmpty();
    $this->assertDatabaseCount('meter_reading_corrections', 1);
    $this->assertDatabaseCount('bill_revisions', 0);
});

it('recalculates only the immediate following billing bill and audits both bills', function (
    string $corrected, string $currentTotal, string $nextConsumption, string $nextRate, string $nextTotal,
) {
    $nextBill = ($this->followingBill)();
    $laterBill = ($this->followingBill)('140.0000', '2026-12-01', '130.0000');
    $monitoring = MeterReading::create([
        'meter_installation_id' => $this->installation->id,
        'billing_period' => '2026-10-01',
        'reading_date' => '2026-10-15',
        'reading_value' => '121.0000',
        'reading_purpose' => 'MONITORING',
        'recorded_by' => $this->admin->id,
    ]);
    $otherInstallation = MeterInstallation::create([
        'connection_id' => $this->connection->id,
        'meter_id' => Meter::create(['meter_number' => 'CORR-OTHER-METER', 'status' => 'RETIRED'])->id,
        'installed_at' => '2026-01-01',
        'removed_at' => '2026-08-31',
        'initial_reading' => '0.0000',
        'created_by' => $this->admin->id,
    ]);
    $otherReading = MeterReading::create([
        'meter_installation_id' => $otherInstallation->id,
        'billing_period' => '2026-11-01',
        'reading_date' => '2026-11-02',
        'reading_value' => '1.0000',
        'reading_purpose' => 'BILLING',
        'recorded_by' => $this->admin->id,
    ]);
    $before = ($this->billSnapshot)($this->bill);
    $nextBefore = ($this->billSnapshot)($nextBill);
    $laterBefore = $laterBill->fresh()->getAttributes();
    $nextReadingBefore = $nextBill->meterReading->getAttributes();
    $monitoringBefore = $monitoring->fresh()->getAttributes();
    $otherBefore = $otherReading->fresh()->getAttributes();

    $correction = $this->service->correct($this->reading, $corrected, $this->admin, 'Correct both periods.');

    expect($this->bill->fresh()->current_reading)->toBe($corrected)
        ->and($this->bill->fresh()->total_charges)->toBe($currentTotal)
        ->and($nextBill->fresh()->previous_reading)->toBe($corrected)
        ->and($nextBill->fresh()->current_reading)->toBe('130.0000')
        ->and($nextBill->fresh()->consumption)->toBe($nextConsumption)
        ->and($nextBill->fresh()->rate_per_m3)->toBe($nextRate)
        ->and($nextBill->fresh()->total_charges)->toBe($nextTotal)
        ->and($nextBill->fresh()->status)->toBe('UNPAID')
        ->and($laterBill->fresh()->getAttributes())->toBe($laterBefore)
        ->and($nextBill->meterReading->fresh()->getAttributes())->toBe($nextReadingBefore)
        ->and($monitoring->fresh()->getAttributes())->toBe($monitoringBefore)
        ->and($otherReading->fresh()->getAttributes())->toBe($otherBefore);
    foreach ([[$this->bill, $before], [$nextBill, $nextBefore]] as [$bill, $snapshot]) {
        $revision = BillRevision::where('bill_id', $bill->id)->sole();
        expect($revision->before)->toEqual($snapshot)
            ->and($revision->after)->toEqual(($this->billSnapshot)($bill->fresh()))
            ->and($revision->meterReadingCorrection->id)->toBe($correction->id)
            ->and($revision->bill->id)->toBe($bill->id);
    }
    $this->assertDatabaseCount('bill_revisions', 2);
    $this->assertDatabaseCount('meter_reading_corrections', 1);
})->with([
    'following bill grows' => ['108.0000', '1440.00', '22.0000', '225.00', '5150.00'],
    'following bill shrinks' => ['125.0000', '5825.00', '5.0000', '125.00', '825.00'],
]);

it('preserves each bills original tariff standing fee and billing metadata', function () {
    $this->tariff->update(['effective_to' => '2026-10-31']);
    $nextTariff = TariffSchedule::create([
        'name' => 'Following original tariff', 'effective_from' => '2026-11-01',
        'standing_fee' => '300.00', 'due_days' => 25, 'created_by' => $this->admin->id,
    ]);
    TariffBracket::create([
        'tariff_schedule_id' => $nextTariff->id, 'min_consumption' => '0.0000',
        'max_consumption' => null, 'rate_per_m3' => '50.00',
    ]);
    $nextBill = ($this->followingBill)();
    $this->bill->update(['standing_fee' => '175.00', 'total_charges' => '4075.00']);
    $nextBill->update(['standing_fee' => '275.00', 'total_charges' => '775.00']);
    $before = ($this->billSnapshot)($this->bill);
    $nextBefore = ($this->billSnapshot)($nextBill);
    $this->tariff->update(['standing_fee' => '999.00', 'effective_to' => '2026-09-30']);
    $nextTariff->update(['standing_fee' => '888.00', 'due_days' => 1]);
    $replacement = TariffSchedule::create([
        'name' => 'Replacement tariff', 'effective_from' => '2026-10-01', 'effective_to' => '2026-10-31',
        'standing_fee' => '777.00', 'due_days' => 1, 'created_by' => $this->admin->id,
    ]);
    TariffBracket::create([
        'tariff_schedule_id' => $replacement->id, 'min_consumption' => '0.0000',
        'max_consumption' => null, 'rate_per_m3' => '999.00',
    ]);

    $correction = $this->service->correct($this->reading, '108.0000', $this->admin, 'Use historical bill pricing.');

    expect($this->bill->fresh()->tariff_schedule_id)->toBe($this->tariff->id)
        ->and($this->bill->fresh()->standing_fee)->toBe('175.00')
        ->and($this->bill->fresh()->rate_per_m3)->toBe('155.00')
        ->and($this->bill->fresh()->total_charges)->toBe('1415.00')
        ->and($nextBill->fresh()->tariff_schedule_id)->toBe($nextTariff->id)
        ->and($nextBill->fresh()->standing_fee)->toBe('275.00')
        ->and($nextBill->fresh()->rate_per_m3)->toBe('50.00')
        ->and($nextBill->fresh()->consumption_charge)->toBe('1100.00')
        ->and($nextBill->fresh()->total_charges)->toBe('1375.00');
    foreach ([[$this->bill, $before], [$nextBill, $nextBefore]] as [$bill, $snapshot]) {
        $revision = BillRevision::where('bill_id', $bill->id)->sole();
        expect($revision->meter_reading_correction_id)->toBe($correction->id)
            ->and($revision->before)->toEqual($snapshot)
            ->and($revision->after)->toEqual(($this->billSnapshot)($bill->fresh()));
        foreach (['bill_number', 'tariff_schedule_id', 'billing_period', 'standing_fee', 'due_date'] as $field) {
            expect($revision->after[$field])->toBe($revision->before[$field]);
        }
    }
});

it('releases excess from a paid following bill with allocation and bill audits', function (string $corrected, string $standing, string $total) {
    $nextBill = ($this->followingBill)();
    $nextBill->update(['standing_fee' => $standing, 'total_charges' => $standing === '0.00' ? '1550.00' : '1750.00']);
    [$payment, $allocation] = ($this->payBill)($nextBill);
    $paymentBefore = $payment->fresh()->getAttributes();
    $before = ($this->billSnapshot)($nextBill);

    $correction = $this->service->correct($this->reading, $corrected, $this->admin, 'Release following overpayment.');

    expect($nextBill->fresh()->total_charges)->toBe($total)
        ->and($nextBill->fresh()->status)->toBe('PAID')
        ->and($allocation->fresh()->amount)->toBe($total)
        ->and($allocation->fresh()->bill_id)->toBe($nextBill->id)
        ->and($payment->fresh()->getAttributes())->toBe($paymentBefore);
    // The released amount pays the customer's older, unpaid bill instead of sitting as credit.
    $applied = PaymentAllocation::query()->whereKeyNot($allocation->id)->sole();
    expect($applied->payment_id)->toBe($payment->id)
        ->and($applied->bill_id)->toBe($this->bill->id)
        ->and($applied->amount)->toBe(bcsub((string) $payment->amount, $total, 2));
    $this->assertDatabaseCount('payment_allocations', 2);
    $this->assertDatabaseCount('payment_allocation_adjustments', 1);
    $this->assertDatabaseHas('payment_allocation_adjustments', [
        'payment_allocation_id' => $allocation->id, 'previous_amount' => $payment->amount,
        'new_amount' => $total, 'adjusted_by' => $this->admin->id,
    ]);
    $adjustment = $allocation->adjustments()->sole();
    expect($adjustment->reason)->toContain($nextBill->bill_number, '120.0000', $corrected, 'Release following overpayment.');
    $revision = BillRevision::where('bill_id', $nextBill->id)->sole();
    expect($revision->meter_reading_correction_id)->toBe($correction->id)
        ->and($revision->before)->toEqual($before)
        ->and($revision->after)->toEqual(($this->billSnapshot)($nextBill->fresh()));
    $this->assertDatabaseCount('bill_revisions', 2);
})->with([
    'partial release' => ['125.0000', '200.00', '825.00'],
    'full release retains zero allocation and zero bill is paid' => ['130.0000', '0.00', '0.00'],
]);

it('keeps payment and allocation unchanged when the paid following bill grows to partially paid', function () {
    $nextBill = ($this->followingBill)();
    [$payment, $allocation] = ($this->payBill)($nextBill);
    $paymentBefore = $payment->fresh()->getAttributes();
    $allocationBefore = $allocation->fresh()->getAttributes();
    $before = ($this->billSnapshot)($nextBill);

    $correction = $this->service->correct($this->reading, '108.0000', $this->admin, 'Following consumption increases.');

    expect($nextBill->fresh()->total_charges)->toBe('5150.00')
        ->and($nextBill->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and($payment->fresh()->getAttributes())->toBe($paymentBefore)
        ->and($allocation->fresh()->getAttributes())->toBe($allocationBefore);
    $revision = BillRevision::where('bill_id', $nextBill->id)->sole();
    expect($revision->meter_reading_correction_id)->toBe($correction->id)
        ->and($revision->before)->toEqual($before)
        ->and($revision->after)->toEqual(($this->billSnapshot)($nextBill->fresh()));
    $this->assertDatabaseCount('payment_allocation_adjustments', 0);
    $this->assertDatabaseCount('bill_revisions', 2);
});

it('rolls back both bills reading payments allocations and audits when the following tariff bracket is missing', function () {
    $this->tariff->update(['effective_to' => '2026-10-31']);
    $nextTariff = TariffSchedule::create([
        'name' => 'Limited following tariff', 'effective_from' => '2026-11-01',
        'standing_fee' => '200.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    TariffBracket::create([
        'tariff_schedule_id' => $nextTariff->id, 'min_consumption' => '0.0000',
        'max_consumption' => '10.0000', 'rate_per_m3' => '155.00',
    ]);
    $nextBill = ($this->followingBill)();
    ($this->payBill)($this->bill);
    ($this->payBill)($nextBill);
    $tables = ['meter_readings', 'bills', 'payments', 'payment_allocations', 'meter_reading_corrections', 'bill_revisions', 'payment_allocation_adjustments'];
    $before = [];
    foreach ($tables as $table) {
        $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (str_starts_with($query->sql, 'insert into') || str_starts_with($query->sql, 'update')) {
            $writes[] = $query->sql;
        }
    });

    expect(fn () => $this->service->correct($this->reading, '108.0000', $this->admin, 'Must roll back everything.'))
        ->toThrow(ValidationException::class, 'No tariff bracket exists for this consumption.');

    // The first bill release and revision happened before the later calculation failed.
    expect(collect($writes)->contains(fn ($sql) => str_contains($sql, 'insert into "bill_revisions"')))->toBeTrue()
        ->and(collect($writes)->contains(fn ($sql) => str_contains($sql, 'insert into "payment_allocation_adjustments"')))->toBeTrue();
    foreach ($tables as $table) {
        expect(DB::table($table)->orderBy('id')->get()->toJson())->toBe($before[$table]);
    }
});

it('rejects an orphan following billing reading without any writes', function () {
    MeterReading::create([
        'meter_installation_id' => $this->installation->id, 'billing_period' => '2026-11-01',
        'reading_date' => '2026-11-04', 'reading_value' => '130.0000',
        'reading_purpose' => 'BILLING', 'recorded_by' => $this->admin->id,
    ]);
    ($this->payBill)($this->bill);
    $before = [];
    foreach (['meter_readings', 'bills', 'payments', 'payment_allocations'] as $table) {
        $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }

    expect(fn () => $this->service->correct($this->reading, '108.0000', $this->admin, 'Orphan following bill.'))
        ->toThrow(ValidationException::class, 'The following billing reading has no bill. Resolve it before correcting this reading.');

    foreach ($before as $table => $snapshot) {
        expect(DB::table($table)->orderBy('id')->get()->toJson())->toBe($snapshot);
    }
    $this->assertDatabaseCount('meter_reading_corrections', 0);
    $this->assertDatabaseCount('bill_revisions', 0);
    $this->assertDatabaseCount('payment_allocation_adjustments', 0);
});

it('uses exact fractional bracket boundaries for both corrected bills', function (
    string $corrected, string $currentConsumption, string $currentRate, string $currentCharge,
    string $nextConsumption, string $nextRate, string $nextCharge,
) {
    $this->reading->update(['reading_value' => '107.0000']);
    $this->bill->update(app(BillingService::class)->calculateForTariff($this->tariff, '100.0000', '107.0000', '200.00'));
    $nextBill = ($this->followingBill)('108.0000', '2026-11-01', '107.0000');

    $this->service->correct($this->reading, $corrected, $this->admin, 'Exact four decimal boundary.');

    expect($this->reading->fresh()->reading_value)->toBe($corrected)
        ->and($this->bill->fresh()->consumption)->toBe($currentConsumption)
        ->and($this->bill->fresh()->rate_per_m3)->toBe($currentRate)
        ->and($this->bill->fresh()->consumption_charge)->toBe($currentCharge)
        ->and($nextBill->fresh()->previous_reading)->toBe($corrected)
        ->and($nextBill->fresh()->consumption)->toBe($nextConsumption)
        ->and($nextBill->fresh()->rate_per_m3)->toBe($nextRate)
        ->and($nextBill->fresh()->consumption_charge)->toBe($nextCharge);
})->with([
    'immediately below four' => ['103.9999', '3.9999', '95.00', '379.99', '4.0001', '125.00', '500.01'],
    'exactly four' => ['104.0000', '4.0000', '125.00', '500.00', '4.0000', '125.00', '500.00'],
    'immediately above four' => ['104.0001', '4.0001', '125.00', '500.01', '3.9999', '95.00', '379.99'],
]);

it('locks fresh stored customer connection installation and reading in order before correction writes', function () {
    $nextBill = ($this->followingBill)();
    MeterReading::whereKey($this->reading->id)->update(['reading_value' => '121.0000']);
    $this->bill->update(app(BillingService::class)->calculateForTariff($this->tariff, '100.0000', '121.0000', '200.00'));
    // Caller state is deliberately stale and must not choose either parents or purpose.
    $this->reading->meter_installation_id = 999999;
    $this->reading->reading_purpose = 'MONITORING';
    $this->reading->setRelation('meterInstallation', new MeterInstallation(['connection_id' => 999999]));
    $queries = [];
    $transactionLevel = DB::transactionLevel();
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings, DB::connection($query->connectionName)->transactionLevel()];
    });

    $correction = $this->service->correct($this->reading, '108.0000', $this->admin, 'Lock fresh persisted parents.');

    $locks = array_values(array_filter($queries, fn ($query) => str_contains($query[0], 'for update')));
    foreach ([['customers', $this->customer->id], ['connections', $this->connection->id], ['meter_installations', $this->installation->id], ['meter_readings', $this->reading->id]] as $index => [$table, $id]) {
        expect($locks[$index][0])->toContain('from "'.$table.'"')
            ->and($locks[$index][1])->toBe([$id])
            ->and($locks[$index][2])->toBeGreaterThan($transactionLevel);
    }
    $billLockIndex = collect($queries)->search(fn ($query) => str_contains($query[0], 'from "bills"') && str_contains($query[0], 'for update'));
    $firstWriteIndex = collect($queries)->search(fn ($query) => str_starts_with($query[0], 'insert into') || str_starts_with($query[0], 'update'));
    expect($billLockIndex)->not->toBeFalse();
    expect($firstWriteIndex)->not->toBeFalse();
    expect($billLockIndex)->toBeLessThan($firstWriteIndex)
        ->and($queries[$billLockIndex][0])->toContain('order by "id" asc')
        ->and($queries[$billLockIndex][1])->toBe([$this->reading->id, $nextBill->meter_reading_id])
        ->and($correction->previous_value)->toBe('121.0000')
        ->and($this->reading->fresh()->reading_purpose)->toBe('BILLING')
        ->and($this->reading->fresh()->meter_installation_id)->toBe($this->installation->id)
        ->and($nextBill->fresh()->previous_reading)->toBe('108.0000');
});

it('rolls back correction when any persisted ownership link changes during discovery', function (string $parent) {
    $otherCustomer = Customer::create(['customer_number' => 'CORR-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    $otherConnection = $otherCustomer->connections()->create(['connection_number' => 'CORR-OTHER-CON', 'status' => 'ACTIVE']);
    $otherMeter = Meter::create(['meter_number' => 'CORR-OTHER-METER', 'status' => 'INSTALLED']);
    $otherInstallation = MeterInstallation::create([
        'connection_id' => $otherConnection->id, 'meter_id' => $otherMeter->id,
        'installed_at' => '2026-01-01', 'removed_at' => '2026-09-01', 'initial_reading' => '0', 'created_by' => $this->admin->id,
    ]);
    $beforeBill = $this->bill->fresh()->getAttributes();
    $beforeReading = $this->reading->fresh()->getAttributes();
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed, $parent, $otherCustomer, $otherConnection, $otherInstallation): void {
        if (! $changed && str_contains($query->sql, '"customers"') && str_contains($query->sql, 'for update')) {
            $changed = true;
            if ($parent === 'customer') {
                Connection::whereKey($this->connection->id)->update(['customer_id' => $otherCustomer->id]);
            } elseif ($parent === 'connection') {
                MeterInstallation::whereKey($this->installation->id)->update(['connection_id' => $otherConnection->id]);
            } else {
                MeterReading::whereKey($this->reading->id)->update(['meter_installation_id' => $otherInstallation->id]);
            }
        }
    });
    expect(fn () => $this->service->correct($this->reading, '118', $this->admin, 'Ownership race'))
        ->toThrow(ValidationException::class, 'Meter reading ownership changed while correcting the reading. Please retry.');
    expect($changed)->toBeTrue()
        ->and($this->reading->fresh()->getAttributes())->toBe($beforeReading)
        ->and($this->bill->fresh()->getAttributes())->toBe($beforeBill);
    $this->assertDatabaseCount('meter_reading_corrections', 0);
    $this->assertDatabaseCount('bill_revisions', 0);
    $this->assertDatabaseCount('payment_allocation_adjustments', 0);
})->with(['customer', 'connection', 'installation']);

it('rejects a bill linked to a different connection before correction writes', function () {
    $other = $this->customer->connections()->create(['connection_number' => 'CORR-WRONG-CON', 'status' => 'ACTIVE']);
    $this->bill->update(['connection_id' => $other->id]);
    expect(fn () => $this->service->correct($this->reading, '118', $this->admin, 'Wrong bill owner'))
        ->toThrow(ValidationException::class, 'Bill ownership does not match the corrected reading.');
    expect($this->reading->fresh()->reading_value)->toBe('120.0000');
    $this->assertDatabaseCount('meter_reading_corrections', 0);
    $this->assertDatabaseCount('bill_revisions', 0);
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
    $this->assertDatabaseCount('bill_revisions', 0);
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
        $adjacentReading = MeterReading::create([
            'meter_installation_id' => $this->installation->id,
            'billing_period' => $period,
            'reading_date' => Carbon::parse($period)->addDays(3),
            'reading_value' => $value,
            'reading_purpose' => $purpose,
            'recorded_by' => $this->admin->id,
        ]);
        if ($purpose === 'BILLING' && $period === '2026-12-01') {
            $nextBill = app(BillingService::class)->createBill($adjacentReading, '120.0000');
        }
    }
    $originalBill = $this->bill->fresh()->getAttributes();
    $originalReadings = MeterReading::orderBy('id')->get()->map->getAttributes()->all();
    $correct = fn () => $this->service->correct($this->reading, $correctedValue, $this->admin, 'Billing-only bounds.');

    if ($error !== null) {
        expect($correct)->toThrow(ValidationException::class, $error);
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
    expect($nextBill->fresh()->previous_reading)->toBe($correctedValue)
        ->and($nextBill->fresh()->current_reading)->toBe('130.0000');
    $this->assertDatabaseCount('meter_reading_corrections', 1);
    $this->assertDatabaseCount('bills', 2);
    $this->assertDatabaseCount('bill_revisions', 2);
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
            'meter_reading_id' => $this->reading->id,

            'corrected_by' => $this->admin->id,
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
        ValidationException::class,
        'Enter a valid non-negative corrected reading'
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
        ValidationException::class,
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
        ValidationException::class,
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
        ValidationException::class,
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
        'meter_installation_id' => $this->installation->id,

        'billing_period' => Carbon::parse('2026-11-01'),

        'reading_date' => Carbon::parse('2026-11-04'),

        'reading_value' => '130.0000',

        'recorded_by' => $this->admin->id,
    ]);

    expect(
        fn () => $this->service->correct(
            reading: $this->reading,
            correctedValue: '131.0000',
            correctedBy: $this->admin,
            reason: 'Above next reading test.',
        )
    )->toThrow(
        ValidationException::class,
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
    $nextReading = MeterReading::create([
        'meter_installation_id' => $this->installation->id,

        'billing_period' => Carbon::parse('2026-11-01'),

        'reading_date' => Carbon::parse('2026-11-04'),

        'reading_value' => '130.0000',

        'recorded_by' => $this->admin->id,
    ]);

    $nextBill = app(BillingService::class)->createBill($nextReading, '120.0000');

    $correction = $this->service->correct(
        reading: $this->reading,
        correctedValue: '130.0000',
        correctedBy: $this->admin,
        reason: 'Correct reading matches next month.',
    );

    $this->reading->refresh();

    expect(
        (float) $this->reading->reading_value
    )->toBe(130.0);
    expect($this->bill->fresh()->total_charges)->toBe('6950.00')
        ->and($nextBill->fresh()->previous_reading)->toBe('130.0000')
        ->and($nextBill->fresh()->current_reading)->toBe('130.0000')
        ->and($nextBill->fresh()->consumption)->toBe('0.0000')
        ->and($nextBill->fresh()->consumption_charge)->toBe('0.00')
        ->and($nextBill->fresh()->total_charges)->toBe('200.00');
    expect(BillRevision::where('meter_reading_correction_id', $correction->id)->count())->toBe(2);
});

it('turns excess payment allocation into customer credit when a paid bill is corrected downward', function () {
    $payment = Payment::create([
        'payment_number' => 'CORR-PAY-001',

        'customer_id' => $this->customer->id,

        'connection_id' => $this->connection->id,

        'amount' => '4100.00',

        'method' => 'MPESA',

        'transaction_reference' => 'TEST-MPESA-001',

        'paid_at' => now(),

        'recorded_by' => $this->admin->id,

        'notes' => 'Fully paid incorrect bill',
    ]);

    $allocation = PaymentAllocation::create([
        'payment_id' => $payment->id,

        'bill_id' => $this->bill->id,

        'amount' => '4100.00',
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
            'payment_allocation_id' => $allocation->id,

            'previous_amount' => '4100.00',

            'new_amount' => '1440.00',

            'adjusted_by' => $this->admin->id,
        ]
    );
});

it('keeps a partial allocation unchanged when it remains below the corrected bill total', function () {
    $payment = Payment::create([
        'payment_number' => 'CORR-PAY-002',

        'customer_id' => $this->customer->id,

        'connection_id' => $this->connection->id,

        'amount' => '1000.00',

        'method' => 'MPESA',

        'transaction_reference' => 'TEST-MPESA-002',

        'paid_at' => now(),

        'recorded_by' => $this->admin->id,
    ]);

    $allocation = PaymentAllocation::create([
        'payment_id' => $payment->id,

        'bill_id' => $this->bill->id,

        'amount' => '1000.00',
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
        'payment_number' => 'CORR-PAY-003',

        'customer_id' => $this->customer->id,

        'connection_id' => $this->connection->id,

        'amount' => '2000.00',

        'method' => 'MPESA',

        'transaction_reference' => 'TEST-MPESA-003',

        'paid_at' => now(),

        'recorded_by' => $this->admin->id,
    ]);

    $allocation = PaymentAllocation::create([
        'payment_id' => $payment->id,

        'bill_id' => $this->bill->id,

        'amount' => '2000.00',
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
            'payment_allocation_id' => $allocation->id,

            'previous_amount' => '2000.00',

            'new_amount' => '1440.00',

            'adjusted_by' => $this->admin->id,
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
        'current_reading' => '108.0000',

        'consumption' => '8.0000',

        'rate_per_m3' => '155.00',

        'consumption_charge' => '1240.00',

        'total_charges' => '1440.00',

        'status' => 'PAID',
    ]);

    $payment = Payment::create([
        'payment_number' => 'CORR-PAY-004',

        'customer_id' => $this->customer->id,

        'connection_id' => $this->connection->id,

        'amount' => '1440.00',

        'method' => 'MPESA',

        'transaction_reference' => 'TEST-MPESA-004',

        'paid_at' => now(),

        'recorded_by' => $this->admin->id,
    ]);

    $allocation = PaymentAllocation::create([
        'payment_id' => $payment->id,

        'bill_id' => $this->bill->id,

        'amount' => '1440.00',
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
        'payment_number' => 'CORR-MULTI-PAY-A',

        'customer_id' => $this->customer->id,

        'connection_id' => $this->connection->id,

        'amount' => '1500.00',

        'method' => 'MPESA',

        'transaction_reference' => 'MULTI-A',

        'paid_at' => Carbon::parse(
            '2026-10-05 10:00:00'
        ),

        'recorded_by' => $this->admin->id,
    ]);

    $allocationA = PaymentAllocation::create([
        'payment_id' => $paymentA->id,

        'bill_id' => $this->bill->id,

        'amount' => '1500.00',
    ]);

    $paymentB = Payment::create([
        'payment_number' => 'CORR-MULTI-PAY-B',

        'customer_id' => $this->customer->id,

        'connection_id' => $this->connection->id,

        'amount' => '1500.00',

        'method' => 'MPESA',

        'transaction_reference' => 'MULTI-B',

        'paid_at' => Carbon::parse(
            '2026-10-06 10:00:00'
        ),

        'recorded_by' => $this->admin->id,
    ]);

    $allocationB = PaymentAllocation::create([
        'payment_id' => $paymentB->id,

        'bill_id' => $this->bill->id,

        'amount' => '1500.00',
    ]);

    $paymentC = Payment::create([
        'payment_number' => 'CORR-MULTI-PAY-C',

        'customer_id' => $this->customer->id,

        'connection_id' => $this->connection->id,

        'amount' => '1100.00',

        'method' => 'MPESA',

        'transaction_reference' => 'MULTI-C',

        'paid_at' => Carbon::parse(
            '2026-10-07 10:00:00'
        ),

        'recorded_by' => $this->admin->id,
    ]);

    $allocationC = PaymentAllocation::create([
        'payment_id' => $paymentC->id,

        'bill_id' => $this->bill->id,

        'amount' => '1100.00',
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
            'payment_allocation_id' => $allocationC->id,

            'previous_amount' => '1100.00',

            'new_amount' => '0.00',
        ]
    );

    $this->assertDatabaseHas(
        'payment_allocation_adjustments',
        [
            'payment_allocation_id' => $allocationB->id,

            'previous_amount' => '1500.00',

            'new_amount' => '0.00',
        ]
    );

    $this->assertDatabaseHas(
        'payment_allocation_adjustments',
        [
            'payment_allocation_id' => $allocationA->id,

            'previous_amount' => '1500.00',

            'new_amount' => '1440.00',
        ]
    );
});

it('applies credit freed by a lowered bill to the customer\'s other unpaid bills', function () {
    // A second connection with an unpaid 726.31 October bill.
    $connection = Connection::create(['connection_number' => 'CORR-CON-002', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    $installation = MeterInstallation::create([
        'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'CORR-METER-002', 'status' => 'INSTALLED'])->id,
        'installed_at' => Carbon::parse('2026-09-01'), 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    $other = app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), '4.2105', $this->admin);
    expect($other->total_charges)->toBe('726.31')->and($other->status)->toBe('UNPAID');

    // The September bill (4,100.00) was paid in full.
    $payment = Payment::create([
        'payment_number' => 'CORR-PAY-FREED', 'customer_id' => $this->customer->id, 'connection_id' => $this->connection->id,
        'amount' => '4100.00', 'method' => 'MPESA', 'transaction_reference' => 'TEST-MPESA-FREED', 'paid_at' => now(), 'recorded_by' => $this->admin->id,
    ]);
    PaymentAllocation::create(['payment_id' => $payment->id, 'bill_id' => $this->bill->id, 'amount' => '4100.00']);
    $this->bill->update(['status' => 'PAID']);

    // 120 -> 108 lowers September to 1,440.00, freeing 2,660.00 of the payment.
    $this->service->correct(reading: $this->reading, correctedValue: '108.0000', correctedBy: $this->admin, reason: 'Misread.');

    expect($other->fresh()->status)->toBe('PAID')
        ->and(PaymentAllocation::query()->where('payment_id', $payment->id)->where('bill_id', $other->id)->value('amount'))->toBe('726.31')
        ->and(app(AccountService::class)->summary($this->customer)['unallocated_credit'])->toBe('1933.69')
        ->and(app(AccountService::class)->summary($this->customer)['total_outstanding'])->toBe('0.00');
    $this->assertDatabaseHas('payment_allocation_operations', ['allocation_mode' => 'FIFO', 'amount' => '726.31']);
});

it('uses existing credit to pay the increase when a correction raises a bill', function () {
    // September (4,100.00) is paid, and the customer also holds 500.00 of unused credit.
    $payment = Payment::create([
        'payment_number' => 'CORR-PAY-RAISE', 'customer_id' => $this->customer->id, 'connection_id' => $this->connection->id,
        'amount' => '4600.00', 'method' => 'MPESA', 'transaction_reference' => 'TEST-MPESA-RAISE', 'paid_at' => now(), 'recorded_by' => $this->admin->id,
    ]);
    PaymentAllocation::create(['payment_id' => $payment->id, 'bill_id' => $this->bill->id, 'amount' => '4100.00']);
    $this->bill->update(['status' => 'PAID']);

    // 120 -> 121 raises September by 225.00 (21 m³ at 225 instead of 20 at 195).
    $this->service->correct(reading: $this->reading, correctedValue: '121.0000', correctedBy: $this->admin, reason: 'Misread.');

    $bill = $this->bill->fresh();
    expect($bill->total_charges)->toBe('4925.00')
        ->and(PaymentAllocation::query()->where('bill_id', $bill->id)->sum('amount'))->toEqual('4600.00')
        ->and($bill->status)->toBe('PARTIALLY_PAID');
});
