<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-31 12:00:00'));
    $this->admin = User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);

    $tariff = TariffSchedule::create([
        'name' => 'Test Belbur Tariff',
        'effective_from' => '2026-01-01',
        'standing_fee' => 200,
        'due_days' => 15,
        'created_by' => $this->admin->id,
    ]);

    $tariff->brackets()->createMany([
        ['min_consumption' => 0,  'max_consumption' => 3.9999,  'rate_per_m3' => 95],
        ['min_consumption' => 4,  'max_consumption' => 6.9999,  'rate_per_m3' => 125],
        ['min_consumption' => 7,  'max_consumption' => 10.9999, 'rate_per_m3' => 155],
        ['min_consumption' => 11, 'max_consumption' => 15.9999, 'rate_per_m3' => 175],
        ['min_consumption' => 16, 'max_consumption' => 20.9999, 'rate_per_m3' => 195],
        ['min_consumption' => 21, 'max_consumption' => null, 'rate_per_m3' => 225],
    ]);

    $customer = Customer::create([
        'customer_number' => 'CUST-001',
        'name' => 'Test Customer',
        'status' => 'ACTIVE',
    ]);

    $this->connection = Connection::create([
        'connection_number' => 'CON-001',
        'customer_id' => $customer->id,
        'status' => 'ACTIVE',
    ]);

    $meter = Meter::create([
        'meter_number' => 'METER-001',
        'status' => 'INSTALLED',
    ]);

    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id,
        'meter_id' => $meter->id,
        'installed_at' => '2026-01-01',
        'initial_reading' => '100.0000',
        'created_by' => $this->admin->id,
    ]);

    $this->record = function (
        string $period,
        string $date,
        string $value,
        string $purpose = 'BILLING',
        ?int $confirmedId = null,
        ?string $notes = null,
        ?MeterInstallation $installation = null,
    ) {
        return app(ReadingService::class)->record(
            $installation ?? $this->installation,
            Carbon::parse($period),
            Carbon::parse($date),
            $value,
            $this->admin,
            $notes,
            $purpose,
            $confirmedId,
        );
    };

    $this->assertReadingRejected = function (Closure $record, string $field): void {
        $readingCount = MeterReading::count();
        $billCount = Bill::count();

        try {
            $record();
            $this->fail("Expected a validation error for {$field}.");
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey($field);
        }

        expect(MeterReading::count())->toBe($readingCount)
            ->and(Bill::count())->toBe($billCount);
    };

    $this->recordComponent = function (?string $purpose = null) {
        $this->actingAs($this->admin);

        $component = Livewire::test('meter-readings.record-reading')
            ->call('selectConnection', $this->connection->id)
            ->set('billingPeriod', '2026-09-01')
            ->set('readingDate', '2026-09-03')
            ->set('currentReading', '108.0000');

        return $purpose === null ? $component : $component->set('readingPurpose', $purpose);
    };
});

it('uses the installation initial reading for the first bill', function () {
    $bill = app(ReadingService::class)->record(
        $this->installation,
        Carbon::parse('2026-09-01'),
        Carbon::parse('2026-09-03'),
        '108.0000',
        $this->admin
    );

    expect($bill->previous_reading)->toBe('100.0000')
        ->and($bill->current_reading)->toBe('108.0000')
        ->and($bill->consumption)->toBe('8.0000')
        ->and($bill->total_charges)->toBe('1440.00');
});

it('automatically uses the previous month reading for the next bill', function () {
    $service = app(ReadingService::class);

    $septemberBill = $service->record(
        $this->installation,
        Carbon::parse('2026-09-01'),
        Carbon::parse('2026-09-03'),
        '108.0000',
        $this->admin
    );

    $octoberBill = $service->record(
        $this->installation,
        Carbon::parse('2026-10-01'),
        Carbon::parse('2026-10-03'),
        '113.0000',
        $this->admin
    );

    expect($septemberBill->previous_reading)->toBe('100.0000')
        ->and($septemberBill->current_reading)->toBe('108.0000')
        ->and($octoberBill->previous_reading)->toBe('108.0000')
        ->and($octoberBill->current_reading)->toBe('113.0000')
        ->and($octoberBill->consumption)->toBe('5.0000')
        ->and($octoberBill->rate_per_m3)->toBe('125.00')
        ->and($octoberBill->total_charges)->toBe('825.00');
});

it('defaults existing record calls to a billing reading', function () {
    $bill = app(ReadingService::class)->record(
        $this->installation,
        Carbon::parse('2026-09-01'),
        Carbon::parse('2026-09-03'),
        '108.0000',
        $this->admin,
        'Monthly bill',
    );

    expect($bill)->toBeInstanceOf(Bill::class);
    $this->assertDatabaseHas('meter_readings', [
        'id' => $bill->meter_reading_id,
        'reading_purpose' => 'BILLING',
        'notes' => 'Monthly bill',
    ]);
});

it('records multiple monitoring readings in one month without generating bills', function () {
    foreach (['2026-09-03' => '103.0000', '2026-09-10' => '106.0000'] as $date => $value) {
        $result = ($this->record)('2026-09-01', $date, $value, 'MONITORING', notes: 'Spot check');

        expect($result)->toBeNull();
        $this->assertDatabaseHas('meter_readings', [
            'meter_installation_id' => $this->installation->id,
            'billing_period' => '2026-09-01',
            'reading_date' => $date,
            'reading_value' => $value,
            'reading_purpose' => 'MONITORING',
            'recorded_by' => $this->admin->id,
            'notes' => 'Spot check',
        ]);
    }

    expect(MeterReading::count())->toBe(2)
        ->and(Bill::count())->toBe(0);
});

it('uses the installation baseline when all earlier readings are monitoring', function () {
    ($this->record)('2026-08-01', '2026-08-03', '105.0000', 'MONITORING');
    $bill = ($this->record)('2026-09-01', '2026-09-03', '108.0000');

    expect($bill->previous_reading)->toBe('100.0000')
        ->and($bill->consumption)->toBe('8.0000');
});

it('uses the previous billing reading rather than later monitoring readings for the next bill', function () {
    ($this->record)('2026-08-01', '2026-08-03', '108.0000');
    ($this->record)('2026-09-01', '2026-09-03', '110.0000', 'MONITORING');
    ($this->record)('2026-09-01', '2026-09-10', '112.0000', 'MONITORING');
    $bill = ($this->record)('2026-10-01', '2026-10-03', '113.0000');

    expect($bill->previous_reading)->toBe('108.0000')
        ->and($bill->consumption)->toBe('5.0000')
        ->and(Bill::count())->toBe(2);
});

it('rejects duplicate billing for the connection and month without persisting another reading', function () {
    ($this->record)('2026-09-01', '2026-09-03', '108.0000');

    ($this->assertReadingRejected)(
        fn () => ($this->record)('2026-09-01', '2026-09-10', '110.0000'),
        'billingPeriod',
    );
});

it('rejects duplicate billing even after the connection receives a replacement meter', function () {
    ($this->record)('2026-09-01', '2026-09-03', '108.0000');
    $this->installation->update(['removed_at' => '2026-09-04']);
    $meter = Meter::create(['meter_number' => 'METER-002', 'status' => 'INSTALLED']);
    $replacement = MeterInstallation::create([
        'connection_id' => $this->connection->id,
        'meter_id' => $meter->id,
        'installed_at' => '2026-09-04',
        'initial_reading' => '0.0000',
        'created_by' => $this->admin->id,
    ]);

    ($this->assertReadingRejected)(
        fn () => ($this->record)('2026-09-01', '2026-09-10', '2.0000', installation: $replacement),
        'billingPeriod',
    );
});

it('allows monitoring after a bill already exists for the same month', function () {
    ($this->record)('2026-09-01', '2026-09-03', '108.0000');
    $result = ($this->record)('2026-09-01', '2026-09-10', '110.0000', 'MONITORING');

    expect($result)->toBeNull()
        ->and(MeterReading::count())->toBe(2)
        ->and(Bill::count())->toBe(1);
});

it('requires confirmation for the selected reading date and accepts a retry with its latest id', function (string $purpose) {
    ($this->record)('2026-09-01', '2026-09-03', '103.0000', 'MONITORING');
    $sameDayId = MeterReading::latest('id')->firstOrFail()->id;

    ($this->assertReadingRejected)(
        fn () => ($this->record)('2026-09-01', '2026-09-03', '108.0000', $purpose),
        'sameDayConfirmation',
    );

    $result = ($this->record)('2026-09-01', '2026-09-03', '108.0000', $purpose, $sameDayId);

    expect(MeterReading::count())->toBe(2)
        ->and(Bill::count())->toBe($purpose === 'BILLING' ? 1 : 0);
    if ($purpose === 'BILLING') {
        expect($result)->toBeInstanceOf(Bill::class)
            ->and($result->previous_reading)->toBe('100.0000');
    } else {
        expect($result)->toBeNull();
    }
})->with(['BILLING', 'MONITORING']);

it('rejects a stale same-day confirmation and accepts only the new latest reading id', function () {
    ($this->record)('2026-09-01', '2026-09-03', '103.0000', 'MONITORING');
    $oldId = MeterReading::latest('id')->firstOrFail()->id;
    ($this->record)('2026-09-01', '2026-09-03', '105.0000', 'MONITORING', $oldId);
    $latestId = MeterReading::latest('id')->firstOrFail()->id;

    ($this->assertReadingRejected)(
        fn () => ($this->record)('2026-09-01', '2026-09-03', '108.0000', 'BILLING', $oldId),
        'sameDayConfirmation',
    );

    $bill = ($this->record)('2026-09-01', '2026-09-03', '108.0000', 'BILLING', $latestId);
    expect($bill)->toBeInstanceOf(Bill::class)
        ->and(MeterReading::count())->toBe(3)
        ->and(Bill::count())->toBe(1);
});

it('checks the selected date rather than the most recent reading date', function () {
    ($this->record)('2026-09-01', '2026-09-03', '103.0000', 'MONITORING');
    $selectedDateId = MeterReading::latest('id')->firstOrFail()->id;
    ($this->record)('2026-09-01', '2026-09-10', '106.0000', 'MONITORING');

    ($this->assertReadingRejected)(
        fn () => ($this->record)('2026-09-01', '2026-09-03', '108.0000'),
        'sameDayConfirmation',
    );

    $bill = ($this->record)('2026-09-01', '2026-09-03', '108.0000', 'BILLING', $selectedDateId);
    expect($bill)->toBeInstanceOf(Bill::class)
        ->and(MeterReading::count())->toBe(3)
        ->and(Bill::count())->toBe(1);
});

it('rejects a confirmation id belonging to a different reading date', function () {
    ($this->record)('2026-09-01', '2026-09-02', '102.0000', 'MONITORING');
    $wrongDateId = MeterReading::latest('id')->firstOrFail()->id;
    ($this->record)('2026-09-01', '2026-09-03', '103.0000', 'MONITORING');

    ($this->assertReadingRejected)(
        fn () => ($this->record)('2026-09-01', '2026-09-03', '108.0000', 'BILLING', $wrongDateId),
        'sameDayConfirmation',
    );
});

it('locks the customer then connection and installation before inserting a reading', function (string $purpose) {
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [strtolower($query->sql), DB::connection($query->connectionName)->transactionLevel()];
    });

    ($this->record)('2026-09-01', '2026-09-03', '108.0000', $purpose);

    $insertIndex = collect($queries)->search(fn (array $query) => str_contains($query[0], 'insert into "meter_readings"'));
    expect($insertIndex)->not->toBeFalse();

    $previousLockIndex = -1;
    foreach (['customers', 'connections', 'meter_installations'] as $table) {
        $lockIndex = collect($queries)->search(fn (array $query) => str_contains($query[0], 'from "'.$table.'"') && str_contains($query[0], 'for update')
        );
        expect($lockIndex)->not->toBeFalse();
        expect($lockIndex)->toBeLessThan($insertIndex)
            ->toBeGreaterThan($previousLockIndex)
            ->and($queries[$lockIndex][1])->toBeGreaterThan(0);
        $previousLockIndex = $lockIndex;
    }
})->with(['BILLING', 'MONITORING']);

it('records monitoring through the admin component without a bill', function () {
    ($this->recordComponent)('MONITORING')
        ->call('recordReading')
        ->assertHasNoErrors()
        ->assertSet('currentReading', '');

    $this->assertDatabaseHas('meter_readings', [
        'meter_installation_id' => $this->installation->id,
        'reading_value' => '108.0000',
        'reading_purpose' => 'MONITORING',
    ]);
    expect(Bill::count())->toBe(0);
});

it('records billing through the admin component using the default purpose', function () {
    $this->actingAs($this->admin);
    Livewire::test('meter-readings.record-reading')
        ->assertSet('readingPurpose', 'BILLING')
        ->call('selectConnection', $this->connection->id)
        ->set('billingPeriod', '2026-09-01')
        ->set('readingDate', '2026-09-03')
        ->set('currentReading', '108.0000')
        ->call('recordReading')
        ->assertHasNoErrors();

    expect(MeterReading::count())->toBe(1)
        ->and(Bill::count())->toBe(1);
});

it('stages same-day confirmation and saves only when the admin confirms', function () {
    ($this->record)('2026-09-01', '2026-09-03', '103.0000', 'MONITORING');
    $component = ($this->recordComponent)()
        ->call('recordReading');

    expect($component->get('pendingConfirmation'))->toBeArray()->not->toBeEmpty();
    expect(MeterReading::count())->toBe(1)
        ->and(Bill::count())->toBe(0);

    $component->call('confirmReading')->assertHasNoErrors();
    expect($component->get('pendingConfirmation'))->toBeEmpty();
    expect(MeterReading::count())->toBe(2)
        ->and(Bill::count())->toBe(1);
});

it('cancels a pending confirmation without saving a reading or bill', function () {
    ($this->record)('2026-09-01', '2026-09-03', '103.0000', 'MONITORING');
    $component = ($this->recordComponent)()->call('recordReading');
    expect($component->get('pendingConfirmation'))->not->toBeEmpty();

    $component->call('cancelConfirmation')->assertHasNoErrors();
    expect($component->get('pendingConfirmation'))->toBeEmpty();
    expect(MeterReading::count())->toBe(1)
        ->and(Bill::count())->toBe(0);

    $component->call('confirmReading');
    expect(MeterReading::count())->toBe(1)
        ->and(Bill::count())->toBe(0);
});

it('does not save on stale component confirmation and allows a fresh confirmation retry', function () {
    ($this->record)('2026-09-01', '2026-09-03', '103.0000', 'MONITORING');
    $oldId = MeterReading::latest('id')->firstOrFail()->id;
    $component = ($this->recordComponent)()->call('recordReading');
    expect($component->get('pendingConfirmation'))->not->toBeEmpty();

    ($this->record)('2026-09-01', '2026-09-03', '105.0000', 'MONITORING', $oldId);
    $component->call('confirmReading');
    expect(MeterReading::count())->toBe(2)
        ->and(Bill::count())->toBe(0);

    $component->call('recordReading');
    expect($component->get('pendingConfirmation'))->not->toBeEmpty();
    $component->call('confirmReading')->assertHasNoErrors();
    expect(MeterReading::count())->toBe(3)
        ->and(Bill::count())->toBe(1);
});

it('requires a fresh review when a form field changes after confirmation is staged', function (string $field, string $value) {
    ($this->record)('2026-09-01', '2026-09-03', '103.0000', 'MONITORING');
    ($this->record)('2026-09-01', '2026-09-04', '104.0000', 'MONITORING');
    $installation = $this->installation;

    if ($field === 'selectedConnectionId') {
        $connection = Connection::create([
            'connection_number' => 'CON-REVIEW-002',
            'customer_id' => $this->connection->customer_id,
            'status' => 'ACTIVE',
        ]);
        $meter = Meter::create(['meter_number' => 'METER-REVIEW-002', 'status' => 'INSTALLED']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id,
            'meter_id' => $meter->id,
            'installed_at' => '2026-01-01',
            'initial_reading' => '100.0000',
            'created_by' => $this->admin->id,
        ]);
        ($this->record)('2026-09-01', '2026-09-03', '103.0000', 'MONITORING', installation: $installation);
        $value = $connection->id;
    }

    $component = ($this->recordComponent)()->call('recordReading');
    expect($component->get('pendingConfirmation'))->not->toBeEmpty();
    $readingCount = MeterReading::count();

    $component->set($field, $value)
        ->call('confirmReading')
        ->assertHasErrors(['currentReading'])
        ->assertSee('The form has changed')
        ->assertSet('pendingConfirmation', [])
        ->assertSet('successMessage', null);
    expect(MeterReading::count())->toBe($readingCount)
        ->and(Bill::count())->toBe(0);

    if ($field === 'selectedConnectionId') {
        $component->call('selectConnection', (int) $value)->set('currentReading', '108.0000');
    }
    $component->call('recordReading')->assertHasNoErrors();
    expect($component->get('pendingConfirmation'))->not->toBeEmpty();
    expect(MeterReading::count())->toBe($readingCount);

    $component->call('confirmReading')
        ->assertHasNoErrors()
        ->assertSet('pendingConfirmation', []);
    $reading = MeterReading::latest('id')->firstOrFail();
    expect(MeterReading::count())->toBe($readingCount + 1)
        ->and($reading->meter_installation_id)->toBe($installation->id)
        ->and($reading->reading_date->toDateString())->toBe($field === 'readingDate' ? $value : '2026-09-03')
        ->and($reading->reading_value)->toBe($field === 'currentReading' ? $value : '108.0000')
        ->and($reading->reading_purpose)->toBe($field === 'readingPurpose' ? $value : 'BILLING')
        ->and($reading->billing_period->toDateString())->toBe($field === 'billingPeriod' ? $value : '2026-09-01')
        ->and(Bill::count())->toBe($field === 'readingPurpose' ? 0 : 1);
})->with([
    'reading date' => ['readingDate', '2026-09-04'],
    'reading value' => ['currentReading', '109.0000'],
    'purpose' => ['readingPurpose', 'MONITORING'],
    'connection' => ['selectedConnectionId', 'another connection'],
    // A late reading for August (read on 3 September); a reading cannot be dated before its billing month.
    'billing month' => ['billingPeriod', '2026-08-01'],
]);

it('allows multiple monitoring rows and one billing row per installation month at database level', function () {
    $attributes = [
        'meter_installation_id' => $this->installation->id,
        'billing_period' => '2026-09-01',
        'reading_date' => '2026-09-03',
        'reading_value' => '108.0000',
        'recorded_by' => $this->admin->id,
    ];

    foreach (['MONITORING', 'MONITORING', 'BILLING', 'MONITORING'] as $purpose) {
        DB::table('meter_readings')->insert($attributes + ['reading_purpose' => $purpose]);
    }

    expect(MeterReading::where('reading_purpose', 'MONITORING')->count())->toBe(3)
        ->and(MeterReading::where('reading_purpose', 'BILLING')->count())->toBe(1)
        ->and(Bill::count())->toBe(0);
});

it('rejects a duplicate billing row through the database partial unique index', function () {
    $attributes = [
        'meter_installation_id' => $this->installation->id,
        'billing_period' => '2026-09-01',
        'reading_date' => '2026-09-03',
        'reading_value' => '108.0000',
        'recorded_by' => $this->admin->id,
        'reading_purpose' => 'BILLING',
    ];
    DB::table('meter_readings')->insert($attributes);

    try {
        // Roll back the failed insert to a savepoint so PostgreSQL can still be queried.
        DB::transaction(fn () => DB::table('meter_readings')->insert(array_replace($attributes, [
            'reading_date' => '2026-09-10',
            'reading_value' => '110.0000',
        ])));
        $this->fail('Expected the database to reject duplicate BILLING readings.');
    } catch (QueryException $exception) {
        expect($exception->errorInfo[0])->toBe('23505')
            ->and($exception->getMessage())->toContain('meter_readings_installation_billing_unique');
    }

    expect(MeterReading::count())->toBe(1)
        ->and(MeterReading::firstOrFail()->reading_value)->toBe('108.0000')
        ->and(Bill::count())->toBe(0);
});

it('locks the pending confirmation array against client tampering', function () {
    $component = ($this->recordComponent)();
    $property = new ReflectionProperty($component->instance(), 'pendingConfirmation');
    expect($property->getType()?->getName())->toBe('array')
        ->and($property->getAttributes(Locked::class))->not->toBeEmpty();

    expect(fn () => $component->set('pendingConfirmation', ['confirmedSameDayReadingId' => 999]))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    expect(MeterReading::count())->toBe(0)
        ->and(Bill::count())->toBe(0);
});

it('shows duplicate billing as a component validation error without SQL disclosure', function () {
    ($this->record)('2026-09-01', '2026-09-02', '103.0000');
    ($this->recordComponent)()
        ->call('recordReading')
        ->assertHasErrors(['billingPeriod'])
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('insert into');

    expect(MeterReading::count())->toBe(1)
        ->and(Bill::count())->toBe(1);
});

it('does not disclose unexpected service failures in the record component', function (string $failure) {
    $secret = 'private-database-detail-7b8c';
    $exception = $failure === 'query'
        ? new QueryException('pgsql', 'insert into meter_readings (notes) values (?)', [$secret], new RuntimeException('SQLSTATE[23505] '.$secret))
        : new RuntimeException('Unexpected internal failure: '.$secret);

    $this->mock(ReadingService::class, function ($mock) use ($exception): void {
        $mock->shouldReceive('record')->once()->andThrow($exception);
    });

    $component = ($this->recordComponent)()
        ->call('recordReading')
        ->assertHasErrors()
        ->assertSet('successMessage', null)
        ->assertDontSee($secret)
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('insert into meter_readings')
        ->assertDontSee('Unexpected internal failure');

    $errors = json_encode($component->instance()->getErrorBag()->toArray());
    expect($errors)->not->toContain($secret)
        ->not->toContain('SQLSTATE')
        ->not->toContain('insert into meter_readings')
        ->not->toContain('Unexpected internal failure');
    expect(MeterReading::count())->toBe(0)
        ->and(Bill::count())->toBe(0);
})->with(['query', 'runtime']);

it('records four-decimal consumption without losing the final digit', function () {
    $bill = ($this->record)('2026-09-01', '2026-09-03', '100.0001');
    expect($bill->current_reading)->toBe('100.0001')
        ->and($bill->consumption)->toBe('0.0001')
        ->and($bill->consumption_charge)->toBe('0.01');
});

it('rejects malformed negative and overflowing readings before persisting', function (string $value) {
    ($this->assertReadingRejected)(fn () => ($this->record)('2026-09-01', '2026-09-03', $value), 'currentReading');
})->with(['1e3', 'NaN', '-0.00001', '100000000', '99999999.99995']);

it('refreshes a stale installation before recording', function () {
    MeterInstallation::whereKey($this->installation->id)->update(['removed_at' => '2026-08-01']);
    ($this->assertReadingRejected)(fn () => ($this->record)('2026-09-01', '2026-09-03', '108'), 'currentReading');
});

it('discovers reading ownership from the stored installation rather than caller parents', function (bool $stale, string $purpose) {
    $otherCustomer = Customer::create(['customer_number' => 'OWNER-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    $otherConnection = Connection::create(['connection_number' => 'OWNER-CON-OTHER', 'customer_id' => $otherCustomer->id, 'status' => 'ACTIVE']);
    if ($stale) {
        MeterInstallation::whereKey($this->installation->id)->update(['connection_id' => $otherConnection->id]);
        $expectedConnection = $otherConnection;
    } else {
        $this->installation->connection_id = $otherConnection->id;
        $expectedConnection = $this->connection;
    }
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = [$query->sql, $query->bindings, DB::connection($query->connectionName)->transactionLevel()];
        }
    });
    $bill = ($this->record)('2026-09-01', '2026-09-03', '108', $purpose);
    foreach (['customers', 'connections', 'meter_installations'] as $index => $table) {
        expect($locks[$index][0])->toContain('"'.$table.'"');
        expect($locks[$index][1])->toBe([[$expectedConnection->customer_id, $expectedConnection->id, $this->installation->id][$index]])
            ->and($locks[$index][2])->toBeGreaterThan(0);
    }
    expect(MeterReading::sole()->meter_installation_id)->toBe($this->installation->id)
        ->and($this->installation->fresh()->connection_id)->toBe($expectedConnection->id);
    if ($purpose === 'BILLING') {
        expect($bill->connection_id)->toBe($expectedConnection->id);
    } else {
        expect($bill)->toBeNull()->and(Bill::count())->toBe(0);
    }
})->with([false, true])->with(['BILLING', 'MONITORING']);

it('aborts reading writes when persisted ownership changes during lock discovery', function (string $parent) {
    $otherCustomer = Customer::create(['customer_number' => 'OWNER-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    $otherConnection = Connection::create(['connection_number' => 'OWNER-CON-OTHER', 'customer_id' => $otherCustomer->id, 'status' => 'ACTIVE']);
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed, $parent, $otherCustomer, $otherConnection): void {
        if (! $changed && str_contains($query->sql, '"customers"') && str_contains($query->sql, 'for update')) {
            $changed = true;
            if ($parent === 'customer') {
                Connection::whereKey($this->connection->id)->update(['customer_id' => $otherCustomer->id]);
            } else {
                MeterInstallation::whereKey($this->installation->id)->update(['connection_id' => $otherConnection->id]);
            }
        }
    });
    ($this->assertReadingRejected)(fn () => ($this->record)('2026-09-01', '2026-09-03', '108'), 'currentReading');
    expect($changed)->toBeTrue();
})->with(['customer', 'connection']);

it('denies ordinary readings on every non-active connection for both recording roles', function (string $status, string $role, string $purpose) {
    $this->connection->update(['status' => $status]);
    $this->admin->update(['role' => $role]);
    ($this->assertReadingRejected)(
        fn () => ($this->record)('2026-09-01', '2026-09-03', '108', $purpose),
        'readingPurpose',
    );
})->with(['DISCONNECTED', 'PENDING', 'CLOSED'])->with(['ADMIN', 'METER_AGENT'])->with(['BILLING', 'MONITORING']);

it('allows only explicit administrator operational monitoring with a reason', function (string $context) {
    $this->connection->update(['status' => 'DISCONNECTED']);
    $result = app(ReadingService::class)->record(
        $this->installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-03'),
        '108', $this->admin, notes: 'Verify final register', readingPurpose: 'MONITORING',
        operationalContext: $context,
    );
    expect($result)->toBeNull()->and(Bill::count())->toBe(0)
        ->and(MeterReading::sole()->operational_context)->toBe($context);
})->with(['FINAL', 'VERIFICATION', 'INVESTIGATION']);

it('rejects invalid operational context purpose role and reason combinations', function (string $role, string $purpose, string $context, string $notes) {
    $this->admin->update(['role' => $role]);
    ($this->assertReadingRejected)(fn () => app(ReadingService::class)->record(
        $this->installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-03'),
        '108', $this->admin, notes: $notes, readingPurpose: $purpose, operationalContext: $context,
    ), 'operationalContext');
})->with([
    ['METER_AGENT', 'MONITORING', 'FINAL', 'Reason'],
    ['ADMIN', 'MONITORING', 'FINAL', '   '],
    ['ADMIN', 'BILLING', 'FINAL', 'Reason'],
    ['ADMIN', 'MONITORING', 'UNKNOWN', 'Reason'],
]);

it('rejects future actual dates and supplied future periods even for monitoring', function (string $purpose) {
    ($this->assertReadingRejected)(fn () => ($this->record)('2026-10-01', '2026-11-01', '108', $purpose), 'readingDate');
    ($this->assertReadingRejected)(fn () => ($this->record)('2026-11-01', '2026-10-31', '108', $purpose), 'billingPeriod');
})->with(['BILLING', 'MONITORING']);

it('accepts a legitimate late entry across a month boundary', function () {
    $bill = ($this->record)('2026-09-01', '2026-10-02', '108');
    expect($bill->billing_period->toDateString())->toBe('2026-09-01');
});

it('checks fresh recorder eligibility rather than a stale caller', function () {
    User::whereKey($this->admin->id)->update(['active' => false]);
    $readings = MeterReading::count();
    expect(fn () => ($this->record)('2026-09-01', '2026-09-03', '108'))->toThrow(AuthorizationException::class)
        ->and(MeterReading::count())->toBe($readings)
        ->and(Bill::count())->toBe(0);
});

it('rejects an operational reading when its previously authorised administrator becomes a meter agent', function () {
    User::whereKey($this->admin->id)->update(['role' => 'METER_AGENT']);
    ($this->assertReadingRejected)(fn () => app(ReadingService::class)->record(
        $this->installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-03'),
        '108', $this->admin, notes: 'Final verification', readingPurpose: 'MONITORING', operationalContext: 'FINAL',
    ), 'operationalContext');
});

it('never transfers a selected register value to a replacement meter including staged confirmation', function (bool $confirm) {
    if ($confirm) {
        ($this->record)('2026-09-01', '2026-09-03', '103', 'MONITORING');
    }
    $component = ($this->recordComponent)();
    if ($confirm) {
        $component->call('recordReading');
    }
    $this->installation->update(['removed_at' => '2026-09-03']);
    $meter = Meter::create(['meter_number' => 'RACE-REPLACEMENT', 'status' => 'INSTALLED']);
    $replacement = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $meter->id,
        'installed_at' => '2026-09-03', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    $component->call($confirm ? 'confirmReading' : 'recordReading')
        ->assertHasErrors(['currentReading'])
        ->assertSet('selectedInstallationId', $this->installation->id)
        ->assertSet('currentReading', '108.0000')
        ->assertSee('METER-001')
        ->assertDontSee('RACE-REPLACEMENT');
    expect($replacement->readings()->count())->toBe(0)
        ->and(MeterReading::count())->toBe($confirm ? 1 : 0)
        ->and(Bill::count())->toBe(0)
        ->and(DB::table('payment_allocations')->count())->toBe(0);
})->with([false, true]);

it('locks selected installation identity against tampering', function () {
    $component = ($this->recordComponent)();
    expect(fn () => $component->set('selectedInstallationId', 999))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    expect(MeterReading::count())->toBe(0)->and(Bill::count())->toBe(0);
});

it('binds query prefill to the selected installation and clears identity and input on deselection', function () {
    $this->actingAs($this->admin);
    Livewire::withQueryParams([
        'connection' => (string) $this->connection->id,
        'currentReading' => '108.0000',
    ])->test('meter-readings.record-reading')
        ->assertSet('selectedInstallationId', $this->installation->id)
        ->assertSet('currentReading', '108.0000')
        ->call('clearSelection')
        ->assertSet('selectedInstallationId', null)
        ->assertSet('selectedConnectionId', null)
        ->assertSet('currentReading', '');
});

it('rejects a selected connection id tampered independently of its bound installation', function () {
    $other = Connection::create([
        'connection_number' => 'TAMPER-CON', 'customer_id' => $this->connection->customer_id, 'status' => 'ACTIVE',
    ]);
    ($this->recordComponent)()->set('selectedConnectionId', $other->id)
        ->call('recordReading')->assertHasErrors(['currentReading']);
    expect(MeterReading::count())->toBe(0)->and(Bill::count())->toBe(0);
});
