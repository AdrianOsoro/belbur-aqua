<?php

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\Zone;
use App\Services\EstimateBacktest;
use App\Services\EstimationService;
use App\Services\MeterReadingCorrectionService;
use App\Services\ReadingService;
use App\Support\ActivityLog;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-06-01 09:00', 'Africa/Nairobi'));
    config(['sms.send.bill_issued' => false, 'billing.estimation.zone_min_meters' => 1, 'billing.reading_cutoff_day' => 25]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Test', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->september = CarbonImmutable::parse('2026-09-01');
    $this->record = function (MeterInstallation $meter, string $date, string $value, ?string $period = null) {
        $at = Carbon::parse($date.' 10:30', 'Africa/Nairobi');
        $this->travelTo($at);

        return app(ReadingService::class)->record($meter, $period ? Carbon::parse($period) : $at->copy()->startOfMonth(), $at, $value, $this->admin);
    };
    $this->meter = function (string $key, bool $withHistory = true): MeterInstallation {
        $this->travelTo(Carbon::parse('2026-06-01 09:00', 'Africa/Nairobi'));
        $customer = Customer::create(['customer_number' => 'BT-'.$key, 'name' => $key, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => 'BT-C-'.$key, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-06-01', 'zone' => 'Zone A']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'BT-M-'.$key, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-06-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
        if ($withHistory) {
            foreach (['06' => '10', '07' => '20', '08' => '30'] as $month => $value) {
                ($this->record)($installation, '2026-'.$month.'-26', $value);
            }
        }

        return $installation;
    };
    $this->replay = fn () => app(EstimateBacktest::class)->run($this->september);
});

it('uses a later actual in the same round and hides each held-out reading from its own zone median', function () {
    $first = ($this->meter)('first');
    $second = ($this->meter)('second');
    ($this->record)($first, '2026-09-25', '42');
    ($this->record)($second, '2026-09-26', '50');

    $result = ($this->replay)();
    expect($result['skipped'])->toBe([])
        ->and(array_column($result['samples'], 'estimate', 'reference'))->toBe(['BT-C-first' => '43.0000', 'BT-C-second' => '42.0000']);
});

it('includes September peers into October through the last day of the round and excludes later billing months', function () {
    $first = ($this->meter)('first');
    $second = ($this->meter)('second');
    ($this->record)($first, '2026-09-25', '42');
    ($this->record)($second, '2026-10-24', '50', '2026-09-01');
    ($this->record)($second, '2026-10-26', '51');

    expect(array_column(($this->replay)()['samples'], 'estimate', 'reference')['BT-C-first'])->toBe('43.0000');
});

it('excludes a September bill captured after the round closed from the peer adjustment', function () {
    $first = ($this->meter)('first');
    $second = ($this->meter)('second');
    ($this->record)($first, '2026-09-25', '42');
    $late = ($this->record)($second, '2026-10-24', '50', '2026-09-01');
    DB::table('bills')->where('id', $late->id)->update(['created_at' => '2026-10-24 21:00:00']); // Midnight in Nairobi.

    expect(array_column(($this->replay)()['samples'], 'estimate', 'reference')['BT-C-first'])->toBe('40.0000');
});

it('keeps both September samples when a same-zone meter without a September bill has its August reading corrected on October 2', function () {
    $first = ($this->meter)('first');
    $second = ($this->meter)('second');
    $third = ($this->meter)('third');
    ($this->record)($first, '2026-09-25', '42');
    ($this->record)($second, '2026-09-26', '50');
    $this->travelTo(Carbon::parse('2026-10-02'));
    app(MeterReadingCorrectionService::class)->correct($third->readings()->whereDate('billing_period', '2026-08-01')->firstOrFail(), '31', $this->admin, 'Checked the August dial');

    $result = ($this->replay)();
    expect($result['skipped'])->toBe([])
        ->and(array_column($result['samples'], 'estimate'))->toBe(['43.0000', '42.0000']);
});

it('skips only the affected sample when a contributing peer reading changes after the round', function () {
    $first = ($this->meter)('first');
    $second = ($this->meter)('second');
    ($this->record)($first, '2026-09-25', '42');
    $bill = ($this->record)($second, '2026-09-26', '50');
    $this->travelTo(Carbon::parse('2026-10-26'));
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '49', $this->admin, 'Checked the September dial');

    $result = ($this->replay)();
    expect($result['skipped'])->toBe(['A later edit or zone merge prevents a reliable historical comparison.' => 1])
        ->and(array_column($result['samples'], 'reference'))->toBe(['BT-C-second']);
});

it('keeps the target when the peer correction is outside the configured history window', function () {
    config(['billing.estimation.history_bills' => 1]);
    $first = ($this->meter)('first');
    $second = ($this->meter)('second');
    ($this->record)($first, '2026-09-25', '42');
    ($this->record)($second, '2026-09-26', '50');
    $this->travelTo(Carbon::parse('2026-11-01'));
    app(MeterReadingCorrectionService::class)->correct($second->readings()->whereDate('billing_period', '2026-06-01')->firstOrFail(), '11', $this->admin, 'Checked the June dial');

    expect(array_column(($this->replay)()['samples'], 'estimate', 'reference'))->toBe(['BT-C-first' => '43.0000']);
});

it('keeps samples when the edited peer does not meet the zone adjustment requirements', function (bool $enabled, int $minimum) {
    config(['billing.estimation.zone_adjustment' => $enabled, 'billing.estimation.zone_min_meters' => $minimum]);
    $first = ($this->meter)('first');
    $second = ($this->meter)('second');
    ($this->record)($first, '2026-09-25', '42');
    $bill = ($this->record)($second, '2026-09-26', '50');
    $this->travelTo(Carbon::parse('2026-11-01'));
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '49', $this->admin, 'Checked the September dial');

    $result = ($this->replay)();
    expect($result['skipped'])->toBe([])->and(array_column($result['samples'], 'estimate'))->toBe(['40.0000', '40.0000']);
})->with(['disabled' => [false, 1], 'below minimum' => [true, 2]]);

it('skips a later correction to the premises history even when zone adjustment is off', function () {
    config(['billing.estimation.zone_adjustment' => false]);
    $meter = ($this->meter)('first');
    ($this->record)($meter, '2026-09-25', '42');
    $this->travelTo(Carbon::parse('2026-10-02'));
    app(MeterReadingCorrectionService::class)->correct($meter->readings()->whereDate('billing_period', '2026-08-01')->firstOrFail(), '31', $this->admin, 'Checked the August dial');

    expect(($this->replay)())->toBe(['samples' => [], 'skipped' => ['A later edit or zone merge prevents a reliable historical comparison.' => 1]]);
});

it('skips a later bulk zone merge with no individual membership history', function () {
    $meter = ($this->meter)('first');
    ($this->record)($meter, '2026-09-25', '42');
    $this->travelTo(Carbon::parse('2026-11-01'));
    ActivityLog::record('merged', Zone::query()->where('name', 'Zone A')->firstOrFail(), ['zone' => ['Old zone', 'Zone A']]);

    expect(($this->replay)()['skipped'])->toBe(['A later edit or zone merge prevents a reliable historical comparison.' => 1]);
});

it('restores the connection and installation from their activity logs as of the reading day', function () {
    $meter = ($this->meter)('first');
    ($this->record)($meter, '2026-09-25', '42');
    $this->travelTo(Carbon::parse('2026-11-01'));
    $meter->connection->update(['zone' => 'Zone B', 'connection_number' => 'BT-RENAMED']);
    $meter->update(['removed_at' => '2026-11-01', 'final_reading' => '42']);

    $result = ($this->replay)();
    expect($result['skipped'])->toBe([])
        ->and(array_column($result['samples'], 'zone', 'reference'))->toBe(['BT-C-first' => 'Zone A'])
        ->and($meter->fresh()->removed_at->toDateString())->toBe('2026-11-01');
});

it('uses disconnections known on the reading day and ignores a later entry backdated into the same usage history', function () {
    $meter = ($this->meter)('first');
    ($this->record)($meter, '2026-09-25', '42');
    $event = ['connection_id' => $meter->connection_id, 'event_type' => 'DISCONNECTION', 'effective_date' => '2026-07-05', 'created_by' => $this->admin->id];
    $this->travelTo(Carbon::parse('2026-11-01'));
    $off = ConnectionStatusEvent::create($event);
    expect(($this->replay)()['samples'][0]['estimate'])->toBe('40.0000');

    DB::table('connection_status_events')->where('id', $off->id)->update(['created_at' => '2026-07-05 07:00:00+00']);
    expect(($this->replay)()['samples'][0]['estimate'])->not->toBe('40.0000');
});

it('skips a replaced estimate whose actual capture time is unavailable', function () {
    $meter = ($this->meter)('first');
    $this->travelTo(Carbon::parse('2026-09-25 12:00', 'Africa/Nairobi'));
    app(EstimationService::class)->estimate($meter->connection, $this->september, $this->admin);
    ($this->record)($meter, '2026-09-26', '42');

    expect(($this->replay)()['skipped'])->toBe(['Original capture time unavailable for the actual reading.' => 1]);
});

it('skips an imported reading when its connection was created after the reading day', function () {
    $meter = ($this->meter)('first');
    ($this->record)($meter, '2026-09-25', '42');
    DB::table('connections')->where('id', $meter->connection_id)->update(['created_at' => '2026-10-01']);

    expect(($this->replay)()['skipped'])->toBe(['Connection history unavailable on the reading day.' => 1]);
});

it('skips a historical bill attached to a different installation from the one the preview selects', function () {
    $meter = ($this->meter)('first');
    ($this->record)($meter, '2026-09-25', '42');
    // Imported replacement with the same capture timestamp. Its start and the old final dial differ.
    $meter->update(['removed_at' => '2026-09-25', 'final_reading' => '42']);
    MeterInstallation::create(['connection_id' => $meter->connection_id, 'meter_id' => Meter::create(['meter_number' => 'BT-NEW', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-09-25', 'initial_reading' => '0', 'created_by' => $this->admin->id]);

    expect(($this->replay)()['skipped'])->toBe(['The preview selected a different meter installation.' => 1]);
});

it('reports the real preview refusal for a meter without a previous actual bill', function () {
    config(['billing.estimation.max_consecutive' => 12]);
    $meter = ($this->meter)('new', false);
    ($this->record)($meter, '2026-09-25', '42');

    expect(($this->replay)()['skipped'])->toBe(['No bill from an actual reading yet, so there is nothing to base an estimate on.' => 1]);
});

it('rolls back its historical views and leaves readings and bills intact', function () {
    $meter = ($this->meter)('first');
    ($this->record)($meter, '2026-09-25', '42');
    $rows = fn (string $table) => DB::table($table)->orderBy('id')->get()->toJson();
    $before = [$rows('meter_readings'), $rows('bills')];
    ($this->replay)();

    expect([$rows('meter_readings'), $rows('bills')])->toBe($before)
        ->and(DB::scalar("SELECT to_regclass('pg_temp.estimate_backtest_case')"))->toBeNull();
});

it('restores the business clock after scoring a reading', function () {
    $meter = ($this->meter)('first');
    ($this->record)($meter, '2026-09-25', '42');
    $this->travelTo(Carbon::parse('2026-11-11 12:34:56', 'Africa/Nairobi'));
    $clock = CarbonImmutable::now()->toIso8601String();
    expect(($this->replay)()['samples'])->toHaveCount(1)
        ->and(CarbonImmutable::now()->toIso8601String())->toBe($clock);
});

it('reports odd and even signed and absolute medians to five decimals including half a dial unit', function () {
    config(['billing.estimation.zone_adjustment' => false]);
    $first = ($this->meter)('first');
    $second = ($this->meter)('second');
    ($this->record)($first, '2026-09-25', '39');
    $this->artisan('billing:backtest-estimates 2026-09')->expectsOutputToContain('1 actual reading scored, 0 skipped')
        ->expectsOutputToContain('Median error 1.00000 m³. Median absolute error 1.00000 m³.')->assertSuccessful();

    ($this->record)($second, '2026-09-26', '42.0001');
    $this->artisan('billing:backtest-estimates 2026-09')->expectsOutputToContain('2 actual readings scored, 0 skipped')
        ->expectsOutputToContain('Median error -0.50005 m³. Median absolute error 1.50005 m³.')->assertSuccessful();
});

it('reports an empty month', function () {
    $this->artisan('billing:backtest-estimates 2026-01')->expectsOutputToContain('0 actual readings scored, 0 skipped')->assertSuccessful();
});

it('rejects an invalid billing month', function () {
    $this->artisan('billing:backtest-estimates 2026-13')->assertExitCode(2);
});
