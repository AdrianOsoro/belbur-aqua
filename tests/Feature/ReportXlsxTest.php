<?php

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\ReportWorkbooks;
use App\Services\CashDepositService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Support\Decimal;
use App\Support\ReportXlsx;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Excel workbooks of reports (report-xlsx, belbur-aqua-rust). The spec built for each report must carry exactly
 * the CSV's figures; with REPORT_XLSX_BINARY set to a built report-xlsx, the workbooks are made and read back.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Office Admin']);
    $this->actingAs($this->admin);
    // A rate with cents, so the amounts are not all whole shillings.
    $tariff = TariffSchedule::create(['name' => 'Excel', 'effective_from' => '2026-01-01', 'standing_fee' => '45.50', 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => '97.35']);
    $metered = function (string $suffix, string $name, string $zone): MeterInstallation {
        $customer = Customer::create(['customer_number' => "XL-{$suffix}", 'name' => $name, 'phone' => '0712000'.str_pad($suffix, 3, '0', STR_PAD_LEFT), 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => "XL-CON-{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => $zone, 'connected_at' => '2026-01-01']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "XL-M-{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
    };
    $read = fn (MeterInstallation $i, string $month, string $value) => app(ReadingService::class)
        ->record($i, Carbon::parse($month), Carbon::parse($month)->addDays(20)->min(now()), $value, $this->admin);
    $meters = [
        $metered('1', 'Amina Wanjiru', 'North'),
        // A name that would be a formula in a careless spreadsheet: it must stay text.
        $metered('2', '=HYPERLINK("http://example.test","Click")', 'North'),
        $metered('3', 'Otieno Kamau', 'South'),
    ];
    foreach (['2026-08-01' => ['12.5', '7', '30.25'], '2026-09-01' => ['20', '9.75', '41'], '2026-10-01' => ['31.125', '15', '52']] as $month => $values) {
        $this->travelTo(Carbon::parse($month, 'Africa/Nairobi')->addDays(24)->setTime(10, 0));
        foreach ($meters as $i => $meter) {
            $read($meter, $month, $values[$i]);
        }
    }
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    $first = $meters[0]->connection->customer;
    app(PaymentService::class)->recordAndAllocate($first, null, '1000.55', 'CASH', CarbonImmutable::parse('2026-11-03 10:00', 'Africa/Nairobi'), $this->admin, 'XL-C1');
    app(PaymentService::class)->recordAndAllocate($meters[2]->connection->customer, null, '5000', 'MPESA', CarbonImmutable::parse('2026-11-04 10:00', 'Africa/Nairobi'), $this->admin, 'QXL1234567');
    AccountAdjustment::create(['customer_id' => $first->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '250.75', 'adjustment_date' => '2026-11-05', 'reason' => 'Meter box', 'created_by' => $this->admin->id]);
    app(CashDepositService::class)->record(Carbon::parse('2026-11-06'), '800', 'XL-SLIP', $this->admin);
});

/** The rows of a CSV download, without its header. @return list<list<string>> */
function csvRows(Testable $component): array
{
    $content = base64_decode((string) data_get($component->effects, 'download.content'));
    $lines = array_values(array_filter(explode("\n", $content), fn (string $line): bool => $line !== ''));
    array_shift($lines);

    return array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), $lines);
}

/**
 * The cells of a sheet of an xlsx, by reference ("B5" => ['v' => '1234.5', 'f' => null, 's' => 4, 'text' => false]),
 * shared strings resolved.
 *
 * @return array<string, array{v: string|null, f: string|null, s: int, text: bool}>
 */
function xlsxSheet(string $bytes, int $sheet): array
{
    $path = tempnam(sys_get_temp_dir(), 'xlsx-test-');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $strings = [];
    $shared = $zip->getFromName('xl/sharedStrings.xml');
    if ($shared !== false) {
        foreach ((new SimpleXMLElement($shared))->si as $si) {
            $strings[] = (string) $si->t;
        }
    }
    $xml = new SimpleXMLElement((string) $zip->getFromName("xl/worksheets/sheet{$sheet}.xml"));
    $zip->close();
    unlink($path);
    $cells = [];
    foreach ($xml->sheetData->row as $row) {
        foreach ($row->c as $c) {
            $text = (string) $c['t'] === 's';
            $cells[(string) $c['r']] = [
                'v' => isset($c->v) ? ($text ? $strings[(int) $c->v] : (string) $c->v) : null,
                'f' => isset($c->f) ? (string) $c->f : null,
                's' => (int) $c['s'],
                'text' => $text,
            ];
        }
    }

    return $cells;
}

function excelColumn(int $index): string
{
    $name = '';
    for ($index++; $index > 0; $index = intdiv($index - 1, 26)) {
        $name = chr(65 + ($index - 1) % 26).$name;
    }

    return $name;
}

function reportBinary(): string
{
    $binary = getenv('REPORT_XLSX_BINARY');
    if (! is_string($binary) || $binary === '' || ! is_executable($binary)) {
        test()->markTestSkipped('REPORT_XLSX_BINARY is not set to a built report-xlsx.');
    }

    return $binary;
}

/**
 * The CSV, the spec and (with the binary) the workbook of each report, with how to turn a CSV cell into what the
 * spec holds where the two are written differently (a month as "2026-10" against "October 2026").
 *
 * @return array<string, array{component: string, set: array<string, mixed>, csv: string, excel: string, file: string, spec: Closure(): array<string, mixed>, map: array<int, Closure(string): (string|null)>}>
 */
function excelReports(): array
{
    $yesNo = fn (string $v): string => $v === 'yes' ? 'Yes' : 'No';
    $month = fn (string $v): string => CarbonImmutable::parse($v.'-01')->format('F Y');

    return [
        'aged debt' => ['component' => 'admin.reports.finance', 'set' => [], 'csv' => 'exportAged', 'excel' => 'exportAgedExcel', 'file' => 'aged-debt-2026-11-20.xlsx',
            'spec' => fn () => app(ReportWorkbooks::class)->agedDebt(), 'map' => []],
        'billing and collections' => ['component' => 'admin.reports.finance', 'set' => ['tab' => 'collections'], 'csv' => 'exportCollections', 'excel' => 'exportCollectionsExcel', 'file' => 'billing-and-collections-2026-11.xlsx',
            'spec' => fn () => app(ReportWorkbooks::class)->billingAndCollections(12),
            'map' => [0 => $month, 7 => fn (string $v): ?string => $v === '' ? null : $v, 8 => fn (string $v): string => $v === 'yes' ? 'Yes' : 'No, so far', 9 => $yesNo]],
        'the month\'s bills' => ['component' => 'admin.billing.billing-run', 'set' => ['month' => '2026-10'], 'csv' => 'exportBills', 'excel' => 'exportBillsExcel', 'file' => 'bills-2026-10.xlsx',
            'spec' => fn () => app(ReportWorkbooks::class)->monthBills(CarbonImmutable::parse('2026-10-01')),
            'map' => [6 => $month, 10 => $yesNo]],
        'the accounts journal' => ['component' => 'admin.reports.cash-up', 'set' => [], 'csv' => 'exportJournal', 'excel' => 'exportJournalExcel', 'file' => 'accounts-2026-11.xlsx',
            'spec' => fn () => app(ReportWorkbooks::class)->accountsJournal(CarbonImmutable::parse('2026-11-01')), 'map' => []],
    ];
}

it('builds each report\'s spec with exactly the CSV\'s rows and figures', function (string $report) {
    $about = excelReports()[$report];
    $page = Livewire::test($about['component']);
    foreach ($about['set'] as $property => $value) {
        $page->set($property, $value);
    }
    $csv = csvRows($page->call($about['csv']));
    $spec = ($about['spec'])();
    $sheet = $spec['sheets'][0];

    expect($csv)->not->toBeEmpty()->and($sheet['rows'])->toHaveCount(count($csv));
    foreach ($csv as $r => $csvRow) {
        expect($sheet['rows'][$r])->toHaveCount(count($sheet['columns']))->and($csvRow)->toHaveCount(count($sheet['columns']));
        foreach ($sheet['columns'] as $c => $column) {
            // The CSV puts an apostrophe before text Excel would run as a formula (App\Support\Csv::cell); the
            // workbook needs none, as it stores text as text: the name as it is.
            $value = preg_match("/\\A'[=+\\-@\\t\\r]/", $csvRow[$c]) === 1 ? substr($csvRow[$c], 1) : $csvRow[$c];
            $expected = isset($about['map'][$c]) ? $about['map'][$c]($value) : ($value === '' ? null : $value);
            $actual = $sheet['rows'][$r][$c];
            if (in_array($column['type'], ['money', 'quantity', 'percent'], true) && $expected !== null) {
                // The very same decimal (the CSV may write 12.5000 where the spec does too: compared as numbers,
                // to the cent and beyond, never as floats).
                expect($actual)->toBeString()->and(bccomp($actual, $expected, 4))->toBe(0, "{$report}, row {$r}, {$column['header']}");
            } else {
                expect($actual)->toBe($expected, "{$report}, row {$r}, {$column['header']}");
            }
        }
    }
})->with(array_keys(excelReports()));

it('shows Download Excel only with report-xlsx installed, and says so if a workbook cannot be made', function () {
    config(['billing.report_xlsx_binary' => '/nonexistent/report-xlsx']);
    Livewire::test('admin.reports.finance')->assertSee('Export CSV')->assertDontSee('Download Excel')
        ->call('exportAged')->assertFileDownloaded('aged-debt-2026-11-20.csv');
    Livewire::test('admin.billing.billing-run')->set('month', '2026-10')->assertSee('Export bills (CSV)')->assertDontSee('Download Excel');
    // Called anyway (an old page): nothing downloaded, and the page says why.
    Livewire::test('admin.reports.finance')->call('exportAgedExcel')->assertNoFileDownloaded()
        ->assertDispatched('toast', type: 'error', message: 'The Excel file could not be made. The CSV export still works.');

    // Installed, but failing (a broken binary): logged, said, nothing downloaded, the CSV unaffected.
    $broken = storage_path('framework/testing/report-xlsx-broken');
    if (! is_dir(dirname($broken))) {
        mkdir(dirname($broken), 0755, true);
    }
    file_put_contents($broken, "#!/bin/sh\necho 'usage: report-xlsx' >&2\nexit 2\n");
    chmod($broken, 0755);
    config(['billing.report_xlsx_binary' => $broken]);
    try {
        Livewire::test('admin.reports.finance')->assertSee('Download Excel')
            ->call('exportAgedExcel')->assertNoFileDownloaded()->assertDispatched('toast', type: 'error')
            ->call('exportAged')->assertFileDownloaded('aged-debt-2026-11-20.csv');
    } finally {
        unlink($broken);
    }
});

it('makes each workbook with report-xlsx: the CSV\'s amounts exactly, real dates, SUM totals, the About sheet', function (string $report) {
    config(['billing.report_xlsx_binary' => reportBinary()]);
    $about = excelReports()[$report];
    $page = Livewire::test($about['component']);
    foreach ($about['set'] as $property => $value) {
        $page->set($property, $value);
    }
    $csv = csvRows($page->call($about['csv']));
    $page->call($about['excel'])->assertFileDownloaded($about['file'], contentType: ReportXlsx::CONTENT_TYPE);
    $bytes = base64_decode((string) data_get($page->effects, 'download.content'));
    $sheet = ($about['spec'])()['sheets'][0];
    $cells = xlsxSheet($bytes, 1);

    $first = 5; // the title, the period, a blank line and the header above
    foreach ($csv as $r => $csvRow) {
        foreach ($sheet['columns'] as $c => $column) {
            $cell = $cells[excelColumn($c).($first + $r)] ?? null;
            $value = $csvRow[$c];
            if ($value === '') {
                expect($cell['v'] ?? null)->toBeNull();

                continue;
            }
            match ($column['type']) {
                // Stored as the number itself: "1234.5" for 1234.50, never 1234.4999999.
                'money', 'quantity' => expect($cell['text'])->toBeFalse()->and($cell['f'])->toBeNull()
                    ->and($cell['v'])->toBe(rtrim(rtrim(Decimal::normalize($value, 4), '0'), '.') ?: '0'),
                'percent' => expect(bccomp((string) $cell['v'], bcdiv($value, '100', 6), 6))->toBe(0),
                // A date is a day number: 1 Jan 1900 is 1 (Excel's count, with its 29 Feb 1900).
                'date' => expect((int) $cell['v'])->toBe((int) CarbonImmutable::parse('1899-12-30')->diffInDays(CarbonImmutable::parse($value))),
                default => expect($cell['text'])->toBeTrue()->and($cell['f'])->toBeNull(),
            };
        }
    }
    // The totals row: a SUM over the rows, with the exact sum of the CSV's column as its result.
    $totalsRow = $first + count($csv);
    foreach ($sheet['columns'] as $c => $column) {
        $cell = $cells[excelColumn($c).$totalsRow] ?? null;
        if (! ($column['total'] ?? false)) {
            expect($cell['f'] ?? null)->toBeNull();

            continue;
        }
        $sum = array_reduce($csv, fn (string $sum, array $row): string => bcadd($sum, $row[$c] === '' ? '0' : $row[$c], 4), '0');
        $letter = excelColumn($c);
        expect($cell['f'])->toBe("SUM({$letter}{$first}:{$letter}".($totalsRow - 1).')')
            ->and(bccomp((string) $cell['v'], $sum, 4))->toBe(0, "{$report}: total of {$column['header']}");
    }
    // No formula anywhere but the totals (the "=HYPERLINK" customer is text).
    expect(collect($cells)->filter(fn (array $cell, string $ref): bool => $cell['f'] !== null && ! str_ends_with($ref, (string) $totalsRow)))->toBeEmpty();

    $aboutSheet = xlsxSheet($bytes, 2);
    expect($aboutSheet['A1']['v'])->toBe('About this report')->and($aboutSheet['B6']['v'])->toBe('Office Admin')
        // 20 November 2026 09:00, Nairobi time.
        ->and(bccomp((string) $aboutSheet['B5']['v'], '46346.375', 6))->toBe(0);
})->with(array_keys(excelReports()));

it('keeps a customer name that looks like a formula as text', function () {
    config(['billing.report_xlsx_binary' => reportBinary()]);
    $spec = ReportXlsx::spec(app(ReportWorkbooks::class)->monthBills(CarbonImmutable::parse('2026-10-01')), $this->admin);
    $cells = xlsxSheet(ReportXlsx::workbook($spec), 1);
    $names = collect($cells)->filter(fn (array $cell, string $ref): bool => str_starts_with($ref, 'C') && $cell['text'])->pluck('v');

    expect($names)->toContain('=HYPERLINK("http://example.test","Click")');
});
