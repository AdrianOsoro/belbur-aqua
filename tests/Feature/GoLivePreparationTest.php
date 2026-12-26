<?php

use App\Imports\Customers\CustomerImporter;
use App\Imports\Customers\CustomerImportPreview;
use App\Imports\Customers\GoLivePreparation;
use App\Imports\Customers\Readers\CustomerSourceReader;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportResult;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Queries\BillingRun;
use App\Queries\BillTextInbox;
use App\Queries\CutoverChecklist;
use App\Services\ReadingService;
use Carbon\Carbon;
use Database\Seeders\TariffSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

// A small copy of the live workbook's shape (synthetic people): headers on row 3 of Customers and Readings_Bills,
// row 1 of Payments_Log, as in the real sheet.
const GO_LIVE_A = 4210000000001;
const GO_LIVE_B = 4210000000002;
const GO_LIVE_C = 4210000000003;

beforeEach(function () {
    $this->travelTo('2026-11-16 10:00:00');
    $this->sheets = [
        'Customers' => [
            ['CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate', 'OpeningReading', 'OpeningArrears', 'Status', 'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote', 'FormLabel (used by Form + script — do not edit)'],
            [GO_LIVE_A, 'Synthetic Alpha', 'GL-M-1', 712345678, 'Belbur', '0', '2024-08-09', 10, 100, 'active', '', '', '', '', '', 'Synthetic Alpha - GL-M-1'],
            [GO_LIVE_B, 'Synthetic Bravo', 'GL-M-2', '0722000002', 'Belbur', 'Plot 7', '2026-11-10', 3.5, 0, 'active', '', '', '', '', '', ''],
            [GO_LIVE_C, 'Synthetic Charlie', 'GL-M-1', '0722000003', 'Belbu', '', '2025-01-01', 50, 200, 'active', '', '', '', '', '', ''],
        ],
        'Readings_Bills' => [
            ['ReadingID', 'CustomerID', 'MonthKey', 'BillDate', 'PreviousReading', 'CurrentReading', 'Consumption', 'Bill', 'Arrears', 'TotalDue', 'PaidAmount', 'Stray helper', 7],
            [1, GO_LIVE_A, '2026-09', '2026-10-01', 10, 18, 8, 1200.40, 100, 1300, 1300, 'x', 1],
            [2, GO_LIVE_A, '2026-10', '2026-11-02', 18, 25.5, 7.5, 1000.30, 0, 1000, 0, 'x', 1],
            [3, GO_LIVE_C, '2026-10', '2026-11-02', 50, 48, -2, 200, 200, 400, 0, '', ''],
            [4, 999, '2026-10', '2026-11-02', 1, 2, 1, 300, 0, 300, 0, '', ''],
        ],
        'Payments_Log' => [
            ['CustomerID', 'AmountPaid', 'MpesaRef', 'PaymentDate'],
            [GO_LIVE_A, 1300, 'SYN0000001', '2026-10-10'],
            [GO_LIVE_C, 100, 'SYN0000002', '2029-05-01'],
            [999, 50, 'SYN0000003', '2026-10-10'],
        ],
    ];
    // Rows keyed by header, as GoLivePreparation reads them.
    $this->keyed = fn (): array => collect($this->sheets)->map(fn (array $rows) => collect(array_slice($rows, 1))
        ->map(fn (array $row) => array_combine(array_map('strval', $rows[0]), $row))->all())->all();
});

it('takes the latest reading with its date, and the sheet balance when the two calculations agree', function () {
    $result = app(GoLivePreparation::class)->prepare(($this->keyed)());
    $import = collect($result['import'])->keyBy('CustomerID');

    // Alpha: October's reading, dated its bill; the sheet's 1,000 (rounded) agrees with 100 + 2,200.70 − 1,300.
    expect($import[(string) GO_LIVE_A])->toMatchArray([
        'OpeningReading' => '25.5000', 'OpeningReadingDate' => '2026-11-02', 'OpeningArrears' => '1000.00',
        'Phone' => '0712345678', 'Address' => '', 'ConnectionDate' => '2024-08-09',
    ])
        // Never billed: the Customers sheet's reading, dated the connection; nothing owed.
        ->and($import[(string) GO_LIVE_B])->toMatchArray(['OpeningReading' => '3.5000', 'OpeningReadingDate' => '2026-11-10', 'OpeningArrears' => '0.00', 'Address' => 'Plot 7'])
        // The sheet says 400, its bills and payments make 300: left for a decision.
        ->and($import[(string) GO_LIVE_C]['OpeningArrears'])->toBe('')
        ->and(array_keys($import[(string) GO_LIVE_A]))->toBe(GoLivePreparation::IMPORT_HEADERS);

    $check = collect($result['report'])->keyBy('CustomerID')->map->Check;
    expect($check[(string) GO_LIVE_C])
        ->toContain('Balance: the sheet says KES 400.00, its bills and logged payments make KES 300.00')
        ->toContain('dated 2029-05-01')
        ->toContain('Reading lower than the month before in 2026-10')
        ->toContain('Zone "Belbu" is on this customer only: a typo of "Belbur"?')
        ->toContain('Meter GL-M-1 is also on another customer')
        ->and($check[(string) GO_LIVE_B])->toContain('Never billed in the sheet');

    expect($result['summary'])->toMatchArray([
        'customers' => 3, 'readings_moved' => 2, 'never_billed' => 1, 'not_read_in_newest_month' => 0,
        'balances_agreed' => 2, 'balances_to_decide' => 1, 'placeholder_addresses' => 1,
        'rows_for_unknown_customers' => 2, 'newest_month' => '2026-10', 'arrears_total' => '1000.00',
    ]);
});

it('imports what is left of a credit the sheet shows as 0, but not a negative bill', function () {
    // Alpha: KES 2,395 in credit, then a bill of 1,054.13 the credit covered (the sheet shows TotalDue 0).
    $this->sheets['Customers'][1][8] = 0;
    $this->sheets['Readings_Bills'][1] = [1, GO_LIVE_A, '2026-09', '2026-10-01', 10, 18, 8, 2605, 0, 2605, 5000, 'x', 1];
    $this->sheets['Readings_Bills'][2] = [2, GO_LIVE_A, '2026-10', '2026-11-02', 18, 25.5, 7.5, 1054.13, -2395, 0, 0, 'x', 1];
    $this->sheets['Payments_Log'][1] = [GO_LIVE_A, 5000, 'SYN0000001', '2026-10-10'];
    // Charlie: a reading lower than the last made the bill negative. That is a mistake, not a credit.
    $this->sheets['Customers'][3][8] = 200;
    $this->sheets['Readings_Bills'][3] = [3, GO_LIVE_C, '2026-10', '2026-11-02', 50, 48, -2, -700, 200, 0, 0, '', ''];
    $this->sheets['Payments_Log'][2] = [GO_LIVE_B, 0, 'SYN0000002', '2026-10-10'];

    $result = app(GoLivePreparation::class)->prepare(($this->keyed)());
    $import = collect($result['import'])->keyBy('CustomerID');

    expect($import[(string) GO_LIVE_A]['OpeningArrears'])->toBe('-1340.87')
        ->and($import[(string) GO_LIVE_C]['OpeningArrears'])->toBe('')
        ->and(collect($result['report'])->keyBy('CustomerID')[(string) GO_LIVE_A])->toMatchArray(['LastBillArrears' => '-2395.00', 'LastBill' => '1054.13', 'LastBillPaid' => '0.00', 'SheetRunningBalance' => '-1340.87']);
});

it('writes only columns the importer accepts', function () {
    expect(array_diff(GoLivePreparation::IMPORT_HEADERS, CustomerSourceReader::HEADERS))->toBe([]);
});

it('prepares a file the importer takes, whose readings the go-live checklist batches', function () {
    $folder = sys_get_temp_dir().'/go-live-test-'.bin2hex(random_bytes(4));
    $workbook = $folder.'.xlsx';
    // (A meter on two rows is fitted to neither: the importer asks for it to be added by hand.)
    $this->sheets['Customers'][3][2] = 'GL-M-3';
    $writer = new Writer;
    $writer->openToFile($workbook);
    $first = true;
    foreach ($this->sheets as $name => $rows) {
        $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName($name);
        $first = false;
        if ($name !== 'Payments_Log') {
            $writer->addRow(Row::fromValues(['Belbur Aqua: '.$name]));
            $writer->addRow(Row::fromValues(['']));
        }
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
    }
    $writer->close();

    try {
        $this->artisan('go-live:prepare', ['workbook' => $workbook, '--out' => $folder])
            ->expectsOutputToContain('Agreed opening balances total KES 1,000.00')
            ->assertSuccessful();
        expect(file_exists($folder.'/go-live-reconciliation.csv'))->toBeTrue()
            ->and(substr(sprintf('%o', fileperms($folder.'/customers-for-import.csv')), -3))->toBe('600');

        // (The importer keeps a private copy of each upload: on a fake disk, not the app's real storage.)
        Storage::fake('customer-imports');
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        $this->actingAs($admin);
        $upload = new UploadedFile($folder.'/customers-for-import.csv', 'customers-for-import.csv', 'text/csv', null, true);
        $batch = app(CustomerImportPreview::class)->stage($upload, $admin);
        expect(app(CustomerImporter::class)->import($batch, $admin)['created'])->toBe(3);
    } finally {
        @unlink($folder.'/customers-for-import.csv');
        @unlink($folder.'/go-live-reconciliation.csv');
        @rmdir($folder);
        @unlink($workbook);
    }

    $alpha = MeterInstallation::whereHas('connection.customer', fn ($q) => $q->where('legacy_customer_id', (string) GO_LIVE_A))->sole();
    $bravo = MeterInstallation::whereHas('connection.customer', fn ($q) => $q->where('legacy_customer_id', (string) GO_LIVE_B))->sole();
    $charlie = Customer::where('legacy_customer_id', (string) GO_LIVE_C)->sole();
    $review = app(CutoverChecklist::class)->review();

    // The first bill is measured from October's reading, and both readings are recent enough to confirm together.
    expect((string) $alpha->initial_reading)->toBe('25.5000')
        ->and(array_keys($review['readings']))->toEqualCanonicalizing([$alpha->id, $bravo->id])
        ->and($review['importedTotal'])->toBe('1000.00')
        ->and($review['attention'][$charlie->id])->toContain('No opening arrears in the import file: enter the balance (go-live:prepare leaves it blank when the sheet and its payments disagree; the reconciliation report has both), or 0 if nothing is owed.');
});

it('says why a high first bill is worth checking', function () {
    // (Without a photo, as the meter agent reads: "No photo" hid this warning on every first bill in the dress rehearsal.)
    $row = fn (string $used) => (object) ['consumption' => $used, 'months_covered' => 1, 'previous_reading' => '12.5000', 'usual' => null,
        'is_estimated' => false, 'no_photo' => true, 'edited_at' => null, 'customer_id' => null];

    expect(app(BillTextInbox::class)->warning($row('42.0000')))
        ->toBe('First bill on this meter, and high: 42.0 m³, more than the 30 m³ expected. Check the opening reading it was measured from (12.5).')
        ->and(app(BillTextInbox::class)->warning($row('8.0000')))->toBe('No photo of the meter: check the reading looks right before sending.');
});

it('bills an imported meter from the round after its dated opening reading', function () {
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->seed(TariffSeeder::class);
    $batch = CustomerImportBatch::query()->create([
        'id' => (string) Str::uuid(), 'created_by' => $admin->id, 'source_name' => 'live.csv', 'source_type' => 'csv',
        'storage_path' => 'go-live/test.csv', 'source_checksum' => str_repeat('a', 64), 'policy_version' => 'customer-preview-v1',
        'status' => 'PREVIEWED', 'manifest_hash' => str_repeat('b', 64), 'summary' => ['total' => 2],
    ]);
    // Imported today (16 Nov, inside October's round): one read on 2 November (October's reading, billed in the
    // sheet), one last read on 1 September (August's: September and October were never billed).
    $imported = function (string $n, string $readOn) use ($admin, $batch): MeterInstallation {
        $customer = Customer::create(['customer_number' => "GL-{$n}", 'name' => "Go-live {$n}", 'status' => 'ACTIVE', 'legacy_customer_id' => "42000000000{$n}"]);
        $connection = Connection::create(['connection_number' => "CON-GL-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2024-08-09']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "M-GL-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2024-08-09', 'initial_reading' => '20.0000', 'initial_reading_on' => $readOn, 'created_by' => $admin->id]);
        CustomerImportResult::query()->create(['run_id' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_row' => (int) $n,
            'legacy_customer_id' => $customer->legacy_customer_id, 'outcome' => CustomerImportResult::CREATED, 'customer_id' => $customer->id,
            'connection_id' => $connection->id, 'messages' => [], 'imported_by' => $admin->id]);

        return $installation;
    };
    $october = $imported('01', '2026-11-02');
    $august = $imported('02', '2026-09-01');
    $run = app(BillingRun::class);
    $readings = app(ReadingService::class);

    // October is not due again for the meter read on 2 November (the agent's list said "Still to read for October").
    expect($run->missingConnectionIds(Carbon::parse('2026-10-01')))->toBe([$august->connection_id])
        ->and($run->missingConnectionIds(Carbon::parse('2026-11-01')))->toContain($october->connection_id)
        ->and(fn () => $readings->record($october, Carbon::parse('2026-10-01'), Carbon::parse('2026-11-16'), '28.0000', $admin))
        ->toThrow(ValidationException::class, 'This meter\'s opening reading, read 2 Nov 2026, is October 2026\'s (billed before go-live): its first bill is for November 2026 or later, not October 2026.');

    // The meter last read in August: the reader is told the bill covers two months...
    $this->actingAs(User::factory()->create(['role' => 'METER_AGENT', 'active' => true]));
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $august->connection_id)
        ->assertSeeText('Monthly bill for October 2026 · covers 2 months, since it was last billed');
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $october->connection_id)
        ->assertDontSee('covers');
    // ...and its first bill covers September and October, a standing fee for each.
    $bill = $readings->record($august, Carbon::parse('2026-10-01'), Carbon::parse('2026-11-16'), '36.0000', $admin); // (record() returns the bill)
    expect($bill->months_covered)->toBe(2)
        ->and((string) $bill->standing_fee)->toBe('400.00');
});

it('works out opening balances from bills and payments when the billing workbook itself is uploaded', function () {
    $workbook = sys_get_temp_dir().'/go-live-direct-'.bin2hex(random_bytes(4)).'.xlsx';
    $this->sheets['Customers'][3][2] = 'GL-M-3';
    $writer = new Writer;
    $writer->openToFile($workbook);
    $first = true;
    foreach ($this->sheets as $name => $rows) {
        $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName($name);
        $first = false;
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
    }
    $writer->close();

    Storage::fake('customer-imports');
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($admin);
    try {
        $batch = app(CustomerImportPreview::class)->stage(new UploadedFile($workbook, 'Billing - LIVE.xlsx', null, null, true), $admin);
    } finally {
        @unlink($workbook);
    }

    // The workbook's own Arrears column says 100 and 200; the balances come from bills and payments instead.
    expect($batch->summary['prepared'])->toBe(['agreed' => 2, 'to_decide' => 1, 'arrears_total' => '1000.00', 'to_check' => $batch->summary['prepared']['to_check']])
        ->and(Storage::disk('customer-imports')->exists($batch->id.'/reconciliation.csv'))->toBeTrue();
    // Before importing, the page says where the balances came from, offers the reconciliation, and points on.
    Livewire::withQueryParams(['batch' => $batch->id])->test('admin.customers.import-customers')
        ->assertSeeText('Opening balances were worked out from each customer\'s bills and payments.', false)
        ->assertSeeText('1 customer disagrees with their own bills and payments')
        ->assertSee('KES 1,000.00')->assertSee('Download the reconciliation')
        ->assertSee('3. Confirm readings and balances')
        ->call('downloadReconciliation')->assertFileDownloaded();

    app(CustomerImporter::class)->import($batch, $admin);
    expect(app(CutoverChecklist::class)->review()['importedTotal'])->toBe('1000.00');
});
