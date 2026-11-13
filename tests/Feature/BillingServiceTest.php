<?php

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingService;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $admin = User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);

    $tariff = TariffSchedule::create([
        'name' => 'Test Belbur Tariff',
        'effective_from' => '2026-01-01',
        'standing_fee' => 200,
        'due_days' => 15,
        'created_by' => $admin->id,
    ]);

    $tariff->brackets()->createMany([
        ['min_consumption' => 0,  'max_consumption' => 3.9999,  'rate_per_m3' => 95],
        ['min_consumption' => 4,  'max_consumption' => 6.9999,  'rate_per_m3' => 125],
        ['min_consumption' => 7,  'max_consumption' => 10.9999, 'rate_per_m3' => 155],
        ['min_consumption' => 11, 'max_consumption' => 15.9999, 'rate_per_m3' => 175],
        ['min_consumption' => 16, 'max_consumption' => 20.9999, 'rate_per_m3' => 195],
        ['min_consumption' => 21, 'max_consumption' => null,    'rate_per_m3' => 225],
    ]);
});

it('calculates a Belbur bill using the whole consumption bracket', function () {
    $result = app(BillingService::class)->calculate(
        Carbon::parse('2026-10-01'),
        '100.0000',
        '108.0000'
    );

    expect($result)
        ->consumption->toBe('8.0000')
        ->rate_per_m3->toBe('155.00')
        ->consumption_charge->toBe('1240.00')
        ->standing_fee->toBe('200.00')
        ->total_charges->toBe('1440.00');
});

it('selects the correct rate for each tariff bracket', function (
    string $consumption,
    string $expectedRate
) {
    $service = app(BillingService::class);

    $result = $service->calculate(
        Carbon::parse('2026-10-01'),
        '100.0000',
        (string) (100 + (float) $consumption)
    );

    expect($result['rate_per_m3'])->toBe($expectedRate);
})->with([
    'first bracket' => ['3.0000', '95.00'],
    'second bracket' => ['5.0000', '125.00'],
    'third bracket' => ['8.0000', '155.00'],
    'fourth bracket' => ['12.0000', '175.00'],
    'fifth bracket' => ['18.0000', '195.00'],
    'sixth bracket' => ['25.0000', '225.00'],
]);

it('rejects a reading lower than the previous reading', function () {
    app(BillingService::class)->calculate(
        Carbon::parse('2026-10-01'),
        '108.0000',
        '100.0000'
    );
})->throws(
    ValidationException::class,
    'Current reading cannot be lower than previous reading.'
);

it('only creates bills for billing readings through the complete Belbur domain', function (string $purpose) {
    $admin = User::where('role', 'ADMIN')->firstOrFail();

    $customer = Customer::create([
        'customer_number' => 'CUST-TEST-001',
        'name' => 'Integration Test Customer',
        'phone' => '0712345678',
        'status' => 'ACTIVE',
    ]);

    $connection = $customer->connections()->create([
        'connection_number' => 'CON-TEST-001',
        'zone' => 'Test Zone',
        'address' => 'Test Address',
        'connected_at' => '2026-01-01',
        'status' => 'ACTIVE',
    ]);

    $meter = Meter::create([
        'meter_number' => 'METER-TEST-001',
        'status' => 'INSTALLED',
    ]);

    $installation = MeterInstallation::create([
        'connection_id' => $connection->id,
        'meter_id' => $meter->id,
        'installed_at' => '2026-01-01',
        'initial_reading' => '100.0000',
        'created_by' => $admin->id,
    ]);

    $reading = MeterReading::create([
        'meter_installation_id' => $installation->id,
        'billing_period' => '2026-10-01',
        'reading_date' => '2026-10-03',
        'reading_value' => '108.0000',
        'recorded_by' => $admin->id,
        'reading_purpose' => $purpose,
    ]);

    // Neither the caller's parent ID nor its purpose may override persisted ownership/state.
    $reading->meter_installation_id = 999999;
    $reading->reading_purpose = $purpose === 'BILLING' ? 'MONITORING' : 'BILLING';
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = [$query->sql, $query->bindings, DB::connection($query->connectionName)->transactionLevel()];
        }
    });

    if ($purpose === 'MONITORING') {
        $originalReading = $reading->fresh()->getAttributes();
        expect(fn () => app(BillingService::class)->createBill($reading, '100.0000'))
            ->toThrow(ValidationException::class, 'Monitoring readings cannot generate bills.');

        expect($reading->fresh()->getAttributes())->toBe($originalReading)
            ->and($reading->bill()->exists())->toBeFalse();
        $this->assertDatabaseCount('bills', 0);
        $this->assertDatabaseCount('meter_readings', 1);

        return;
    }

    $bill = app(BillingService::class)->createBill(
        $reading,
        '100.0000'
    );

    expect($bill)
        ->toBeInstanceOf(Bill::class)
        ->connection_id->toBe($connection->id)
        ->meter_reading_id->toBe($reading->id)
        ->previous_reading->toBe('100.0000')
        ->current_reading->toBe('108.0000')
        ->consumption->toBe('8.0000')
        ->rate_per_m3->toBe('155.00')
        ->consumption_charge->toBe('1240.00')
        ->standing_fee->toBe('200.00')
        ->total_charges->toBe('1440.00')
        ->status->toBe('UNPAID');

    foreach (['customers', 'connections', 'meter_installations', 'meter_readings'] as $index => $table) {
        expect($locks[$index][0])->toContain('"'.$table.'"');
        expect($locks[$index][1])->toBe([[$customer->id, $connection->id, $installation->id, $reading->id][$index]])
            ->and($locks[$index][2])->toBeGreaterThan(0);
    }

    expect($reading->bill->id)->toBe($bill->id);

    $this->assertDatabaseHas('bills', [
        'id' => $bill->id,
        'connection_id' => $connection->id,
        'meter_reading_id' => $reading->id,
        'status' => 'UNPAID',
    ]);
})->with(['BILLING', 'MONITORING']);
it('creates a paid bill for zero consumption and a zero standing fee', function () {
    $admin = User::where('role', 'ADMIN')->firstOrFail();
    TariffSchedule::firstOrFail()->update(['standing_fee' => '0.00']);
    $customer = Customer::create([
        'customer_number' => 'ZERO-BILL-CUST', 'name' => 'Zero bill customer', 'status' => 'ACTIVE',
    ]);
    $connection = $customer->connections()->create([
        'connection_number' => 'ZERO-BILL-CON', 'status' => 'ACTIVE',
    ]);
    $meter = Meter::create(['meter_number' => 'ZERO-BILL-METER', 'status' => 'INSTALLED']);
    $installation = MeterInstallation::create([
        'connection_id' => $connection->id,
        'meter_id' => $meter->id,
        'installed_at' => '2026-01-01',
        'initial_reading' => '100.0000',
        'created_by' => $admin->id,
    ]);
    $reading = MeterReading::create([
        'meter_installation_id' => $installation->id,
        'billing_period' => '2026-10-01',
        'reading_date' => '2026-10-03',
        'reading_value' => '100.0000',
        'reading_purpose' => 'BILLING',
        'recorded_by' => $admin->id,
    ]);

    $bill = app(BillingService::class)->createBill($reading, '100.0000');

    expect($bill->fresh())
        ->consumption->toBe('0.0000')
        ->consumption_charge->toBe('0.00')
        ->standing_fee->toBe('0.00')
        ->total_charges->toBe('0.00')
        ->status->toBe('PAID');
});

it('uses exact readings and rounds a half-cent consumption charge', function () {
    $tariff = TariffSchedule::firstOrFail();
    $tariff->brackets()->update(['rate_per_m3' => '0.05']);
    $result = app(BillingService::class)->calculateForTariff($tariff, '0.10', '0.20', '0.30');
    expect($result['consumption'])->toBe('0.1000')
        ->and($result['consumption_charge'])->toBe('0.01')
        ->and($result['standing_fee'])->toBe('0.30')
        ->and($result['total_charges'])->toBe('0.31');
    expect(app(BillingService::class)->calculateForTariff($tariff, '0.10', '0.30')['consumption'])->toBe('0.2000');
});

it('selects brackets at four-decimal boundaries', function (string $current, string $rate) {
    $result = app(BillingService::class)->calculate(Carbon::parse('2026-10-01'), '100.0000', $current);
    expect($result['rate_per_m3'])->toBe($rate)
        // Due 15 days after the bill is issued (today), not after the 1st of its month.
        ->and($result['due_date'])->toBe(BusinessDate::today()->addDays(15)->toDateString());
})->with([['103.9999', '95.00'], ['104.0000', '125.00'], ['104.0001', '125.00']]);

it('uses the supplied historical tariff and preserves even a zero standing fee', function () {
    $tariff = TariffSchedule::firstOrFail();
    $tariff->update(['effective_to' => '2026-01-31']);
    $newTariff = TariffSchedule::create([
        'name' => 'New tariff', 'effective_from' => '2026-02-01',
        'standing_fee' => '999.00', 'due_days' => 1, 'created_by' => $tariff->created_by,
    ]);
    $newTariff->brackets()->create(['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '999.00']);
    $result = app(BillingService::class)->calculateForTariff($tariff, '0', '1', '0.00');
    expect($result['tariff_schedule_id'])->toBe($tariff->id)
        ->and($result['rate_per_m3'])->toBe('95.00')
        ->and($result['standing_fee'])->toBe('0.00')
        ->and($result['total_charges'])->toBe('95.00');
});

it('rejects readings and calculated charges exceeding database precision', function (string $previous, string $current) {
    expect(fn () => app(BillingService::class)->calculateForTariff(TariffSchedule::firstOrFail(), $previous, $current))
        ->toThrow(ValidationException::class);
})->with([['0', '100000000'], ['0', '99999999.9999'], ['-0.00001', '1'], ['0', '99999999.99995']]);

function persistedBaselineFixture(): MeterReading
{
    $admin = User::where('role', 'ADMIN')->firstOrFail();
    $customer = Customer::create(['customer_number' => 'BASE-CUST', 'name' => 'Baseline customer', 'status' => 'ACTIVE']);
    $connection = $customer->connections()->create(['connection_number' => 'BASE-CON', 'status' => 'ACTIVE']);
    $meter = Meter::create(['meter_number' => 'BASE-METER', 'status' => 'INSTALLED']);
    $installation = MeterInstallation::create([
        'connection_id' => $connection->id, 'meter_id' => $meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100', 'created_by' => $admin->id,
    ]);

    return MeterReading::create([
        'meter_installation_id' => $installation->id, 'billing_period' => '2026-10-01',
        'reading_date' => '2026-10-03', 'reading_value' => '108', 'reading_purpose' => 'BILLING',
        'recorded_by' => $admin->id,
    ]);
}

it('rejects a fabricated initial or prior billing baseline without financial writes', function (bool $hasPrior) {
    $reading = persistedBaselineFixture();
    if ($hasPrior) {
        MeterReading::create([
            'meter_installation_id' => $reading->meter_installation_id, 'billing_period' => '2026-09-01',
            'reading_date' => '2026-09-03', 'reading_value' => '104', 'reading_purpose' => 'BILLING',
            'recorded_by' => $reading->recorded_by,
        ]);
    }
    expect(fn () => app(BillingService::class)->createBill($reading, $hasPrior ? '100' : '99'))
        ->toThrow(ValidationException::class, 'Previous reading does not match the persisted billing baseline.');
    $this->assertDatabaseCount('bills', 0);
    $this->assertDatabaseCount('payment_allocation_operations', 0);
})->with([false, true]);

it('uses the persisted latest billing baseline and ignores monitoring readings', function () {
    $reading = persistedBaselineFixture();
    foreach ([['2026-08-01', '102', 'BILLING'], ['2026-09-01', '104', 'BILLING'], ['2026-09-01', '107', 'MONITORING']] as [$period, $value, $purpose]) {
        MeterReading::create([
            'meter_installation_id' => $reading->meter_installation_id, 'billing_period' => $period,
            'reading_date' => $period, 'reading_value' => $value, 'reading_purpose' => $purpose,
            'recorded_by' => $reading->recorded_by,
        ]);
    }
    $bill = app(BillingService::class)->createBill($reading, '104.00000');
    expect($bill->previous_reading)->toBe('104.0000')->and($bill->consumption)->toBe('4.0000');
});

it('rejects direct bill insertion before any later billing reading even one missing its bill', function () {
    $reading = persistedBaselineFixture();
    MeterReading::create([
        'meter_installation_id' => $reading->meter_installation_id, 'billing_period' => '2026-11-01',
        'reading_date' => '2026-11-03', 'reading_value' => '110', 'reading_purpose' => 'BILLING',
        'recorded_by' => $reading->recorded_by,
    ]);
    expect(fn () => app(BillingService::class)->createBill($reading, '100'))
        ->toThrow(ValidationException::class, 'A later billing reading exists.');
    $this->assertDatabaseCount('bills', 0);
});

it('aborts bill creation if persisted ownership changes during lock discovery', function (string $parent) {
    $admin = User::where('role', 'ADMIN')->firstOrFail();
    $customer = Customer::create(['customer_number' => 'BILL-OWNER', 'name' => 'Bill owner', 'status' => 'ACTIVE']);
    $connection = $customer->connections()->create(['connection_number' => 'BILL-CON', 'status' => 'ACTIVE']);
    $meter = Meter::create(['meter_number' => 'BILL-METER', 'status' => 'INSTALLED']);
    $installation = MeterInstallation::create([
        'connection_id' => $connection->id, 'meter_id' => $meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100', 'created_by' => $admin->id,
    ]);
    $reading = MeterReading::create([
        'meter_installation_id' => $installation->id, 'billing_period' => '2026-10-01',
        'reading_date' => '2026-10-03', 'reading_value' => '108', 'recorded_by' => $admin->id,
        'reading_purpose' => 'BILLING',
    ]);
    $otherCustomer = Customer::create(['customer_number' => 'BILL-OTHER', 'name' => 'Other owner', 'status' => 'ACTIVE']);
    $otherConnection = $otherCustomer->connections()->create(['connection_number' => 'BILL-CON-OTHER', 'status' => 'ACTIVE']);
    $otherMeter = Meter::create(['meter_number' => 'BILL-METER-OTHER', 'status' => 'INSTALLED']);
    $otherInstallation = MeterInstallation::create([
        'connection_id' => $otherConnection->id, 'meter_id' => $otherMeter->id,
        'installed_at' => '2026-01-01', 'removed_at' => '2026-09-01',
        'initial_reading' => '0', 'created_by' => $admin->id,
    ]);
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed, $parent, $connection, $installation, $reading, $otherCustomer, $otherConnection, $otherInstallation): void {
        if (! $changed && str_contains($query->sql, '"customers"') && str_contains($query->sql, 'for update')) {
            $changed = true;
            if ($parent === 'customer') {
                $connection->newQuery()->whereKey($connection->id)->update(['customer_id' => $otherCustomer->id]);
            } elseif ($parent === 'connection') {
                MeterInstallation::whereKey($installation->id)->update(['connection_id' => $otherConnection->id]);
            } else {
                MeterReading::whereKey($reading->id)->update(['meter_installation_id' => $otherInstallation->id]);
            }
        }
    });
    expect(fn () => app(BillingService::class)->createBill($reading, '100'))
        ->toThrow(ValidationException::class, 'Meter reading ownership changed while creating the bill. Please retry.');
    expect($changed)->toBeTrue()->and(Bill::count())->toBe(0)
        ->and($reading->fresh()->meter_installation_id)->toBe($installation->id);
})->with(['customer', 'connection', 'installation']);
