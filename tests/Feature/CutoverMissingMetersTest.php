<?php

use App\Models\Customer;
use App\Models\CustomerImportResult;
use App\Models\CustomerImportRow;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Queries\CutoverChecklist;
use App\Queries\TodayChecklist;
use App\Services\CutoverService;
use App\Services\DataHealthService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

// 24 Dec 2026: the import left five customers without a meter (none in the Sheet, "00", one meter on two rows). The
// checklist said only "No meter installed", and once their balance was confirmed they left its list altogether.
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-24 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->batch = (string) Str::uuid();
    DB::table('customer_import_batches')->insert(['id' => $this->batch, 'created_by' => $this->admin->id, 'source_name' => 'customers.csv', 'source_type' => 'csv', 'storage_path' => 'x', 'source_checksum' => 'x',
        'policy_version' => '1', 'status' => 'PREVIEWED', 'manifest_hash' => 'x', 'summary' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $this->row = 1;
    // An imported customer the import created without a connection, as it records one.
    $this->imported = function (string $number, array $values, string $message): Customer {
        $customer = Customer::create(['customer_number' => $number, 'legacy_customer_id' => 'L'.$number, 'name' => 'Customer '.$number, 'status' => 'ACTIVE']);
        $row = ++$this->row;
        CustomerImportRow::create(['batch_id' => $this->batch, 'source_row' => $row, 'category' => 'READY', 'legacy_customer_id' => 'L'.$number, 'fingerprint' => str_repeat('a', 64),
            'source_values' => [], 'source_types' => [], 'normalized_values' => $values + ['Status' => 'ACTIVE', 'Zone' => 'Kikapu'], 'issues' => []]);
        CustomerImportResult::create(['run_id' => (string) Str::uuid(), 'batch_id' => $this->batch, 'source_row' => $row, 'legacy_customer_id' => 'L'.$number, 'outcome' => CustomerImportResult::CREATED,
            'customer_id' => $customer->id, 'connection_id' => null, 'messages' => [$message], 'imported_by' => $this->admin->id]);

        return $customer;
    };
    $this->placeholder = ($this->imported)('2623', ['MeterNo' => '00', 'ConnectionDate' => '2025-10-17', 'OpeningReading' => '14.0100', 'OpeningReadingDate' => '2026-12-19'],
        'Meter number is a placeholder (all zeros); add the connection manually.');
    $this->current = ($this->imported)('5480', ['MeterNo' => '24080402', 'ConnectionDate' => '2024-12-20', 'OpeningReading' => '119.0406', 'OpeningReadingDate' => '2026-12-03'],
        'Meter 24080402 appears on 2 rows in this file (counting leading zeros as the same); add the connection manually to the correct customer.');
    $this->former = ($this->imported)('7651', ['MeterNo' => '24080402', 'ConnectionDate' => '2024-12-21', 'OpeningReading' => '10.6756', 'OpeningReadingDate' => '2024-12-21', 'Status' => 'DISCONNECTED'],
        'Meter 24080402 appears on 2 rows in this file (counting leading zeros as the same); add the connection manually to the correct customer.');
    // Balances already confirmed: they used to drop off the list here.
    foreach ([$this->placeholder, $this->current, $this->former] as $customer) {
        app(CutoverService::class)->confirmOpeningBalance($customer, '0.00', now(), $this->admin, 'Live workbook checklist');
    }
});

it('lists the customers still without a meter, with why, and prefills what the Sheet had', function () {
    $missing = app(CutoverChecklist::class)->withoutMeter();

    expect($missing)->toHaveCount(3)
        ->and($missing[$this->placeholder->id])->toMatchArray(['active' => true, 'meter' => '', 'placeholder' => '00', 'reading' => '14.0100', 'read_on' => '2026-12-19'])
        ->and($missing[$this->current->id])->toMatchArray(['active' => true, 'meter' => '24080402', 'shared' => true])
        ->and($missing[$this->former->id]['active'])->toBeFalse();

    $review = app(CutoverChecklist::class)->review();
    expect($review['attention'][$this->placeholder->id])->toBe(['No meter yet: the Sheet\'s meter number is "00". Enter the real one.'])
        ->and($review['attention'][$this->current->id])->toBe(['No meter yet: meter 24080402 is also on customer 7651\'s row (disconnected in the Sheet). Add it here if it is this customer\'s.'])
        // Disconnected in the Sheet (the former occupant): no meter needed, nothing to do.
        ->and($review['attention'])->not->toHaveKey($this->former->id)
        ->and(app(CutoverChecklist::class)->progress()['meters_to_add'])->toBe(2);

    Livewire::test('admin.customers.cutover')
        ->assertSee('Meters to add')->assertSee('Customer 2623')->assertSee('Customer 5480')->assertDontSee('Customer 7651')
        ->assertSet('newMeters.'.$this->current->id, ['meter' => '24080402', 'reading' => '119.0406', 'read_on' => '2026-12-03'])
        ->set('show', 'all')->assertSee('Disconnected in the Sheet, so no meter was added: meter 24080402 is also on customer 5480\'s row.');
});

it('adds the meter in one step, dated as the Sheet has it, and the customer leaves the list', function () {
    Livewire::test('admin.customers.cutover')
        ->call('addMeter', $this->current->id)->assertHasNoErrors()
        ->assertDontSee('Customer 5480');

    $installation = MeterInstallation::query()->sole();
    expect($installation->meter->meter_number)->toBe('24080402')
        ->and($installation->connection->customer_id)->toBe($this->current->id)
        // From the Sheet: connected in Dec 2024 (refused as long ago on the customer page), read on 3 Dec.
        ->and($installation->connection->connected_at)->toStartWith('2024-12-20')
        ->and((string) $installation->initial_reading)->toBe('119.0406')
        ->and($installation->initial_reading_on->toDateString())->toBe('2026-12-03')
        ->and($installation->connection->zone)->toBe('Kikapu')
        ->and(app(CutoverChecklist::class)->withoutMeter())->not->toHaveKey($this->current->id);

    // Once fitted, the other row's note says where.
    expect(CutoverChecklist::withoutMeterReason(app(CutoverChecklist::class)->withoutMeter()[$this->former->id]))
        ->toBe('Disconnected in the Sheet, so no meter was added: meter 24080402 is fitted on customer 5480. Add one only if it is connected.');

    // The shared meter cannot go on the second customer too.
    Livewire::test('admin.customers.cutover')->set('show', 'all')
        ->set('newMeters.'.$this->former->id.'.meter', '24080402')
        ->call('addMeter', $this->former->id)->assertHasErrors(['meterNumber']);
    expect(MeterInstallation::query()->count())->toBe(1);
});

it('is counted the same on Data health', function () {
    $left = app(DataHealthService::class)->findings('go_live_incomplete')->items();

    expect(array_column($left, 'reference'))->toBe(['2623', '5480'])->and(array_unique(array_column($left, 'actual')))->toBe(['No meter yet'])
        ->and($left)->toHaveCount(app(CutoverChecklist::class)->progress()['meters_to_add']);
});

it('asks for the real meter number instead of the placeholder', function () {
    Livewire::test('admin.customers.cutover')
        ->call('addMeter', $this->placeholder->id)->assertHasErrors(['meterNumber' => 'required'])
        ->set('newMeters.'.$this->placeholder->id.'.meter', '000')
        ->call('addMeter', $this->placeholder->id)->assertHasErrors(['meterNumber' => 'regex'])
        ->set('newMeters.'.$this->placeholder->id.'.meter', 'KM-20915')
        ->set('newMeters.'.$this->placeholder->id.'.read_on', '2026-12-30')
        ->call('addMeter', $this->placeholder->id)->assertHasErrors(['readOn'])
        ->set('newMeters.'.$this->placeholder->id.'.read_on', '2026-12-19')
        ->call('addMeter', $this->placeholder->id)->assertHasNoErrors();

    expect(Meter::query()->where('meter_number', 'KM-20915')->sole()->status)->toBe('INSTALLED')
        ->and(app(CutoverChecklist::class)->progress()['meters_to_add'])->toBe(1);
});

it('does not hold back a matching balance in the bulk confirm', function () {
    $owing = ($this->imported)('0129', ['MeterNo' => null, 'ConnectionDate' => '2026-12-23', 'OpeningReading' => '0.0000', 'OpeningReadingDate' => '2026-12-23', 'OpeningArrears' => '250.00'],
        'No meter number, so no connection is created.');

    $review = app(CutoverChecklist::class)->review();
    expect($review['attention'][$owing->id])->toBe(['No meter yet: no meter number in the Sheet. Enter it.'])
        // The balance matches the Sheet: confirmed with the others, and only the meter is left.
        ->and($review['balances'])->toBe([$owing->id => '250.00']);
});

it('says so on the dashboard until every meter is added', function () {
    $item = fn () => collect(app(TodayChecklist::class)->items())->firstWhere('key', 'meters-to-add');
    expect($item()['text'])->toBe('2 imported customers have no meter yet, so they are not read or billed. Add each on the go-live checklist.')
        ->and($item()['rows'])->toHaveCount(2);

    Livewire::test('admin.customers.cutover')->call('addMeter', $this->current->id)
        ->set('newMeters.'.$this->placeholder->id.'.meter', 'KM-20915')->call('addMeter', $this->placeholder->id);
    expect($item())->toBeNull();
});
