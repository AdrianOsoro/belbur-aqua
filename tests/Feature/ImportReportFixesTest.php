<?php

use App\Imports\Customers\CustomerImporter;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
use App\Models\CustomerImportRow;
use App\Models\CutoverEvent;
use App\Models\SourceMeter;
use App\Models\User;
use App\Models\Zone;
use App\Queries\WaterBalance;
use App\Services\SourceReadingService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Import and report fixes from the pre-launch deep test on the real workbook.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    Storage::fake('customer-imports');
    Storage::fake('local');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    Zone::ensure('Belbur');
    $this->plan = function (array $rows): array {
        $defaults = ['CustomerID' => '', 'Name' => '', 'MeterNo' => '', 'Phone' => '', 'Zone' => '', 'Address' => '', 'ConnectionDate' => '', 'OpeningReading' => '',
            'OpeningArrears' => '', 'Status' => '', 'DisconnectedDate' => '', 'DisconnectedReason' => '', 'ReconnectedDate' => '', 'DisconnectedBy' => '', 'DisconnectedNote' => ''];
        $out = fopen('php://temp', 'w+b');
        fputcsv($out, array_keys($defaults), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_values(array_replace($defaults, $row)), ',', '"', '');
        }
        rewind($out);
        $this->batch = app(CustomerImportPreview::class)->stage(UploadedFile::fake()->createWithContent('customers.csv', (string) stream_get_contents($out)), $this->admin);

        return collect(app(CustomerImporter::class)->plan($this->batch))->keyBy('source_row')->all();
    };
    $this->row = fn (string $id, array $overrides = []) => array_replace(['CustomerID' => $id, 'Name' => 'Loice Toroitich', 'Phone' => '0725597104',
        'MeterNo' => '23103325', 'Zone' => 'Belbur', 'ConnectionDate' => '2024-08-09', 'OpeningReading' => '41.4256', 'Status' => 'active'], $overrides);
    ($this->plan)([($this->row)('1781431429743')]);
    app(CustomerImporter::class)->import($this->batch, $this->admin);
});

it('says what an updated workbook changes for a customer already imported, instead of "nothing to change"', function () {
    $plan = ($this->plan)([($this->row)('1781431429743', ['Phone' => '0711000000', 'Status' => 'disconnected', 'DisconnectedDate' => '2026-11-01', 'MeterNo' => '26020460'])]);

    expect($plan[2]['action'])->toBe(CustomerImporter::SKIP)
        ->and($plan[2]['notes'][0])->toContain('NOT applied')->toContain('phone 0725597104 → 0711000000')
        ->toContain('connection active → disconnected')->toContain('meter 23103325 → 26020460');
});

it('does not create a second customer or meter from Excel re-save artefacts', function (array $overrides) {
    $plan = ($this->plan)([($this->row)('1781431429799', $overrides + ['Name' => 'Someone Else', 'Phone' => '0799000000'])]);

    expect($plan[2]['action'])->toBe(CustomerImporter::CREATE)
        ->and(implode(' ', $plan[2]['notes']))->toContain('already registered');
})->with([
    'meter with .0' => [['MeterNo' => '23103325.0']],
    'meter with a leading zero' => [['MeterNo' => '023103325']],
]);

it('reads an ID retyped with .0 or thousands commas as the same customer', function (string $id) {
    $plan = ($this->plan)([($this->row)($id)]);

    expect($plan[2]['action'])->toBe(CustomerImporter::SKIP)->and($plan[2]['customer_number'])->toBe(Customer::query()->value('customer_number'));
})->with(['1781431429743.0', '1,781,431,429,743']);

it('spots the same person submitted again with a new CustomerID', function () {
    $plan = ($this->plan)([($this->row)('1781499999999', ['Name' => 'LOICE TOROITICH', 'MeterNo' => '24000001'])]);

    expect($plan[2]['action'])->toBe(CustomerImporter::SKIP)->and($plan[2]['notes'][0])->toContain('imported with CustomerID 1781431429743');
});

it('imports the customer even when a column it does not use has a bad value', function () {
    $plan = ($this->plan)([($this->row)('1781431429800', ['Name' => 'Arrears Typo', 'Phone' => '0788000000', 'MeterNo' => '24000002', 'OpeningArrears' => '500/=', 'ReconnectedDate' => 'n/a'])]);

    expect($plan[2]['action'])->toBe(CustomerImporter::CREATE)
        ->and(implode(' ', $plan[2]['notes']))->toContain('OpeningArrears was left out')->toContain('ReconnectedDate was left out');
});

it('warns that a misspelt zone would be created as a new one', function () {
    $plan = ($this->plan)([($this->row)('1781431429801', ['Name' => 'Zone Typo', 'Phone' => '0788000001', 'MeterNo' => '24000003', 'Zone' => 'Belbu'])]);

    expect(implode(' ', $plan[2]['notes']))->toContain('Zone "Belbu" is not on the zones list')->toContain('did you mean Belbur?');
});

it('does not count a borehole\'s lifetime total as one month when no opening reading was set', function () {
    app(SourceReadingService::class)->recordMonth(['EXTRACTION' => '48250'], Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), $this->admin);
    $september = app(WaterBalance::class)->month(Carbon::parse('2026-09-01'));

    expect($september['nrw'])->toBeNull()
        ->and($september['extracted'])->toBeNull() // its starting point, not a month's pumping
        ->and(implode(' ', $september['warnings']))->toContain('first reading, its starting point');
    expect(SourceMeter::query()->where('code', 'EXTRACTION')->value('opening_reading'))->toBe('0.0000');
});

it('compares a re-uploaded workbook with what was imported, not with later edits in the app', function () {
    // The office corrected the phone in the app; the workbook still has the old one: not a change in the file.
    Customer::query()->update(['phone' => '0700111222']);
    $plan = ($this->plan)([($this->row)('1781431429743', ['OpeningArrears' => '800'])]);

    expect($plan[2]['notes'][0])->not->toContain('phone')
        ->toContain('opening arrears')->toContain('→ 800');
});

it('reports a changed phone in the file along with the app\'s own change', function () {
    Customer::query()->update(['phone' => '0700111222']);
    $plan = ($this->plan)([($this->row)('1781431429743', ['Phone' => '0711000000'])]);

    expect($plan[2]['notes'][0])->toContain('phone 0725597104 → 0711000000')->toContain('already changed in the app to 0700111222');
});

it('imports the same person once when the file has them twice under different IDs', function () {
    $plan = ($this->plan)([
        ($this->row)('1781431429900', ['Name' => 'Mary  Atieno', 'Phone' => '0799000111', 'MeterNo' => '24000010']),
        ($this->row)('1781431429901', ['Name' => 'mary atieno', 'Phone' => '0799000111', 'MeterNo' => '24000011']),
    ]);

    expect($plan[2]['action'])->toBe(CustomerImporter::CREATE)
        ->and($plan[3]['action'])->toBe(CustomerImporter::SKIP)
        ->and($plan[3]['notes'][0])->toContain('row 2 of this file');
});

it('suggests the more common spelling of a new zone used elsewhere in the file', function () {
    $rows = [];
    foreach (range(1, 3) as $i) {
        $rows[] = ($this->row)('17814314300'.$i, ['Name' => "Zone Person {$i}", 'Phone' => '079900020'.$i, 'MeterNo' => '2400002'.$i, 'Zone' => 'Kapsoya']);
    }
    $rows[] = ($this->row)('178143143009', ['Name' => 'Zone Typo', 'Phone' => '0799000209', 'MeterNo' => '24000029', 'Zone' => 'Kapsoy']);
    $plan = ($this->plan)($rows);

    expect(implode(' ', $plan[5]['notes']))->toContain('did you mean Kapsoya (on 3 rows of this file)?');
});

it('warns about a date before 2000', function () {
    $plan = ($this->plan)([($this->row)('1781431430100', ['Name' => 'Old Date', 'Phone' => '0799000300', 'MeterNo' => '24000030', 'ConnectionDate' => '1924-08-09'])]);

    expect(implode(' ', $plan[2]['notes']))->toContain('before 2000');
});

it('compares re-uploaded arrears with the balance confirmed at go-live', function () {
    $customer = Customer::query()->sole();
    CutoverEvent::query()->create(['customer_id' => $customer->id, 'type' => 'OPENING_BALANCE', 'previous_value' => '0', 'confirmed_value' => '2477.42',
        'reason' => 'Reconciled ledger', 'recorded_by' => $this->admin->id]);

    $same = ($this->plan)([($this->row)('1781431429743', ['OpeningArrears' => '2477.42'])]);
    expect($same[2]['notes'][0])->toContain('nothing to change');

    $changed = ($this->plan)([($this->row)('1781431429743', ['OpeningArrears' => '2500.00'])]);
    expect($changed[2]['notes'][0])->toContain('opening arrears 2477.42 → 2500.00 (the opening balance confirmed at go-live is 2477.42');
});

it('imports the second of two rows for one person when the first cannot be imported', function () {
    $plan = ($this->plan)([
        ($this->row)('1781431430200', ['Name' => 'Ann Chebet', 'Phone' => '0799000400', 'MeterNo' => '24000040', 'ConnectionDate' => '2099-01-01']),
        ($this->row)('1781431430201', ['Name' => 'Ann Chebet', 'Phone' => '0799000400', 'MeterNo' => '24000041']),
    ]);

    expect($plan[2]['action'])->toBe(CustomerImporter::SKIP)->and($plan[3]['action'])->toBe(CustomerImporter::CREATE);
});

it('skips a row whose CustomerID is too long without stopping the rest of the import', function () {
    ($this->plan)([
        ($this->row)(str_repeat('9', 52), ['Name' => 'Long Id', 'Phone' => '0799000500', 'MeterNo' => '24000050']),
        ($this->row)('1781431430500', ['Name' => 'After Long', 'Phone' => '0799000501', 'MeterNo' => '24000051']),
    ]);
    app(CustomerImporter::class)->import($this->batch, $this->admin);

    expect(Customer::query()->where('legacy_customer_id', '1781431430500')->exists())->toBeTrue();
});

it('reports a phone added in the file for a customer imported without one', function () {
    Customer::query()->update(['phone' => null]);
    CustomerImportRow::query()->get()->each(function ($row) {
        $values = $row->normalized_values;
        $values['Phone'] = null;
        $row->normalized_values = $values;
        $row->save();
    });
    $plan = ($this->plan)([($this->row)('1781431429743', ['Phone' => '0711000000'])]);

    expect($plan[2]['notes'][0])->toContain('phone none → 0711000000');
});
