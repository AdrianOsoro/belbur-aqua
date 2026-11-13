<?php

use App\Imports\Customers\CustomerImporter;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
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
        ->and(implode(' ', $september['warnings']))->toContain('has no opening reading');
    expect(SourceMeter::query()->where('code', 'EXTRACTION')->value('opening_reading'))->toBe('0.0000');
});
