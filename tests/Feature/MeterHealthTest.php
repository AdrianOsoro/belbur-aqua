<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\Zone;
use App\Queries\MeterHealth;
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
 * Meter health: what the app knows about each meter's health, exported for meter-health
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

it('does nothing, and says so, while meter-health is not installed: the page works without it', function () {
    config(['data-health.meter_health_binary' => '/nonexistent/meter-health']);
    ($this->meter)([10, 11]);

    $this->artisan('meters:health')->expectsOutputToContain('meter-health is not installed')->assertSuccessful();
    expect(app(MeterHealthService::class)->run())->toBeNull()
        ->and(collect(AdminNavigation::groups())->flatMap(fn ($g) => $g['items'])->flatMap(fn ($i) => array_column($i['tabs'] ?? [], 'route'))->all())
        ->toContain('admin.meters.health');
    Livewire::test('admin.meters.meter-health')->assertSee('MH-M-1')->assertSee('No signs found');
});

it('shows age, place and water use, to administrators only, and never calls a meter faulty for its age', function () {
    $old = ($this->meter)([10, 12, 11], 'Zone A', '2015-01-15');
    ($this->meter)([40, 42, 44], 'Zone B', '2026-06-20');
    ($this->meter)([3, 2, 1], 'Zone B', '2025-01-15');
    // Scored for its age alone: not a sign of a fault.
    app(MeterHealthService::class)->keep([healthRow($old, 1, 20, 'watch', [['kind' => 'age', 'points' => 20, 'detail' => 'In service since January 2015.']])]);

    $page = Livewire::test('admin.meters.meter-health')->assertSee('No signs found')->assertDontSee('In service since January 2015.')->assertDontSee('Replace first');
    expect($page->viewData('ages'))->toBe(['Under 6 months' => 1, '6–12 months' => 0, '1–2 years' => 1, '2–3 years' => 0, '3–5 years' => 0, '5–10 years' => 0, 'Over 10 years' => 1])
        ->and($page->viewData('zones')->map(fn ($z) => [$z['name'], $z['meters']])->all())->toBe([['Zone B', 2], ['Zone A', 1]])
        ->and(collect($page->viewData('cards'))->map(fn ($card) => $card['rows']->pluck('meter_number')->all())->all())
        ->toBe([['MH-M-1', 'MH-M-3', 'MH-M-2'], ['MH-M-2', 'MH-M-1', 'MH-M-3'], ['MH-M-3', 'MH-M-1', 'MH-M-2']]);
    $busy = $page->viewData('all')->firstWhere('meter_number', 'MH-M-2');
    expect($busy->average)->toBe(42.0)->and($busy->measured)->toBe(1126.0)->and($busy->use)->toBe([null, null, null, 40.0, 42.0, 44.0]);

    $page->call('seeAll', 'least')->assertSet('order', 'least');
    expect(collect($page->viewData('meters')->items())->pluck('meter_number')->all())->toBe(['MH-M-3', 'MH-M-1', 'MH-M-2']);
    $page->set('zone', 'Zone A');
    expect(collect($page->viewData('meters')->items())->pluck('meter_number')->all())->toBe(['MH-M-1']);
    $page->set('zone', '')->set('search', 'customer 2');
    expect(collect($page->viewData('meters')->items())->pluck('meter_number')->all())->toBe(['MH-M-2']);

    // The spreadsheet: as filtered, no names.
    $page->call('download')->assertFileDownloaded('meter-health-2026-12-03.csv');
    ob_start();
    $page->instance()->download(app(MeterHealth::class))->sendContent();
    $csv = (string) ob_get_clean();
    expect(explode("\n", trim($csv)))->toHaveCount(2)->and($csv)->toContain('MH-M-2,MH-CON-2,"Zone B",2026-06-20,0.5,1126.0,42.0,3,')->not->toContain('Customer 2');

    $this->get('/admin/meters/replace-first')->assertRedirect('/admin/meters/health');
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.meters.health'))->assertForbidden();
});

it('lists the meters that may have a fault, with why, until the fault is gone', function () {
    ($this->meter)([10, 0, 9, 0]);
    $dry = ($this->meter)([10, 9, 0, 0]);
    $fogged = ($this->meter)([10, 9]);
    app(MissedReadingService::class)->report($fogged, Carbon::parse('2026-09-01'), 'DIAL_UNREADABLE', $this->admin);
    $job = app(WorkOrderService::class)->raiseMeterFault(($this->meter)([10, 9])->connection_id, ['title' => 'Faulty'], $this->admin);
    $signs = fn () => Livewire::test('admin.meters.meter-health')->viewData('faulty')->mapWithKeys(fn ($m) => [$m->meter_number => $m->signs])->all();

    // One month without water is not a sign.
    expect($signs())->toBe([
        'MH-M-2' => ['No water measured since September 2026. Stopped meter, or nobody using water?'],
        'MH-M-3' => ['Dial dirty, fogged or unreadable (September 2026).'],
        'MH-M-4' => ['Open job: meter fault ('.$job->number().').'],
    ]);

    app(ReadingService::class)->record($fogged, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), '1030', $this->admin);
    DB::table('work_orders')->where('id', $job->id)->update(['status' => 'DONE', 'completed_at' => now()]);
    $dry->connection->update(['status' => 'DISCONNECTED']);
    expect($signs())->toBe([]);
});

it('dates a meter changed before the app from the change, and leaves the old meter its use', function () {
    $meter = ($this->meter)([], 'Zone A', '2025-01-15');
    $customer = $meter->connection->customer_id;
    DB::table('sheet_events')->insert(['customer_id' => $customer, 'kind' => 'meter', 'happened_on' => '2026-09-05', 'detail' => 'New meter']);
    foreach (['2026-08-01' => 90, '2026-09-01' => 5, '2026-10-01' => 7] as $month => $m3) {
        DB::table('sheet_bills')->insert(['customer_id' => $customer, 'connection_id' => $meter->connection_id, 'billing_period' => $month, 'billed_on' => $month,
            'consumption' => $m3, 'consumption_charge' => 0, 'total_charges' => 0, 'unpaid' => 0, 'created_at' => now()]);
    }

    $shown = app(MeterHealth::class)->meters()->sole();
    expect($shown->since->toDateString())->toBe('2026-09-05')->and($shown->average)->toBe(6.0)->and($shown->months)->toBe(2);

    // The Meters page says the same, and orders by it.
    ($this->meter)([], 'Zone A', '2026-03-10');
    $listed = Livewire::test('admin.meters.meters')->set('sort', 'oldest')->assertSee('Sep 2026')->assertDontSee('Jan 2025')->viewData('meters');
    expect(collect($listed->items())->pluck('meter_number')->all())->toBe(['MH-M-2', 'MH-M-1']);

    // Changed again in the app: the new meter counts from its own first day.
    $meter->update(['removed_at' => '2026-11-10']);
    MeterInstallation::create(['connection_id' => $meter->connection_id, 'meter_id' => Meter::create(['meter_number' => 'MH-NEW', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-11-10', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    expect(app(MeterHealth::class)->meters()->firstWhere('meter_number', 'MH-NEW')->since->toDateString())->toBe('2026-11-10');
});

it('works out every meter in a few queries', function () {
    for ($i = 0; $i < 8; $i++) {
        ($this->meter)([10, 11]);
    }
    DB::enableQueryLog();
    expect(app(MeterHealth::class)->meters())->toHaveCount(8)->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(8);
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

it('says since when a meter has measured nothing, also when that began before the months shown', function () {
    $long = ($this->meter)([5, 0, 0, 0, 0]);
    $wet = ($this->meter)([5, 0, 5, 5, 5]);
    // Three more bills for the other meter move the months shown on: all of the dry meter's are now without water.
    foreach (['2026-12-01', '2027-01-01', '2027-02-01', '2027-03-01'] as $i => $month) {
        $this->travelTo(Carbon::parse($month)->day(28));
        app(ReadingService::class)->record($wet, Carbon::parse($month), Carbon::parse($month)->day(28), (string) (1025 + $i * 5), $this->admin);
    }

    $meters = app(MeterHealth::class)->meters()->keyBy('installation_id');
    expect($meters[$long->id]->signs)->toBe(['No water measured since August 2026. Stopped meter, or nobody using water?'])
        ->and($meters[$wet->id]->signs)->toBe([])
        ->and($meters[$wet->id]->use)->toBe([5.0, 5.0, 5.0, 5.0, 5.0, 5.0]);
});
