<?php

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingService;
use App\Services\MeterReadingCorrectionService;
use App\Services\MeterService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-11 12:00:00'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $customer = Customer::create(['customer_number' => 'SAFE-CUST', 'name' => 'Replacement safety', 'status' => 'ACTIVE']);
    $this->connection = $customer->connections()->create(['connection_number' => 'SAFE-CON', 'status' => 'ACTIVE']);
    $this->meter = Meter::create(['meter_number' => 'SAFE-OLD', 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $this->meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    $tariff = TariffSchedule::create([
        'name' => 'Safety tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '200.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $tariff->brackets()->create(['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '95.00']);
    $this->reading = function (string $value = '120', string $purpose = 'BILLING', string $period = '2026-05-01', string $date = '2026-05-31', bool $billed = true) {
        $previous = $this->installation->readings()->where('reading_purpose', 'BILLING')
            ->orderByDesc('billing_period')->first()?->reading_value ?? $this->installation->initial_reading;
        $reading = $this->installation->readings()->create([
            'reading_value' => $value, 'reading_purpose' => $purpose, 'billing_period' => $period,
            'reading_date' => $date, 'recorded_by' => $this->admin->id,
        ]);
        if ($billed && $purpose === 'BILLING') {
            app(BillingService::class)->createBill($reading, (string) $previous);
        }

        return $reading;
    };
    $this->replace = fn (string $value = '120', string $date = '2026-06-01') => app(MeterService::class)->replaceMeter(
        $this->connection, $this->installation, $value, 'SAFE-NEW', '5.0000', Carbon::parse($date), $this->admin, 'Damaged'
    );
    $this->snapshot = fn () => collect(['meters', 'meter_installations', 'meter_readings', 'bills', 'payment_allocations', 'bill_revisions', 'service_fees', 'service_fee_payments'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    $this->ui = function (string $value = '120') {
        $this->actingAs($this->admin);

        return Livewire::test('admin.customers.replace-meter', [
            'connectionId' => $this->connection->id, 'installationId' => $this->installation->id,
        ])->call('openForm')->set('replacementDate', '2026-06-01')->set('oldMeterFinalReading', $value)
            ->set('newMeterNumber', 'SAFE-NEW')->set('newMeterInitialReading', '5')->set('replacementReason', 'Damaged');
    };
});

it('rejects 125 final after 120 billed without changing meter or financial history', function () {
    ($this->reading)();
    $before = ($this->snapshot)();
    expect(fn () => ($this->replace)('125'))->toThrow(ValidationException::class, 'Bill this final reading first');
    expect(($this->snapshot)())->toBe($before);
    $component = ($this->ui)('125')->call('save')->assertHasErrors('oldMeterFinalReading')
        ->assertSee('Bill this final reading first')->assertSee('Reading corrections')->assertSet('showForm', true)
        ->assertSet('successMessage', null)->assertNotDispatched('meter-replaced');
    expect(substr_count($component->html(), 'Bill this final reading first'))->toBe(1);
    expect(($this->snapshot)())->toBe($before);
});

it('does not treat monitoring readings as settled consumption', function (bool $hasBilling) {
    if ($hasBilling) {
        ($this->reading)();
    }
    ($this->reading)('125', 'MONITORING', '2026-06-01', '2026-06-01');
    $before = ($this->snapshot)();
    expect(fn () => ($this->replace)('125'))->toThrow(ValidationException::class, 'Bill this final reading first');
    expect(($this->snapshot)())->toBe($before);
})->with([false, true]);

it('blocks a missing bill anywhere in the billing history', function (bool $older) {
    $reading = ($this->reading)();
    if ($older) {
        ($this->reading)('125', 'BILLING', '2026-06-01', '2026-06-02');
    }
    $reading->bill()->delete();
    $before = ($this->snapshot)();
    expect(fn () => ($this->replace)($older ? '125' : '120', '2026-06-03'))
        ->toThrow(ValidationException::class, 'has no bill');
    expect(($this->snapshot)())->toBe($before);
})->with([false, true]);

it('rejects falsely reconciled linked bills', function (string $field) {
    $reading = ($this->reading)();
    $bill = $reading->bill;
    $value = match ($field) {
        'connection_id' => $this->connection->customer->connections()->create(['connection_number' => 'OTHER-CON', 'status' => 'ACTIVE'])->id,
        'billing_period' => '2026-04-01',
        'previous_reading' => '99.0000',
        'consumption' => '19.0000',
        default => '119.0000',
    };
    $bill->update([$field => $value]);
    $before = ($this->snapshot)();
    expect(fn () => ($this->replace)())->toThrow(ValidationException::class, 'needs review');
    expect(($this->snapshot)())->toBe($before);
})->with(['connection_id', 'billing_period', 'current_reading', 'previous_reading', 'consumption']);

it('allows zero consumption without bills and rejects unbilled consumption', function (string $final) {
    if ($final === '101') {
        $before = ($this->snapshot)();
        expect(fn () => ($this->replace)($final))->toThrow(ValidationException::class, 'Bill this final reading first');
        expect(($this->snapshot)())->toBe($before);
    } else {
        ($this->replace)($final);
        expect($this->installation->fresh()->final_reading)->toBe('100.0000');
    }
    expect(Bill::count())->toBe(0);
})->with(['100', '101']);

it('replaces a billed meter without billing and uses the new baseline for the next bill', function () {
    $reading = ($this->reading)();
    // A matching later monitoring reading is allowed but never becomes a billing baseline.
    ($this->reading)('120', 'MONITORING', '2026-06-01', '2026-06-01');
    $oldBill = $reading->bill->getAttributes();
    $new = ($this->replace)('120.0000');
    expect(Bill::count())->toBe(1)->and($reading->bill->fresh()->getAttributes())->toBe($oldBill);
    $next = app(ReadingService::class)->record($new, Carbon::parse('2026-07-01'), Carbon::parse('2026-07-02'), '8', $this->admin);
    expect($next->previous_reading)->toBe('5.0000')->and($next->current_reading)->toBe('8.0000')
        ->and($next->consumption)->toBe('3.0000')
        // No reading for June (replaced on 1 June, next read for July): two months, two standing fees.
        ->and($next->months_covered)->toBe(2)->and($next->standing_fee)->toBe('400.00')
        ->and(Bill::count())->toBe(2)->and($reading->bill->fresh()->getAttributes())->toBe($oldBill);
});

it('locks all reconciliation bills in one ordered query regardless of history length', function (int $count) {
    $history = [
        ['120', '2026-02-01', '2026-02-02'],
        ['125', '2026-03-01', '2026-03-02'],
        ['130', '2026-04-01', '2026-04-02'],
    ];
    $readingIds = [];
    foreach (array_slice($history, 0, $count) as [$value, $period, $date]) {
        $readingIds[] = ($this->reading)($value, 'BILLING', $period, $date)->id;
    }
    $queries = [];
    $capturing = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$capturing): void {
        if ($capturing) {
            $queries[] = $query;
        }
    });
    try {
        ($this->replace)($history[$count - 1][0]);
    } finally {
        $capturing = false;
    }

    $billQueries = collect($queries)->filter(fn ($query) => str_contains($query->sql, '"bills"'))->values();
    expect($billQueries)->toHaveCount(1);
    expect($billQueries[0]->sql)->toContain('"meter_reading_id" in (', 'order by "id" asc', 'for update')
        ->and($billQueries[0]->bindings)->toBe($readingIds);
    $locks = collect($queries)->filter(fn ($query) => str_contains($query->sql, 'for update'))->values();
    foreach (['customers', 'connections', 'meter_installations'] as $index => $table) {
        expect($locks[$index]->sql)->toContain('"'.$table.'"');
    }
    foreach (['meter_reading_corrections', 'bill_revisions', 'payments', 'payment_allocations'] as $table) {
        expect(collect($queries)->filter(fn ($query) => str_contains($query->sql, '"'.$table.'"')))->toHaveCount(0);
    }
})->with([1, 3]);

it('allows replacement after correcting the existing monthly bill without extra billing', function () {
    $reading = ($this->reading)();
    $billId = $reading->bill->id;
    expect(fn () => ($this->replace)('125'))->toThrow(ValidationException::class, 'Bill this final reading first');
    app(MeterReadingCorrectionService::class)->correct($reading, '125', $this->admin, 'Reconcile final consumption before replacement');
    $settled = ($this->snapshot)();
    ($this->replace)('125');
    $after = ($this->snapshot)();
    foreach (['meters', 'meter_installations'] as $table) {
        unset($settled[$table], $after[$table]);
    }
    expect($after)->toBe($settled)->and(Bill::count())->toBe(1)
        ->and(Bill::first()->id)->toBe($billId)->and(Bill::first()->current_reading)->toBe('125.0000');
});

it('allows equality with both the latest reading date and billing period', function () {
    ($this->reading)('120', 'BILLING', '2026-06-01', '2026-06-01');
    ($this->replace)();
    expect($this->installation->fresh()->removed_at->toDateString())->toBe('2026-06-01');
});

it('enforces all replacement date boundaries without writes', function (string $case, string $date, string $message) {
    if ($case === 'reading') {
        ($this->reading)('100', 'MONITORING', '2026-05-01', '2026-06-02');
    } elseif ($case === 'period') {
        ($this->reading)('100', 'BILLING', '2026-07-01', '2026-05-31');
    }
    $before = ($this->snapshot)();
    expect(fn () => ($this->replace)('100', $date))->toThrow(ValidationException::class, $message);
    expect(($this->snapshot)())->toBe($before);
})->with([
    ['installation', '2025-12-31', 'or a later date'],
    ['reading', '2026-06-01', 'after the last recorded reading'],
    ['period', '2026-06-01', 'the latest billing period'],
    ['future', '2026-10-12', 'Choose today or an earlier date.'],
]);

it('allows replacement on the installation date and today', function (string $date) {
    ($this->replace)('100', $date);
    expect($this->installation->fresh()->removed_at->toDateString())->toBe($date);
})->with(['2026-01-01', '2026-10-11']);

it('shows concise next steps and keeps unpaid bills on the customer account', function () {
    $reading = ($this->reading)();
    $component = ($this->ui)()
        ->assertSee('Bill the old meter’s final reading first')
        ->assertSee('Reading corrections')
        ->assertSee('customer’s account')
        ->assertSee('Record the final reading')
        ->assertDontSee('Monitoring readings do not settle consumption');

    $component->assertSee(route('admin.readings.corrections', ['search' => $this->meter->meter_number]))
        ->assertSee(route('admin.billing.accounts.show', $this->connection->customer_id));

    $component->call('save')->assertHasNoErrors()->assertSet('showForm', false)
        ->assertDispatched('meter-replaced')->assertSee('Any unpaid bills remain on the customer’s account');
    expect(Bill::count())->toBe(1);
});

it('links directly to the monthly correction when that month already has a bill', function () {
    $reading = ($this->reading)('120', 'BILLING', '2026-06-01', '2026-06-01');
    $component = ($this->ui)('125')->assertDontSee('Record the final reading')->assertSee('Reading corrections');
    $component->assertSee(route('admin.readings.corrections', ['search' => '#'.$reading->id]));
});

it('links to a prefilled final reading when the replacement month has no bill', function () {
    $before = ($this->snapshot)();
    $component = ($this->ui)('125')->assertSee('Record the final reading')->assertSee('Reading corrections');
    $expected = route('readings.record', [
        'connection' => $this->connection->id,
        'readingDate' => '2026-06-01',
        'billingPeriod' => '2026-05-01', // read on 1 June, before the reading day: May's bill
        'currentReading' => '125',
    ]);
    $component->assertSee($expected);
    expect(($this->snapshot)())->toBe($before);
});

it('hides raw query errors and leaves the replacement form open', function () {
    $this->mock(MeterService::class, function ($mock) {
        $mock->shouldReceive('replaceMeter')->once()->andThrow(new QueryException(
            'pgsql', 'secret replacement query', [], new Exception('private database detail')
        ));
    });
    $before = ($this->snapshot)();
    ($this->ui)()->call('save')->assertHasErrors('replacement')->assertSet('showForm', true)
        ->assertSee('We could not replace the meter')->assertDontSee('secret replacement query')
        ->assertDontSee('private database detail')->assertSet('successMessage', null)->assertNotDispatched('meter-replaced');
    expect(($this->snapshot)())->toBe($before);
});
