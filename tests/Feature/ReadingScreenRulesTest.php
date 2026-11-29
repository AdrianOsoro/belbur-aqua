<?php

// The rules the reading screen applies, now in services and queries rather than in the screen itself.

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillingRun;
use App\Queries\ConnectionSearch;
use App\Queries\MeterReadings;
use App\Services\ConsumptionCheck;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-10 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->tariff = TariffSchedule::create(['name' => 'Rules', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $this->tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);

    $this->connection = function (string $number, string $status = 'ACTIVE', ?string $installed = '2026-01-01', ?string $zone = 'Zone A'): Connection {
        $customer = Customer::create(['customer_number' => 'C-'.$number, 'name' => 'Customer '.$number, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => $number, 'customer_id' => $customer->id, 'status' => $status, 'zone' => $zone, 'connected_at' => '2026-01-01']);
        if ($installed !== null) {
            MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
                'installed_at' => $installed, 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        }

        return $connection;
    };
    $this->bill = function (Connection $connection, string $month): Bill {
        $installation = $connection->meterInstallations()->whereNull('removed_at')->firstOrFail();
        $reading = MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => $month, 'reading_date' => $month, 'reading_value' => '10', 'recorded_by' => $this->admin->id]);

        return Bill::create(['bill_number' => 'B-'.$connection->id.'-'.$month, 'connection_id' => $connection->id, 'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $this->tariff->id,
            'billing_period' => $month, 'previous_reading' => '0', 'current_reading' => '10', 'consumption' => '10', 'rate_per_m3' => '100',
            'consumption_charge' => '1000', 'standing_fee' => '0', 'total_charges' => '1000', 'due_date' => Carbon::parse($month)->addDays(20)->toDateString(), 'status' => 'UNPAID']);
    };
});

it('lets a meter agent open only an active connection, and an administrator any', function () {
    $active = ($this->connection)('RS-ACTIVE');
    $disconnected = ($this->connection)('RS-OFF', 'DISCONNECTED');
    $search = app(ConnectionSearch::class);

    expect($search->forReading($active->id, $this->agent)?->id)->toBe($active->id)
        ->and($search->forReading($disconnected->id, $this->agent))->toBeNull()
        ->and($search->forReading($disconnected->id, $this->admin)?->id)->toBe($disconnected->id)
        ->and($search->forReading(999999, $this->admin))->toBeNull()
        // Nobody signed in is no administrator.
        ->and($search->forReading($disconnected->id, null))->toBeNull();
});

it('opens a connection from a link only when it has a meter fitted now', function () {
    $noMeter = ($this->connection)('RS-NOMETER', installed: null);
    $search = app(ConnectionSearch::class);

    expect($search->forReading($noMeter->id, $this->admin))->not->toBeNull()
        ->and($search->forReading($noMeter->id, $this->admin, withActiveMeter: true))->toBeNull();
});

it('bills an agent\'s reading for the round\'s month, or a replacement meter\'s first for the month it went on', function () {
    // The old meter comes off on 3 December and a new one goes on; $billNovember bills November on the old one first.
    $replace = function (string $number, bool $billNovember): MeterInstallation {
        $connection = ($this->connection)($number, installed: '2026-06-01');
        if ($billNovember) {
            ($this->bill)($connection, '2026-11-01');
        }
        $connection->meterInstallations()->sole()->update(['removed_at' => '2026-12-03']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number.'-NEW', 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-12-03', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    };
    $service = app(ReadingService::class);

    // November still unbilled: the new meter's first reading is for December, the month it went on.
    expect($service->agentBillingMonth($replace('RS-REPLACED', false), Carbon::parse('2026-11-01'))->toDateString())->toBe('2026-12-01')
        // November billed on the old meter: stays November (and is refused as already billed when saved).
        ->and($service->agentBillingMonth($replace('RS-BILLED', true), Carbon::parse('2026-11-01'))->toDateString())->toBe('2026-11-01');
});

it('keeps the round\'s month for a first meter fitted later, and for one fitted before', function () {
    $later = ($this->connection)('RS-FIRST', installed: '2026-12-05');
    $before = ($this->connection)('RS-EARLY', installed: '2026-03-01');
    $service = app(ReadingService::class);

    // No meter was removed: it is not a replacement.
    expect($service->agentBillingMonth($later->meterInstallations()->sole(), Carbon::parse('2026-11-15'))->toDateString())->toBe('2026-11-01')
        ->and($service->agentBillingMonth($before->meterInstallations()->sole(), Carbon::parse('2026-11-01'))->toDateString())->toBe('2026-11-01');
});

it('asks to check a billing reading far above what a new meter uses, measured from the reading before the month', function () {
    $installation = ($this->connection)('RS-HIGH')->meterInstallations()->sole();
    $check = app(ConsumptionCheck::class);

    // A new meter: no usual use yet, so more than 30 m³ in a month is asked about.
    expect($check->billingReading($installation, '25', Carbon::parse('2026-11-01')))->toBeNull()
        ->and($check->billingReading($installation, '45', Carbon::parse('2026-11-20')))->toBeString();

    // Measured from the reading before November, not from an estimate for November itself.
    MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-10-01', 'reading_date' => '2026-10-28', 'reading_value' => '40', 'recorded_by' => $this->admin->id]);
    MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-11-01', 'reading_date' => '2026-11-28', 'reading_value' => '44', 'is_estimated' => true, 'recorded_by' => $this->admin->id]);
    expect($check->previousReading($installation, Carbon::parse('2026-11-01')))->toBe('40.0000')
        ->and($check->billingReading($installation, '60', Carbon::parse('2026-11-01')))->toBeNull();
});

it('gives the last billing reading and the baseline a reading for a month is measured from', function () {
    $installation = ($this->connection)('RS-LAST')->meterInstallations()->sole();
    $readings = app(MeterReadings::class);
    $installation->update(['initial_reading' => '7']);

    // Before any reading: the meter's opening reading.
    expect($readings->billingBaseline($installation->fresh(), Carbon::parse('2026-11-01')))->toBe(['last' => null, 'previous' => '7.0000']);

    MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-10-01', 'reading_date' => '2026-10-28', 'reading_value' => '12', 'recorded_by' => $this->admin->id]);
    MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-11-01', 'reading_date' => '2026-11-28', 'reading_value' => '15', 'is_estimated' => true, 'estimate_basis' => 'Average of 1 bill', 'recorded_by' => $this->admin->id]);

    // November billed on an estimate: the notice shows it, but a November reading is measured from October's.
    $november = $readings->billingBaseline($installation, Carbon::parse('2026-11-01'));
    expect($november['last']->billing_period->toDateString())->toBe('2026-11-01')
        ->and($november['last']->is_estimated)->toBeTrue()
        ->and($november['last']->estimate_basis)->toBe('Average of 1 bill')
        ->and($november['previous'])->toBe('12.0000')
        ->and($november['previous'])->toBe(app(ConsumptionCheck::class)->previousReading($installation, Carbon::parse('2026-11-01')));

    // December: the latest reading is before it, so it is the baseline, in one query.
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect($readings->billingBaseline($installation, Carbon::parse('2026-12-01'))['previous'])->toBe('15.0000')
        ->and(DB::getQueryLog())->toHaveCount(1);
    DB::disableQueryLog();
});

it('lists the walk list as connection ids, in the order the screen walks them', function () {
    $b = ($this->connection)('RS-WALK-B', zone: 'Zone A');
    $a = ($this->connection)('RS-WALK-A', zone: 'Zone A');
    $read = ($this->connection)('RS-WALK-READ', zone: 'Zone A');
    ($this->bill)($read, '2026-11-01');

    $ids = app(BillingRun::class)->walkListIds(Carbon::parse('2026-11-01'));
    $expected = array_map(fn ($row) => (int) $row->id, app(BillingRun::class)->firstMissingReadings(Carbon::parse('2026-11-01'), 500)->all());

    expect($ids)->toBe($expected)
        ->and($ids)->toContain($a->id, $b->id)->not->toContain($read->id);
});
