<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingService;
use App\Services\MeterService;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-11 12:00:00'));
});

function createReplacementBillingFixture(array $fixture, string $value, string $period = '2026-05-01', string $date = '2026-05-31'): MeterReading
{
    $tariff = TariffSchedule::first() ?? TariffSchedule::create([
        'name' => 'Replacement test tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '200.00', 'due_days' => 15, 'created_by' => $fixture['user']->id,
    ]);
    if (! $tariff->brackets()->exists()) {
        $tariff->brackets()->create(['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '95.00']);
    }
    $previous = $fixture['installation']->readings()->where('reading_purpose', 'BILLING')
        ->orderByDesc('billing_period')->first()?->reading_value ?? $fixture['installation']->initial_reading;
    $reading = $fixture['installation']->readings()->create([
        'billing_period' => $period, 'reading_date' => $date, 'reading_value' => $value,
        'reading_purpose' => 'BILLING', 'recorded_by' => $fixture['user']->id,
    ]);
    app(BillingService::class)->createBill($reading, (string) $previous);

    return $reading;
}

function createMeterReplacementFixture(): array
{
    $user = User::factory()->create([
        'role' => 'ADMIN',
    ]);

    $customer = Customer::create([
        'customer_number' => 'TEST-CUST-001',
        'name' => 'Meter Replacement Customer',
        'phone' => '0700000000',
        'status' => 'ACTIVE',
    ]);

    $connection = Connection::create([
        'connection_number' => 'TEST-CON-001',
        'customer_id' => $customer->id,
        'zone' => 'Test Zone',
        'address' => 'Test Address',
        'connected_at' => '2026-01-01',
        'status' => 'ACTIVE',
    ]);

    $meter = Meter::create([
        'meter_number' => 'TEST-METER-OLD',
        'status' => 'INSTALLED',
    ]);

    $installation = MeterInstallation::create([
        'connection_id' => $connection->id,
        'meter_id' => $meter->id,
        'installed_at' => '2026-01-01',
        'initial_reading' => '100.0000',
        'created_by' => $user->id,
    ]);

    return [
        'user' => $user,
        'customer' => $customer,
        'connection' => $connection,
        'meter' => $meter,
        'installation' => $installation,
    ];
}

test('admin can replace an active meter', function () {
    $fixture = createMeterReplacementFixture();
    createReplacementBillingFixture($fixture, '150.0000');

    $service = app(MeterService::class);

    $newInstallation = $service->replaceMeter(
        $fixture['connection'],
        $fixture['installation'],
        '150.0000',
        'TEST-METER-NEW',
        '0.0000',
        Carbon::parse('2026-06-01'),
        $fixture['user'],
        'Old meter damaged',
    );

    /*
     * Old installation should now be closed.
     */
    $fixture['installation']->refresh();

    expect($fixture['installation']->removed_at)
        ->not->toBeNull();

    expect(
        $fixture['installation']->removed_at
            ->toDateString()
    )->toBe('2026-06-01');

    expect(
        (float) $fixture['installation']->final_reading
    )->toBe(150.0);

    expect(
        $fixture['installation']->removal_reason
    )->toBe('Old meter damaged');

    /*
     * Old physical meter should be retired.
     */
    $fixture['meter']->refresh();

    expect($fixture['meter']->status)
        ->toBe('RETIRED');

    /*
     * New meter should exist and be installed.
     */
    $newMeter = Meter::findOrFail(
        $newInstallation->meter_id
    );

    expect($newMeter->meter_number)
        ->toBe('TEST-METER-NEW');

    expect($newMeter->status)
        ->toBe('INSTALLED');

    /*
     * New installation must remain attached to
     * exactly the same connection.
     */
    expect($newInstallation->connection_id)
        ->toBe($fixture['connection']->id);

    expect(
        (float) $newInstallation->initial_reading
    )->toBe(0.0);

    expect($newInstallation->removed_at)
        ->toBeNull();

    expect($newInstallation->created_by)
        ->toBe($fixture['user']->id);
});

test('replacement preserves the old installation history', function () {
    $fixture = createMeterReplacementFixture();
    createReplacementBillingFixture($fixture, '160.0000');

    $service = app(MeterService::class);

    $oldInstallationId =
        $fixture['installation']->id;

    $service->replaceMeter(
        $fixture['connection'],
        $fixture['installation'],
        '160.0000',
        'TEST-METER-NEW',
        '0.0000',
        Carbon::parse('2026-06-01'),
        $fixture['user'],
        'Scheduled replacement',
    );

    /*
     * We should now have TWO installation records:
     *
     * old closed installation
     * new active installation
     */
    expect(
        MeterInstallation::where(
            'connection_id',
            $fixture['connection']->id
        )->count()
    )->toBe(2);

    /*
     * The old installation must still exist.
     */
    expect(
        MeterInstallation::find(
            $oldInstallationId
        )
    )->not->toBeNull();

    /*
     * There must still be exactly one active
     * installation for this connection.
     */
    expect(
        MeterInstallation::where(
            'connection_id',
            $fixture['connection']->id
        )
            ->whereNull('removed_at')
            ->count()
    )->toBe(1);
});

test('final reading cannot be lower than initial reading', function () {
    $fixture = createMeterReplacementFixture();

    $service = app(MeterService::class);

    expect(
        fn () => $service->replaceMeter(
            $fixture['connection'],
            $fixture['installation'],
            '90.0000',
            'TEST-METER-NEW',
            '0.0000',
            Carbon::parse('2026-06-01'),
            $fixture['user'],
            'Testing invalid reading',
        )
    )->toThrow(
        RuntimeException::class,
        'The final reading cannot be lower than the meter initial reading.'
    );

    /*
     * Nothing should have changed.
     */
    $fixture['installation']->refresh();
    $fixture['meter']->refresh();

    expect($fixture['installation']->removed_at)
        ->toBeNull();

    expect($fixture['meter']->status)
        ->toBe('INSTALLED');

    expect(
        Meter::where(
            'meter_number',
            'TEST-METER-NEW'
        )->exists()
    )->toBeFalse();
});

test('final reading cannot be lower than latest recorded reading', function () {
    $fixture = createMeterReplacementFixture();

    /*
     * Meter started at 100 and has subsequently
     * reached 175.
     */
    MeterReading::create([
        'meter_installation_id' => $fixture['installation']->id,

        'billing_period' => '2026-05-01',

        'reading_date' => '2026-05-31',

        'reading_value' => '175.0000',

        'recorded_by' => $fixture['user']->id,
    ]);

    $service = app(MeterService::class);

    /*
     * 160 is above the initial reading (100),
     * but below the actual latest reading (175).
     */
    expect(
        fn () => $service->replaceMeter(
            $fixture['connection'],
            $fixture['installation'],
            '160.0000',
            'TEST-METER-NEW',
            '0.0000',
            Carbon::parse('2026-06-01'),
            $fixture['user'],
            'Testing invalid final reading',
        )
    )->toThrow(
        RuntimeException::class,
        'The final reading cannot be lower than the latest recorded meter reading.'
    );
});

test('final reading may equal latest recorded reading', function () {
    $fixture = createMeterReplacementFixture();
    createReplacementBillingFixture($fixture, '175.0000');

    $service = app(MeterService::class);

    $newInstallation = $service->replaceMeter(
        $fixture['connection'],
        $fixture['installation'],
        '175.0000',
        'TEST-METER-NEW',
        '0.0000',
        Carbon::parse('2026-06-01'),
        $fixture['user'],
        'Routine replacement',
    );

    expect($newInstallation->exists)
        ->toBeTrue();
});

test('replacement date cannot be before installation date', function () {
    $fixture = createMeterReplacementFixture();

    $service = app(MeterService::class);

    expect(
        fn () => $service->replaceMeter(
            $fixture['connection'],
            $fixture['installation'],
            '150.0000',
            'TEST-METER-NEW',
            '0.0000',

            /*
             * Installation was 2026-01-01.
             */
            Carbon::parse('2025-12-31'),

            $fixture['user'],
            'Invalid replacement date',
        )
    )->toThrow(
        RuntimeException::class,
        'The replacement date cannot be before the meter installation date.'
    );
});

test('cannot replace an installation belonging to another connection', function () {
    $fixture = createMeterReplacementFixture();

    $otherConnection = Connection::create([
        'connection_number' => 'TEST-CON-OTHER',

        'customer_id' => $fixture['customer']->id,

        'zone' => 'Other Zone',

        'connected_at' => '2026-01-01',

        'status' => 'ACTIVE',
    ]);

    $service = app(MeterService::class);

    expect(
        fn () => $service->replaceMeter(
            $otherConnection,

            /*
             * Deliberately pass installation
             * belonging to TEST-CON-001.
             */
            $fixture['installation'],

            '150.0000',
            'TEST-METER-NEW',
            '0.0000',
            Carbon::parse('2026-06-01'),
            $fixture['user'],
            'Invalid connection test',
        )
    )->toThrow(
        RuntimeException::class,
        'The meter installation does not belong to this connection.'
    );
});
test('meter replacement locks persisted owners rather than a stale or tampered customer id', function (bool $stale) {
    $fixture = createMeterReplacementFixture();
    createReplacementBillingFixture($fixture, '150.0000');
    $otherCustomer = Customer::create(['customer_number' => 'OWNER-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    if ($stale) {
        Connection::whereKey($fixture['connection']->id)->update(['customer_id' => $otherCustomer->id]);
        $expectedCustomerId = $otherCustomer->id;
    } else {
        $fixture['connection']->customer_id = $otherCustomer->id;
        $expectedCustomerId = $fixture['customer']->id;
    }
    $fixture['installation']->connection_id = 999999;
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = [$query->sql, $query->bindings, DB::connection($query->connectionName)->transactionLevel()];
        }
    });
    $newInstallation = app(MeterService::class)->replaceMeter(
        $fixture['connection'], $fixture['installation'], '150', 'TEST-METER-NEW', '0',
        Carbon::parse('2026-06-01'), $fixture['user'], 'Replacement'
    );
    foreach (['customers', 'connections', 'meter_installations'] as $index => $table) {
        expect($locks[$index][0])->toContain('"'.$table.'"');
        expect($locks[$index][1])->toBe([[$expectedCustomerId, $fixture['connection']->id, $fixture['installation']->id][$index]])
            ->and($locks[$index][2])->toBeGreaterThan(0);
    }
    expect($newInstallation->connection_id)->toBe($fixture['connection']->id)
        ->and($fixture['installation']->fresh()->removed_at)->not->toBeNull();
})->with([false, true]);

test('tampering with installation ownership cannot select unrelated replacement locks', function () {
    $fixture = createMeterReplacementFixture();
    $otherCustomer = Customer::create(['customer_number' => 'OWNER-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    $otherConnection = Connection::create(['connection_number' => 'OWNER-CON-OTHER', 'customer_id' => $otherCustomer->id, 'status' => 'ACTIVE']);
    $fixture['installation']->connection_id = $otherConnection->id;
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = $query->sql;
        }
    });
    expect(fn () => app(MeterService::class)->replaceMeter(
        $otherConnection, $fixture['installation'], '150', 'TEST-METER-NEW', '0',
        Carbon::parse('2026-06-01'), $fixture['user'], 'Replacement'
    ))->toThrow(RuntimeException::class, 'The meter installation does not belong to this connection.');
    expect($locks)->toBe([])
        ->and($fixture['installation']->fresh()->removed_at)->toBeNull()
        ->and(Meter::count())->toBe(1)
        ->and(MeterInstallation::count())->toBe(1);
});

test('meter replacement aborts if a locked child no longer belongs to its locked parents', function (string $parent) {
    $fixture = createMeterReplacementFixture();
    $otherCustomer = Customer::create(['customer_number' => 'OWNER-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    $otherConnection = Connection::create(['connection_number' => 'OWNER-CON-OTHER', 'customer_id' => $otherCustomer->id, 'status' => 'ACTIVE']);
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed, $parent, $fixture, $otherCustomer, $otherConnection): void {
        if (! $changed && str_contains($query->sql, '"customers"') && str_contains($query->sql, 'for update')) {
            $changed = true;
            if ($parent === 'customer') {
                Connection::whereKey($fixture['connection']->id)->update(['customer_id' => $otherCustomer->id]);
            } else {
                MeterInstallation::whereKey($fixture['installation']->id)->update(['connection_id' => $otherConnection->id]);
            }
        }
    });
    expect(fn () => app(MeterService::class)->replaceMeter(
        $fixture['connection'], $fixture['installation'], '150', 'TEST-METER-NEW', '0',
        Carbon::parse('2026-06-01'), $fixture['user'], 'Replacement'
    ))->toThrow(RuntimeException::class);
    expect($changed)->toBeTrue()
        ->and($fixture['installation']->fresh()->removed_at)->toBeNull()
        ->and($fixture['meter']->fresh()->status)->toBe('INSTALLED')
        ->and(Meter::count())->toBe(1)
        ->and(MeterInstallation::count())->toBe(1);
})->with(['customer', 'connection']);
