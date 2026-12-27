<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\Zone;
use App\Queries\BillReviewExport;
use App\Queries\BillTextInbox;
use App\Queries\MeterReadings;
use App\Services\BillingPeriodService;
use App\Services\BillReviewService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

/*
 * The month's bills ranked by what is at stake if they are wrong (bill-review from belbur-aqua-rust), shown on the
 * billing run and marked on Bill texts to approve. With BILL_REVIEW_BINARY set to a built bill-review, the whole
 * run is tested against bills the app's ReadingService and BillingService made.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['queue.default' => 'sync', 'sms.bill_review' => true, 'sms.send.bill_issued' => true, 'billing.reading_cutoff_day' => 25,
        'billing.bill_review_binary' => '/nonexistent/bill-review']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Flat', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->dir = storage_path('framework/testing/bill-review-'.uniqid());
    File::ensureDirectoryExists($this->dir);
    $n = 0;
    // A meter read each month from April 2026 with these readings (it started at 0), in a zone.
    $this->meter = function (array $readings, string $zone = 'Zone A') use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "BR-{$n}", 'name' => "Review Customer {$n}", 'status' => 'ACTIVE', 'phone' => '07120001'.str_pad((string) $n, 2, '0', STR_PAD_LEFT)]);
        $connection = Connection::create(['connection_number' => "BR-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01', 'zone' => $zone]);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "BR-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        foreach (array_values($readings) as $i => $value) {
            $month = Carbon::parse('2026-04-01')->addMonths($i);
            $this->travelTo($month->copy()->addDays(5));
            app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), (string) $value, $this->admin, photoPath: 'readings/dial.jpg');
        }

        return $installation;
    };
    $this->october = CarbonImmutable::parse('2026-10-01');
    // A stand-in bill-review that prints what the test wrote and exits as told.
    $this->fakeTool = function (array|string $report, int $exit = 1): string {
        file_put_contents($this->dir.'/report.json', is_string($report) ? $report : json_encode($report));
        $path = $this->dir.'/bill-review';
        file_put_contents($path, "#!/bin/sh\ncat > /dev/null\ncat '{$this->dir}/report.json'\nexit {$exit}\n");
        chmod($path, 0755);
        config(['billing.bill_review_binary' => $path]);

        return $path;
    };
    $this->billFor = fn (MeterInstallation $meter, string $period = '2026-10-01'): Bill => Bill::query()
        ->where('connection_id', $meter->connection_id)->whereDate('billing_period', $period)->firstOrFail();
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('exports the month\'s bills with each connection\'s earlier bills, in cents, with no names or phones', function () {
    $meter = ($this->meter)([8, 16, 24, 32, 40, 48, 89]);
    $export = app(BillReviewExport::class)->export($this->october);
    $json = json_encode($export, JSON_THROW_ON_ERROR);
    $october = ($this->billFor)($meter);

    expect($export['format'])->toBe(1)->and($export['period'])->toBe('2026-10-01')
        ->and($export['bills'])->toHaveCount(1)
        ->and($export['bills'][0])->toMatchArray([
            'bill_id' => $october->id, 'connection_id' => $meter->connection_id, 'zone' => 'Zone A', 'category' => 'DOMESTIC', 'active' => true,
            'months' => 1, 'previous_reading' => '48.0000', 'consumption' => '41.0000', 'total_cents' => 410000, 'estimated' => false,
        ])
        ->and(array_column($export['bills'][0]['earlier'], 'period'))->toBe(['2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01'])
        ->and($export['bills'][0]['earlier'][0])->toBe(['period' => '2026-04-01', 'months' => 1, 'consumption' => '8.0000', 'total_cents' => 80000, 'estimated' => false])
        ->and($json)->not->toContain('Review Customer')->not->toContain('0712000101')->not->toContain('BR-CON');

    // A void bill is neither reviewed nor history.
    $october->update(['status' => 'VOID']);
    expect(app(BillReviewExport::class)->export($this->october)['bills'])->toBe([]);
});

it('does nothing, and says so, while bill-review is not installed: both pages are as before', function () {
    ($this->meter)([8, 16, 24, 32, 40, 48, 89]);

    $this->artisan('billing:review-bills')->expectsOutputToContain('bill-review is not installed')->assertSuccessful();
    expect(app(BillReviewService::class)->run($this->october))->toBeNull()
        ->and(DB::table('bill_reviews')->count())->toBe(0)
        ->and(DB::table('automation_runs')->where('automation', 'billing:review-bills')->count())->toBe(0);
    Livewire::test('admin.billing.billing-run')->set('month', '2026-10')->assertDontSee('Bills worth checking first');
    Livewire::test('admin.messages.bill-texts')->set('month', '2026-10')->assertDontSee('worth checking first')->assertDontSee('Riskiest first');
});

it('keeps a good report, lists it on the billing run, and marks the held texts on Bill texts, riskiest first on request', function () {
    // The walk list: Zone A, then Zone B.
    Zone::query()->create(['name' => 'Zone A', 'sort_order' => 10]);
    Zone::query()->create(['name' => 'Zone B', 'sort_order' => 20]);
    $high = ($this->meter)([8, 16, 24, 32, 40, 48, 89], 'Zone B');
    $low = ($this->meter)([14, 28, 42, 56, 70, 84, 87], 'Zone A');
    ($this->meter)([10, 20, 30, 40, 50, 60, 70], 'Zone A');
    [$highBill, $lowBill] = [($this->billFor)($high), ($this->billFor)($low)];
    $this->travelTo(Carbon::parse('2026-10-12 09:00', 'Africa/Nairobi'));
    ($this->fakeTool)(['format' => 1, 'period' => '2026-10-01', 'bills_reviewed' => 3, 'flagged' => 2, 'bills' => [
        ['bill_id' => $highBill->id, 'connection_id' => $high->connection_id, 'at_stake_cents' => 330000, 'reasons' => [
            ['kind' => 'high_use', 'detail' => 'Used about 8 m³ a month in its last 6 read bills; this bill is for 41 m³. Check the reading before the text goes out.', 'at_stake_cents' => 330000],
        ]],
        ['bill_id' => $lowBill->id, 'connection_id' => $low->connection_id, 'at_stake_cents' => 110000, 'reasons' => [
            ['kind' => 'low_use', 'detail' => 'Used about 14 m³ a month; this bill is for 3 m³. Check the reading before the text goes out.', 'at_stake_cents' => 110000],
        ]],
    ]]);

    $this->artisan('billing:review-bills', ['--month' => '2026-10'])
        ->expectsOutputToContain('Bill review: October 2026: 3 bills reviewed, 2 worth checking first.')->assertSuccessful();

    expect(DB::table('bill_review_findings')->orderBy('rank')->pluck('bill_id')->all())->toBe([$highBill->id, $lowBill->id])
        ->and(DB::table('bill_review_findings')->where('bill_id', $highBill->id)->value('at_stake'))->toBe('3300.00')
        ->and(DB::table('automation_runs')->where('automation', 'billing:review-bills')->value('failed'))->toBeFalse();

    Livewire::test('admin.billing.billing-run')->set('month', '2026-10')
        ->assertSee('Bills worth checking first · October 2026')
        ->assertSeeInOrder(['Review Customer 1', 'KES 3,300', 'this bill is for 41 m', 'Waiting for approval', 'Review Customer 2', 'KES 1,100'])
        ->assertSeeInOrder(['3 bills,', '2 worth checking first.']);

    // Bill texts: marked, in street order (Zone A first) until asked for the riskiest first.
    Livewire::test('admin.messages.bill-texts')->set('month', '2026-10')
        ->assertSee('2 texts here are marked')
        ->assertSee('Worth checking first')
        ->assertSeeInOrder(['Review Customer 2', 'Review Customer 3', 'Review Customer 1'])
        ->set('order', 'risk')
        ->assertSeeInOrder(['Review Customer 1', 'Review Customer 2', 'Review Customer 3'])
        ->assertSee('Street order');
    $rows = collect(app(BillTextInbox::class)->paginate('2026-10', riskFirst: true)->items());
    expect($rows->pluck('review_rank')->all())->toBe([1, 2, null])
        ->and($rows[0]->review_reasons[0]['kind'])->toBe('high_use');
});

it('stops showing a finding once its bill is corrected: it spoke of figures the bill no longer has', function () {
    $high = ($this->meter)([8, 16, 24, 32, 40, 48, 89]);
    $bill = ($this->billFor)($high);
    ($this->fakeTool)(['format' => 1, 'period' => '2026-10-01', 'bills_reviewed' => 1, 'flagged' => 1, 'bills' => [
        ['bill_id' => $bill->id, 'connection_id' => $high->connection_id, 'at_stake_cents' => 330000, 'reasons' => [
            ['kind' => 'high_use', 'detail' => 'Check the reading.', 'at_stake_cents' => 330000],
        ]],
    ]]);
    app(BillReviewService::class)->run($this->october);
    expect(app(BillReviewService::class)->findings($this->october))->toHaveCount(1);

    $bill->update(['consumption' => '9.0000', 'total_charges' => '900.00']);

    expect(app(BillReviewService::class)->findings($this->october))->toHaveCount(0)
        ->and(app(BillReviewService::class)->changedSince($this->october))->toBe(1)
        ->and(app(BillTextInbox::class)->markedCount('2026-10'))->toBe(0);
    Livewire::test('admin.billing.billing-run')->set('month', '2026-10')->assertSee('1 bill was corrected since and is left out until the next check.');
});

it('refuses a report with anything out of place, and keeps the last good one', function (Closure $spoil) {
    $high = ($this->meter)([8, 16, 24, 32, 40, 48, 89]);
    $other = ($this->meter)([10, 20, 30, 40, 50, 60, 70]);
    $bills = [($this->billFor)($high), ($this->billFor)($other)];
    $good = ['format' => 1, 'period' => '2026-10-01', 'bills_reviewed' => 2, 'flagged' => 2, 'bills' => [
        ['bill_id' => $bills[0]->id, 'connection_id' => $high->connection_id, 'at_stake_cents' => 330000, 'reasons' => [
            ['kind' => 'high_use', 'detail' => 'Check the reading.', 'at_stake_cents' => 330000],
            ['kind' => 'total_jump', 'detail' => 'Check the charges.', 'at_stake_cents' => 1000],
        ]],
        ['bill_id' => $bills[1]->id, 'connection_id' => $other->connection_id, 'at_stake_cents' => 500, 'reasons' => [
            ['kind' => 'zone_low', 'detail' => 'Check the reading.', 'at_stake_cents' => 500],
        ]],
    ]];
    ($this->fakeTool)($good);
    app(BillReviewService::class)->run($this->october);
    $before = DB::table('bill_review_findings')->orderBy('rank')->get(['bill_id', 'rank', 'at_stake'])->toArray();
    expect($before)->toHaveCount(2);

    ($this->fakeTool)($spoil($good, $bills));
    $this->artisan('billing:review-bills', ['--month' => '2026-10'])->assertFailed();

    expect(DB::table('bill_review_findings')->orderBy('rank')->get(['bill_id', 'rank', 'at_stake'])->toArray())->toEqual($before)
        ->and(DB::table('automation_runs')->where('automation', 'billing:review-bills')->orderByDesc('id')->value('summary'))
        ->toContain('bill-review gave a report this app cannot read');
})->with([
    'not JSON' => [fn (array $r) => 'Segmentation fault'],
    'another format' => [fn (array $r) => ['format' => 2] + $r],
    'another month' => [fn (array $r) => ['period' => '2026-09-01'] + $r],
    'not every bill reviewed' => [fn (array $r) => ['bills_reviewed' => 1] + $r],
    'fewer flagged than listed' => [fn (array $r) => ['flagged' => 1] + $r],
    'a bill that was not sent' => [function (array $r) {
        $r['bills'][1]['bill_id'] = 999999;

        return $r;
    }],
    'the wrong connection' => [function (array $r) {
        $r['bills'][1]['connection_id'] = $r['bills'][0]['connection_id'];

        return $r;
    }],
    'a bill listed twice' => [function (array $r) {
        $r['bills'][1] = $r['bills'][0];

        return $r;
    }],
    'out of order' => [function (array $r) {
        $r['bills'] = array_reverse($r['bills']);

        return $r;
    }],
    'a stake that is not its largest reason\'s' => [function (array $r) {
        $r['bills'][0]['at_stake_cents'] = 330001;

        return $r;
    }],
    'money as a float' => [function (array $r) {
        $r['bills'][1]['at_stake_cents'] = 5.5;
        $r['bills'][1]['reasons'][0]['at_stake_cents'] = 5.5;

        return $r;
    }],
    'an unknown kind' => [function (array $r) {
        $r['bills'][1]['reasons'][0]['kind'] = 'customer_is_lying';

        return $r;
    }],
    'no reasons' => [function (array $r) {
        $r['bills'][1]['reasons'] = [];

        return $r;
    }],
    'an empty detail' => [function (array $r) {
        $r['bills'][1]['reasons'][0]['detail'] = ' ';

        return $r;
    }],
]);

it('keeps the last good review when bill-review fails, and logs the failure', function () {
    ($this->meter)([8, 16, 24, 32, 40, 48, 89]);
    ($this->fakeTool)('', 2);

    $this->artisan('billing:review-bills', ['--month' => '2026-10'])->assertFailed();
    expect(DB::table('automation_runs')->where('automation', 'billing:review-bills')->value('summary'))->toContain('bill-review failed (exit 2)');

    // From the billing run, the failure is said and the page carries on.
    Livewire::test('admin.billing.billing-run')->set('month', '2026-10')->call('reviewBills')
        ->assertDispatched('toast', type: 'error', message: 'The check could not finish, so the last one is kept. System health shows why.');
});

it('reviews the open month, and the month before while it is not closed', function () {
    // On 12 November the October round is being read (readings close on the 25th): October, and September until it is closed.
    $this->travelTo(Carbon::parse('2026-11-12 09:00', 'Africa/Nairobi'));
    expect(array_map(fn ($m) => $m->format('Y-m'), app(BillReviewService::class)->openMonths()))->toBe(['2026-09', '2026-10']);
    app(BillingPeriodService::class)->close(CarbonImmutable::parse('2026-09-01'), $this->admin);
    expect(array_map(fn ($m) => $m->format('Y-m'), app(BillReviewService::class)->openMonths()))->toBe(['2026-10']);
    $this->artisan('billing:review-bills', ['--month' => '2026-13'])->assertFailed();
});

it('ranks bills the app made, riskiest first, with the reasons in words (with the real bill-review)', function () {
    $binary = getenv('BILL_REVIEW_BINARY');
    if ($binary === false || ! is_executable($binary)) {
        $this->markTestSkipped('BILL_REVIEW_BINARY is not set to a built bill-review.');
    }
    config(['billing.bill_review_binary' => $binary]);
    // Twelve ordinary customers in Zone A at 10 m³ a month.
    for ($i = 0; $i < 12; $i++) {
        ($this->meter)([10, 20, 30, 40, 50, 60, 70 + $i % 2]);
    }
    // About 8 m³ a month, then October's reading 89 (41 m³): a misread digit, or a leak.
    $high = ($this->meter)([8, 16, 24, 32, 40, 48, 89]);
    // About 14 m³ a month, then nothing in October on a connection that is on.
    $zero = ($this->meter)([14, 28, 42, 56, 70, 84, 84]);
    $this->travelTo(Carbon::parse('2026-10-12 09:00', 'Africa/Nairobi'));

    $this->artisan('billing:review-bills', ['--month' => '2026-10'])
        ->expectsOutputToContain('Bill review: October 2026: 14 bills reviewed, 2 worth checking first.')->assertSuccessful();

    $found = app(BillReviewService::class)->findings($this->october);
    expect($found->pluck('bill_id')->all())->toBe([($this->billFor)($high)->id, ($this->billFor)($zero)->id])
        // KES 4,100 against a usual KES 800; KES 1,400 usual against KES 0.
        ->and($found->pluck('at_stake')->all())->toBe(['3300.00', '1400.00'])
        ->and(array_column($found[0]->reasons, 'kind'))->toBe(['high_use', 'zone_high'])
        ->and($found[0]->reasons[0]['detail'])->toBe('Used about 8 m³ a month in its last 6 read bills; this bill is for 41 m³ (KES 4,100, about KES 3,300 more than its usual bill). Check the reading before the text goes out.')
        ->and(array_column($found[1]->reasons, 'kind'))->toContain('zero_use');

    Livewire::test('admin.messages.bill-texts')->set('month', '2026-10')->set('order', 'risk')
        ->assertSee('2 texts here are marked')
        ->assertSeeInOrder(['Review Customer 13', 'Review Customer 14', 'Review Customer 1']);
});

/** Bills from the Google Sheet for the months before the app, oldest first, ending the month before October 2026. */
function sheetBills(MeterInstallation $meter, array $used): void
{
    foreach (array_values($used) as $i => $m3) {
        $month = CarbonImmutable::parse('2026-10-01')->subMonths(count($used) - $i);
        DB::table('sheet_bills')->insert(['customer_id' => $meter->connection->customer_id, 'connection_id' => $meter->connection_id, 'billing_period' => $month->toDateString(),
            'billed_on' => $month->addMonth()->toDateString(), 'consumption' => $m3, 'consumption_charge' => $m3 * 100, 'total_charges' => $m3 * 100, 'unpaid' => 0, 'created_at' => now()]);
    }
}

/** A first bill in the app, for October 2026, of this much water. */
function firstBill(MeterInstallation $meter, string $used, User $admin): Bill
{
    test()->travelTo(Carbon::parse('2026-10-28 09:00', 'Africa/Nairobi'));
    app(ReadingService::class)->record($meter, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), $used, $admin, photoPath: 'readings/dial.jpg');

    return Bill::query()->where('connection_id', $meter->connection_id)->whereDate('billing_period', '2026-10-01')->sole();
}

it('compares a first bill in the app with the Google Sheet\'s bills from before it', function (array $sheet, string $used, ?string $reason, ?float $usual) {
    $meter = ($this->meter)([]);
    sheetBills($meter, $sheet);
    $bill = firstBill($meter, $used, $this->admin);
    $inbox = app(BillTextInbox::class);
    $row = collect($inbox->paginate('2026-10')->items())->first();

    expect($inbox->reviewReason($bill))->toBe($reason)->and($inbox->usualUse($bill))->toBe($usual)
        // The list, and its groups, say the same as the bill alone.
        ->and($row->usual === null ? null : (float) $row->usual)->toBe($usual)
        ->and($inbox->groupCounts('2026-10'))->toMatchArray($reason === null ? ['ready' => 1, 'check' => 0] : ['check' => 1, 'ready' => 0])
        // Only marked: nobody is sent back to the meter by the Sheet's figures.
        ->and(DB::table('work_orders')->count())->toBe(0);
})->with([
    'as usual' => [[40, 10, 11, 12], '12', null, 11.0], // the latest three
    'high' => [[10, 10, 10], '18', 'high', 10.0],
    'low' => [[10, 10, 10], '4', 'low', 10.0],
    'nothing used' => [[10, 10, 10], '0', 'zero', 10.0],
    'a meter changed in the Sheet is no usual use' => [[10, 10, -500], '10', null, 10.0],
    'not in the Sheet' => [[], '10', 'first', null],
]);

it('still sends the meter agent back at once for a bill that is high for any meter', function () {
    $meter = ($this->meter)([]);
    sheetBills($meter, [10, 10, 10]);
    firstBill($meter, '45', $this->admin);

    expect(DB::table('work_orders')->where('type', 'METER_CHECK')->count())->toBe(1);
});

it('starts afresh for a meter fitted after the first, and never counts one month twice', function () {
    $meter = ($this->meter)([]);
    sheetBills($meter, [10, 10, 30]); // July, August, September
    $readings = app(MeterReadings::class);
    expect((float) $readings->typicalConsumption($meter))->toBeGreaterThan(16.6)->toBeLessThan(16.7)
        ->and($readings->typicalConsumptions([$meter->id])[$meter->id])->toBe($readings->typicalConsumption($meter));

    // The app has its own September: 10, not the Sheet's 30.
    app(ReadingService::class)->record($meter, Carbon::parse('2026-09-01'), Carbon::parse('2026-10-02'), '10', $this->admin);
    expect((float) $readings->typicalConsumption($meter))->toBe(10.0);

    $meter->update(['removed_at' => '2026-10-10', 'final_reading' => '10', 'removal_reason' => 'Broken']);
    $new = MeterInstallation::create(['connection_id' => $meter->connection_id, 'meter_id' => Meter::create(['meter_number' => 'BR-NEW', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-10-10', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    expect($readings->typicalConsumption($new))->toBeNull()->and($readings->typicalConsumptions([$new->id])[$new->id])->toBeNull();
});

it('gives bill-review the Sheet\'s bills with the app\'s, oldest first', function () {
    $meter = ($this->meter)([]);
    sheetBills($meter, [8, -3, 9, 10]);
    firstBill($meter, '41', $this->admin);

    expect(app(BillReviewExport::class)->export($this->october)['bills'][0]['earlier'])->toBe([
        ['period' => '2026-06-01', 'months' => 1, 'consumption' => '8.0000', 'total_cents' => 80000, 'estimated' => false],
        ['period' => '2026-08-01', 'months' => 1, 'consumption' => '9.0000', 'total_cents' => 90000, 'estimated' => false],
        ['period' => '2026-09-01', 'months' => 1, 'consumption' => '10.0000', 'total_cents' => 100000, 'estimated' => false],
    ]);
});

it('marks a first bill far above the Sheet\'s (with the real bill-review)', function () {
    $binary = getenv('BILL_REVIEW_BINARY');
    if (! is_string($binary) || ! is_executable($binary)) {
        $this->markTestSkipped('BILL_REVIEW_BINARY is not set to a built bill-review.');
    }
    config(['billing.bill_review_binary' => $binary]);
    [$high, $normal] = [($this->meter)([]), ($this->meter)([])];
    sheetBills($high, [8, -3, 9, 10]);
    sheetBills($normal, [8, 9, 10]);
    $bill = firstBill($high, '41', $this->admin);
    firstBill($normal, '9', $this->admin);
    app(BillReviewService::class)->run($this->october);

    expect(DB::table('bill_review_findings')->pluck('bill_id')->all())->toBe([$bill->id])
        ->and(DB::table('bill_review_findings')->value('reasons'))->toContain('high_use');
});
