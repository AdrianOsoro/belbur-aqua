<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MissedReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillingRun;
use App\Services\DataHealthService;
use App\Services\MissedReadingService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    // About missed-reading reasons, not the reading convention: read the current month (reading day the 1st).
    config(['billing.reading_cutoff_day' => 1]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);

    $this->metered = function (string $suffix): MeterInstallation {
        $customer = Customer::create(['customer_number' => "MR-{$suffix}", 'name' => "Missed {$suffix}", 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => "MR-CON-{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => 'North', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "MR-M-{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id,
        ]);
    };
});

it('lets a meter agent report why a meter was not read, once per month', function () {
    $installation = ($this->metered)('01');
    $service = app(MissedReadingService::class);

    $service->report($installation, Carbon::parse('2026-11-01'), 'GATE_LOCKED', $this->agent);
    $service->report($installation, Carbon::parse('2026-11-01'), 'DOG', $this->agent, 'Big dog at the gate');

    expect(MissedReading::query()->count())->toBe(1);
    expect(MissedReading::query()->first())->reason->toBe('DOG')->notes->toBe('Big dog at the gate');
});

it('requires notes for "other" and refuses a meter that was already read', function () {
    $installation = ($this->metered)('01');
    $service = app(MissedReadingService::class);

    expect(fn () => $service->report($installation, Carbon::parse('2026-11-01'), 'OTHER', $this->agent))->toThrow(ValidationException::class);

    app(ReadingService::class)->record($installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), '12', $this->admin);
    expect(fn () => $service->report($installation, Carbon::parse('2026-11-01'), 'GATE_LOCKED', $this->agent))->toThrow(ValidationException::class);
});

it('shows the reason on the billing run and walk list', function () {
    $installation = ($this->metered)('01');
    app(MissedReadingService::class)->report($installation, Carbon::parse('2026-11-01'), 'METER_BROKEN', $this->agent);

    $row = collect(app(BillingRun::class)->missingReadings(Carbon::parse('2026-11-01'))->items())->first();
    expect($row->missed_reason)->toBe('METER_BROKEN');

    $this->actingAs($this->agent);
    Livewire::test('meter-readings.record-reading')->assertSee('Not read: Meter broken or stopped');
});

it('reports from the reading screen and returns to the walk list', function () {
    $installation = ($this->metered)('01');
    $this->actingAs($this->agent);

    Livewire::test('meter-readings.record-reading')
        ->call('selectConnection', $installation->connection_id)
        ->call('reportMissed')
        ->assertHasErrors('missedReason')
        ->set('missedReason', 'METER_COVERED')
        ->call('reportMissed')
        ->assertHasNoErrors()
        ->assertSet('selectedConnectionId', null)
        // Said on the list it returns to, not only in a toast.
        ->assertSee('Reported '.$installation->connection->connection_number.' not read: Meter buried or covered.');

    expect(MissedReading::query()->first()->reported_by)->toBe($this->agent->id);
});

it('flags meters reported faulty or not read in two of the last three months', function () {
    $faulty = ($this->metered)('01');
    $locked = ($this->metered)('02');
    $once = ($this->metered)('03');
    $service = app(MissedReadingService::class);
    $service->report($faulty, Carbon::parse('2026-11-01'), 'METER_MISSING', $this->agent);
    $service->report($locked, Carbon::parse('2026-10-01'), 'GATE_LOCKED', $this->agent);
    $service->report($locked, Carbon::parse('2026-11-01'), 'GATE_LOCKED', $this->agent);
    $service->report($once, Carbon::parse('2026-11-01'), 'GATE_LOCKED', $this->agent);

    $references = collect(app(DataHealthService::class)->findings('meter_access_problem', 100)->items())->pluck('reference')->sort()->values()->all();
    expect($references)->toBe(['MR-CON-01 / meter MR-M-01', 'MR-CON-02 / meter MR-M-02']);
});
