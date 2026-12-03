<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\Zone;
use App\Queries\MeterHealthExport;
use App\Services\EstimationService;
use App\Services\MeterHealthService;
use App\Services\MissedReadingService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\WorkOrderService;
use App\Support\AdminNavigation;
use App\Support\SwapPrompts;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Meters to replace first: what the app knows about each meter's health, exported for meter-health
 * (belbur-aqua-rust), the scores kept, and the page. With METER_HEALTH_BINARY set to a built meter-health, the
 * whole run is tested on readings, missed readings, jobs and bills made through the app's own services.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Flat', 'effective_from' => '2025-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    foreach (['Zone A', 'Zone B'] as $zone) {
        Zone::query()->firstOrCreate(['name' => $zone]);
    }
    $n = 0;
    // A meter in a zone, fitted on $since, read each month from July 2026 with this use (m³ a month, null: not read).
    $this->meter = function (array $uses, string $zone = 'Zone A', string $since = '2026-01-15') use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "MH-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "MH-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => $since, 'zone' => $zone]);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "MH-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => $since, 'initial_reading' => '1000.0000', 'created_by' => $this->admin->id]);
        $value = 1000;
        foreach (array_values($uses) as $i => $used) {
            if ($used === null) {
                continue;
            }
            $month = Carbon::parse('2026-07-01')->addMonths($i);
            $value += $used;
            app(ReadingService::class)->record($installation, $month, $month->copy()->day(28), (string) $value, $this->admin);
        }

        return $installation;
    };
});

it('exports each installed meter with its bills, walk-list reasons, jobs and questions, and no customer data', function () {
    $meter = ($this->meter)([10, 11]);
    // A meter check before this meter was recorded on the connection belongs to the meter before it.
    $before = app(WorkOrderService::class)->create(['type' => 'METER_CHECK', 'title' => 'Old meter', 'connection_id' => $meter->connection_id], $this->admin);
    DB::table('work_orders')->where('id', $before->id)->update(['created_at' => $meter->created_at->copy()->subDay()]);
    $check = app(WorkOrderService::class)->create(['type' => 'METER_CHECK', 'title' => 'Re-read', 'connection_id' => $meter->connection_id], $this->admin);
    app(WorkOrderService::class)->create(['type' => 'LEAK', 'title' => 'Leak', 'connection_id' => $meter->connection_id], $this->admin);
    app(MissedReadingService::class)->report($meter, Carbon::parse('2026-09-01'), 'DIAL_UNREADABLE', $this->admin);
    SwapPrompts::record($this->admin->id, $meter->connection_id, $meter->id, 'online', '1245', '1425', '1425');
    $retired = ($this->meter)([10]);
    $retired->update(['removed_at' => '2026-08-01']);

    $stream = fopen('php://memory', 'w+b');
    expect(app(MeterHealthExport::class)->write($stream))->toBe(1);
    rewind($stream);
    $json = (string) stream_get_contents($stream);
    $export = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($export['format'])->toBe(1)->and($export['as_of'])->toBe('2026-12-03')
        ->and($export['installations'][0])->toMatchArray([
            'installation_id' => $meter->id, 'meter_id' => $meter->meter_id, 'reference' => 'MH-CON-1 / meter MH-M-1', 'zone' => 'Zone A',
            'first_seen' => '2026-01-15', 'last_paid' => null,
            'missed' => [['period' => '2026-09-01', 'reason' => 'DIAL_UNREADABLE']],
            'jobs' => [['number' => $check->number(), 'opened' => '2026-12-03', 'type' => 'METER_CHECK', 'status' => 'OPEN', 'automatic' => false]],
            'swap_prompts' => [['on' => '2026-12-03', 'outcome' => 'corrected']],
        ])
        ->and($export['installations'][0]['bills'])->toBe([
            ['period' => '2026-07-01', 'previous' => '1000.0000', 'reading' => '1010.0000', 'months' => 1, 'estimated' => false],
            ['period' => '2026-08-01', 'previous' => '1010.0000', 'reading' => '1021.0000', 'months' => 1, 'estimated' => false],
        ])
        ->and($json)->not->toContain('Customer 1')->not->toContain('0712345678');
});

it('reads every meter in a few queries', function () {
    for ($i = 0; $i < 12; $i++) {
        ($this->meter)([10, 11]);
    }
    DB::enableQueryLog();
    $count = app(MeterHealthExport::class)->write(fopen('php://memory', 'w+b'));

    expect($count)->toBe(12)->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(8);
});

/** A meter as meter-health 0.1 reports it. */
function healthRow(MeterInstallation $meter, int $rank, int $score, string $band, array $reasons = []): array
{
    return ['rank' => $rank, 'installation_id' => $meter->id, 'connection_id' => $meter->connection_id, 'meter_id' => $meter->meter_id,
        'reference' => 'x', 'zone' => 'Zone A', 'score' => $score, 'band' => $band, 'months_of_bills' => 2,
        'history_from' => '2026-07-01', 'history_to' => '2026-08-01', 'age_years' => 0.9, 'reasons' => $reasons];
}

it('keeps the scores, replacing the last run, and keeps the old ones when a report cannot be read', function () {
    $first = ($this->meter)([10, 11]);
    $second = ($this->meter)([10, 11]);
    $service = app(MeterHealthService::class);
    $broken = ['kind' => 'reported_faulty', 'points' => 50, 'detail' => 'Reported broken or stopped on the walk list in November 2026.'];

    expect($service->keep([healthRow($first, 1, 50, 'replace_first', [$broken]), healthRow($second, 2, 0, 'none')]))->toBe(['scored' => 2, 'replace_first' => 1]);
    expect(DB::table('meter_health_scores')->orderBy('rank')->pluck('score', 'meter_installation_id')->all())->toBe([$first->id => 50, $second->id => 0]);

    // A meter taken off since the export is not kept; the next run replaces the last.
    $second->update(['removed_at' => '2026-12-01']);
    expect($service->keep([healthRow($second, 1, 20, 'watch'), healthRow($first, 2, 0, 'none')]))->toBe(['scored' => 1, 'replace_first' => 0])
        ->and(DB::table('meter_health_scores')->pluck('score', 'meter_installation_id')->all())->toBe([$first->id => 0]);

    foreach ([['score' => 101], ['band' => 'urgent'], ['reasons' => [['kind' => 'astrology', 'points' => 5, 'detail' => 'x']]], ['history_from' => 'July']] as $bad) {
        expect(fn () => $service->keep([array_merge(healthRow($first, 1, 50, 'replace_first'), $bad)]))->toThrow(RuntimeException::class);
    }
    expect(DB::table('meter_health_scores')->count())->toBe(1);
});

it('does nothing, and says so, while meter-health is not installed: no menu item, the page says why', function () {
    config(['data-health.meter_health_binary' => '/nonexistent/meter-health']);

    $this->artisan('meters:health')->expectsOutputToContain('meter-health is not installed')->assertSuccessful();
    expect(app(MeterHealthService::class)->run())->toBeNull()
        ->and(collect(AdminNavigation::groups())->flatMap(fn ($g) => $g['items'])->flatMap(fn ($i) => array_column($i['tabs'] ?? [], 'route'))->all())
        ->not->toContain('admin.meters.health');
    Livewire::test('admin.meters.meter-health')->assertSee('meter-health is not installed, so no meters are scored.');
});

it('shows the list to administrators only, with the reasons, the count by zone and how much history there is', function () {
    $broken = ($this->meter)([10, 11, 9]);
    $fine = ($this->meter)([10, 11, 9], 'Zone B');
    $short = ($this->meter)([10], 'Zone B');
    app(MeterHealthService::class)->keep([
        ['months_of_bills' => 3] + healthRow($broken, 1, 50, 'replace_first', [['kind' => 'reported_faulty', 'points' => 50, 'detail' => 'Reported broken or stopped on the walk list in November 2026.']]),
        ['zone' => 'Zone B', 'months_of_bills' => 3] + healthRow($fine, 2, 0, 'none'),
        ['zone' => 'Zone B', 'months_of_bills' => 1] + healthRow($short, 3, 0, 'none'),
    ]);

    $page = Livewire::test('admin.meters.meter-health')
        ->assertSeeText('+50 Reported broken or stopped on the walk list in November 2026.')
        ->assertSee('They rest on 3 months of bills for the typical meter')
        ->assertSee('1 meter has fewer than 3 months')
        ->assertSeeInOrder(['MH-M-1', 'MH-M-2', 'MH-M-3']);
    // By zone: Zone A has the one to replace first.
    expect($page->viewData('zones')->map(fn ($z) => [$z->zone, (int) $z->meters, (int) $z->replace_first])->all())->toBe([['Zone A', 1, 1], ['Zone B', 2, 0]]);
    $page->set('band', 'replace_first')->assertSee('MH-M-1')->assertDontSee('MH-M-2');
    $page->set('band', '')->set('zone', 'Zone B')->assertSee('MH-M-2')->assertDontSee('MH-M-1');

    // The spreadsheet: every meter (as filtered), no names.
    $page->set('zone', '')->call('download')->assertFileDownloaded('meters-to-replace-first-2026-12-03.csv');
    ob_start();
    $page->instance()->download()->sendContent();
    $csv = (string) ob_get_clean();
    expect(explode("\n", trim($csv)))->toHaveCount(4)
        ->and($csv)->toContain('1,MH-M-1,MH-CON-1,"Zone A",50,"Replace first",2026-01-15')
        ->and($csv)->not->toContain('Customer 1');

    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.meters.health'))->assertForbidden();
});

it('ranks meters on readings, walk-list reports, jobs and bills made by the app (with the real meter-health)', function () {
    $binary = getenv('METER_HEALTH_BINARY');
    if ($binary === false || ! is_executable($binary)) {
        $this->markTestSkipped('METER_HEALTH_BINARY is not set to a built meter-health.');
    }
    config(['data-health.meter_health_binary' => $binary]);
    // Ten ordinary meters in Zone A at about 10 m³ a month, July to November.
    for ($i = 0; $i < 10; $i++) {
        ($this->meter)([10, 9 + $i % 3, 10, 11 - $i % 2, 10]);
    }
    // Reported broken on the walk list in November (which raises a meter fault job): replace first.
    $broken = ($this->meter)([10, 11, 9, 10, null]);
    app(MissedReadingService::class)->report($broken, Carbon::parse('2026-11-01'), 'METER_BROKEN', $this->admin);
    // The dial stopped after August; the customer still pays.
    $stuck = ($this->meter)([9, 10, 0, 0, 0]);
    app(PaymentService::class)->recordAndAllocate($stuck->connection->customer, null, '500.00', 'CASH', Carbon::parse('2026-11-20 10:00', 'Africa/Nairobi'), $this->admin, 'MH-PAY-1');
    // Use falling month after month while the zone's did not.
    $slowing = ($this->meter)([14, 12, 10, 8, 6]);
    // A fogged dial in October, billed on an estimate; and an old meter.
    $fogged = ($this->meter)([10, 11, 9], 'Zone A', '2017-01-10');
    app(MissedReadingService::class)->report($fogged, Carbon::parse('2026-10-01'), 'DIAL_UNREADABLE', $this->admin);
    $estimate = app(EstimationService::class)->estimate($fogged->connection, Carbon::parse('2026-10-01'), $this->admin);
    app(ReadingService::class)->record($fogged, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-28'), (string) ((int) $estimate->current_reading + 10), $this->admin);

    $this->artisan('meters:health')->expectsOutputToContain('Meter health: 14 meters scored, 1 to replace first.')->assertSuccessful();

    $scores = DB::table('meter_health_scores')->orderBy('rank')->get()->keyBy('meter_installation_id');
    $reasons = fn (MeterInstallation $m) => collect(json_decode((string) $scores[$m->id]->reasons, true))->pluck('kind')->all();
    expect($scores->keys()->take(4)->all())->toBe([$broken->id, $fogged->id, $stuck->id, $slowing->id])
        ->and($scores[$broken->id]->band)->toBe('replace_first')
        ->and($reasons($broken))->toBe(['reported_faulty'])
        ->and(json_decode((string) $scores[$broken->id]->reasons, true)[0]['detail'])->toStartWith('Reported broken or stopped on the walk list in November 2026; meter fault job JOB-')
        ->and($reasons($fogged))->toBe(['age', 'could_not_be_read'])
        ->and(json_decode((string) $scores[$fogged->id]->reasons, true)[1]['detail'])->toBe('Could not be read in 1 month: dial dirty, fogged or unreadable (October 2026). That month was billed on an estimate.')
        ->and($reasons($stuck))->toBe(['stuck'])
        ->and(json_decode((string) $scores[$stuck->id]->reasons, true)[0]['detail'])->toContain('the account has been paid since')
        ->and($reasons($slowing))->toBe(['fell_against_zone'])
        ->and((int) $scores->last()->score)->toBe(0);
    expect(DB::table('automation_runs')->where('automation', 'meters:health')->value('summary'))->toBe('Meter health: 14 meters scored, 1 to replace first.');
});
