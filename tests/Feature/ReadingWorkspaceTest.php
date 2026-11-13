<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 10, 11)->startOfDay());
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);

    $this->connections = collect(['FIRST', 'INTENDED'])->map(function (string $suffix) {
        $customer = Customer::create([
            'customer_number' => 'CUST-'.$suffix,
            'name' => 'Customer '.$suffix,
            'status' => 'ACTIVE',
        ]);
        $connection = Connection::create([
            'connection_number' => 'CON-'.$suffix,
            'customer_id' => $customer->id,
            'status' => 'ACTIVE',
        ]);
        $meter = Meter::create(['meter_number' => 'METER-'.$suffix, 'status' => 'INSTALLED']);
        MeterInstallation::create([
            'connection_id' => $connection->id,
            'meter_id' => $meter->id,
            'installed_at' => '2026-01-01',
            'initial_reading' => '100.0000',
            'created_by' => $this->admin->id,
        ]);

        return $connection;
    });
    $this->connection = $this->connections->last();
    $this->prefill = [
        'connection' => (string) $this->connection->id,
        'readingDate' => '2026-09-23',
        'billingPeriod' => '2026-08-01',
        'currentReading' => '108.1234',
    ];
    $this->writes = [];
    $this->watchWrites = function () {
        DB::listen(function (QueryExecuted $query) {
            if (preg_match('/\A\s*(insert|update|delete|truncate|alter|create|drop)\b/i', $query->sql)) {
                $this->writes[] = $query->sql;
            }
        });
    };
});

afterEach(function () {
    expect($this->writes)->toBe([]);
    $this->travelBack();
});

it('prefills the intended connection and billing values without recording anything', function () {
    ($this->watchWrites)();

    Livewire::withQueryParams($this->prefill + ['readingPurpose' => 'MONITORING'])
        ->test('meter-readings.record-reading')
        ->assertSet('selectedConnectionId', $this->connection->id)
        ->assertSet('readingDate', '2026-09-23')
        ->assertSet('billingPeriod', '2026-08-01')
        ->assertSet('currentReading', '108.1234')
        ->assertSet('readingPurpose', 'BILLING')
        ->assertSet('pendingConfirmation', [])
        ->assertSet('successMessage', null)
        ->assertSet('billNumber', null)
        ->assertSee('Customer INTENDED')
        ->assertSee('CON-INTENDED')
        ->assertSee('METER-INTENDED')
        ->assertDontSee('Customer FIRST')
        ->assertHasNoErrors();
});

it('prefills the actual HTTP workspace for permitted roles without writes', function (string $role) {
    $this->admin->update(['role' => $role]);
    ($this->watchWrites)();

    $response = $this->get(route('readings.record', $this->prefill))
        ->assertOk()->assertSee('Customer INTENDED')->assertSee('METER-INTENDED');

    preg_match_all('/wire:snapshot="([^"]+)"/', $response->getContent(), $matches);
    $snapshot = collect($matches[1])->map(fn ($value) => json_decode(html_entity_decode($value, ENT_QUOTES), true))
        ->first(fn ($value) => array_key_exists('selectedConnectionId', $value['data'] ?? []));
    expect($snapshot)->not->toBeNull()
        ->and($snapshot['data']['selectedConnectionId'])->toBe($this->connection->id)
        ->and($snapshot['data']['readingDate'])->toBe('2026-09-23')
        ->and($snapshot['data']['billingPeriod'])->toBe('2026-08-01')
        ->and($snapshot['data']['currentReading'])->toBe('108.1234')
        ->and($snapshot['data']['readingPurpose'])->toBe('BILLING');
})->with(['ADMIN', 'METER_AGENT']);

it('retains the existing defaults when there is no query', function () {
    ($this->watchWrites)();
    Livewire::test('meter-readings.record-reading')
        ->assertSet('selectedConnectionId', null)
        ->assertSet('readingDate', '2026-10-11')
        // Meters are read early in the following month: on 11 Oct the open month is September.
        ->assertSet('billingPeriod', '2026-09-01')
        ->assertSet('currentReading', '')
        ->assertSet('readingPurpose', 'BILLING')
        ->assertHasNoErrors();
});

it('uses the reading month unless a valid billing period is supplied', function (mixed $period, string $expected) {
    ($this->watchWrites)();
    Livewire::withQueryParams(array_replace($this->prefill, ['billingPeriod' => $period]))
        ->test('meter-readings.record-reading')
        ->assertSet('readingDate', '2026-09-23')
        ->assertSet('billingPeriod', $expected)
        ->assertHasNoErrors();
})->with([
    // Read on 23 September, before the reading day (the 25th): August's bill.
    'missing' => [null, '2026-08-01'],
    'invalid' => ['2026-02-30', '2026-08-01'],
    'explicit other month' => ['2026-07-19', '2026-07-01'],
]);

it('ignores invalid query dates without crashing or errors', function (mixed $date) {
    ($this->watchWrites)();
    Livewire::withQueryParams(['readingDate' => $date, 'billingPeriod' => $date])
        ->test('meter-readings.record-reading')
        ->assertSet('readingDate', '2026-10-11')
        ->assertSet('billingPeriod', '2026-09-01')
        ->assertHasNoErrors();
})->with([
    'array' => [['2026-09-23']],
    'empty' => [''],
    'impossible date' => ['2026-02-30'],
    'non leap day' => ['2025-02-29'],
    'zero year' => ['0000-01-01'],
    'short format' => ['2026-9-3'],
    'timestamp' => ['2026-09-23T12:00:00'],
    'relative date' => ['tomorrow'],
]);

it('ignores invalid decimal query values at their exact precision', function (mixed $value) {
    ($this->watchWrites)();
    Livewire::withQueryParams(array_replace($this->prefill, ['currentReading' => $value]))
        ->test('meter-readings.record-reading')
        ->assertSet('currentReading', '')
        ->assertSet('selectedConnectionId', $this->connection->id)
        ->assertHasNoErrors();
})->with([
    'array' => [['108.1234']],
    'empty' => [''],
    'exponent' => ['1e2'],
    'negative' => ['-1'],
    'tiny negative' => ['-0.00001'],
    'overflow' => ['100000000'],
    'precision overflow' => ['99999999.99991'],
    'very large' => [str_repeat('9', 100)],
    'not decimal' => ['NaN'],
    'whitespace' => [' 108.1234 '],
]);

it('accepts valid plain decimals including the bounds', function (string $value) {
    ($this->watchWrites)();
    Livewire::withQueryParams(['currentReading' => $value])
        ->test('meter-readings.record-reading')
        ->assertSet('currentReading', $value)->assertHasNoErrors();
})->with(['0', '99999999.9999', '108.1234', '0.00001']);

it('ignores invalid or nonexistent connection ids without crashing', function (mixed $id) {
    ($this->watchWrites)();
    Livewire::withQueryParams(['connection' => $id])
        ->test('meter-readings.record-reading')
        ->assertSet('selectedConnectionId', null)->assertHasNoErrors();
})->with([
    'array' => [['1']],
    'zero' => ['0'],
    'negative' => ['-1'],
    'decimal' => ['1.0'],
    'exponent' => ['1e0'],
    'overflow' => [str_repeat('9', 100)],
    'missing connection' => ['2147483647'],
]);

it('requires an active installation belonging to the requested connection', function () {
    $this->connection->meterInstallations()->update(['removed_at' => '2026-09-01']);
    ($this->watchWrites)();
    Livewire::withQueryParams($this->prefill)
        ->test('meter-readings.record-reading')
        ->assertSet('selectedConnectionId', null)->assertHasNoErrors();
});

it('preserves selection of nonactive connections with an active installation', function () {
    $this->connection->update(['status' => 'DISCONNECTED']);
    ($this->watchWrites)();
    Livewire::withQueryParams($this->prefill)
        ->test('meter-readings.record-reading')
        ->assertSet('selectedConnectionId', $this->connection->id)
        ->assertSee('METER-INTENDED')->assertHasNoErrors();
});

it('loads query values only once and preserves edited dates but clears readings across meters', function () {
    ($this->watchWrites)();
    Livewire::withQueryParams($this->prefill)
        ->test('meter-readings.record-reading')
        ->set('readingDate', '2026-10-10')
        ->set('billingPeriod', '2026-10-01')
        ->set('currentReading', '120.0000')
        ->call('clearSelection')
        ->assertSet('selectedConnectionId', null)
        ->assertSet('currentReading', '')
        ->call('selectConnection', $this->connections->first()->id)
        ->assertSet('selectedConnectionId', $this->connections->first()->id)
        ->assertSet('readingDate', '2026-10-10')
        ->assertSet('billingPeriod', '2026-10-01')
        ->assertSet('currentReading', '')
        ->assertHasNoErrors();
});

it('does not bypass route middleware through a prefill URL', function () {
    $this->admin->update(['active' => false]);
    ($this->watchWrites)();
    $this->get(route('readings.record', $this->prefill))->assertForbidden();
    auth()->forgetGuards();
    $this->get(route('readings.record', $this->prefill))->assertRedirect(route('login'));
});
