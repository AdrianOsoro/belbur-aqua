<?php

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\MeterReadings;
use App\Services\BillingService;
use App\Services\ConsumptionCheck;
use App\Services\OfflineReadingService;
use App\Services\ReadingService;
use App\Support\ReadingRound;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// The phone's round download (OfflineReadingService::round) looks every meter up together: the same answers as
// one meter at a time, in a few queries whatever the number of meters.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.payment_received' => false, 'sms.send.bill_issued' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2025-01-01', 'standing_fee' => 50, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    $this->meter = function (string $fitted = '2026-01-01', string $start = '0') use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "RD-{$n}", 'name' => "Round {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "RD-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "RD-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => $fitted, 'initial_reading' => $start, 'created_by' => $this->admin->id]);
    };
    $this->read = fn (MeterInstallation $m, string $month, string $value) => app(ReadingService::class)
        ->record($m, Carbon::parse($month.'-01'), Carbon::parse($month.'-25'), $value, $this->admin);
});

it('gives each meter the same previous reading, usual use and months as looking it up alone', function () {
    ($this->meter)();                                                       // never billed
    $steady = ($this->meter)();
    foreach (['2026-06' => '10', '2026-07' => '22', '2026-08' => '31', '2026-09' => '45'] as $m => $v) {
        ($this->read)($steady, $m, $v);
    }
    $gap = ($this->meter)();                                                // a missed month: October covers two
    ($this->read)($gap, '2026-07', '5');
    ($this->read)($gap, '2026-08', '9');
    $off = ($this->meter)();                                                // disconnected all of September
    ($this->read)($off, '2026-08', '7');
    ConnectionStatusEvent::create(['connection_id' => $off->connection_id, 'event_type' => 'DISCONNECTION', 'effective_date' => '2026-08-28', 'reason' => 'Arrears', 'created_by' => $this->admin->id]);
    ConnectionStatusEvent::create(['connection_id' => $off->connection_id, 'event_type' => 'RECONNECTION', 'effective_date' => '2026-10-03', 'created_by' => $this->admin->id]);
    $estimated = ($this->meter)();
    ($this->read)($estimated, '2026-08', '12');
    DB::table('meter_readings')->where('meter_installation_id', $estimated->id)->update(['is_estimated' => true]);
    ($this->meter)('2026-11-05', '300');                                    // fitted this month, after the round's month

    $round = app(OfflineReadingService::class)->round($this->agent);
    expect($round['meters'])->not->toBeEmpty();

    $month = ReadingRound::openMonth();
    foreach ($round['meters'] as $meter) {
        $installation = MeterInstallation::query()->with('connection')->findOrFail($meter['installation_id']);
        $period = app(ReadingService::class)->agentBillingMonth($installation, $month);
        expect([$meter['previous_reading'], $meter['usual_use'], $meter['months']])->toBe([
            app(ConsumptionCheck::class)->previousReading($installation, $period),
            app(MeterReadings::class)->typicalConsumption($installation),
            app(BillingService::class)->monthsCovered($installation->connection, $period),
        ], 'meter '.$installation->id);
    }
    // The cases really differ: months covered and usual use vary.
    expect(collect($round['meters'])->pluck('months')->unique()->count())->toBeGreaterThan(1)
        ->and(collect($round['meters'])->pluck('usual_use')->filter()->isNotEmpty())->toBeTrue();
});

it('looks 60 meters up in a handful of queries, not several each', function () {
    foreach (range(1, 60) as $i) {
        ($this->read)(($this->meter)(), '2026-09', (string) (10 + $i));
    }

    DB::enableQueryLog();
    $round = app(OfflineReadingService::class)->round($this->agent);
    $queries = count(DB::getQueryLog());

    expect($round['meters'])->toHaveCount(60)
        ->and($queries)->toBeLessThan(20); // it was over 240
});
