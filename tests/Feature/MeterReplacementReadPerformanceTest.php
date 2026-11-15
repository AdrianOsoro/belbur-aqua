<?php

use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingService;
use App\Services\MeterService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function captureMeterReplacementReadQueries(Closure $action): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $component = $action();

        return [$component, collect(DB::getQueryLog())->pluck('query')];
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

function expectMeterReplacementReadCounts(Collection $queries, array $counts): void
{
    foreach (['meter_installations', 'meters', 'connections', 'bills', 'meter_readings'] as $table) {
        expect($queries->filter(fn (string $sql) => str_contains($sql, '"'.$table.'"')))
            ->toHaveCount($counts[$table] ?? 0);
    }
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-11 12:00:00'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $customer = Customer::create([
        'customer_number' => 'REPLACEMENT-READ-CUST', 'name' => 'Replacement read performance', 'status' => 'ACTIVE',
    ]);
    $this->connection = $customer->connections()->create([
        'connection_number' => 'REPLACEMENT-READ-CON', 'status' => 'ACTIVE',
    ]);
    $this->meter = Meter::create(['meter_number' => 'REPLACEMENT-READ-OLD', 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $this->meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    $tariff = TariffSchedule::create([
        'name' => 'Replacement read tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '200.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $tariff->brackets()->create(['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '95.00']);
    $this->ui = fn () => Livewire::test('admin.customers.replace-meter', [
        'connectionId' => $this->connection->id, 'installationId' => $this->installation->id,
    ]);
});

it('uses only a minimal installation query for the closed widget', function (string $status) {
    $connectionId = $this->connection->id;
    if ($status === 'removed') {
        $this->installation->update(['removed_at' => '2026-10-10']);
    } elseif ($status === 'missing') {
        $this->installation->delete();
    } elseif ($status === 'another connection') {
        $connectionId = $this->connection->customer->connections()->create([
            'connection_number' => 'REPLACEMENT-READ-OTHER', 'status' => 'ACTIVE',
        ])->id;
    }

    [$component, $queries] = captureMeterReplacementReadQueries(fn () => Livewire::test('admin.customers.replace-meter', [
        'connectionId' => $connectionId, 'installationId' => $this->installation->id,
    ]));

    expectMeterReplacementReadCounts($queries, ['meter_installations' => 1]);
    expect($queries->first(fn (string $sql) => str_contains($sql, '"meter_installations"')))
        ->toStartWith('select "id", "removed_at" from "meter_installations"')
        ->toContain('"connection_id" = ?', '"id" = ?', 'limit 1');
    $component->assertSet('showForm', false)->assertDontSee('Before you replace this meter');

    if (in_array($status, ['active', 'removed'], true)) {
        $component->assertViewHas('installation', fn ($installation) => $installation->id === $this->installation->id
            && array_keys($installation->getAttributes()) === ['id', 'removed_at']
            && $installation->getRelations() === []
            && ($installation->removed_at === null) === ($status === 'active'));
    } else {
        $component->assertViewHas('installation', null);
    }

    if ($status === 'active') {
        $component->assertSeeHtml('wire:click="openForm"')->assertSee('Replace meter');
    } else {
        $component->assertDontSee('Replace meter');
    }
})->with(['active', 'removed', 'missing', 'another connection']);

it('loads full open details and current recovery links without extra render queries', function (bool $hasMonthlyBill) {
    $reading = $this->installation->readings()->create([
        'reading_value' => '120.0000', 'reading_purpose' => 'BILLING',
        'billing_period' => $hasMonthlyBill ? '2026-10-01' : '2026-09-01',
        'reading_date' => $hasMonthlyBill ? '2026-10-01' : '2026-09-30',
        'recorded_by' => $this->admin->id,
    ]);
    app(BillingService::class)->createBill($reading, '100.0000');
    $this->installation->readings()->create([
        'reading_value' => '125.0000', 'reading_purpose' => 'MONITORING',
        'billing_period' => '2026-10-01', 'reading_date' => '2026-10-10', 'recorded_by' => $this->admin->id,
    ]);
    $component = ($this->ui)();

    [$component, $queries] = captureMeterReplacementReadQueries(fn () => $component->call('openForm'));

    // Opening includes the authoritative connection and active-installation checks before the five detail reads.
    expectMeterReplacementReadCounts($queries, [
        'meter_installations' => 2, 'connections' => 2, 'meters' => 1, 'bills' => 1, 'meter_readings' => 2, // the bills read names meter_readings (is the bill an estimate?)
    ]);
    $component->assertSet('showForm', true)->assertSet('replacementDate', '2026-10-11')
        ->assertSee($this->meter->meter_number)
        ->assertViewHas('installation', fn ($installation) => $installation->relationLoaded('meter')
            && $installation->relationLoaded('connection')
            && $installation->initial_reading === '100.0000'
            && $installation->meter->id === $this->meter->id
            && $installation->connection->customer_id === $this->connection->customer_id)
        ->assertViewHas('lastBilledReading', '120.0000')
        ->assertViewHas('hasMonthlyBill', $hasMonthlyBill);

    [$component, $queries] = captureMeterReplacementReadQueries(fn () => $component->set('oldMeterFinalReading', '125'));

    expectMeterReplacementReadCounts($queries, [
        'meter_installations' => 1, 'connections' => 1, 'meters' => 1, 'bills' => 1, 'meter_readings' => 2, // the bills read names meter_readings (is the bill an estimate?)
    ]);
    $billingUrl = route('readings.record', [
        'connection' => $this->connection->id, 'readingDate' => '2026-10-11',
        'billingPeriod' => '2026-10-01', 'currentReading' => '125',
    ]);
    $correctionUrl = route('admin.readings.corrections', [
        'search' => $hasMonthlyBill ? '#'.$reading->id : $this->meter->meter_number,
    ]);
    $accountUrl = route('admin.billing.accounts.show', $this->connection->customer_id);
    $component->assertViewHas('billingUrl', $billingUrl)->assertViewHas('correctionUrl', $correctionUrl)
        ->assertViewHas('accountUrl', $accountUrl)->assertSee($correctionUrl)->assertSee($accountUrl)
        ->assertSee('Reading corrections')->assertSee('customer’s account');

    if ($hasMonthlyBill) {
        $component->assertSee('This month already has a bill')->assertDontSee('Record the final reading');
    } else {
        $component->assertSee('Record the final reading')->assertSee($billingUrl);
    }
})->with([false, true]);

it('uses the installation starting value when no billing readings exist', function (bool $hasMonitoringReading) {
    if ($hasMonitoringReading) {
        $this->installation->readings()->create([
            'reading_value' => '125.0000', 'reading_purpose' => 'MONITORING',
            'billing_period' => '2026-10-01', 'reading_date' => '2026-10-10', 'recorded_by' => $this->admin->id,
        ]);
    }
    $component = ($this->ui)();

    [$component, $queries] = captureMeterReplacementReadQueries(fn () => $component->call('openForm'));

    expectMeterReplacementReadCounts($queries, [
        'meter_installations' => 2, 'connections' => 2, 'meters' => 1, 'bills' => 1, 'meter_readings' => 2, // the bills read names meter_readings (is the bill an estimate?)
    ]);
    $component->assertViewHas('lastBilledReading', '100.0000')->assertViewHas('hasMonthlyBill', false)
        ->assertSee('Last billed reading: 100')->assertSee('Record the final reading');
})->with([false, true]);

it('returns to minimal reads on cancel and rechecks removal status', function (bool $removedWhileOpen) {
    $component = ($this->ui)()->call('openForm')->call('save')->assertHasErrors('replacementReason');
    if ($removedWhileOpen) {
        $this->installation->update(['removed_at' => '2026-10-10']);
    }

    [$component, $queries] = captureMeterReplacementReadQueries(fn () => $component->call('cancel'));

    expectMeterReplacementReadCounts($queries, ['meter_installations' => 1]);
    $component->assertSet('showForm', false)->assertHasNoErrors()->assertNotDispatched('meter-replaced')
        ->assertDontSee('Confirm replacement')->assertDontSee('Before you replace this meter')
        ->assertViewHas('installation', fn ($installation) => $installation->getRelations() === []
            && ($installation->removed_at !== null) === $removedWhileOpen);
    if ($removedWhileOpen) {
        $component->assertDontSee('Replace meter');
    } else {
        $component->assertSee('Replace meter');
    }
})->with([false, true]);

it('still authoritatively rejects stale installations when opening or saving', function (string $action, string $status) {
    $component = ($this->ui)();
    if ($action === 'save') {
        $component->call('openForm')->set('oldMeterFinalReading', '100')
            ->set('newMeterNumber', 'REPLACEMENT-READ-NEW')->set('newMeterInitialReading', '5')
            ->set('replacementReason', 'Damaged meter');
    }
    $this->mock(MeterService::class, fn ($mock) => $mock->shouldNotReceive('replaceMeter'));

    if ($status === 'removed') {
        $this->installation->update(['removed_at' => '2026-10-10']);
    } elseif ($status === 'missing') {
        $this->installation->delete();
    } else {
        $otherConnection = $this->connection->customer->connections()->create([
            'connection_number' => 'REPLACEMENT-READ-OTHER', 'status' => 'ACTIVE',
        ]);
        $this->installation->update(['connection_id' => $otherConnection->id]);
    }

    $component->call($action)->assertNotFound()->assertNotDispatched('meter-replaced');
    expect(Meter::where('meter_number', 'REPLACEMENT-READ-NEW')->exists())->toBeFalse();
})->with([
    ['openForm', 'removed'], ['openForm', 'missing'], ['openForm', 'another connection'],
    ['save', 'removed'], ['save', 'missing'], ['save', 'another connection'],
]);

it('keeps a successful replacement closed and cheap without showing the old replace button', function () {
    $component = ($this->ui)()->call('openForm')->set('oldMeterFinalReading', '100')
        ->set('newMeterNumber', 'REPLACEMENT-READ-NEW')->set('newMeterInitialReading', '5')
        ->set('replacementReason', 'Damaged meter')->call('save')
        ->assertHasNoErrors()->assertSet('showForm', false)->assertDispatched('meter-replaced')
        ->assertSee('Meter replaced successfully. Any unpaid bills remain on the customer’s account.')
        ->assertDontSee('Replace meter')->assertDontSee('Confirm replacement');

    expect($this->installation->fresh()->removed_at->toDateString())->toBe('2026-10-11');
    $newInstallation = $this->connection->meterInstallations()->whereNull('removed_at')->firstOrFail();
    expect($newInstallation->meter->meter_number)->toBe('REPLACEMENT-READ-NEW')
        ->and($newInstallation->initial_reading)->toBe('5.0000');

    [$component, $queries] = captureMeterReplacementReadQueries(fn () => $component->call('$refresh'));

    expectMeterReplacementReadCounts($queries, ['meter_installations' => 1]);
    $component->assertSet('showForm', false)->assertSee('Meter replaced successfully.')
        ->assertDontSee('Replace meter')->assertDontSee('Before you replace this meter');
});
