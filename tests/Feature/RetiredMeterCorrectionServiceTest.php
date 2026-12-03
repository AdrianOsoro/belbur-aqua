<?php

use App\Models\Bill;
use App\Models\BillRevision;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingService;
use App\Services\MeterReadingCorrectionService;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-12 12:00:00'));
    $this->service = app(MeterReadingCorrectionService::class);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create([
        'customer_number' => 'RETIRED-CORRECTION-CUSTOMER',
        'name' => 'Retired meter correction customer',
        'status' => 'ACTIVE',
    ]);
    $this->connection = $this->customer->connections()->create([
        'connection_number' => 'RETIRED-CORRECTION-CONNECTION', 'status' => 'ACTIVE',
    ]);
    $this->meter = Meter::create(['meter_number' => 'RETIRED-CORRECTION-METER', 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $this->meter->id,
        'installed_at' => '2026-04-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    $this->tariff = TariffSchedule::create([
        'name' => 'Original earlier tariff', 'effective_from' => '2026-01-01', 'effective_to' => '2026-06-30',
        'standing_fee' => '200.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    foreach ([['0.0000', '10.9999', '100.00'], ['11.0000', null, '150.00']] as [$min, $max, $rate]) {
        $this->tariff->brackets()->create(['min_consumption' => $min, 'max_consumption' => $max, 'rate_per_m3' => $rate]);
    }
    $this->terminalTariff = TariffSchedule::create([
        'name' => 'Original terminal tariff', 'effective_from' => '2026-07-01',
        'standing_fee' => '300.00', 'due_days' => 20, 'created_by' => $this->admin->id,
    ]);
    $this->terminalTariff->brackets()->create(['min_consumption' => '0.0000', 'max_consumption' => null, 'rate_per_m3' => '200.00']);

    foreach ([['first', '2026-05-01', '110.0000'], ['earlier', '2026-06-01', '120.0000'], ['terminal', '2026-07-01', '130.0000']] as [$name, $period, $value]) {
        $previous = $this->installation->readings()->where('reading_purpose', 'BILLING')
            ->orderByDesc('billing_period')->first()?->reading_value ?? $this->installation->initial_reading;
        $this->{$name} = $this->installation->readings()->create([
            'billing_period' => $period, 'reading_date' => Carbon::parse($period)->addDays(3),
            'reading_value' => $value, 'reading_purpose' => 'BILLING', 'recorded_by' => $this->admin->id,
        ]);
        $this->{$name.'Bill'} = app(BillingService::class)->createBill($this->{$name}, (string) $previous);
    }

    $this->pay = function (Bill $bill, string $amount, string $suffix): PaymentAllocation {
        $payment = Payment::create([
            'payment_number' => 'RETIRED-CORRECTION-PAY-'.$suffix,
            'customer_id' => $this->customer->id, 'connection_id' => $this->connection->id,
            'amount' => $amount, 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id,
        ]);

        return $payment->allocations()->create(['bill_id' => $bill->id, 'amount' => $amount]);
    };
    $this->oldAllocation = ($this->pay)($this->earlierBill, '400.00', 'EARLIER-OLD');
    $this->newAllocation = ($this->pay)($this->earlierBill, '800.00', 'EARLIER-NEW');
    $this->terminalAllocation = ($this->pay)($this->terminalBill, '2300.00', 'TERMINAL');
    $this->earlierBill->update(['status' => 'PAID']);
    $this->terminalBill->update(['status' => 'PAID']);

    $this->monitoring = fn () => $this->installation->readings()->create([
        'billing_period' => '2026-08-01', 'reading_date' => '2026-08-01',
        'reading_value' => '121.0000', 'reading_purpose' => 'MONITORING', 'recorded_by' => $this->admin->id,
    ]);
    $this->retire = function (?string $final = '130.0000'): void {
        $this->installation->update(['removed_at' => '2026-08-01', 'final_reading' => $final, 'removal_reason' => 'Replaced']);
        $this->meter->update(['status' => 'RETIRED']);
    };
    $this->snapshot = fn () => collect([
        'meters', 'meter_installations', 'meter_readings', 'bills', 'payments', 'payment_allocations',
        'meter_reading_corrections', 'bill_revisions', 'payment_allocation_adjustments',
    ])->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    // As stored (a bill made in the test lacks the columns the database defaults, such as minimum_top_up).
    $this->billSnapshot = fn (Bill $bill): array => json_decode(json_encode(($bill->fresh() ?? $bill)->only([
        'bill_number', 'tariff_schedule_id', 'billing_period', 'previous_reading', 'current_reading',
        // (As MeterReadingCorrectionService::snapshot: the billing engine's bands and minimum top-up too.)
        'consumption', 'rate_per_m3', 'consumption_charge', 'standing_fee', 'minimum_top_up', 'water_bands', 'levies', 'levies_total', 'early_discount_amount', 'total_charges', 'due_date', 'status',
    ]), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
});

it('leaves active latest billing corrections unchanged regardless of a recorded final value', function (
    string $corrected, ?string $final, string $total, string $status, string $allocated,
) {
    $this->installation->update(['final_reading' => $final]);
    $before = ($this->snapshot)();

    $correction = $this->service->correct($this->terminal, $corrected, $this->admin, 'Correct active latest reading.');

    expect($this->installation->fresh()->removed_at)->toBeNull()
        ->and($this->terminal->fresh()->reading_value)->toBe($corrected)
        ->and($this->terminalBill->fresh()->previous_reading)->toBe('120.0000')
        ->and($this->terminalBill->fresh()->current_reading)->toBe($corrected)
        ->and($this->terminalBill->fresh()->total_charges)->toBe($total)
        ->and($this->terminalBill->fresh()->status)->toBe($status)
        ->and($this->terminalAllocation->fresh()->amount)->toBe($allocated)
        ->and($correction->meter_reading_id)->toBe($this->terminal->id);
    $after = ($this->snapshot)();
    foreach (['meters', 'meter_installations', 'payments'] as $table) {
        expect($after[$table])->toBe($before[$table]);
    }
    $this->assertDatabaseCount('meter_reading_corrections', 1);
    $this->assertDatabaseCount('bill_revisions', 1);
})->with([
    'upward with no final' => ['135.0000', null, '3300.00', 'PARTIALLY_PAID', '2300.00'],
    'downward with no final' => ['125.0000', null, '1300.00', 'PAID', '1300.00'],
    'upward above a final on an active installation' => ['135.0000', '130.0000', '3300.00', 'PARTIALLY_PAID', '2300.00'],
    'downward with a final on an active installation' => ['125.0000', '130.0000', '1300.00', 'PAID', '1300.00'],
]);

it('does not impose a retirement ceiling on active monitoring corrections', function (?string $final) {
    $reading = ($this->monitoring)();
    $this->installation->update(['final_reading' => $final]);
    $before = ($this->snapshot)();

    $this->service->correct($reading, '140.0000', $this->admin, 'Correct active monitoring reading.');

    expect($reading->fresh()->reading_value)->toBe('140.0000')->and($reading->bill()->exists())->toBeFalse();
    $after = ($this->snapshot)();
    unset($before['meter_readings'], $before['meter_reading_corrections'], $after['meter_readings'], $after['meter_reading_corrections']);
    expect($after)->toBe($before);
    $this->assertDatabaseCount('meter_reading_corrections', 1);
})->with(['without a final' => [null], 'with a nonretired final' => ['130.0000']]);

it('rejects retired terminal billing changes even when a later monitoring reading exists', function (
    string $corrected, string $final, string $message,
) {
    ($this->monitoring)();
    $this->terminal->load('meterInstallation');
    ($this->retire)($final);
    $before = ($this->snapshot)();

    expect(fn () => $this->service->correct($this->terminal, $corrected, $this->admin, 'Must preserve the retirement endpoint.'))
        ->toThrow(ValidationException::class, $message);

    expect(($this->snapshot)())->toBe($before);
})->with([
    'upward beyond final' => ['130.0001', '130.0000', 'Corrected reading cannot be higher than the retired meter final reading (130.0000). The retirement final reading cannot be changed.'],
    'downward within billing bounds' => ['129.9999', '130.0000', 'The latest billing reading on a replaced meter cannot be changed: it is the replacement\'s final reading (130.0000), which the new meter\'s starting point depends on.'],
    'downward below the previous reading' => ['119.9999', '130.0000', 'The latest billing reading on a replaced meter cannot be changed'],
    'historical mismatch is not implicitly reconciled' => ['135.0000', '135.0000', 'The latest billing reading on a replaced meter cannot be changed: it is the replacement\'s final reading (135.0000), which the new meter\'s starting point depends on.'],
]);

it('preserves original pricing audits and allocated payment behavior for earlier active and retired corrections', function (
    bool $retired, string $corrected, string $currentTotal, string $nextTotal, string $currentStatus,
    string $nextStatus, string $newAllocation, string $terminalAllocation, string $credit,
) {
    $monitoring = ($this->monitoring)();
    if ($retired) {
        ($this->retire)();
    }
    $before = ($this->snapshot)();
    $currentBefore = ($this->billSnapshot)($this->earlierBill);
    $nextBefore = ($this->billSnapshot)($this->terminalBill);
    $firstBefore = $this->firstBill->fresh()->getAttributes();
    $terminalBefore = $this->terminal->fresh()->getAttributes();
    $monitoringBefore = $monitoring->fresh()->getAttributes();
    $allocationIds = PaymentAllocation::orderBy('id')->pluck('id')->all();
    $this->tariff->update(['standing_fee' => '999.00', 'due_days' => 1]);
    $this->terminalTariff->update(['standing_fee' => '888.00', 'due_days' => 1, 'effective_to' => '2026-08-31']);
    $replacementTariff = TariffSchedule::create([
        'name' => 'Newly configured tariff', 'effective_from' => '2026-09-01',
        'standing_fee' => '777.00', 'due_days' => 1, 'created_by' => $this->admin->id,
    ]);
    $replacementTariff->brackets()->create(['min_consumption' => '0.0000', 'max_consumption' => null, 'rate_per_m3' => '999.00']);

    $correction = $this->service->correct($this->earlier, $corrected, $this->admin, '  Correct an earlier billed reading.  ');

    expect($this->earlier->fresh()->reading_value)->toBe($corrected)
        ->and($this->earlierBill->fresh()->previous_reading)->toBe('110.0000')
        ->and($this->earlierBill->fresh()->current_reading)->toBe($corrected)
        ->and($this->earlierBill->fresh()->consumption)->toBe(Decimal::subtract($corrected, '110.0000', 4))
        ->and($this->earlierBill->fresh()->total_charges)->toBe($currentTotal)
        ->and($this->earlierBill->fresh()->status)->toBe($currentStatus)
        ->and($this->terminalBill->fresh()->previous_reading)->toBe($corrected)
        ->and($this->terminalBill->fresh()->current_reading)->toBe('130.0000')
        ->and($this->terminalBill->fresh()->consumption)->toBe(Decimal::subtract('130.0000', $corrected, 4))
        ->and($this->terminalBill->fresh()->total_charges)->toBe($nextTotal)
        ->and($this->terminalBill->fresh()->status)->toBe($nextStatus)
        ->and($this->oldAllocation->fresh()->amount)->toBe('400.00')
        ->and($this->newAllocation->fresh()->amount)->toBe($newAllocation)
        ->and($this->terminalAllocation->fresh()->amount)->toBe($terminalAllocation)
        ->and(array_slice(PaymentAllocation::orderBy('id')->pluck('id')->all(), 0, count($allocationIds)))->toBe($allocationIds)
        ->and(Decimal::subtract((string) Payment::sum('amount'), (string) PaymentAllocation::sum('amount')))->toBe($credit)
        ->and($this->terminal->fresh()->getAttributes())->toBe($terminalBefore)
        ->and($monitoring->fresh()->getAttributes())->toBe($monitoringBefore);
    $after = ($this->snapshot)();
    foreach (['meters', 'meter_installations', 'payments'] as $table) {
        expect($after[$table])->toBe($before[$table]);
    }
    $this->assertDatabaseHas('meter_reading_corrections', [
        'id' => $correction->id, 'meter_reading_id' => $this->earlier->id, 'previous_value' => '120.0000',
        'corrected_value' => $corrected, 'corrected_by' => $this->admin->id, 'reason' => 'Correct an earlier billed reading.',
    ]);
    foreach ([[$this->earlierBill, $currentBefore], [$this->terminalBill, $nextBefore]] as [$bill, $snapshot]) {
        $revision = BillRevision::where('bill_id', $bill->id)->sole();
        expect($revision->meter_reading_correction_id)->toBe($correction->id)
            ->and($revision->before)->toEqual($snapshot)
            ->and($revision->after)->toEqual(($this->billSnapshot)($bill->fresh()));
        foreach (['bill_number', 'tariff_schedule_id', 'billing_period', 'standing_fee', 'due_date'] as $field) {
            expect($revision->after[$field])->toBe($revision->before[$field]);
        }
    }
    // The released money settles the oldest unpaid charge first (the unpaid 1,200.00 May bill),
    // exactly as a new payment would, instead of sitting as credit.
    $applied = PaymentAllocation::query()->whereNotIn('id', $allocationIds)->orderBy('id')->get()
        ->map(fn (PaymentAllocation $allocation) => [$allocation->bill_id, $allocation->amount])->all();
    expect($applied)->toBe([[$this->firstBill->id, $corrected === '115.0000' ? '500.00' : '1000.00']])
        ->and($this->firstBill->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and(collect($this->firstBill->fresh()->getAttributes())->except(['status', 'updated_at'])->all())
        ->toBe(collect($firstBefore)->except(['status', 'updated_at'])->all());
    $releasedAllocation = $corrected === '115.0000' ? $this->newAllocation : $this->terminalAllocation;
    $adjustment = $releasedAllocation->adjustments()->sole();
    expect($adjustment->previous_amount)->toBe($corrected === '115.0000' ? '800.00' : '2300.00')
        ->and($adjustment->new_amount)->toBe($releasedAllocation->fresh()->amount)
        ->and($adjustment->adjusted_by)->toBe($this->admin->id)
        ->and($adjustment->reason)->toContain('120.0000', $corrected, 'Correct an earlier billed reading.', $releasedAllocation->bill->bill_number);
    $this->assertDatabaseCount('bills', 3);
    $this->assertDatabaseCount('meter_reading_corrections', 1);
    $this->assertDatabaseCount('bill_revisions', 2);
    $this->assertDatabaseCount('payment_allocation_adjustments', 1);
})->with([
    'active earlier downward' => [false, '115.0000', '700.00', '3300.00', 'PAID', 'PARTIALLY_PAID', '300.00', '2300.00', '0.00'],
    'retired earlier downward' => [true, '115.0000', '700.00', '3300.00', 'PAID', 'PARTIALLY_PAID', '300.00', '2300.00', '0.00'],
    'active earlier upward' => [false, '125.0000', '2450.00', '1300.00', 'PARTIALLY_PAID', 'PAID', '800.00', '1300.00', '0.00'],
    'retired earlier upward' => [true, '125.0000', '2450.00', '1300.00', 'PARTIALLY_PAID', 'PAID', '800.00', '1300.00', '0.00'],
]);

it('revises only the immediate next bill when correcting a nonpenultimate retired billing reading', function () {
    ($this->retire)();
    $terminalReadingBefore = $this->terminal->fresh()->getAttributes();
    $terminalBillBefore = $this->terminalBill->fresh()->getAttributes();
    $terminalAllocationBefore = $this->terminalAllocation->fresh()->getAttributes();
    $installationBefore = $this->installation->fresh()->getAttributes();

    $this->service->correct($this->first, '105.0000', $this->admin, 'Correct the first billed reading.');

    expect($this->firstBill->fresh()->current_reading)->toBe('105.0000')
        ->and($this->firstBill->fresh()->total_charges)->toBe('700.00')
        ->and($this->earlierBill->fresh()->previous_reading)->toBe('105.0000')
        ->and($this->earlierBill->fresh()->current_reading)->toBe('120.0000')
        ->and($this->earlierBill->fresh()->total_charges)->toBe('2450.00')
        ->and($this->earlierBill->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and($this->terminal->fresh()->getAttributes())->toBe($terminalReadingBefore)
        ->and($this->terminalBill->fresh()->getAttributes())->toBe($terminalBillBefore)
        ->and($this->terminalAllocation->fresh()->getAttributes())->toBe($terminalAllocationBefore)
        ->and($this->installation->fresh()->getAttributes())->toBe($installationBefore)
        ->and(BillRevision::orderBy('bill_id')->pluck('bill_id')->all())->toBe([$this->firstBill->id, $this->earlierBill->id]);
    $this->assertDatabaseCount('payment_allocation_adjustments', 0);
});

it('retains previous next and final bounds for earlier retired billing corrections without writes', function (
    string $target, string $corrected, string $message,
) {
    ($this->retire)();
    $before = ($this->snapshot)();

    expect(fn () => $this->service->correct($this->{$target}, $corrected, $this->admin, 'Invalid earlier correction.'))
        ->toThrow(ValidationException::class, $message);

    expect(($this->snapshot)())->toBe($before);
})->with([
    'below installation baseline' => ['first', '99.9999', 'Corrected reading cannot be lower than the previous reading.'],
    'below previous billing reading' => ['earlier', '109.9999', 'Corrected reading cannot be lower than the previous reading.'],
    'above next but below retirement final' => ['first', '120.0001', 'Corrected reading cannot be higher than the next reading.'],
    'above retirement final' => ['earlier', '130.0001', 'Corrected reading cannot be higher than the retired meter final reading (130.0000). The retirement final reading cannot be changed.'],
]);

it('allows retired monitoring corrections throughout the inclusive initial final range without financial changes', function (string $corrected) {
    $reading = ($this->monitoring)();
    ($this->retire)();
    $before = ($this->snapshot)();

    $correction = $this->service->correct($reading, $corrected, $this->admin, '  Correct a retired monitoring reading.  ');

    expect($reading->fresh()->reading_value)->toBe($corrected)
        ->and($reading->fresh()->reading_purpose)->toBe('MONITORING')
        ->and($reading->bill()->exists())->toBeFalse();
    $this->assertDatabaseHas('meter_reading_corrections', [
        'id' => $correction->id, 'meter_reading_id' => $reading->id, 'previous_value' => '121.0000',
        'corrected_value' => $corrected, 'corrected_by' => $this->admin->id, 'reason' => 'Correct a retired monitoring reading.',
    ]);
    $after = ($this->snapshot)();
    unset($before['meter_readings'], $before['meter_reading_corrections'], $after['meter_readings'], $after['meter_reading_corrections']);
    expect($after)->toBe($before);
    $this->assertDatabaseCount('bills', 3);
    $this->assertDatabaseCount('meter_reading_corrections', 1);
    $this->assertDatabaseCount('bill_revisions', 0);
    $this->assertDatabaseCount('payment_allocation_adjustments', 0);
})->with(['initial endpoint' => '100.0000', 'downward' => '115.0000', 'upward' => '125.0000', 'final endpoint' => '130.0000']);

it('rejects retired monitoring corrections outside initial final bounds without writes', function (string $corrected, string $message) {
    $reading = ($this->monitoring)();
    ($this->retire)();
    $before = ($this->snapshot)();

    expect(fn () => $this->service->correct($reading, $corrected, $this->admin, 'Out of bounds monitoring correction.'))
        ->toThrow(ValidationException::class, $message);

    expect(($this->snapshot)())->toBe($before);
})->with([
    'below initial' => ['99.9999', 'Monitoring reading cannot be lower than the meter initial reading.'],
    'above final' => ['130.0001', 'Corrected reading cannot be higher than the retired meter final reading (130.0000). The retirement final reading cannot be changed.'],
]);

it('requires reconciliation for historical retired installations without a final reading before any correction', function (string $target, string $corrected) {
    $reading = $target === 'monitoring' ? ($this->monitoring)() : $this->{$target};
    ($this->retire)(null);
    $before = ($this->snapshot)();

    expect(fn () => $this->service->correct($reading, $corrected, $this->admin, 'Do not infer a historical final reading.'))
        ->toThrow(ValidationException::class, 'This retired meter has no recorded final reading. Contact billing support to reconcile the retirement record before correcting any readings.');

    expect(($this->snapshot)())->toBe($before)->and($this->installation->fresh()->final_reading)->toBeNull();
})->with([
    'earlier billing' => ['earlier', '115.0000'],
    'terminal billing' => ['terminal', '125.0000'],
    'monitoring' => ['monitoring', '125.0000'],
    'unchanged historical value' => ['earlier', '120.0000'],
]);

it('rolls back earlier retired corrections allocations and audits if recalculating the terminal bill fails', function () {
    ($this->retire)();
    $this->terminalTariff->brackets()->sole()->update(['max_consumption' => '10.9999']);
    $before = ($this->snapshot)();
    $writes = [];
    $capturing = true;
    DB::listen(function (QueryExecuted $query) use (&$writes, &$capturing): void {
        if ($capturing && str_starts_with($query->sql, 'insert into')) {
            $writes[] = $query->sql;
        }
    });
    try {
        expect(fn () => $this->service->correct($this->earlier, '115.0000', $this->admin, 'Roll back the whole correction.'))
            ->toThrow(ValidationException::class, 'No tariff bracket exists for this consumption.');
    } finally {
        $capturing = false;
    }

    expect(collect($writes)->contains(fn ($sql) => str_contains($sql, '"bill_revisions"')))->toBeTrue()
        ->and(collect($writes)->contains(fn ($sql) => str_contains($sql, '"payment_allocation_adjustments"')))->toBeTrue()
        ->and(($this->snapshot)())->toBe($before);
});

it('surfaces retired correction errors in the existing workspace without writes or a success event', function (
    string $target, string $corrected, ?string $final, string $message,
) {
    $reading = $target === 'monitoring' ? ($this->monitoring)() : $this->{$target};
    ($this->retire)($final);
    $before = ($this->snapshot)();
    $this->actingAs($this->admin);

    Livewire::test('admin.readings.correct-reading')
        ->call('selectReading', $reading->id)
        ->set('correctedValue', $corrected)
        ->set('reason', 'Review the retired reading.')
        ->call('correctReading')
        ->assertSet('readingId', $reading->id)
        ->assertSet('errorMessage', $message)
        ->assertSeeText($message)
        ->assertSet('successMessage', '')
        ->assertNotDispatched('meter-reading-corrected');

    expect(($this->snapshot)())->toBe($before);
})->with([
    'terminal rejection' => ['terminal', '125.0000', '130.0000', 'The latest billing reading on a replaced meter cannot be changed: it is the replacement\'s final reading (130.0000), which the new meter\'s starting point depends on.'],
    'missing historical final' => ['earlier', '115.0000', null, 'This retired meter has no recorded final reading. Contact billing support to reconcile the retirement record before correcting any readings.'],
    'monitoring final bound' => ['monitoring', '130.0001', '130.0000', 'Corrected reading cannot be higher than the retired meter final reading (130.0000). The retirement final reading cannot be changed.'],
]);
