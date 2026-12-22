<?php

use App\Health\Checks\Integrity\EstimateCheckerFindings;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\EstimateCheckExport;
use App\Services\EstimateCheckService;
use App\Services\EstimationService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * estimate-checker (belbur-aqua-rust) works every estimated reading out again from the meter's history, nightly
 * (billing:check-estimates), and the data health page lists what it finds. The estimates here are made by the real
 * EstimationService.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['billing.estimation.check_since' => null]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Estimate', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $customer = Customer::create(['customer_number' => 'EC-1', 'name' => 'Estimate Check Customer', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'EC-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'EC-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    foreach (['2026-06-01' => '10', '2026-07-01' => '22', '2026-08-01' => '36'] as $month => $value) {
        app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($month)->addDays(25), $value, $this->admin);
    }
    $this->september = app(EstimationService::class)->estimate($this->connection, Carbon::parse('2026-09-01'), $this->admin);
    $this->good = ['format' => 1, 'checked' => 1, 'skipped' => [], 'findings' => [[
        'reading_id' => $this->september->meter_reading_id, 'bill_id' => $this->september->id, 'connection_id' => $this->connection->id,
        'period' => '2026-09-01', 'kind' => 'different', 'app' => '48.0000', 'checker' => '49.0000', 'detail' => 'Average of the last 3 bills (3 months): 13.00 m³ a month.',
    ]]];
});

it('exports ids, dates and readings only, with the history the checker needs', function () {
    $stream = fopen('php://memory', 'w+b');
    expect(app(EstimateCheckExport::class)->write($stream))->toBe(1);
    rewind($stream);
    $text = (string) stream_get_contents($stream);
    $export = json_decode($text, true, flags: JSON_THROW_ON_ERROR);

    expect($export['format'])->toBe(1)
        ->and($export['check_since'])->toBeNull()
        ->and($export['readings'])->toHaveCount(4)
        ->and(collect($export['readings'])->firstWhere('estimated', true))->toMatchArray(['reading_value' => '48.0000', 'billing_period' => '2026-09-01', 'corrected_at' => null])
        ->and($export['bills'])->toHaveCount(4)
        ->and($export['settings'])->toMatchArray(['history_bills' => 3, 'max_consecutive' => 2])
        ->and($text)->not->toContain('Estimate Check Customer')
        ->and($export['readings'][0]['created_at'])->toMatch('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/');
});

it('keeps what it found and shows it on the data health page', function () {
    expect(app(EstimateCheckService::class)->keep($this->good))->toBe(['checked' => 1, 'found' => 1, 'skipped' => 0]);

    $found = (new EstimateCheckerFindings)->query()->get();
    expect($found)->toHaveCount(1)
        ->and($found[0]->expected)->toBe('Estimate 49.0000 m³: Average of the last 3 bills (3 months): 13.00 m³ a month.')
        ->and($found[0]->actual)->toBe('Estimate 48.0000 m³');
});

it('leaves out an estimate corrected since the export', function () {
    DB::table('meter_readings')->where('id', $this->september->meter_reading_id)->update(['reading_value' => '47.0000']);

    expect(app(EstimateCheckService::class)->keep($this->good)['found'])->toBe(0)
        ->and(DB::table('estimate_check_findings')->count())->toBe(0);
});

it('refuses a report with anything out of place, and keeps the last good one', function (Closure $spoil) {
    app(EstimateCheckService::class)->keep($this->good);

    expect(fn () => app(EstimateCheckService::class)->keep($spoil($this->good)))->toThrow(RuntimeException::class, 'estimate-checker gave a report this app cannot read')
        ->and(DB::table('estimate_check_findings')->count())->toBe(1);
})->with([
    'another format' => [fn (array $r) => ['format' => 2] + $r],
    'no count' => [fn (array $r) => ['checked' => null] + $r],
    'more findings than checked' => [fn (array $r) => ['checked' => 0] + $r],
    'an unknown kind' => [function (array $r) {
        $r['findings'][0]['kind'] = 'odd';

        return $r;
    }],
    'different but the same' => [function (array $r) {
        $r['findings'][0]['checker'] = '48.0000';

        return $r;
    }],
    'refused with a value' => [function (array $r) {
        $r['findings'][0]['kind'] = 'refused';

        return $r;
    }],
    'not a reading' => [function (array $r) {
        $r['findings'][0]['app'] = '48';

        return $r;
    }],
    'an empty detail' => [function (array $r) {
        $r['findings'][0]['detail'] = ' ';

        return $r;
    }],
    'a reading listed twice' => [function (array $r) {
        $r['findings'][] = $r['findings'][0];
        $r['checked'] = 2;

        return $r;
    }],
]);

it('does nothing without the binary', function () {
    config(['billing.estimate_checker_binary' => '/nonexistent/estimate-checker']);

    $this->artisan('billing:check-estimates')->expectsOutputToContain('estimate-checker is not installed')->assertSuccessful();
});

it('agrees with the app\'s estimate and finds one changed outside it, with the real estimate-checker', function () {
    $binary = getenv('ESTIMATE_CHECKER_BINARY');
    if (! is_string($binary) || ! is_executable($binary)) {
        $this->markTestSkipped('Set ESTIMATE_CHECKER_BINARY to run against the real estimate-checker.');
    }
    config(['billing.estimate_checker_binary' => $binary]);
    // October too: two estimates in a row, the second still on the June–August average.
    app(EstimationService::class)->estimate($this->connection, Carbon::parse('2026-10-01'), $this->admin);

    $this->artisan('billing:check-estimates')->expectsOutputToContain('Estimate check: 2 checked, 0 to look at')->assertSuccessful();

    // Changed in the database, outside the app: September's 12 m³ became 13. October's estimate started from
    // September's reading, so it is a cubic metre off too.
    DB::table('meter_readings')->where('id', $this->september->meter_reading_id)->update(['reading_value' => '49.0000']);
    $this->artisan('billing:check-estimates')->expectsOutputToContain('2 to look at')->assertSuccessful();

    expect(DB::table('estimate_check_findings')->orderBy('meter_reading_id')->get(['kind', 'app_value', 'checker_value'])->map(fn ($f) => (array) $f)->all())->toBe([
        ['kind' => 'different', 'app_value' => '49.0000', 'checker_value' => '48.0000'],
        ['kind' => 'different', 'app_value' => '60.0000', 'checker_value' => '61.0000'],
    ]);
});
