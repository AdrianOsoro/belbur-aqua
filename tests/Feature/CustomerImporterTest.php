<?php

use App\Imports\Customers\CustomerImporter;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportResult;
use App\Models\Meter;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('customer-imports');
    Storage::fake('local');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
});

function importerCsv(array $rows): UploadedFile
{
    $defaults = [
        'CustomerID' => '', 'Name' => '', 'MeterNo' => '', 'Phone' => '', 'Zone' => '', 'Address' => '',
        'ConnectionDate' => '', 'OpeningReading' => '', 'OpeningArrears' => '', 'Status' => '',
        'DisconnectedDate' => '', 'DisconnectedReason' => '', 'ReconnectedDate' => '',
        'DisconnectedBy' => '', 'DisconnectedNote' => '',
    ];
    $output = fopen('php://temp', 'w+b');
    fputcsv($output, array_keys($defaults), ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($output, array_values(array_replace($defaults, $row)), ',', '"', '');
    }
    rewind($output);
    $content = stream_get_contents($output);
    fclose($output);

    return UploadedFile::fake()->createWithContent('customers.csv', $content);
}

function serviceRow(string $id, string $meter, array $overrides = []): array
{
    return array_replace([
        'CustomerID' => $id, 'Name' => 'Customer '.$id, 'Phone' => '07'.substr($id, -8),
        'MeterNo' => $meter, 'Zone' => 'North', 'Address' => 'Plot '.$id,
        'ConnectionDate' => '2024-08-09', 'OpeningReading' => '41.4256', 'Status' => 'active',
    ], $overrides);
}

function stageRows(User $admin, array $rows): CustomerImportBatch
{
    return app(CustomerImportPreview::class)->stage(importerCsv($rows), $admin);
}

function planByRow(CustomerImportBatch $batch): array
{
    return collect(app(CustomerImporter::class)->plan($batch))->keyBy('source_row')->all();
}

it('creates new customers with their connection, meter and opening reading', function () {
    $batch = stageRows($this->admin, [serviceRow('9100000000001', '00123456')]);

    $result = app(CustomerImporter::class)->import($batch, $this->admin);

    expect($result)->toMatchArray(['created' => 1, 'service_added' => 0, 'skipped' => 0, 'failed' => 0]);
    $customer = Customer::query()->where('legacy_customer_id', '9100000000001')->firstOrFail();
    expect($customer->name)->toBe('Customer 9100000000001')
        ->and($customer->phone)->toBe('0700000001')
        ->and($customer->status)->toBe('ACTIVE')
        ->and($customer->migration_hold)->toBeFalse()
        ->and($customer->customer_number)->toStartWith('CUS-');

    $connection = $customer->connections()->sole();
    expect($connection->status)->toBe('ACTIVE')
        ->and($connection->zone)->toBe('North')
        ->and(substr((string) $connection->connected_at, 0, 10))->toBe('2024-08-09');
    $installation = $connection->meterInstallations()->sole();
    expect($installation->meter->meter_number)->toBe('00123456')
        ->and((string) $installation->initial_reading)->toBe('41.4256')
        ->and($installation->created_by)->toBe($this->admin->id);

    $record = CustomerImportResult::query()->sole();
    expect($record->outcome)->toBe('CREATED')
        ->and($record->customer_id)->toBe($customer->id)
        ->and($record->connection_id)->toBe($connection->id);
});

it('creates a customer without a connection when the row has no meter', function () {
    $batch = stageRows($this->admin, [['CustomerID' => '9100000000002', 'Name' => 'No meter']]);

    expect(planByRow($batch)[2]['action'])->toBe(CustomerImporter::CREATE);
    app(CustomerImporter::class)->import($batch, $this->admin);

    $customer = Customer::query()->where('legacy_customer_id', '9100000000002')->sole();
    expect($customer->connections()->count())->toBe(0);
});

it('is safe to run twice: the second run creates nothing', function () {
    $batch = stageRows($this->admin, [serviceRow('9100000000003', '700001'), serviceRow('9100000000004', '700002')]);
    $importer = app(CustomerImporter::class);

    $importer->import($batch, $this->admin);
    $second = $importer->import($batch, $this->admin);

    expect($second)->toMatchArray(['created' => 0, 'service_added' => 0, 'skipped' => 2, 'failed' => 0])
        ->and(Customer::query()->whereNotNull('legacy_customer_id')->count())->toBe(2)
        ->and(Connection::query()->count())->toBe(2)
        ->and(Meter::query()->count())->toBe(2);
});

it('adds the connection to an existing imported customer that has none', function () {
    $existing = Customer::query()->create(['name' => 'Previously imported', 'status' => 'ACTIVE', 'legacy_customer_id' => '9100000000005']);
    $batch = stageRows($this->admin, [serviceRow('9100000000005', '700005', ['Name' => 'Previously imported'])]);

    expect(planByRow($batch)[2]['action'])->toBe(CustomerImporter::ADD_SERVICE);
    $result = app(CustomerImporter::class)->import($batch, $this->admin);

    expect($result['service_added'])->toBe(1)
        ->and(Customer::query()->count())->toBe(1)
        ->and($existing->connections()->sole()->meterInstallations()->sole()->meter->meter_number)->toBe('700005');
});

it('creates the customers but not the service when a meter appears twice in the file', function () {
    $batch = stageRows($this->admin, [serviceRow('9100000000006', '777777'), serviceRow('9100000000007', '777777')]);

    $plan = planByRow($batch);
    expect($plan[2]['action'])->toBe(CustomerImporter::CREATE)
        ->and($plan[2]['service'])->toBeNull()
        ->and(implode(' ', $plan[2]['notes']))->toContain('appears on 2 rows');

    app(CustomerImporter::class)->import($batch, $this->admin);
    expect(Customer::query()->whereNotNull('legacy_customer_id')->count())->toBe(2)
        ->and(Connection::query()->count())->toBe(0);
});

it('creates the customer but not the service when the meter is already registered', function () {
    Meter::query()->create(['meter_number' => '888888', 'status' => 'AVAILABLE']);
    $batch = stageRows($this->admin, [serviceRow('9100000000008', '888888')]);

    app(CustomerImporter::class)->import($batch, $this->admin);

    expect(Customer::query()->where('legacy_customer_id', '9100000000008')->sole()->connections()->count())->toBe(0)
        ->and(CustomerImportResult::query()->sole()->messages)->toContain('Meter 888888 is already registered; add the connection manually.');
});

it('skips invalid rows and duplicate customer IDs while importing the rest', function () {
    $batch = stageRows($this->admin, [
        ['CustomerID' => '9100000000009', 'Name' => ''],
        ['CustomerID' => '9100000000010', 'Name' => 'Twin A'],
        ['CustomerID' => '9100000000010', 'Name' => 'Twin B'],
        ['CustomerID' => '9100000000011', 'Name' => 'Valid'],
    ]);

    $plan = planByRow($batch);
    expect($plan[2]['action'])->toBe(CustomerImporter::SKIP)
        ->and($plan[2]['errors'])->not->toBeEmpty()
        ->and($plan[3]['action'])->toBe(CustomerImporter::SKIP)
        ->and($plan[4]['action'])->toBe(CustomerImporter::SKIP);

    $result = app(CustomerImporter::class)->import($batch, $this->admin);

    expect($result)->toMatchArray(['created' => 1, 'skipped' => 3])
        ->and(Customer::query()->pluck('legacy_customer_id')->all())->toBe(['9100000000011']);
});

it('does not duplicate a manually added customer with the same name and phone', function () {
    $manual = Customer::query()->create(['name' => 'Jane Wanjiru', 'phone' => '0712345678', 'status' => 'ACTIVE']);
    $batch = stageRows($this->admin, [['CustomerID' => '9100000000012', 'Name' => 'JANE WANJIRU', 'Phone' => '0712345678']]);

    $plan = planByRow($batch);
    expect($plan[2]['action'])->toBe(CustomerImporter::SKIP)
        ->and($plan[2]['notes'][0])->toContain($manual->customer_number);
});

it('records a disconnected source service as a disconnected connection', function () {
    $batch = stageRows($this->admin, [serviceRow('9100000000013', '700013', [
        'Status' => 'disconnected', 'DisconnectedDate' => '2025-01-15', 'DisconnectedReason' => 'Arrears',
        'DisconnectedBy' => 'Field officer', 'DisconnectedNote' => 'Valve locked',
    ])]);

    app(CustomerImporter::class)->import($batch, $this->admin);

    $connection = Customer::query()->where('legacy_customer_id', '9100000000013')->sole()->connections()->sole();
    $event = $connection->statusEvents()->sole();
    expect($connection->status)->toBe('DISCONNECTED')
        ->and($event->event_type)->toBe('DISCONNECTION')
        ->and($event->effective_date->toDateString())->toBe('2025-01-15')
        ->and($event->reason)->toBe('Arrears')
        ->and($event->notes)->toContain('Valve locked')->toContain('Field officer');
});

it('only lets active administrators import', function () {
    $batch = stageRows($this->admin, [['CustomerID' => '9100000000014', 'Name' => 'Someone']]);
    $reader = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    expect(fn () => app(CustomerImporter::class)->import($batch, $reader))->toThrow(AuthorizationException::class)
        ->and(Customer::query()->count())->toBe(0);
});

it('no longer traps customers on a permanent migration hold', function () {
    $customer = Customer::query()->create(['name' => 'Held', 'status' => 'ACTIVE']);
    $customer->forceFill(['migration_hold' => true])->save();

    $customer->forceFill(['migration_hold' => false])->save();

    expect($customer->fresh()->migration_hold)->toBeFalse();
});

it('lets an administrator upload, review and import from the page', function () {
    $this->actingAs($this->admin);

    $component = Livewire::test('admin.customers.import-customers')
        ->set('upload', importerCsv([serviceRow('9100000000015', '700015'), ['CustomerID' => '9100000000016', 'Name' => '']]))
        ->call('stage')
        ->assertHasNoErrors()
        ->assertSee('Import 1 customer')
        ->assertSee('Customer 9100000000015');

    $component->call('import')
        ->assertSee('Last import of this file')
        ->assertSee('Created')
        ->assertSee('Nothing left to import from this file.');

    expect(Customer::query()->where('legacy_customer_id', '9100000000015')->sole()->connections()->count())->toBe(1);
});

it('serves the import page to administrators only', function () {
    $this->actingAs($this->admin)->get(route('admin.customers.import'))->assertOk()->assertSee('Upload and check');

    $reader = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($reader)->get(route('admin.customers.import'))->assertForbidden();
});
