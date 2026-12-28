<?php

use App\Models\Activity;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\ServiceInterruption;
use App\Models\SourceMeter;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WasrebFigure;
use App\Queries\ReportWorkbooks;
use App\Queries\WasrebReport;
use App\Services\ExpenseService;
use App\Services\PaymentService;
use App\Services\PlantLogService;
use App\Services\ReadingService;
use App\Services\SourceReadingService;
use App\Services\WasrebFigures;
use App\Services\WorkOrderService;
use App\Support\ReportXlsx;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * The WASREB report pack. A small year worked by hand: four metered households (three in North, one in South), one
 * active connection with no meter (South), one disconnected. The app goes live with September 2026's bills and the
 * report is read on 10 January 2027, when November is the last month whose reading round is done: so FY 2026/27
 * counts September to November, 3 of its 12 months.
 */

beforeEach(function () {
    config(['sms.send.payment_received' => false]);
    $this->travelTo(Carbon::parse('2026-09-25 10:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Office Admin']);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Flat', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);

    $connection = function (string $suffix, string $zone, string $status = 'ACTIVE'): Connection {
        $customer = Customer::create(['customer_number' => "WR-{$suffix}", 'name' => "Household {$suffix}", 'status' => 'ACTIVE']);

        return Connection::create(['connection_number' => "WR-CON-{$suffix}", 'customer_id' => $customer->id, 'status' => $status, 'zone' => $zone, 'connected_at' => '2026-01-01']);
    };
    $this->meters = [];
    foreach (['A' => 'North', 'B' => 'North', 'C' => 'North', 'D' => 'South'] as $suffix => $zone) {
        $this->meters[$suffix] = MeterInstallation::create([
            'connection_id' => $connection($suffix, $zone)->id, 'meter_id' => Meter::create(['meter_number' => "WR-M-{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-09-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
    }
    $connection('E', 'South');                  // water on, no meter
    $connection('F', 'South', 'DISCONNECTED');  // brought in disconnected

    // Each household uses 10 m³ a month: 40 m³ billed a month at KES 100, so KES 4,000 a month, issued in that month.
    foreach (['2026-09-01', '2026-10-01', '2026-11-01'] as $i => $month) {
        $this->travelTo(Carbon::parse($month, 'Africa/Nairobi')->addDays(24)->setTime(10, 0));
        foreach ($this->meters as $meter) {
            app(ReadingService::class)->record($meter, Carbon::parse($month), Carbon::parse($month)->addDays(24), (string) (10 * ($i + 1)), $this->admin);
        }
    }

    $this->travelTo(Carbon::parse('2027-01-10 09:00:00', 'Africa/Nairobi'));
    // The borehole pumps 50 m³ a month and the homestead uses 2 m³ of it.
    SourceMeter::query()->whereIn('code', ['EXTRACTION', 'DOMESTIC'])->update(['installed_on' => '2026-09-01']);
    foreach (['2026-09-01' => ['50', '2'], '2026-10-01' => ['100', '4'], '2026-11-01' => ['150', '6']] as $month => [$borehole, $homestead]) {
        app(SourceReadingService::class)->recordMonth(['EXTRACTION' => $borehole, 'DOMESTIC' => $homestead], Carbon::parse($month), Carbon::parse($month)->endOfMonth(), $this->agent);
    }

    $customer = fn (string $suffix): Customer => Customer::query()->where('customer_number', "WR-{$suffix}")->sole();
    $pay = fn (string $suffix, string $amount, string $at) => app(PaymentService::class)->recordAndAllocate($customer($suffix), null, $amount, 'CASH', CarbonImmutable::parse($at, 'Africa/Nairobi'), $this->admin);
    $pay('A', '3000', '2026-10-05 10:00');
    $pay('D', '6000', '2026-11-10 10:00');
    $pay('B', '1800', '2026-12-05 10:00');   // December: not counted

    $expenses = app(ExpenseService::class);
    $electricity = ExpenseCategory::query()->where('plant_measure', 'POWER_COST')->sole();
    $salaries = $expenses->addCategory('Salaries', $this->admin);
    $pipes = $expenses->addCategory('New pipes', $this->admin);
    app(WasrebFigures::class)->classify($salaries, 'STAFF', $this->admin);
    app(WasrebFigures::class)->classify($pipes, 'NOT_OM', $this->admin);
    $expenses->record(Carbon::parse('2026-09-15'), $electricity->id, '2000', 'MPESA', [], $this->admin);
    $expenses->record(Carbon::parse('2026-10-15'), $electricity->id, '2000', 'MPESA', [], $this->admin);
    $expenses->record(Carbon::parse('2026-10-30'), $salaries->id, '3000', 'BANK', [], $this->admin);
    $expenses->record(Carbon::parse('2026-11-12'), $pipes->id, '5000', 'BANK', [], $this->admin);
    $cancelled = $expenses->record(Carbon::parse('2026-11-30'), $salaries->id, '1000', 'CASH', [], $this->admin);
    $expenses->cancel($cancelled, 'Typed twice', $this->admin);
    $expenses->record(Carbon::parse('2026-12-02'), $electricity->id, '500', 'MPESA', [], $this->admin);   // December

    $plant = app(PlantLogService::class);
    $plant->record(Carbon::parse('2026-09-10'), 'CHLORINE_RESIDUAL', '0.3', $this->admin);
    $plant->record(Carbon::parse('2026-10-10'), 'CHLORINE_RESIDUAL', '0.1', $this->admin);   // below 0.2 mg/L
    $plant->record(Carbon::parse('2026-11-10'), 'CHLORINE_RESIDUAL', '0.4', $this->admin);
    $plant->record(Carbon::parse('2026-10-11'), 'E_COLI', '0', $this->admin);
    $plant->record(Carbon::parse('2026-11-11'), 'E_COLI', '0', $this->admin);
    $plant->record(Carbon::parse('2026-12-11'), 'E_COLI', '3', $this->admin);                // December

    $cut = fn (array $zones, string $from, string $to) => ServiceInterruption::create(['kind' => 'UNPLANNED', 'cause' => 'Pump', 'zones' => $zones,
        'starts_at' => Carbon::parse($from, 'Africa/Nairobi'), 'ended_at' => Carbon::parse($to, 'Africa/Nairobi'), 'notify' => false, 'created_by' => $this->admin->id]);
    $cut([], '2026-10-10 08:00', '2026-10-10 20:00');             // 12 h, everyone
    $cut(['North'], '2026-11-05 06:00', '2026-11-06 06:00');      // 24 h, North
    $cut(['North'], '2026-11-05 12:00', '2026-11-05 18:00');      // inside the one above: not counted twice
    $cut([], '2026-12-02 08:00', '2026-12-02 20:00');             // December

    $jobs = app(WorkOrderService::class);
    $job = function (string $type, ?string $suffix, string $at) use ($jobs, $customer) {
        $this->travelTo(Carbon::parse($at, 'Africa/Nairobi'));

        return $jobs->create(['type' => $type, 'title' => 'Call', 'customer_id' => $suffix !== null ? $customer($suffix)->id : null], $this->admin);
    };
    $noWater = $job('NO_WATER', 'A', '2026-10-03 09:00');
    $this->travelTo(Carbon::parse('2026-10-05 09:00', 'Africa/Nairobi'));
    $jobs->complete($noWater, 'Valve opened', $this->admin);
    $job('BILLING_QUERY', 'D', '2026-11-20 09:00');   // still open
    $job('LEAK', null, '2026-11-21 09:00');           // field work: no customer, not a complaint
    $job('MAINTENANCE', 'A', '2026-11-22 09:00');     // not a complaint
    $job('NO_WATER', 'B', '2026-12-03 09:00');        // December

    $this->travelTo(Carbon::parse('2027-01-10 09:00:00', 'Africa/Nairobi'));
    $figures = app(WasrebFigures::class);
    $figures->record(2026, 'population_service_area', '25', 'Test census', $this->admin);
    $figures->record(2026, 'household_size', '4.5', null, $this->admin);
    $figures->record(2026, 'staff', '1', null, $this->admin);
    $figures->record(2026, 'chlorine_tests_planned', '4', null, $this->admin);
    $figures->record(2026, 'bacteriological_tests_planned', '2', null, $this->admin);
});

/** @return array<string, array<string, mixed>> the year's indicators by key */
function wasrebIndicators(int $year = 2026): array
{
    return collect(app(WasrebReport::class)->forYear($year)['indicators'])->keyBy('key')->all();
}

it('works out each indicator from the year\'s data, as computed by hand', function () {
    $i = wasrebIndicators();

    // Active connections at the end of November: A, B, C, D and E (F was brought in disconnected) = 5; metered: 4.
    // Metering: 4 ÷ 5 = 80.0%, poor (below 95%).
    expect($i['metering']['value'])->toBe('80.0')->and($i['metering']['band'])->toBe('Poor')
        ->and($i['metering']['formula'])->toContain('4 ÷ 5 × 100 = 80.0%');

    // Coverage: 5 connections × 4.5 people = 22.5 served, of 25 = 90.0%: satisfactory (good is above 90).
    expect($i['coverage']['value'])->toBe('90.0')->and($i['coverage']['band'])->toBe('Satisfactory')
        ->and($i['coverage']['formula'])->toContain('5 × 4.5 = 22.5 people');

    // NRW: produced 150 m³, billed 3 × 40 = 120 m³: (150 − 120) ÷ 150 = 20.0%, satisfactory (20–25%).
    // Without the homestead's 6 m³: (150 − 6 − 120) ÷ 150 = 16.0% lost.
    expect($i['nrw']['value'])->toBe('20.0')->and($i['nrw']['band'])->toBe('Satisfactory')
        ->and($i['nrw']['formula'])->toContain('(150 − 120) m³ ÷ 150 m³')
        ->and(implode(' ', $i['nrw']['notes']))->toContain('water lost is 16.0%');

    // Collection: billed 3 × KES 4,000 = 12,000; collected 3,000 (October) + 6,000 (November) = 9,000 (December's
    // 1,800 is outside): 75.0%, poor (below 85%).
    expect($i['collection']['value'])->toBe('75.0')->and($i['collection']['band'])->toBe('Poor')
        ->and($i['collection']['formula'])->toContain('KES 9,000.00 ÷ KES 12,000.00');

    // O&M costs: electricity 2,000 + 2,000, salaries 3,000 = 7,000 (the pipes are not O&M, the cancelled 1,000 and
    // December's 500 do not count). Coverage: 12,000 ÷ 7,000 = 171.4%, good (150% or more).
    expect($i['om_coverage']['value'])->toBe('171.4')->and($i['om_coverage']['band'])->toBe('Good')
        ->and($i['om_coverage']['source'])->toContain('KES 5,000.00 left out');

    // Personnel: 3,000 ÷ 7,000 = 42.857… = 42.9%, satisfactory for a small provider (40–45%).
    expect($i['personnel']['value'])->toBe('42.9')->and($i['personnel']['band'])->toBe('Satisfactory');

    // Staff: 1 ÷ 5 × 1,000 = 200 staff per 1,000 connections: poor (above 11).
    expect($i['staff']['value'])->toBe('200.0')->and($i['staff']['band'])->toBe('Poor');

    // Water quality. Chlorine: 3 of 4 planned tests done (75%), 2 of 3 within 0.2–0.5 mg/L (66.7%):
    // 0.6 × 75 + 0.4 × 66.7 = 45 + 26.68 = 71.7. E. coli: 2 of 2 done (100%), both 0 (100%): 100.
    // 0.4 × 71.7 + 0.6 × 100 = 28.68 + 60 = 88.7%: poor (below 90%).
    expect($i['water_quality']['value'])->toBe('88.7')->and($i['water_quality']['band'])->toBe('Poor')
        ->and($i['water_quality']['formula'])->toContain('= 71.7')->toContain('= 100.0');

    // Hours: 1 September to 1 December is 91 days = 2,184 hours. North lost 12 + 24 = 36 h (the 6 h inside the
    // 24 h counted once), South 12 h. 24 × (1 − (3 × 36 + 2 × 12) ÷ (5 × 2,184)) = 24 − 0.290… = 23.7 hours a day.
    expect($i['hours']['value'])->toBe('23.7')->and($i['hours']['band'])->toBe('Good');

    // Complaints: the no-water call (done) and the billing query (open); the leak has no customer, maintenance is
    // not a complaint, December's call is outside. 1 ÷ 2 = 50.0%, no WASREB band.
    expect($i['complaints']['value'])->toBe('50.0')->and($i['complaints']['band'])->toBeNull()
        ->and(implode(' ', $i['complaints']['notes']))->toContain('2 received, 1 resolved, 0 cancelled, 1 still open');
});

it('says plainly that the year is incomplete, and counts only the months the app has', function () {
    $report = app(WasrebReport::class)->forYear(2026);

    expect($report['monthsCounted'])->toBe(3)
        ->and($report['period'])->toBe('September 2026 to November 2026 (3 of 12 months)')
        ->and($report['notes'][0])->toContain('first bills are for September 2026')
        ->and($report['notes'][1])->toContain('run to the end of November 2026')
        ->and($report['notes'][2])->toContain('all 12 months; this covers 3');
    expect(collect($report['months'])->map(fn (array $m) => $m['month']->format('Y-m'))->all())->toBe(['2026-09', '2026-10', '2026-11']);

    // The year before go-live has nothing: no indicator gets a number, and each says why.
    $before = app(WasrebReport::class)->forYear(2025);
    expect($before['monthsCounted'])->toBe(0)->and($before['notes'][0])->toContain('holds no bills for 2025/26');
    foreach ($before['indicators'] as $indicator) {
        expect($indicator['value'])->toBeNull()->and($indicator['missing'])->not->toBeEmpty();
    }
});

it('never fills in a missing figure: the indicator says what to enter', function () {
    WasrebFigure::query()->whereIn('figure', ['population_service_area', 'staff', 'chlorine_tests_planned'])->delete();
    ExpenseCategory::query()->where('name', 'Salaries')->update(['wasreb_class' => null]);
    $i = wasrebIndicators();

    expect($i['coverage']['value'])->toBeNull()->and($i['coverage']['missing'])->toBe(['Enter people in the service area.'])
        ->and($i['staff']['value'])->toBeNull()->and($i['staff']['missing'])->toBe(['Enter number of staff.'])
        ->and($i['water_quality']['value'])->toBeNull()->and($i['water_quality']['missing'])->toBe(['Enter chlorine tests planned.'])
        ->and($i['personnel']['value'])->toBeNull()->and($i['personnel']['missing'])->toBe(['Mark which expenses are staff costs.']);
    // Salaries are now an ordinary running cost: O&M is unchanged at 7,000.
    expect($i['om_coverage']['value'])->toBe('171.4');
});

it('keeps hand-entered figures per year with who recorded them, and logs every change', function () {
    $other = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Second Admin']);
    $this->actingAs($other);
    Livewire::test('admin.reports.wasreb')->assertSet('year', '2026')->assertSet('values.staff', '1')
        ->set('values.staff', '2')->set('notes.staff', 'Payroll, June')->call('saveFigure', 'staff')->assertHasNoErrors()
        ->assertDispatched('toast', type: 'success', message: 'Staff at the end of the year saved for 2026/27.')
        ->set('values.household_size', 'four')->call('saveFigure', 'household_size')->assertHasErrors('values.household_size')
        ->set('values.staff', '2.5')->call('saveFigure', 'staff')->assertHasErrors('values.staff');

    $staff = WasrebFigure::query()->where('financial_year', 2026)->where('figure', 'staff')->sole();
    expect((string) $staff->value)->toBe('2.00')->and($staff->note)->toBe('Payroll, June')->and($staff->recorded_by)->toBe($other->id);
    // The wrong household size was refused, the saved one kept.
    expect((string) WasrebFigure::query()->where('figure', 'household_size')->sole()->value)->toBe('4.50');
    // The change is in the activity log, by whom, from 1 to 2.
    $change = Activity::query()->where('subject_type', 'WasrebFigure')->where('subject_id', (string) $staff->id)->where('action', 'updated')->sole();
    expect($change->actor_id)->toBe($other->id)->and(json_encode($change->changes))->toContain('"1.00"')->toContain('"2.00"');
    expect(wasrebIndicators()['staff']['value'])->toBe('400.0');   // 2 ÷ 5 × 1,000

    // Another year has its own figures; removing one is logged too.
    expect(WasrebFigure::query()->where('financial_year', 2025)->count())->toBe(0);
    app(WasrebFigures::class)->record(2026, 'staff', '', null, $other);
    expect(WasrebFigure::query()->where('figure', 'staff')->exists())->toBeFalse()
        ->and(Activity::query()->where('subject_type', 'WasrebFigure')->where('subject_id', (string) $staff->id)->where('action', 'deleted')->exists())->toBeTrue();

    // Only an administrator can enter one, and the plant log's categories stay running costs.
    expect(fn () => app(WasrebFigures::class)->record(2026, 'staff', '3', null, $this->agent))->toThrow(AuthorizationException::class);
    expect(fn () => app(WasrebFigures::class)->classify(ExpenseCategory::query()->where('plant_measure', 'POWER_COST')->sole(), 'STAFF', $this->admin))
        ->toThrow(ValidationException::class);
});

it('is for administrators only, and changes how a category counts from the page', function () {
    $this->actingAs($this->agent)->get(route('admin.reports.wasreb'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('admin.reports.wasreb'))->assertOk()->assertSee('WASREB report')->assertSee('3 of 12 months');

    $pipes = ExpenseCategory::query()->where('name', 'New pipes')->sole();
    Livewire::test('admin.reports.wasreb')->set('classes.'.$pipes->id, '')->assertDispatched('toast', type: 'success');
    expect($pipes->fresh()->wasreb_class)->toBeNull()
        ->and(Activity::query()->where('subject_type', 'ExpenseCategory')->where('subject_id', (string) $pipes->id)->where('action', 'updated')->exists())->toBeTrue();
    // The pipes now count as O&M: 7,000 + 5,000 = 12,000, so coverage is 12,000 ÷ 12,000 = 100.0%.
    expect(wasrebIndicators()['om_coverage']['value'])->toBe('100.0');
});

it('shows each indicator as one row, with its working folded under it, and says how many figures are missing', function () {
    $page = Livewire::test('admin.reports.wasreb')->assertDontSee('overflow-x-auto', false)
        ->assertSeeInOrder(['Metering ratio', '80.0%', 'Poor', 'Good 100%, poor below 95%', 'Worked out:', '4 ÷ 5 × 100 = 80.0%'])
        ->assertSee('5 of 5 entered')->assertDontSee('missing figure');
    expect(substr_count($page->html(), 'data-working '))->toBe(count(wasrebIndicators()));

    WasrebFigure::query()->where('figure', 'staff')->delete();
    Livewire::test('admin.reports.wasreb')->assertSee('4 of 5 entered')->assertSee('Enter 1 missing figure')->assertSee('Enter number of staff.');
});

it('exports the CSV with exactly the workbook\'s indicator rows, and the workbook with an About sheet', function () {
    $page = Livewire::test('admin.reports.wasreb')->call('exportCsv')->assertFileDownloaded('wasreb-report-2026-27.csv');
    $lines = array_values(array_filter(explode("\n", base64_decode((string) data_get($page->effects, 'download.content'))), fn (string $l): bool => $l !== ''));
    $header = str_getcsv(array_shift($lines), ',', '"', '');
    $rows = array_map(fn (string $line): array => array_map(fn (string $v): ?string => $v === '' ? null : $v, str_getcsv($line, ',', '"', '')), $lines);

    $spec = app(ReportWorkbooks::class)->wasreb(2026);
    expect($header)->toHaveCount(count(ReportWorkbooks::wasrebColumns()))
        ->and($rows)->toBe($spec['sheets'][0]['rows'])
        ->and(array_column($spec['sheets'], 'name'))->toBe(['Indicators', 'Months', 'Figures entered', 'Expense categories'])
        ->and($spec['period'])->toBe('Financial year 2026/27: September 2026 to November 2026 (3 of 12 months)')
        ->and(implode(' ', $spec['about']))->toContain('Impact-18-Report.pdf')->toContain('Non-revenue water: (Water produced − water billed)');
    // The Months sheet adds up to the indicators' figures: 150 m³ produced, KES 12,000 billed, 9,000 collected, 7,000 O&M.
    $months = $spec['sheets'][1]['rows'];
    expect(array_sum(array_map(fn ($r) => (float) $r[1], $months)))->toBe(150.0)
        ->and(array_sum(array_map(fn ($r) => (float) $r[7], $months)))->toBe(12000.0)
        ->and(array_sum(array_map(fn ($r) => (float) $r[8], $months)))->toBe(9000.0)
        ->and(array_sum(array_map(fn ($r) => (float) $r[9], $months)))->toBe(7000.0);

    // With report-xlsx built (REPORT_XLSX_BINARY), the workbook itself.
    $binary = getenv('REPORT_XLSX_BINARY');
    if (! is_string($binary) || $binary === '' || ! is_executable($binary)) {
        $this->markTestSkipped('REPORT_XLSX_BINARY is not set to a built report-xlsx.');
    }
    config(['billing.report_xlsx_binary' => $binary]);
    $bytes = ReportXlsx::workbook(ReportXlsx::spec($spec, $this->admin));
    $path = tempnam(sys_get_temp_dir(), 'wasreb-xlsx-');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $book = (string) $zip->getFromName('xl/workbook.xml');
    $strings = (string) $zip->getFromName('xl/sharedStrings.xml');
    $zip->close();
    unlink($path);
    foreach (['Indicators', 'Months', 'Figures entered', 'Expense categories', 'About this report'] as $sheet) {
        expect($book)->toContain('name="'.$sheet.'"');
    }
    expect($strings)->toContain('Non-revenue water')->toContain('Impact-18-Report.pdf');
    Livewire::test('admin.reports.wasreb')->assertSee('Download Excel')->call('exportExcel')->assertFileDownloaded('wasreb-report-2026-27.xlsx');
});
