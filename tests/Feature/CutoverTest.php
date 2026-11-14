<?php

use App\Models\AccountAdjustment;
use App\Models\BillingPeriod;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportResult;
use App\Models\CustomerImportRow;
use App\Models\CutoverEvent;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\User;
use App\Queries\BillingRun;
use App\Services\AccountService;
use App\Services\CutoverService;
use App\Services\ReadingService;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['customer_number' => 'CUT-1', 'name' => 'Cutover customer', 'status' => 'ACTIVE', 'legacy_customer_id' => '9100000000099']);
    $connection = Connection::create(['connection_number' => 'CON-CUT-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2024-08-09']);
    $meter = Meter::create(['meter_number' => 'M-CUT-1', 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $connection->id, 'meter_id' => $meter->id, 'installed_at' => '2024-08-09',
        'initial_reading' => '41.4256', 'created_by' => $this->admin->id,
    ]);
    $this->cutover = app(CutoverService::class);
});

it('verifies an opening reading once, allowing a reasoned change only while the meter is unused', function () {
    expect(fn () => $this->cutover->verifyOpeningReading($this->installation, '45', $this->admin))
        ->toThrow(ValidationException::class, 'reason');

    $event = $this->cutover->verifyOpeningReading($this->installation, '45', $this->admin, 'Site visit 30 Oct');

    expect($this->installation->fresh()->initial_reading)->toBe('45.0000')
        ->and($event->previous_value)->toBe('41.4256')
        ->and(fn () => $this->cutover->verifyOpeningReading($this->installation, '45', $this->admin))->toThrow(ValidationException::class, 'already verified');
});

it('will not move an opening reading that readings already depend on', function () {
    MeterReading::create([
        'meter_installation_id' => $this->installation->id, 'billing_period' => '2026-10-01', 'reading_date' => '2026-10-02',
        'reading_value' => '50.0000', 'reading_purpose' => 'MONITORING', 'recorded_by' => $this->admin->id,
    ]);

    expect(fn () => $this->cutover->verifyOpeningReading($this->installation, '45', $this->admin, 'Change'))
        ->toThrow(ValidationException::class, 'can no longer change');
    expect($this->cutover->verifyOpeningReading($this->installation, '41.4256', $this->admin)->previous_value)->toBeNull();
});

it('confirms an opening balance once as an opening balance, a credit, or zero', function (string $amount, ?string $type, string $balance) {
    $this->cutover->confirmOpeningBalance($this->customer, $amount, Carbon::parse('2026-10-31'), $this->admin, 'LIVE workbook');

    expect(AccountAdjustment::query()->value('type'))->toBe($type)
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe($balance)
        ->and(fn () => $this->cutover->confirmOpeningBalance($this->customer, '1', now(), $this->admin, 'Again'))->toThrow(ValidationException::class, 'already confirmed');
})->with([
    'owes' => ['2377.42', 'OPENING_BALANCE', '2377.42'],
    'credit' => ['-808.45', 'CREDIT_ADJUSTMENT', '-808.45'],
    'settled' => ['0', null, '0.00'],
]);

it('lets only administrators perform cutover steps', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    expect(fn () => $this->cutover->verifyOpeningReading($this->installation, '41.4256', $agent))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->cutover->confirmOpeningBalance($this->customer, '0', now(), $agent, 'x'))->toThrow(AuthorizationException::class)
        ->and(CutoverEvent::count())->toBe(0);
});

it('prefills spreadsheet arrears and completes both steps from the checklist page', function () {
    $batch = CustomerImportBatch::query()->create([
        'id' => (string) Str::uuid(), 'created_by' => $this->admin->id, 'source_name' => 'live.xlsx', 'source_type' => 'xlsx',
        'storage_path' => 'cutover/source.xlsx', 'source_checksum' => str_repeat('a', 64), 'policy_version' => 'customer-preview-v1',
        'status' => 'PREVIEWED', 'manifest_hash' => str_repeat('b', 64), 'summary' => ['total' => 1],
    ]);
    $normalized = array_fill_keys(['CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate', 'OpeningReading', 'OpeningArrears', 'Status', 'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote'], null);
    $normalized = ['CustomerID' => '9100000000099', 'OpeningArrears' => '2377.42'] + $normalized;
    CustomerImportRow::query()->create([
        'batch_id' => $batch->id, 'source_row' => 4, 'category' => 'READY', 'legacy_customer_id' => '9100000000099',
        'fingerprint' => str_repeat('c', 64), 'source_values' => $normalized, 'source_types' => [], 'normalized_values' => $normalized, 'issues' => [],
    ]);
    // This upload was imported: it created the customer (only such an upload's arrears count).
    CustomerImportResult::query()->create(['run_id' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_row' => 4,
        'legacy_customer_id' => '9100000000099', 'outcome' => CustomerImportResult::CREATED, 'customer_id' => $this->customer->id,
        // (The importer records the connection it created: only those are go-live steps.)
        'connection_id' => $this->installation->connection_id, 'messages' => [], 'imported_by' => $this->admin->id]);
    $this->actingAs($this->admin);

    Livewire::test('admin.customers.cutover')
        ->assertSee('Spreadsheet: 2,377.42')
        ->assertSet('openingBalances.'.$this->customer->id, '2377.42')
        ->call('confirmBalance', $this->customer->id)
        ->assertHasErrors('balanceSource')
        // An opening balance date in a closed month is refused where the date is (nothing showed before).
        ->tap(fn () => BillingPeriod::query()->updateOrCreate(['period' => '2026-09-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]))
        ->set('balanceSource', 'LIVE workbook')->set('balanceAsOf', '2026-09-30')->call('confirmBalance', $this->customer->id)->assertHasErrors('balanceAsOf')
        // (Also as a toast: confirming a row far down the page, the message at the top went unseen.)
        ->assertDispatched('toast', type: 'error', message: 'September 2026 is closed: date the opening balances in an open month.')
        // One keystroke too many in the year ("20266") read as a date in 2006: refused, not saved twenty years back.
        ->set('balanceAsOf', '20266-05-20')->call('confirmBalance', $this->customer->id)->assertHasErrors('balanceAsOf')
        ->tap(fn () => BillingPeriod::query()->where('period', '2026-09-01')->delete())
        ->set('balanceAsOf', now()->toDateString())
        // A balance other than the sheet's (here the sign typed the wrong way) needs a reason on the row.
        ->set('balanceSource', 'LIVE workbook, 31 Oct 2026')->set('openingBalances.'.$this->customer->id, '-2377.42')
        ->call('confirmBalance', $this->customer->id)
        ->assertHasErrors('openingBalance')
        // An amount the confirmation cannot read is refused with a message, not an error page.
        ->set('openingBalances.'.$this->customer->id, '8e2')->call('confirmBalance', $this->customer->id)->assertHasErrors('openingBalance')
        // A different amount however it is typed ("+", a trailing point) needs the reason too; a comma out of place is refused.
        ->set('openingBalances.'.$this->customer->id, '+2377.')->call('confirmBalance', $this->customer->id)->assertHasErrors('openingBalance')
        ->set('openingBalances.'.$this->customer->id, '2,37742')->call('confirmBalance', $this->customer->id)->assertHasErrors('openingBalance')
        ->set('openingBalances.'.$this->customer->id, '2,377.42')
        ->set('balanceSource', 'LIVE workbook, 31 Oct 2026')
        ->call('confirmBalance', $this->customer->id)
        ->assertHasNoErrors()
        ->call('verifyReading', $this->installation->id)
        ->assertHasNoErrors()
        ->assertSee('Every imported customer is ready for go-live.');

    expect(app(AccountService::class)->accountBalance($this->customer))->toBe('2377.42');
});

it('uses the Nairobi operating day for future-date rules', function () {
    // 00:30 in Nairobi is still the previous day in UTC.
    $this->travelTo(Carbon::parse('2026-11-01 00:30:00', 'Africa/Nairobi'));

    expect(BusinessDate::today()->toDateString())->toBe('2026-11-01')
        ->and(BusinessDate::isFuture(Carbon::parse('2026-11-01')))->toBeFalse();
});

it('corrects a verified opening reading while nothing has been read against the meter', function () {
    // Confirmed in bulk with a typo (1041.4256 for 41.4256): the meter would be blocked for good.
    $this->installation->update(['initial_reading' => '1041.4256']);
    $this->cutover->verifyOpeningReading($this->installation, '1041.4256', $this->admin);

    expect(fn () => $this->cutover->verifyOpeningReading($this->installation, '41.4256', $this->admin))->toThrow(ValidationException::class, 'reason');
    $event = $this->cutover->verifyOpeningReading($this->installation, '41.4256', $this->admin, 'Typo in the spreadsheet');

    expect($this->installation->fresh()->initial_reading)->toBe('41.4256')
        ->and($event->previous_value)->toBe('1041.4256')
        ->and(CutoverEvent::query()->where('type', 'OPENING_READING')->count())->toBe(1);
});

it('refuses a correction of a verified opening reading made from a page showing an older value', function () {
    $this->cutover->verifyOpeningReading($this->installation, '41.4256', $this->admin);
    // Another administrator corrects it first; this page still shows 41.4256.
    $this->cutover->verifyOpeningReading($this->installation, '320', $this->admin, 'Site visit', '41.4256');

    expect(fn () => $this->cutover->verifyOpeningReading($this->installation, '310', $this->admin, 'Typo', '41.4256'))
        ->toThrow(ValidationException::class, 'Another administrator corrected this meter\'s opening reading to 320.0000 meanwhile');
    expect($this->installation->fresh()->initial_reading)->toBe('320.0000');

    $this->actingAs($this->admin);
    Livewire::test('admin.customers.cutover')
        ->set('openingReadings.'.$this->installation->id, '330')->set('readingReasons.'.$this->installation->id, 'Checked again')
        ->call('verifyReading', $this->installation->id, '320.0000')
        ->assertHasNoErrors()->assertDispatched('toast', type: 'success', message: 'Opening reading corrected to 330.0000.');
});

it('refuses a date whose year has a figure too many or too few', function (string $value, bool $passes) {
    expect(Validator::make(['d' => $value], ['d' => 'required|date'])->passes())->toBe($passes);
})->with([['2026-05-20', true], ['2026-11-14T10:00', true], ['20266-05-20', false], ['0026-05-20', false], ['226-05-20', false]]);

it('refuses to verify an opening reading another administrator verified meanwhile', function () {
    // The other admin verifies 110 first; this page still shows the meter unverified.
    $this->cutover->verifyOpeningReading($this->installation, '110', $this->admin, 'Photo shows 110');

    expect(fn () => $this->cutover->verifyOpeningReading($this->installation, '120', $this->admin, 'Photo shows 120', firstVerify: true))
        ->toThrow(ValidationException::class, 'Another administrator verified this meter\'s opening reading as 110.0000 meanwhile');
    expect($this->installation->fresh()->initial_reading)->toBe('110.0000');
});

it('says what is wrong with a refused date, without a code name', function () {
    $errors = Validator::make(['balanceAsOf' => '20266-05-20'], ['balanceAsOf' => 'date'])->errors();

    expect($errors->first('balanceAsOf'))->toBe('Enter a real date, with a four-figure year.');
});

it('tells the admin as a toast when their verify lost to another administrator\'s', function () {
    $this->actingAs($this->admin);
    $page = Livewire::test('admin.customers.cutover')->set('openingReadings.'.$this->installation->id, '120')
        ->set('readingReasons.'.$this->installation->id, 'Photo shows 120');
    // The other admin verifies first (the row may then leave the list: the toast is what the admin sees).
    $this->cutover->verifyOpeningReading($this->installation, '110', $this->admin, 'Photo shows 110');

    $page->call('verifyReading', $this->installation->id, null, true)
        ->assertDispatched('toast', type: 'error')->assertHasErrors('openingReading');
    expect($this->installation->fresh()->initial_reading)->toBe('110.0000');
});

it('does not take a first reading for an imported connection for a month before it was imported', function () {
    $this->travelTo(Carbon::parse('2026-11-14 10:00:00', 'Africa/Nairobi'));
    $this->installation->forceFill(['created_at' => now()])->save();
    $batch = CustomerImportBatch::query()->create([
        'id' => (string) Str::uuid(), 'created_by' => $this->admin->id, 'source_name' => 'live.xlsx', 'source_type' => 'xlsx',
        'storage_path' => 'cutover/source.xlsx', 'source_checksum' => str_repeat('a', 64), 'policy_version' => 'customer-preview-v1',
        'status' => 'PREVIEWED', 'manifest_hash' => str_repeat('b', 64), 'summary' => ['total' => 1],
    ]);
    CustomerImportResult::query()->create(['run_id' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_row' => 4,
        'legacy_customer_id' => '9100000000099', 'outcome' => CustomerImportResult::CREATED, 'customer_id' => $this->customer->id,
        'connection_id' => $this->installation->connection_id, 'messages' => [], 'imported_by' => $this->admin->id]);

    // The starting reading (and the arrears) already count July's water: billing it again added a standing fee per month.
    expect(fn () => app(ReadingService::class)->record($this->installation, Carbon::parse('2026-07-01'), now(), '60', $this->admin))
        ->toThrow(ValidationException::class, 'its first bill is for that month or later')
        ->and(app(BillingRun::class)->missingConnectionIds(Carbon::parse('2026-07-01')))->not->toContain($this->installation->connection_id)
        ->and(app(BillingRun::class)->missingConnectionIds(Carbon::parse('2026-10-01')))->toContain($this->installation->connection_id);
});

it('counts an imported connection\'s first round from its first meter, and not from a later close', function () {
    $this->travelTo(Carbon::parse('2026-11-14 10:00:00', 'Africa/Nairobi'));
    $this->installation->forceFill(['created_at' => now()])->save();
    $batch = CustomerImportBatch::query()->create([
        'id' => (string) Str::uuid(), 'created_by' => $this->admin->id, 'source_name' => 'live.xlsx', 'source_type' => 'xlsx',
        'storage_path' => 'cutover/source.xlsx', 'source_checksum' => str_repeat('a', 64), 'policy_version' => 'customer-preview-v1',
        'status' => 'PREVIEWED', 'manifest_hash' => str_repeat('b', 64), 'summary' => ['total' => 1],
    ]);
    CustomerImportResult::query()->create(['run_id' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_row' => 4,
        'legacy_customer_id' => '9100000000099', 'outcome' => CustomerImportResult::CREATED, 'customer_id' => $this->customer->id,
        'connection_id' => $this->installation->connection_id, 'messages' => [], 'imported_by' => $this->admin->id]);
    $this->travelTo(Carbon::parse('2026-11-26 10:00:00', 'Africa/Nairobi'));
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);

    // October is closed: refused as closed, not as before the import (the import was in October's round).
    expect(fn () => app(ReadingService::class)->record($this->installation, Carbon::parse('2026-10-01'), now(), '60', $this->admin))
        ->toThrow(ValidationException::class, 'October 2026');
    try {
        app(ReadingService::class)->record($this->installation, Carbon::parse('2026-10-01'), now(), '60', $this->admin);
    } catch (ValidationException $e) {
        expect(collect($e->errors())->flatten()->implode(' '))->not->toContain('starting reading');
    }
});

it('tells the second admin the balance was confirmed meanwhile, even when they typed a different amount', function () {
    $batch = CustomerImportBatch::query()->create([
        'id' => (string) Str::uuid(), 'created_by' => $this->admin->id, 'source_name' => 'live.xlsx', 'source_type' => 'xlsx',
        'storage_path' => 'cutover/source.xlsx', 'source_checksum' => str_repeat('a', 64), 'policy_version' => 'customer-preview-v1',
        'status' => 'PREVIEWED', 'manifest_hash' => str_repeat('b', 64), 'summary' => ['total' => 1],
    ]);
    $normalized = ['CustomerID' => '9100000000099', 'OpeningArrears' => '450.50'] + array_fill_keys(['Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate', 'OpeningReading', 'Status', 'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote'], null);
    CustomerImportRow::query()->create(['batch_id' => $batch->id, 'source_row' => 4, 'category' => 'READY', 'legacy_customer_id' => '9100000000099',
        'fingerprint' => str_repeat('c', 64), 'source_values' => $normalized, 'source_types' => [], 'normalized_values' => $normalized, 'issues' => []]);
    CustomerImportResult::query()->create(['run_id' => (string) Str::uuid(), 'batch_id' => $batch->id, 'source_row' => 4,
        'legacy_customer_id' => '9100000000099', 'outcome' => CustomerImportResult::CREATED, 'customer_id' => $this->customer->id,
        'connection_id' => $this->installation->connection_id, 'messages' => [], 'imported_by' => $this->admin->id]);
    $this->actingAs($this->admin);
    $page = Livewire::test('admin.customers.cutover')->set('balanceSource', 'LIVE workbook')
        ->set('openingBalances.'.$this->customer->id, '0');
    $this->cutover->confirmOpeningBalance($this->customer, '450.50', now(), $this->admin, 'LIVE workbook');

    $page->call('confirmBalance', $this->customer->id)
        ->assertDispatched('toast', type: 'error', message: 'Cutover customer\'s opening balance was confirmed by another administrator meanwhile: nothing more was posted.');
    expect(CutoverEvent::query()->where('type', 'OPENING_BALANCE')->count())->toBe(1);
});
