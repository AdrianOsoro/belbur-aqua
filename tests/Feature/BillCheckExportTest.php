<?php

use App\Health\DataHealth;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillCheckExport;
use App\Services\BillCheckService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
 * Bills made by the real billing code, exported for the Rust bill checker (belbur-aqua-rust, crates/bill-checker).
 *
 * With BILL_CHECKER_BINARY set to a built bill-checker, the checker must agree with every bill the app made,
 * and must catch one changed behind the app's back. With BILL_CHECK_FIXTURE_OUT set to a file, the export is
 * also written there, for the checker's own tests in belbur-aqua-rust (tests/fixtures/app-bills.json).
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    // 0–13.9999 m³ a month at 100.00, then 150.00; 50.00 standing fee a month.
    $tariff = TariffSchedule::create(['name' => 'Check', 'effective_from' => '2026-01-01', 'standing_fee' => '50.00', 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => '0', 'max_consumption' => '13.9999', 'rate_per_m3' => '100.00']);
    $tariff->brackets()->create(['min_consumption' => '14', 'max_consumption' => null, 'rate_per_m3' => '150.00']);

    $this->meter = function (string $number): MeterInstallation {
        $customer = Customer::create(['customer_number' => $number, 'name' => 'Customer '.$number, 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
    };
    $this->read = fn (MeterInstallation $meter, string $month, string $value) => app(ReadingService::class)
        ->record($meter, Carbon::parse($month.'-01'), Carbon::parse($month.'-25'), $value, $this->admin);

    // Monthly bills in both bands, a missed month (the band from the truncated average), and half a cent.
    $a = ($this->meter)('CUS-0001');
    ($this->read)($a, '2026-08', '5');
    ($this->read)($a, '2026-09', '25');          // 20 m³: the upper band
    ($this->read)($a, '2026-10', '38.9999');     // 13.9999 m³: the top of the lower band
    $b = ($this->meter)('CUS-0002');
    ($this->read)($b, '2026-08', '10');
    ($this->read)($b, '2026-10', '37.9999');     // 27.9999 m³ over two months: 13.99995 a month, the lower band
    $c = ($this->meter)('CUS-0003');
    ($this->read)($c, '2026-09', '1');
    ($this->read)($c, '2026-10', '2.0025');      // 1.0025 m³ × 100.00 = 100.25
    $d = ($this->meter)('CUS-0004');
    ($this->read)($d, '2026-09', '1');
    ($this->read)($d, '2026-10', '15.0003');     // 14.0003 m³ × 150.00 = 2100.045: half a cent, rounded up to 2100.05
    // Disconnected from 20 June to 10 September: July and August had no water, so September's bill covers one month.
    $e = ($this->meter)('CUS-0005');
    ($this->read)($e, '2026-06', '2');
    ConnectionStatusEvent::create(['connection_id' => $e->connection_id, 'event_type' => 'DISCONNECTION', 'effective_date' => '2026-06-20', 'reason' => 'Arrears', 'created_by' => $this->admin->id]);
    ConnectionStatusEvent::create(['connection_id' => $e->connection_id, 'event_type' => 'RECONNECTION', 'effective_date' => '2026-09-10', 'created_by' => $this->admin->id]);
    ($this->read)($e, '2026-09', '4');
});

/** A bill by its connection and month (bill numbers carry database ids, which differ from test to test). */
function billFor(string $connectionNumber, string $month): Bill
{
    return Bill::query()->whereHas('connection', fn ($q) => $q->where('connection_number', $connectionNumber))
        ->whereDate('billing_period', $month.'-01')->firstOrFail();
}

function exportBills(?CarbonImmutable $period = null): string
{
    $stream = fopen('php://memory', 'w+b');
    app(BillCheckExport::class)->write($stream, $period);
    rewind($stream);

    return (string) stream_get_contents($stream);
}

it('exports every bill and tariff exactly as stored, with no customer data', function () {
    $json = exportBills();
    $export = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($export['format'])->toBe(4)
        ->and($export['reading_cutoff_day'])->toBe(25)
        // Format 3: how the bands charge and any minimum; on a bill, its bands (none: whole-band) and top-up.
        ->and($export['tariffs'][0])->toMatchArray(['band_mode' => 'WHOLE', 'minimum_charge' => null, 'levies' => []])
        ->and($export['bills'][0])->toMatchArray(['water_bands' => null, 'minimum_top_up' => '0.00', 'levies' => null, 'levies_total' => '0.00'])
        ->and($export['period'])->toBeNull()
        ->and($export['bills'])->toHaveCount(Bill::count())
        ->and($export['tariffs'][0]['brackets'])->toHaveCount(2)
        ->and($export['tariffs'][0]['standing_fee'])->toBe('50.00')
        ->and($json)->not->toContain('Customer CUS-')->not->toContain('0712345678');

    $bill = Bill::query()->orderBy('id')->firstOrFail();
    expect($export['bills'][0])->toMatchArray([
        'id' => $bill->id, 'bill_number' => $bill->bill_number, 'tariff_category' => 'DOMESTIC',
        'previous_reading' => (string) $bill->getRawOriginal('previous_reading'),
        'total_charges' => (string) $bill->getRawOriginal('total_charges'),
        'months_covered' => $bill->months_covered,
    ]);
    // Format 2: what months covered and due dates are checked from.
    expect($export['bills'][0])->toMatchArray(['issued_on' => '2026-11-20', 'due_date' => '2026-12-05', 'revised' => false, 'previous_billing_period' => null])
        ->and(collect($export['bills'])->firstWhere('id', billFor('CON-CUS-0002', '2026-10')->id)['previous_billing_period'])->toBe('2026-08-01')
        ->and(collect($export['connections'])->pluck('id')->all())->toBe(Bill::query()->distinct()->orderBy('connection_id')->pluck('connection_id')->all())
        ->and($export['connections'][0]['first_meter'])->toMatchArray(['installed_at' => '2026-01-01', 'initial_reading_on' => null]);

    // The scenario really covers a bill for more than one month.
    expect(collect($export['bills'])->max('months_covered'))->toBeGreaterThan(1);

    if (($fixture = getenv('BILL_CHECK_FIXTURE_OUT')) !== false && $fixture !== '') {
        file_put_contents($fixture, $json);
    }
});

it('exports one billing month', function () {
    $export = json_decode(exportBills(CarbonImmutable::parse('2026-10-01')), true, flags: JSON_THROW_ON_ERROR);

    expect($export['period'])->toBe('2026-10')
        ->and(collect($export['bills'])->pluck('billing_period')->unique()->values()->all())->toBe(['2026-10-01'])
        ->and($export['bills'])->toHaveCount(Bill::query()->whereDate('billing_period', '2026-10-01')->count());
});

it('writes the export to a file from the command line', function () {
    $path = tempnam(sys_get_temp_dir(), 'bill-check-');
    $this->artisan('billing:export-for-check', ['period' => '2026-10', '--output' => $path])->assertSuccessful();
    expect(json_decode((string) file_get_contents($path), true)['period'])->toBe('2026-10');

    $this->artisan('billing:export-for-check', ['period' => '10/2026'])->assertFailed();
});

describe('with the Rust bill checker', function () {
    beforeEach(function () {
        $binary = getenv('BILL_CHECKER_BINARY');
        if ($binary === false || ! is_executable($binary)) {
            $this->markTestSkipped('BILL_CHECKER_BINARY is not set to a built bill-checker.');
        }
        $this->check = function () use ($binary): array {
            $path = tempnam(sys_get_temp_dir(), 'bill-check-');
            file_put_contents($path, exportBills());
            $result = Process::run([$binary, '--json', $path]);

            return [$result->exitCode(), json_decode($result->output(), true)];
        };
    });

    it('agrees with every bill the app made', function () {
        // Including months covered across a disconnection, worked out by BillingService itself.
        expect(billFor('CON-CUS-0005', '2026-09')->months_covered)->toBe(1);
        [$exit, $report] = ($this->check)();

        expect($report['findings'])->toBe([])
            ->and($exit)->toBe(0)
            ->and($report['bills_checked'])->toBe(Bill::count());
    });

    it('catches months covered and a due date that the rules would not give, but lets a correction move a due date later', function () {
        $twoMonths = billFor('CON-CUS-0002', '2026-10');
        $monthly = billFor('CON-CUS-0001', '2026-09');
        DB::table('bills')->where('id', $twoMonths->id)->update(['months_covered' => 1]);
        DB::table('bills')->where('id', $monthly->id)->update(['due_date' => '2026-12-01']);

        [$exit, $report] = ($this->check)();
        $found = collect($report['findings'])->map(fn ($f) => [$f['bill_number'], $f['check'], $f['expected'], $f['actual']])->all();
        expect($exit)->toBe(1)
            ->and($found)->toContain([$twoMonths->bill_number, 'months_covered', '2', '1'])
            ->and($found)->toContain([$monthly->bill_number, 'due_date', '2026-12-05', '2026-12-01']);

        // A corrected bill may be due later (a fresh date for new charges), never sooner.
        DB::table('bills')->where('id', $twoMonths->id)->update(['months_covered' => 2]);
        DB::table('bills')->where('id', $monthly->id)->update(['due_date' => '2026-12-20']);
        $correction = DB::table('meter_reading_corrections')->insertGetId(['meter_reading_id' => $monthly->meter_reading_id, 'previous_value' => '24', 'corrected_value' => '25', 'reason' => 'test', 'corrected_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('bill_revisions')->insert(['bill_id' => $monthly->id, 'meter_reading_correction_id' => $correction, 'before' => '{}', 'after' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        [$exit, $report] = ($this->check)();
        expect($report['findings'])->toBe([])->and($exit)->toBe(0);
    });

    it('runs nightly and shows what it found on the data health page', function () {
        config(['billing.bill_checker_binary' => getenv('BILL_CHECKER_BINARY')]);
        $bill = billFor('CON-CUS-0001', '2026-09');
        DB::table('bills')->where('id', $bill->id)->update(['due_date' => '2026-12-01', 'total_charges' => DB::raw('total_charges + 0.01')]);

        $this->artisan('billing:check')->expectsOutputToContain('Bill check: 2 findings.')->assertSuccessful();

        // The charge is BillReadingMismatch's to show (it checks charges in SQL): only the due date is shown here.
        $rows = app(DataHealth::class)->get('bill_checker')->query()->get();
        expect($rows->pluck('record_id')->all())->toBe([$bill->id.':due_date'])
            ->and($rows[0]->expected)->toBe('Due: 2026-12-05')
            ->and($rows[0]->actual)->toBe('Due: 2026-12-01');
    });

    it('catches a bill changed behind the app', function () {
        $bill = Bill::query()->orderByDesc('id')->firstOrFail();
        DB::table('bills')->where('id', $bill->id)->update(['total_charges' => DB::raw('total_charges + 0.01')]);

        [$exit, $report] = ($this->check)();

        expect($exit)->toBe(1)
            ->and($report['findings'])->toHaveCount(1)
            ->and($report['findings'][0])->toMatchArray(['bill_id' => $bill->id, 'check' => 'total_charges']);
    });
});

it('does nothing, and says so, while bill-checker is not installed', function () {
    config(['billing.bill_checker_binary' => '/nonexistent/bill-checker']);

    $this->artisan('billing:check')->expectsOutputToContain('bill-checker is not installed')->assertSuccessful();
    expect(app(BillCheckService::class)->run())->toBeNull();
});
