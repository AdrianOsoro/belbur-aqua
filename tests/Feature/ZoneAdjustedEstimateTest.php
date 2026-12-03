<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\EstimationService;
use App\Services\ReadingService;
use App\Services\ZoneAdjustment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Estimates adjusted by how this month's read meters in the zone compare with their usual use (ZoneAdjustment).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.bill_issued' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Zone', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->meter = function (string $key, string $zone): MeterInstallation {
        $customer = Customer::create(['customer_number' => 'ZA-'.$key, 'name' => 'Zone '.$key, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => 'ZA-CON-'.$key, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01', 'zone' => $zone]);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'ZA-M-'.$key, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    };
    // Each month's use, read on the 26th: June to August usual, then September as given.
    $this->history = function (MeterInstallation $installation, array $uses): void {
        $value = 0;
        foreach ($uses as $month => $use) {
            $value += $use;
            app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($month)->addDays(25), (string) $value, $this->admin);
        }
    };
    // The meter that could not be read in September: 12 m³ a month usually.
    $this->unread = ($this->meter)('unread', 'Zone A');
    ($this->history)($this->unread, ['2026-06-01' => 10, '2026-07-01' => 12, '2026-08-01' => 14]);
    $this->estimate = fn () => app(EstimationService::class)->estimate($this->unread->connection, Carbon::parse('2026-09-01'), $this->admin);
    // Ten meters in Zone A read in September, using 20% more than their usual 10 m³; one leaking (5 times usual).
    $this->zoneRead = function (int $count = 10, int $september = 12, string $zone = 'Zone A'): void {
        for ($i = 0; $i < $count; $i++) {
            ($this->history)(($this->meter)($zone.'-'.$i, $zone), ['2026-06-01' => 10, '2026-07-01' => 10, '2026-08-01' => 10,
                '2026-09-01' => $i === 0 ? 50 : $september]);
        }
    };
});

it('raises an estimate as much as the meters read in its zone this month used above usual', function () {
    ($this->zoneRead)();
    $bill = ($this->estimate)();

    // 12 m³ usual × 1.20 (the median: the leak does not move it).
    expect($bill->consumption)->toBe('14.4000')
        ->and($bill->meterReading->estimate_basis)->toBe('Average of the last 3 bills: 12.00 m³, +20% as the 10 meters read in Zone A this month used 20% more than usual: 14.40 m³');
});

it('lowers it when they used less, and caps the change at 30% either way', function () {
    ($this->zoneRead)(10, 8);
    expect(app(ZoneAdjustment::class)->for('Zone A', Carbon::parse('2026-09-01')))->toBe(['factor' => 0.8, 'meters' => 10]);

    config(['billing.estimation.zone_max_change' => 10]);
    $bill = ($this->estimate)();
    expect($bill->consumption)->toBe('10.8000')
        ->and($bill->meterReading->estimate_basis)->toContain('−10% as the 10 meters read in Zone A this month used 10% less than usual: 10.80 m³');
});

it('keeps the plain average with too few meters read, another zone’s meters, no zone, or when switched off', function () {
    ($this->zoneRead)(9);
    ($this->zoneRead)(10, 15, 'Zone B');
    expect(app(ZoneAdjustment::class)->for('Zone A', Carbon::parse('2026-09-01')))->toBeNull()
        ->and(app(ZoneAdjustment::class)->for(null, Carbon::parse('2026-09-01')))->toBeNull()
        ->and(app(ZoneAdjustment::class)->for('Zone B', Carbon::parse('2026-09-01')))->toBe(['factor' => 1.3, 'meters' => 10]);

    config(['billing.estimation.zone_adjustment' => false]);
    expect(app(ZoneAdjustment::class)->for('Zone B', Carbon::parse('2026-09-01')))->toBeNull();

    $bill = ($this->estimate)();
    expect($bill->consumption)->toBe('12.0000')
        ->and($bill->meterReading->estimate_basis)->toBe('Average of the last 3 bills: 12.00 m³');
});

it('counts only actual readings: a zone whose meters were all estimated this month is not "read"', function () {
    ($this->zoneRead)(10);
    // October: every Zone A meter estimated, none read.
    foreach (Connection::query()->where('zone', 'Zone A')->where('connection_number', '!=', 'ZA-CON-unread')->get() as $connection) {
        app(EstimationService::class)->estimate($connection, Carbon::parse('2026-10-01'), $this->admin);
    }

    expect(app(ZoneAdjustment::class)->for('Zone A', Carbon::parse('2026-10-01')))->toBeNull();
});

it('looks up each zone only once during Estimate all when too few peers qualify', function () {
    config(['billing.estimation.zone_min_meters' => 10]);
    foreach (['Zone A' => ['a2'], 'Zone B' => ['b1', 'b2']] as $zone => $keys) {
        foreach ($keys as $key) {
            ($this->history)(($this->meter)($key, $zone), ['2026-06-01' => 10, '2026-07-01' => 10, '2026-08-01' => 10]);
        }
    }
    // The shared fixture already has one unread meter in Zone A. Each zone also has one actual September bill.
    ($this->zoneRead)(1, 12, 'Zone A');
    ($this->zoneRead)(1, 12, 'Zone B');

    DB::enableQueryLog();
    try {
        $result = app(EstimationService::class)->estimateMissing(Carbon::parse('2026-09-01'), $this->admin);
        $zoneQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'WITH read_now AS'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($result['skipped'])->toBe([])->and($result['estimated'])->toHaveCount(4)
        ->and($zoneQueries->pluck('bindings.0')->sort()->values()->all())->toBe(['Zone A', 'Zone B']);
});

it('keeps a pinned empty round empty when a fresh preview would now find an adjustment', function () {
    $month = Carbon::parse('2026-09-01');
    $round = (new ZoneAdjustment)->replay('Zone A', $month);
    $pinned = ZoneAdjustment::pinned($round['adjustment']);
    ($this->zoneRead)();

    expect($round)->toBe(['adjustment' => null, 'readings' => []])
        ->and((new ZoneAdjustment)->for('Zone A', $month))->toBe(['factor' => 1.2, 'meters' => 10])
        ->and($pinned->for('Zone A', $month))->toBeNull();
});
