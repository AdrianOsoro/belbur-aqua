<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\EstimateBacktest;
use App\Services\ReadingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

it('replays the real estimate before the held-out reading, excludes later peers and restores the database and clock', function () {
    $this->travelTo(Carbon::parse('2026-06-01 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.bill_issued' => false, 'billing.estimation.zone_min_meters' => 1]);
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Test', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $meters = [];
    foreach (['first', 'second'] as $key) {
        $customer = Customer::create(['customer_number' => 'BT-'.$key, 'name' => $key, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => 'BT-C-'.$key, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-06-01', 'zone' => 'Zone A']);
        $meters[$key] = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'BT-M-'.$key, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-06-01', 'initial_reading' => '0.0000', 'created_by' => $admin->id]);
    }
    $record = function (string $key, string $date, string $value) use ($meters, $admin) {
        $instant = Carbon::parse($date.' 10:30', 'Africa/Nairobi');
        $this->travelTo($instant);
        app(ReadingService::class)->record($meters[$key], $instant->copy()->startOfMonth(), $instant, $value, $admin);
    };
    foreach (['06' => '10', '07' => '20', '08' => '30'] as $month => $value) {
        foreach (array_keys($meters) as $key) {
            $record($key, '2026-'.$month.'-26', $value);
        }
    }
    $record('first', '2026-09-25', '42');
    $record('second', '2026-09-26', '50');
    $clock = CarbonImmutable::now()->toIso8601String();
    $before = DB::table('meter_readings')->orderBy('id')->get()->toJson();
    $bills = DB::table('bills')->orderBy('id')->get()->toJson();
    $result = app(EstimateBacktest::class)->run(CarbonImmutable::parse('2026-09-01'));
    expect($result['skipped'])->toBe([])
        ->and(array_column($result['samples'], 'estimate'))->toBe(['40.0000', '42.0000'])
        ->and(array_column($result['samples'], 'error'))->toBe(['-2.0000', '-8.0000'])
        ->and(DB::table('meter_readings')->orderBy('id')->get()->toJson())->toBe($before)
        ->and(DB::table('bills')->orderBy('id')->get()->toJson())->toBe($bills)
        ->and(CarbonImmutable::now()->toIso8601String())->toBe($clock);
    expect(DB::scalar("SELECT to_regclass('pg_temp.estimate_backtest_case')"))->toBeNull();
    $this->artisan('billing:backtest-estimates 2026-09')->expectsOutputToContain('2 actual readings scored, 0 skipped')
        ->expectsOutputToContain('Median error -5.00000 m³. Median absolute error 5.00000 m³.')->assertSuccessful();
});

it('reports an empty month and rejects invalid month input', function () {
    $this->artisan('billing:backtest-estimates 2026-13')->assertExitCode(2);
    $this->artisan('billing:backtest-estimates 2026-01')->expectsOutputToContain('0 actual readings scored, 0 skipped')->assertSuccessful();
});
