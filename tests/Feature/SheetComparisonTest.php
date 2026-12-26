<?php

use App\Imports\Customers\AppSnapshot;
use App\Imports\Customers\GoLivePreparation;
use App\Imports\Customers\SheetComparison;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\CutoverService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

// Synthetic people, in the live workbook's shape (as GoLivePreparationTest).
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    $this->sheets = [
        'Customers' => [
            ['CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate', 'OpeningReading', 'OpeningArrears', 'Status'],
            [10101, 'Synthetic Alpha', 'SC-M-1', 712345678, 'Belbur', '', '2024-08-09', 10, 100, 'Active'],
            [10102, 'Synthetic Bravo', 'SC-M-2', '0722000002', 'Belbur', '', '2026-11-10', 3.5, 0, 'Active'],
            [10103, 'Synthetic Charlie', 'SC-M-3', '0722000003', 'Belbur', '', '2025-01-01', 50, 200, 'Active'],
        ],
        'Readings_Bills' => [
            ['ReadingID', 'CustomerID', 'MonthKey', 'BillDate', 'PreviousReading', 'CurrentReading', 'Consumption', 'Bill', 'Arrears', 'TotalDue', 'PaidAmount'],
            [1, 10101, '2026-10', '2026-11-02', 10, 18, 8, 900, 100, 1000, 0],
            [2, 10103, '2026-10', '2026-11-02', 50, 55, 5, 500, 200, 700, 0],
        ],
        'Payments_Log' => [['CustomerID', 'AmountPaid', 'MpesaRef', 'PaymentDate']],
    ];
    $this->keyed = fn (): array => collect($this->sheets)->map(fn (array $rows) => collect(array_slice($rows, 1))
        ->map(fn (array $row) => array_combine(array_map('strval', $rows[0]), $row))->all())->all();
    // The app agreeing with the Sheet for each customer, to change one thing at a time.
    $this->inApp = [
        '10101' => ['CustomerID' => '10101', 'CustomerNumber' => '10101', 'Status' => 'ACTIVE', 'Phone' => '+254712345678', 'OtherPhone' => '', 'MeterNo' => 'SC-M-1', 'LatestReading' => '18.0000', 'LatestReadingDate' => '2026-11-02', 'Balance' => '1000.00', 'GoLiveBalance' => 'confirmed'],
        '10102' => ['CustomerID' => '10102', 'CustomerNumber' => '10102', 'Status' => 'ACTIVE', 'Phone' => '+254722000002', 'OtherPhone' => '', 'MeterNo' => 'SC-M-2', 'LatestReading' => '3.5000', 'LatestReadingDate' => '2026-11-10', 'Balance' => '0.00', 'GoLiveBalance' => 'confirmed'],
        '10103' => ['CustomerID' => '10103', 'CustomerNumber' => '10103', 'Status' => 'ACTIVE', 'Phone' => '+254722000003', 'OtherPhone' => '', 'MeterNo' => 'SC-M-3', 'LatestReading' => '55.0000', 'LatestReadingDate' => '2026-11-02', 'Balance' => '700.00', 'GoLiveBalance' => 'confirmed'],
    ];
    $this->compare = fn (): array => app(SheetComparison::class)->compare(app(GoLivePreparation::class)->prepare(($this->keyed)()), array_values($this->inApp));
});

it('finds nothing when the Sheet and the app agree, allowing for the Sheet\'s rounding', function () {
    $this->inApp['10101']['Balance'] = '1004.50'; // within KES 5

    $result = ($this->compare)();

    expect($result['differences'])->toBe([])
        ->and($result['summary'])->toMatchArray(['customers_in_sheet' => 3, 'customers_in_app' => 3, 'matching' => 3, 'sheet_total' => '1700.00', 'app_total' => '1704.50']);
});

it('lists each difference with what to check', function () {
    $this->inApp['10101']['Balance'] = '600.00';                  // a payment in the app not yet in the Sheet
    $this->inApp['10101']['LatestReading'] = '25.0000';           // read in the app since
    $this->inApp['10101']['LatestReadingDate'] = '2026-11-18';
    $this->inApp['10102']['Phone'] = '+254799000999';             // corrected in the app
    $this->inApp['10103']['MeterNo'] = '';                        // shared meter, not fitted
    $this->inApp['10103']['Status'] = 'DISCONNECTED';
    $this->inApp['10999'] = ['CustomerID' => '10999', 'CustomerNumber' => '10999', 'Status' => 'ACTIVE', 'Phone' => '', 'OtherPhone' => '', 'MeterNo' => '', 'LatestReading' => '', 'LatestReadingDate' => '', 'Balance' => '50.00', 'GoLiveBalance' => ''];
    $this->sheets['Customers'][] = [10104, 'Synthetic Delta', 'SC-M-4', '0722000004', 'Belbur', '', '2026-01-01', 1, 300, 'Active'];

    $result = ($this->compare)();
    $rows = collect($result['differences'])->map(fn (array $r): string => implode(' | ', [$r['CustomerID'], $r['What'], $r['Sheet'], $r['App'], $r['Difference']]))->all();

    expect($rows)->toBe([
        '10104 | Only in the Sheet | KES 300.00 |  | ',
        '10999 | Only in the app |  | KES 50.00 | ',
        '10101 | Balance | KES 1,000.00 | KES 600.00 | -400.00',
        '10101 | Latest reading | 18 (2026-11-02) | 25 (2026-11-18) | +7',
        '10103 | Meter | SC-M-3 |  | ',
        '10102 | Phone | 0722000002 | +254799000999 | ',
        '10103 | Status | Active | DISCONNECTED | ',
    ])
        ->and($result['differences'][2]['Note'])->toContain('a payment in the app not yet in the Sheet')
        ->and($result['differences'][3]['Note'])->toBe('The app has a newer reading: enter it in the Sheet.')
        ->and($result['differences'][4]['Note'])->toContain('No meter fitted in the app')
        ->and($result['summary']['matching'])->toBe(0)
        ->and($result['summary']['by_kind'])->toMatchArray(['Only in the Sheet' => 1, 'Only in the app' => 1, 'Balance' => 1, 'Latest reading' => 1, 'Meter' => 1, 'Phone' => 1, 'Status' => 1]);
});

it('reads a credit the Sheet shows as 0 after the bill it covered', function () {
    // KES 1,000 in credit, a bill of 300: the Sheet shows TotalDue 0 and carries -700 into the next month.
    $this->sheets['Customers'][1][8] = -1000;
    $this->sheets['Readings_Bills'][1] = [1, 10101, '2026-10', '2026-11-02', 10, 18, 8, 300, -1000, 0, 0];
    $this->inApp['10101']['Balance'] = '-700.00';
    expect(($this->compare)()['differences'])->toBe([]);

    $this->inApp['10101']['Balance'] = '-1000.00'; // typed from the Arrears column: the bill is missing
    expect(($this->compare)()['differences'][0])->toMatchArray(['What' => 'Balance', 'Sheet' => 'KES -700.00', 'App' => 'KES -1,000.00', 'Difference' => '-300.00']);
});

it('accepts two phone numbers in one cell when the app has both, and says when one is missing', function () {
    $this->sheets['Customers'][2][3] = '0722000002/0733000002';
    $this->inApp['10102']['OtherPhone'] = '+254733000002';
    expect(($this->compare)()['differences'])->toBe([]);

    $this->inApp['10102']['OtherPhone'] = '';
    expect(($this->compare)()['differences'][0])->toMatchArray(['What' => 'Phone', 'Note' => 'The Sheet has two numbers: add the missing one to the customer in the app.']);
});

it('still lists a payment that may be counted twice in the Sheet, and says how to tell', function () {
    // Never billed: KES 500 paid, logged, and perhaps also taken off the Arrears column by hand.
    $this->sheets['Customers'][2][8] = 687.19;
    $this->sheets['Payments_Log'][] = [10102, 500, 'Cash', '2026-11-18'];
    $this->inApp['10102']['Balance'] = '687.19';

    $row = ($this->compare)()['differences'][0];
    expect($row)->toMatchArray(['What' => 'Balance', 'Sheet' => 'KES 187.19', 'App' => 'KES 687.19'])
        ->and($row['Note'])->toContain('The app matches the Sheet\'s Arrears column (KES 687.19), before KES 500.00 of logged payments.');
});

it('says when the go-live checklist was never finished for a customer, and when that explains the balance', function () {
    // Bravo (nothing owed) and Charlie (KES 700) were never confirmed: the app has no opening balance for them.
    $this->inApp['10102']['GoLiveBalance'] = 'not confirmed';
    $this->inApp['10103']['GoLiveBalance'] = 'not confirmed';
    $this->inApp['10103']['Balance'] = '0.00';
    // A shared meter: imported without its connection, disconnected in the Sheet.
    $this->sheets['Customers'][1][9] = 'Disconnected';
    $this->inApp['10101']['Status'] = 'NO CONNECTION';
    $this->inApp['10101']['MeterNo'] = '';

    $rows = collect(($this->compare)()['differences'])->map(fn (array $r): string => $r['CustomerID'].' | '.$r['What'].' | '.$r['Note']);

    expect($rows->all())->toBe([
        '10102 | Go-live not finished | The opening balance was never confirmed on the go-live checklist, so the app has none for this customer: confirm it there.',
        '10103 | Go-live not finished | The opening balance was never confirmed on the go-live checklist, so the app has none for this customer: confirm it there.',
        '10103 | Balance | No opening balance in the app (go-live not finished): confirming it on the checklist puts this right.',
        '10101 | Meter | No meter fitted in the app (a meter shared with another customer is added by hand).',
        '10101 | Status | No connection in the app (a meter shared with another customer is added by hand): add it, disconnected.',
    ]);
});

it('takes each customer\'s figures from the app, and reads back what it wrote', function () {
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Standard', 'effective_from' => '2026-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $read = Customer::create(['customer_number' => '10101', 'legacy_customer_id' => '10101', 'name' => 'Synthetic Alpha', 'status' => 'ACTIVE', 'phone' => '0712345678', 'alt_phone' => '0733000001']);
    $connection = Connection::create(['connection_number' => 'CON-1', 'customer_id' => $read->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'SC-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '10.0000', 'created_by' => $admin->id]);
    app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '18', $admin); // 8 m3: 1,000.00
    app(PaymentService::class)->recordAndAllocate($read, null, '400.00', 'CASH', now(), $admin);
    // Imported, never read in the app: its opening reading, and its opening balance.
    $opening = Customer::create(['customer_number' => '10102', 'name' => 'Synthetic Bravo', 'status' => 'ACTIVE', 'phone' => '']);
    $connection = Connection::create(['connection_number' => 'CON-2', 'customer_id' => $opening->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'SC-M-2', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-11-10', 'initial_reading' => '3.5000', 'created_by' => $admin->id]);
    app(CutoverService::class)->confirmOpeningBalance($opening, '250.00', now(), $admin, 'Opening balance from the Sheet');

    $shared = Customer::create(['customer_number' => '10103', 'legacy_customer_id' => '10103', 'name' => 'Synthetic Charlie', 'status' => 'ACTIVE', 'phone' => '0722000003']);
    app(CutoverService::class)->confirmOpeningBalance($shared, '120.00', now(), $admin, 'Opening balance from the Sheet');

    // Alpha and Charlie came from the import; Bravo was added in the app.
    $batch = (string) Str::uuid();
    DB::table('customer_import_batches')->insert(['id' => $batch, 'created_by' => $admin->id, 'source_name' => 'customers.csv', 'source_type' => 'csv', 'storage_path' => 'x', 'source_checksum' => 'x',
        'policy_version' => '1', 'status' => 'PREVIEWED', 'manifest_hash' => 'x', 'summary' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    foreach ([$read, $shared] as $i => $customer) {
        DB::table('customer_import_results')->insert(['run_id' => (string) Str::uuid(), 'batch_id' => $batch, 'source_row' => $i + 2, 'outcome' => 'CREATED',
            'customer_id' => $customer->id, 'messages' => '[]', 'imported_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    $rows = collect(app(AppSnapshot::class)->rows())->keyBy('CustomerID');

    expect($rows['10101'])->toBe(['CustomerID' => '10101', 'CustomerNumber' => '10101', 'Status' => 'ACTIVE', 'Phone' => '+254712345678', 'OtherPhone' => '+254733000001', 'MeterNo' => 'SC-M-1', 'LatestReading' => '18.0000', 'LatestReadingDate' => '2026-10-25', 'Balance' => '600.00', 'GoLiveBalance' => 'not confirmed'])
        ->and($rows['10102'])->toMatchArray(['CustomerID' => '10102', 'Phone' => '', 'LatestReading' => '3.5000', 'LatestReadingDate' => '2026-11-10', 'Balance' => '250.00', 'GoLiveBalance' => 'confirmed']);

    $file = tempnam(sys_get_temp_dir(), 'snapshot-');
    $stream = fopen($file, 'wb');
    app(AppSnapshot::class)->write($stream);
    fclose($stream);
    expect(AppSnapshot::read($file))->toBe(array_values($rows->all()));
    file_put_contents($file, "Name,Balance\nX,1\n");
    expect(fn () => AppSnapshot::read($file))->toThrow(RuntimeException::class, 'not an app snapshot');
    @unlink($file);
});

it('compares a workbook with a snapshot from the server, and writes the report privately', function () {
    $folder = sys_get_temp_dir().'/sheet-compare-'.bin2hex(random_bytes(4));
    mkdir($folder, 0700);
    $workbook = $folder.'/workbook.xlsx';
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
    $this->inApp['10103']['Balance'] = '900.00';
    $snapshot = $folder.'/app.csv';
    $handle = fopen($snapshot, 'wb');
    fputcsv($handle, AppSnapshot::HEADERS, ',', '"', '');
    foreach ($this->inApp as $row) {
        fputcsv($handle, array_values($row), ',', '"', '');
    }
    fclose($handle);

    try {
        $this->artisan('sheet:compare', ['workbook' => $workbook, '--app' => $snapshot, '--out' => $folder])
            ->expectsOutputToContain('Owed in total: Sheet KES 1,700.00, app KES 1,900.00 (difference 200.00)')
            ->assertSuccessful();
        $report = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), file($folder.'/sheet-vs-app.csv', FILE_IGNORE_NEW_LINES));
        expect($report[0])->toBe(SheetComparison::HEADERS)
            ->and(array_slice($report[1], 0, 6))->toBe(['10103', 'Synthetic Charlie', 'Balance', 'KES 700.00', 'KES 900.00', '+200.00'])
            ->and(count($report))->toBe(2)
            ->and(substr(sprintf('%o', fileperms($folder.'/sheet-vs-app.csv')), -3))->toBe('600');

        $this->artisan('sheet:compare', ['workbook' => $folder.'/missing.xlsx'])->assertFailed();
        $this->artisan('sheet:compare', ['workbook' => $workbook, '--app' => $workbook])->expectsOutputToContain('not an app snapshot')->assertFailed();
    } finally {
        array_map('unlink', glob($folder.'/*') ?: []);
        rmdir($folder);
    }
});
