<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingService;
use App\Services\MeterReadingCorrectionService;
use App\Services\TariffService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function tariffPolicyBrackets(string $rate = '95.00'): array
{
    return [
        ['min_consumption' => '0.0000', 'max_consumption' => '3.9999', 'rate_per_m3' => $rate],
        ['min_consumption' => '4.0000', 'max_consumption' => '6.9999', 'rate_per_m3' => '125.00'],
        ['min_consumption' => '7.0000', 'max_consumption' => '10.9999', 'rate_per_m3' => '155.00'],
        ['min_consumption' => '11.0000', 'max_consumption' => '15.9999', 'rate_per_m3' => '175.00'],
        ['min_consumption' => '16.0000', 'max_consumption' => '20.9999', 'rate_per_m3' => '195.00'],
        ['min_consumption' => '21.0000', 'max_consumption' => null, 'rate_per_m3' => '225.00'],
    ];
}

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->service = app(TariffService::class);
    $this->old = $this->service->create(
        'Original', CarbonImmutable::parse('2026-01-01'), null,
        '200.00', 15, tariffPolicyBrackets(), $this->admin,
    );
    $this->supersede = fn (string $from = '2026-11-01', ?array $brackets = null) => $this->service->supersede(
        $this->old, 'Successor', CarbonImmutable::parse($from), null,
        '300.00', 20, $brackets ?? tariffPolicyBrackets('100.00'), $this->admin,
    );
    $this->issue = function () {
        $customer = Customer::create(['customer_number' => 'TP-C', 'name' => 'Tariff policy', 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => 'TP-CON', 'customer_id' => $customer->id, 'zone' => 'Test', 'status' => 'ACTIVE']);
        $meter = Meter::create(['meter_number' => 'TP-M', 'status' => 'INSTALLED']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => $meter->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
        ]);
        $reading = MeterReading::create([
            'meter_installation_id' => $installation->id, 'billing_period' => '2026-10-01',
            'reading_date' => '2026-10-04', 'reading_value' => '102.0000', 'reading_purpose' => 'BILLING',
            'recorded_by' => $this->admin->id,
        ]);

        return app(BillingService::class)->createBill($reading, '100.0000');
    };
});

it('rejects non-month-start creation in the service', function (string $from) {
    expect(fn () => $this->service->create(
        'Invalid start', CarbonImmutable::parse($from), null, '0.00', 0, tariffPolicyBrackets(), $this->admin,
    ))->toThrow(ValidationException::class, 'first day');
    $this->assertDatabaseCount('tariff_schedules', 1);
})->with(['2027-01-02', '2027-01-31', '2028-02-29']);

it('atomically supersedes without modifying original prices and rejects a stale second submission', function () {
    $original = $this->old->brackets->toArray();
    $next = ($this->supersede)();

    expect($this->old->fresh()->effective_to->toDateString())->toBe('2026-10-31')
        ->and($this->old->fresh()->standing_fee)->toBe('200.00')
        ->and($this->old->fresh()->brackets->toArray())->toBe($original)
        ->and($next->effective_from->toDateString())->toBe('2026-11-01')
        ->and($next->effective_to)->toBeNull();
    expect(fn () => ($this->supersede)('2026-12-01'))->toThrow(ValidationException::class, 'no longer ongoing');
    expect($this->old->fresh()->effective_to->toDateString())->toBe('2026-10-31');
    $this->assertDatabaseCount('tariff_schedules', 2);
});

it('preserves issued bills and uses original tariff for corrections across the successor boundary', function () {
    $bill = ($this->issue)();
    $before = $bill->getAttributes();
    $next = ($this->supersede)();
    expect($bill->fresh()->getAttributes())->toBe($before);
    $billing = app(BillingService::class);
    $oldPrice = $billing->calculate(CarbonImmutable::parse('2026-10-01'), '100', '104');
    $newPrice = $billing->calculate(CarbonImmutable::parse('2026-11-01'), '100', '102');
    expect($oldPrice['tariff_schedule_id'])->toBe($this->old->id)
        ->and($oldPrice['consumption_charge'])->toBe('500.00') // Whole 4 m³ at 125, not progressive.
        ->and($newPrice['tariff_schedule_id'])->toBe($next->id)
        ->and($newPrice['total_charges'])->toBe('500.00');

    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '103.0000', $this->admin, 'Correct original reading');
    expect($bill->fresh()->tariff_schedule_id)->toBe($this->old->id)
        ->and($bill->fresh()->rate_per_m3)->toBe('95.00')
        ->and($bill->fresh()->standing_fee)->toBe('200.00')
        ->and($bill->fresh()->total_charges)->toBe('485.00');
});

it('rejects boundaries invalidating an issued original tariff month regardless of status', function (string $from, string $status) {
    $bill = ($this->issue)();
    $bill->update(['status' => $status]);
    $before = $bill->fresh()->getAttributes();
    expect(fn () => ($this->supersede)($from))->toThrow(ValidationException::class, 'already issued');
    expect($this->old->fresh()->effective_to)->toBeNull()
        ->and($bill->fresh()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('tariff_schedules', 1);
})->with([
    ['2026-10-01', 'UNPAID'], ['2026-09-01', 'PAID'], ['2026-10-01', 'VOID'],
]);

it('rolls back the original end date for invalid successor inputs', function (string $from, array $brackets) {
    expect(fn () => ($this->supersede)($from, $brackets))->toThrow(ValidationException::class);
    expect($this->old->fresh()->effective_to)->toBeNull();
    $this->assertDatabaseCount('tariff_schedules', 1);
    $this->assertDatabaseCount('tariff_brackets', 6);
})->with([
    'mid-month' => ['2026-11-02', tariffPolicyBrackets()],
    'same start' => ['2026-01-01', tariffPolicyBrackets()],
    'empty brackets' => ['2026-11-01', []],
    'gap' => ['2026-11-01', [['min_consumption' => '1', 'max_consumption' => null, 'rate_per_m3' => '10']]],
]);

it('rolls back the old end date when a competing insert defeats the successor precheck', function () {
    // Inject a competing write after create's precheck to exercise constraint-error translation.
    $event = 'eloquent.creating: '.TariffSchedule::class;
    Event::listen($event, function (TariffSchedule $schedule) {
        DB::table('tariff_schedules')->insert([
            'name' => 'Competing', 'effective_from' => $schedule->effective_from->toDateString(),
            'effective_to' => null, 'standing_fee' => '0.00', 'due_days' => 0, 'created_by' => $this->admin->id,
        ]);
    });
    try {
        expect(fn () => ($this->supersede)())->toThrow(ValidationException::class, 'overlaps');
    } finally {
        Event::forget($event);
    }
    expect($this->old->fresh()->effective_to)->toBeNull();
    $this->assertDatabaseCount('tariff_schedules', 1);
    $this->assertDatabaseCount('tariff_brackets', 6);
});

it('authorizes superseding against the persisted active admin identity', function (string $role, bool $active) {
    $this->admin->update(['role' => $role, 'active' => $active]);
    expect(fn () => ($this->supersede)())->toThrow(AuthorizationException::class);
    expect($this->old->fresh()->effective_to)->toBeNull();
    $this->assertDatabaseCount('tariff_schedules', 1);
})->with([['METER_AGENT', true], ['ADMIN', false]]);

it('authorizes ordinary tariff creation against the persisted active admin identity', function (string $role, bool $active) {
    $this->admin->update(['role' => $role, 'active' => $active]);

    expect(fn () => app(TariffService::class)->create(
        'Unauthorised schedule', CarbonImmutable::parse('2028-01-01'), null, '0.00', 15,
        [['min_consumption' => '0.0000', 'max_consumption' => null, 'rate_per_m3' => '95.00']],
        $this->admin,
    ))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('tariff_schedules', 1);
})->with([['METER_AGENT', true], ['ADMIN', false]]);

it('does not silently normalize a legacy mid-month predecessor', function () {
    $this->old->update(['effective_from' => '2026-01-15']);
    ($this->supersede)();
    expect($this->old->fresh()->effective_from->toDateString())->toBe('2026-01-15');
});

it('offers explicit superseding and keeps independent creation available in the admin form', function () {
    Livewire::actingAs($this->admin)->test('admin.billing.tariffs')
        ->assertSee('Create an independent schedule')
        ->assertSee('Supersede Original')
        ->set('supersedeId', (string) $this->old->id)
        // Starts from the tariff it replaces, not from the usual figures.
        ->assertSet('standingFee', (string) $this->old->fresh()->standing_fee)->assertSet('dueDays', (int) $this->old->due_days)
        ->assertSet('brackets.0.rate_per_m3', (string) $this->old->brackets()->orderBy('min_consumption')->first()->rate_per_m3)
        ->set('name', 'Form successor')
        ->set('effectiveFrom', '2026-11-01')
        ->call('createTariff')
        ->assertHasNoErrors()
        ->assertSet('supersedeId', '');
    expect($this->old->fresh()->effective_to->toDateString())->toBe('2026-10-31');
});

it('says which tariff is in the way, and to supersede it, when a new one would overlap', function () {
    // The owner's case: a tariff with no end date covers every month to come, so a new one from a later month
    // must supersede it (it used to say only "This tariff period overlaps an existing tariff schedule").
    $page = Livewire::actingAs($this->admin)->test('admin.billing.tariffs')
        ->set('name', 'Demo tariff')->set('effectiveFrom', '2028-03-01')
        ->call('createTariff')->assertHasErrors('effectiveFrom');

    expect($page->errors()->first('effectiveFrom'))->toBe('Original already applies to domestic bills from '.$this->old->effective_from->format('F Y')
        .' with no end date. To start a new tariff in March 2028, choose "Supersede Original" at the top of this form: Original then ends in February 2028.');
});
