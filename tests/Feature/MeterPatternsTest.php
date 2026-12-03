<?php

use App\Health\DataHealth;
use App\Health\DataHealthScanner;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\DataHealthRun;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\DataHealthReport;
use App\Queries\MeterHistoryExport;
use App\Services\DataHealthService;
use App\Services\MeterPatternService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * Meter histories for meter-patterns (belbur-aqua-rust), and what it finds shown on the data health page.
 * With METER_PATTERNS_BINARY set to a built meter-patterns, the whole run is tested against bills the real
 * billing code made.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Flat', 'effective_from' => '2025-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    // A meter read each month from January 2026 with these readings (it started at 1000).
    $this->meter = function (array $readings) use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "MP-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "MP-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2025-01-01']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "MP-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2025-01-01', 'initial_reading' => '1000.0000', 'created_by' => $this->admin->id]);
        foreach (array_values($readings) as $i => $value) {
            $month = Carbon::parse('2026-01-01')->addMonths($i);
            app(ReadingService::class)->record($installation, $month, $month->copy()->day(28), $value, $this->admin);
        }

        return $installation;
    };
});

it('exports each active meter\'s billing history, oldest first, with no customer data', function () {
    $meter = ($this->meter)(['1015', '1030', '1045']);
    $retired = ($this->meter)(['1010']);
    $retired->update(['removed_at' => '2026-03-01']);

    $stream = fopen('php://memory', 'w+b');
    expect(app(MeterHistoryExport::class)->write($stream))->toBe(1);
    rewind($stream);
    $json = (string) stream_get_contents($stream);
    $export = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($export['format'])->toBe(1)
        ->and($export['installations'][0])->toMatchArray(['installation_id' => $meter->id, 'reference' => 'MP-CON-1 / meter MP-M-1', 'zone' => null])
        ->and($export['installations'][0]['bills'])->toBe([
            ['period' => '2026-01-01', 'previous' => '1000.0000', 'reading' => '1015.0000', 'months' => 1, 'estimated' => false],
            ['period' => '2026-02-01', 'previous' => '1015.0000', 'reading' => '1030.0000', 'months' => 1, 'estimated' => false],
            ['period' => '2026-03-01', 'previous' => '1030.0000', 'reading' => '1045.0000', 'months' => 1, 'estimated' => false],
        ])
        ->and($json)->not->toContain('Customer 1')->not->toContain('0712345678');
});

it('keeps what meter-patterns found and shows it on the data health page, replacing the last run', function () {
    $meter = ($this->meter)(['1015', '1030']);
    $finding = fn (string $kind, int $installation = 0) => [
        'installation_id' => $installation ?: $meter->id, 'connection_id' => $meter->connection_id, 'reference' => 'x',
        'kind' => $kind, 'period' => '2026-02-01', 'detail' => "Detail for {$kind}.", 'evidence' => ['n' => 1],
    ];
    $service = app(MeterPatternService::class);

    expect($service->keep([$finding('sustained_drop'), $finding('steady_climb'), $finding('sustained_drop', 999999)]))->toBe(2);
    $rows = app(DataHealth::class)->get('meter_patterns')->query()->orderBy('record_id')->get();
    expect($rows->pluck('record_id')->all())->toBe([$meter->id.':steady_climb', $meter->id.':sustained_drop'])
        ->and($rows->first()->expected)->toBe('Use rising every month')
        ->and($rows->first()->actual)->toBe('Detail for steady_climb.')
        ->and($rows->first()->reference)->toBe('MP-CON-1 / meter MP-M-1');

    // The next run replaces it: what is no longer found is no longer shown.
    expect($service->keep([$finding('swapped_digits')]))->toBe(1)
        ->and(DB::table('meter_pattern_findings')->pluck('kind')->all())->toBe(['swapped_digits']);

    expect(fn () => $service->keep([['kind' => 'something else']]))->toThrow(RuntimeException::class);
});

it('keeps how much water each finding is about, and lists the most first (meter-patterns 0.2)', function () {
    $first = ($this->meter)(['1015', '1030']);
    $second = ($this->meter)(['1015', '1030']);
    $finding = fn (MeterInstallation $meter, string $kind, mixed $water) => [
        'installation_id' => $meter->id, 'connection_id' => $meter->connection_id, 'reference' => 'x', 'kind' => $kind,
        'period' => '2026-02-01', 'detail' => "Detail for {$kind}.", 'water_at_stake' => $water, 'evidence' => [],
    ];
    $service = app(MeterPatternService::class);

    expect($service->keep([$finding($first, 'guessed_readings', null), $finding($first, 'fell_behind_zone', 7.6),
        $finding($second, 'swapped_digits', 18), $finding($second, 'steady_climb', 2.25)]))->toBe(4);

    $check = app(DataHealth::class)->get('meter_patterns');
    $rows = $check->order(DB::query()->fromSub($check->query(), 'findings'))->get();
    expect($rows->pluck('expected')->all())->toBe([
        'Digits swapped? · about 18.0 m³ in that bill',
        'Use fell; its zone did not · about 7.6 m³ a month',
        'Use rising every month · about 2.3 m³ a month',
        'Same use every month',
    ]);
    // The data health page lists them in that order too.
    expect(app(DataHealthService::class)->findings('meter_patterns')->pluck('record_id')->all())
        ->toBe([$second->id.':swapped_digits', $first->id.':fell_behind_zone', $second->id.':steady_climb', $first->id.':guessed_readings']);

    expect(fn () => $service->keep([$finding($first, 'steady_climb', -1)]))->toThrow(RuntimeException::class)
        ->and(fn () => $service->keep([$finding($first, 'steady_climb', 'lots')]))->toThrow(RuntimeException::class);
});

it('does nothing, and says so, while meter-patterns is not installed', function () {
    config(['data-health.meter_patterns_binary' => '/nonexistent/meter-patterns']);

    $this->artisan('meters:find-patterns')->expectsOutputToContain('meter-patterns is not installed')->assertSuccessful();
    expect(app(MeterPatternService::class)->run())->toBeNull();
});

it('finds swapped digits and a lasting drop in bills the app made (with the real meter-patterns)', function () {
    $binary = getenv('METER_PATTERNS_BINARY');
    if ($binary === false || ! is_executable($binary)) {
        $this->markTestSkipped('METER_PATTERNS_BINARY is not set to a built meter-patterns.');
    }
    config(['data-health.meter_patterns_binary' => $binary]);
    // About 15 m³ a month; October's 1150 was typed 1510.
    $typo = ($this->meter)(['1015', '1030', '1045', '1060', '1075', '1090', '1105', '1120', '1135', '1510']);
    // 12 m³ a month, then 2 since July.
    $drop = ($this->meter)(['1012', '1024', '1036', '1048', '1060', '1072', '1074', '1076', '1078']);
    ($this->meter)(['1012', '1030', '1041', '1060', '1071', '1090', '1099', '1115', '1131', '1144']); // ordinary

    $this->artisan('meters:find-patterns')->expectsOutputToContain('Meter patterns: 2 findings.')->assertSuccessful();

    $found = DB::table('meter_pattern_findings')->orderBy('meter_installation_id')->get();
    expect($found->map(fn ($f) => [$f->meter_installation_id, $f->kind])->all())->toBe([[$typo->id, 'swapped_digits'], [$drop->id, 'sustained_drop']])
        ->and($found[0]->detail)->toStartWith('The October 2026 reading 1510 reads like 1150 with two digits swapped')
        ->and($found[1]->detail)->toStartWith('Use fell from about 12 to about 2 m³ a month in July 2026');
});

it('finds a meter that fell behind its zone, from three bills (with the real meter-patterns)', function () {
    $binary = getenv('METER_PATTERNS_BINARY');
    if ($binary === false || ! is_executable($binary)) {
        $this->markTestSkipped('METER_PATTERNS_BINARY is not set to a built meter-patterns.');
    }
    config(['data-health.meter_patterns_binary' => $binary]);
    // Ten meters in Zone A at about 10 m³ a month; one at 12 that fell to 5 in February and March.
    for ($i = 0; $i < 10; $i++) {
        ($this->meter)(['1010', (string) (1020 + $i % 3), (string) (1031 + $i % 3)])->connection->update(['zone' => 'Zone A']);
    }
    $fell = ($this->meter)(['1012', '1017', '1022']);
    $fell->connection->update(['zone' => 'Zone A']);

    $this->artisan('meters:find-patterns')->assertSuccessful();

    $found = DB::table('meter_pattern_findings')->get();
    expect($found->map(fn ($f) => [$f->meter_installation_id, $f->kind])->all())->toBe([[$fell->id, 'fell_behind_zone']])
        ->and($found[0]->detail)->toStartWith('Use fell from about 12 to about 5 m³ a month in February 2026 while the meters in Zone A as a whole used')
        ->and((float) $found[0]->water_at_stake)->toBeGreaterThan(5.0);
});

it('lists the saved data health report most water first, across scans (not newest first)', function () {
    $big = ($this->meter)(['1015', '1030']);
    $small = ($this->meter)(['1015', '1030']);
    $finding = fn (MeterInstallation $meter, float $water) => [
        'installation_id' => $meter->id, 'connection_id' => $meter->connection_id, 'reference' => 'x', 'kind' => 'fell_behind_zone',
        'period' => '2026-02-01', 'detail' => 'Fell.', 'water_at_stake' => $water, 'evidence' => [],
    ];
    $scan = function () {
        $scanner = app(DataHealthScanner::class);
        $scanner->run($scanner->request());
    };
    $listed = fn () => app(DataHealthReport::class)
        ->findings(DataHealthRun::query()->latest('id')->firstOrFail(), 'meter_patterns')->pluck('record_id')->all();

    app(MeterPatternService::class)->keep([$finding($big, 9.5)]);
    $scan();
    // Next night a smaller one is new: it comes after the bigger one, which was seen first.
    $this->travel(1)->day();
    app(MeterPatternService::class)->keep([$finding($big, 9.5), $finding($small, 1.2)]);
    $scan();

    expect($listed())->toBe([$big->id.':fell_behind_zone', $small->id.':fell_behind_zone']);
});

it('reads bill histories for many meters in a few queries', function () {
    for ($i = 0; $i < 12; $i++) {
        ($this->meter)(['1010', '1020']);
    }
    DB::enableQueryLog();
    $count = app(MeterHistoryExport::class)->write(fopen('php://memory', 'w+b'));

    expect($count)->toBe(12)->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(3);
});
