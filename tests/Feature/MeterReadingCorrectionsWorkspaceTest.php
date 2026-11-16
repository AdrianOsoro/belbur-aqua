<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN']);
    $this->customer = Customer::create([
        'customer_number' => 'RECENT-CUSTOMER',
        'name' => 'Recent Reading Customer',
        'status' => 'ACTIVE',
    ]);
    $this->connection = Connection::create([
        'connection_number' => 'RECENT-CONNECTION',
        'customer_id' => $this->customer->id,
        'status' => 'ACTIVE',
    ]);
    $this->meter = Meter::create(['meter_number' => 'RECENT-METER', 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id,
        'meter_id' => $this->meter->id,
        'installed_at' => '2026-01-01',
        'initial_reading' => '0.0000',
        'created_by' => $this->admin->id,
    ]);
    $this->readingAttributes = [
        'meter_installation_id' => $this->installation->id,
        'billing_period' => '2026-10-01',
        'reading_date' => '2026-10-31',
        'reading_value' => '64.9490',
        'reading_purpose' => 'MONITORING',
        'recorded_by' => $this->admin->id,
        'created_at' => '2026-10-10 12:00:00',
        'updated_at' => '2026-10-10 12:00:00',
    ];
    $this->createReading = fn (array $overrides = []) => MeterReading::forceCreate(
        array_replace($this->readingAttributes, $overrides)
    );

    $this->actingAs($this->admin);
});

it('paginates newly recorded readings before future-dated readings by recorded time then id', function () {
    for ($i = 0; $i < 51; $i++) {
        ($this->createReading)();
    }

    $recent = ($this->createReading)([
        'reading_date' => '2026-10-11',
        'reading_value' => '68.9399',
        'created_at' => '2026-10-11 12:00:00',
    ]);
    $sameTime = ($this->createReading)([
        'reading_date' => '2026-10-11',
        'created_at' => '2026-10-11 12:00:00',
    ]);
    // A higher ID must not outrank a record created more recently.
    ($this->createReading)();

    Livewire::test('admin.readings.correct-reading')
        ->assertSet('search', '')
        ->assertSet('readingDateFrom', '')
        ->assertSet('readingDateTo', '')
        ->assertSet('purposeFilter', '')
        ->assertSet('perPage', 25)
        ->assertViewHas('readings', fn ($readings) => $readings instanceof LengthAwarePaginator
            && $readings->count() === 25
            && $readings->total() === 54
            && $readings->perPage() === 25
            && $readings->currentPage() === 1
            && $readings->getCollection()->take(2)->pluck('id')->all() === [$sameTime->id, $recent->id])
        ->assertSeeText('Reading date')
        ->assertSeeText('recorded')
        ->assertSeeText('11 Oct 2026')
        ->assertSeeText('31 Oct 2026')
        ->assertSeeText('10 Oct 2026')
        ->assertSeeTextInOrder(['Showing', '1', 'to', '25', 'of', '54', 'results'])
        ->assertSee('68.9399')
        ->assertSee('Check only')
        ->call('selectReading', $recent->id)
        ->assertSet('readingId', $recent->id)
        ->assertSet('correctedValue', '68.9399');
});

it('searches each related identifier using a case-insensitive substring', function (string $model, string $field) {
    $this->{$model}->update([$field => 'Prefix MiXeD Needle Suffix']);
    $reading = ($this->createReading)();

    Livewire::test('admin.readings.correct-reading')
        ->set('search', 'mixed needle')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1
            && $readings->pluck('id')->all() === [$reading->id])
        ->set('search', 'unrelated identifier')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 0);
})->with([
    'customer name' => ['customer', 'name'],
    'customer number' => ['customer', 'customer_number'],
    'connection number' => ['connection', 'connection_number'],
    'meter number' => ['meter', 'meter_number'],
]);

it('searches an exact reading id with or without a hash rather than an id substring', function (string $prefix) {
    $reading = ($this->createReading)(['id' => 123]);
    ($this->createReading)(['id' => 1234]);

    Livewire::test('admin.readings.correct-reading')
        ->set('search', $prefix.'123')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1
            && $readings->pluck('id')->all() === [$reading->id])
        ->set('search', $prefix.'12')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 0);
})->with(['plain id' => '', 'hash-prefixed id' => '#']);

it('keeps bare numeric searches matching related text as well as an exact reading id', function (string $model, string $field) {
    $reading = ($this->createReading)(['id' => 123]);
    $related = ($this->createReading)(['id' => 1234]);
    $this->{$model}->update([$field => 'Prefix 123 Suffix']);

    Livewire::test('admin.readings.correct-reading')
        ->set('search', ' 123 ')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 2
            && $readings->pluck('id')->all() === [$related->id, $reading->id])
        ->set('search', '#123')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1
            && $readings->pluck('id')->all() === [$reading->id]);
})->with([
    'customer name' => ['customer', 'name'],
    'customer number' => ['customer', 'customer_number'],
    'connection number' => ['connection', 'connection_number'],
    'meter number' => ['meter', 'meter_number'],
]);

it('uses only an exact key predicate for hash id count and page queries', function () {
    $reading = ($this->createReading)(['id' => 123]);
    ($this->createReading)(['id' => 1234]);
    $this->customer->update(['name' => 'Customer #123']);
    $component = Livewire::test('admin.readings.correct-reading');

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $component->set('search', ' #123 ')
            ->assertViewHas('readings', fn ($readings) => $readings->total() === 1
                && $readings->pluck('id')->all() === [$reading->id]);
        $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'from "meter_readings"'))->values();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($queries)->toHaveCount(2);
    expect($queries[0]['query'])->toContain('count(*) as "aggregate"');
    expect($queries[1]['query'])->toContain('order by "created_at" desc, "id" desc');
    foreach ($queries as $query) {
        expect($query['query'])->toContain('where "meter_readings"."id" = ?')
            ->not->toContain('ilike')
            ->not->toContain('exists (')
            ->not->toContain(' or ');
        expect($query['bindings'])->toBe([123]);
    }
});

it('preserves repeated hashes and leading zeroes for explicit reading ids', function (string $search) {
    $reading = ($this->createReading)(['id' => 123]);
    ($this->createReading)(['id' => 1234]);

    Livewire::test('admin.readings.correct-reading')
        ->set('search', $search)
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1
            && $readings->pluck('id')->all() === [$reading->id]);
})->with(['##123', '#000123', ' #123 ']);

it('falls back to literal related text for malformed or oversized hash ids', function (string $search) {
    ($this->createReading)(['id' => 123]);
    $component = Livewire::test('admin.readings.correct-reading')
        ->set('search', $search)
        ->assertHasNoErrors()
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 0);

    $this->customer->update(['name' => 'Prefix '.$search.' Suffix']);
    $component->set('search', $search)
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1);
})->with(['#', '#abc', '#123abc', '# 123', '#1234567890123456789']);

it('combines an explicit reading id with purpose and inclusive date filters', function () {
    $reading = ($this->createReading)(['id' => 123, 'reading_date' => '2026-10-11']);

    Livewire::test('admin.readings.correct-reading')
        ->set('search', '#123')
        ->set('purposeFilter', 'MONITORING')
        ->set('readingDateFrom', '2026-10-11')
        ->set('readingDateTo', '2026-10-11')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1
            && $readings->pluck('id')->all() === [$reading->id])
        ->set('purposeFilter', 'BILLING')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 0)
        ->set('purposeFilter', 'MONITORING')
        ->set('readingDateTo', '2026-10-12')
        ->set('readingDateFrom', '2026-10-12')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 0);
});

it('treats SQL wildcard characters as literal search text in every search field', function (string $model, string $field, string $wildcard) {
    $reading = ($this->createReading)();
    $component = Livewire::test('admin.readings.correct-reading')
        ->set('search', $wildcard)
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 0);

    $this->{$model}->update([$field => 'Literal'.$wildcard.'Identifier']);

    $component->set('search', 'literal'.$wildcard.'identifier')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1
            && $readings->pluck('id')->all() === [$reading->id])
        ->set('search', $wildcard)
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1);
})->with([
    'customer name' => ['customer', 'name'],
    'customer number' => ['customer', 'customer_number'],
    'connection number' => ['connection', 'connection_number'],
    'meter number' => ['meter', 'meter_number'],
])->with(['percent' => '%', 'underscore' => '_']);

it('filters by the exact billing or monitoring purpose', function (string $purpose) {
    $billing = ($this->createReading)(['reading_purpose' => 'BILLING']);
    $monitoring = ($this->createReading)(['reading_purpose' => 'MONITORING']);
    $expected = $purpose === 'BILLING' ? $billing : $monitoring;

    Livewire::test('admin.readings.correct-reading')
        ->set('purposeFilter', $purpose)
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1
            && $readings->pluck('id')->all() === [$expected->id])
        ->set('purposeFilter', '')
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 2);
})->with(['BILLING', 'MONITORING']);

it('combines search purpose and inclusive reading dates rather than recorded dates', function () {
    $from = ($this->createReading)(['reading_date' => '2026-10-11', 'created_at' => '2026-09-01 12:00:00']);
    $to = ($this->createReading)(['reading_date' => '2026-10-20', 'created_at' => '2026-11-01 12:00:00']);
    ($this->createReading)(['reading_date' => '2026-10-10']);
    ($this->createReading)(['reading_date' => '2026-10-21']);
    ($this->createReading)(['reading_date' => '2026-10-15', 'reading_purpose' => 'BILLING']);
    $otherCustomer = Customer::create([
        'customer_number' => 'OTHER-CUSTOMER', 'name' => 'Unrelated Customer', 'status' => 'ACTIVE',
    ]);
    $otherConnection = Connection::create([
        'connection_number' => 'OTHER-CONNECTION', 'customer_id' => $otherCustomer->id, 'status' => 'ACTIVE',
    ]);
    $otherMeter = Meter::create(['meter_number' => 'OTHER-METER', 'status' => 'INSTALLED']);
    $otherInstallation = MeterInstallation::create([
        'connection_id' => $otherConnection->id, 'meter_id' => $otherMeter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    ($this->createReading)(['meter_installation_id' => $otherInstallation->id, 'reading_date' => '2026-10-15']);

    Livewire::test('admin.readings.correct-reading')
        ->set('search', 'recent reading')
        ->set('purposeFilter', 'MONITORING')
        ->set('readingDateFrom', '2026-10-11')
        ->set('readingDateTo', '2026-10-20')
        ->assertHasNoErrors()
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 2
            && $readings->pluck('id')->all() === [$to->id, $from->id])
        ->assertSee('Showing 1–2 of 2 readings');
});

it('supports an open-ended reading date range', function (string $field, string $date, string $expectedDate) {
    $older = ($this->createReading)(['reading_date' => '2026-10-10']);
    $newer = ($this->createReading)(['reading_date' => '2026-10-20']);
    $expected = $expectedDate === '2026-10-10' ? $older : $newer;

    Livewire::test('admin.readings.correct-reading')
        ->set($field, $date)
        ->assertHasNoErrors()
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1
            && $readings->pluck('id')->all() === [$expected->id]);
})->with([
    'from only' => ['readingDateFrom', '2026-10-20', '2026-10-20'],
    'to only' => ['readingDateTo', '2026-10-10', '2026-10-10'],
]);

it('shows an empty state and zero result count when filters match nothing', function () {
    ($this->createReading)();

    Livewire::test('admin.readings.correct-reading')
        ->set('search', 'no matching reading')
        ->assertViewHas('readings', fn ($readings) => $readings->count() === 0 && $readings->total() === 0)
        ->assertSeeText('No meter readings found.')
        ->assertDontSee('Showing 0'); // the empty state says it: no "0–0 of 0" count above it
});

it('can review a reading beyond the old fifty-row limit on page two', function () {
    $oldest = ($this->createReading)(['created_at' => '2026-09-01 12:00:00']);
    for ($i = 0; $i < 53; $i++) {
        ($this->createReading)();
    }

    Livewire::test('admin.readings.correct-reading')
        ->set('perPage', 50)
        ->assertViewHas('readings', fn ($readings) => $readings->count() === 50 && ! $readings->contains('id', $oldest->id))
        ->call('gotoPage', 2)
        ->assertViewHas('readings', fn ($readings) => $readings->currentPage() === 2
            && $readings->count() === 4 && $readings->total() === 54
            && $readings->pluck('id')->last() === $oldest->id)
        ->assertSeeTextInOrder(['Showing', '51', 'to', '54', 'of', '54', 'results'])
        ->call('selectReading', $oldest->id)
        ->assertSet('readingId', $oldest->id);
});

it('supports each allowed page size without truncating the total', function (int $perPage, int $count) {
    for ($i = 0; $i < 54; $i++) {
        ($this->createReading)();
    }

    Livewire::test('admin.readings.correct-reading')
        ->set('perPage', $perPage)
        ->assertSet('perPage', $perPage)
        ->assertHasNoErrors()
        ->assertViewHas('readings', fn ($readings) => $readings->perPage() === $perPage
            && $readings->count() === $count && $readings->total() === 54)
        ->assertSee("Showing 1–{$count} of 54 readings");
})->with([
    '25 per page' => [25, 25],
    '50 per page' => [50, 50],
    '100 per page' => [100, 54],
]);

it('resets the page when any filter or page size changes', function (string $field, string|int $value) {
    for ($i = 0; $i < 54; $i++) {
        ($this->createReading)();
    }

    Livewire::test('admin.readings.correct-reading')
        ->call('gotoPage', 2)
        ->assertViewHas('readings', fn ($readings) => $readings->currentPage() === 2)
        ->set($field, $value)
        ->assertSet($field, $value)
        ->assertViewHas('readings', fn ($readings) => $readings->currentPage() === 1 && $readings->total() === 54);
})->with([
    'search' => ['search', 'recent'],
    'date from' => ['readingDateFrom', '2026-10-01'],
    'date to' => ['readingDateTo', '2026-10-31'],
    'purpose' => ['purposeFilter', 'MONITORING'],
    '50 per page' => ['perPage', 50],
    '100 per page' => ['perPage', 100],
]);

it('clears all filters and restores the default page size and first page', function () {
    for ($i = 0; $i < 54; $i++) {
        ($this->createReading)();
    }

    Livewire::test('admin.readings.correct-reading')
        ->set('search', 'recent')
        ->set('readingDateFrom', '2026-10-01')
        ->set('readingDateTo', '2026-10-31')
        ->set('purposeFilter', 'MONITORING')
        ->set('perPage', 50)
        ->call('gotoPage', 2)
        ->assertViewHas('readings', fn ($readings) => $readings->currentPage() === 2)
        ->call('clearFilters')
        ->assertSet('search', '')
        ->assertSet('readingDateFrom', '')
        ->assertSet('readingDateTo', '')
        ->assertSet('purposeFilter', '')
        ->assertSet('perPage', 25)
        ->assertHasNoErrors()
        ->assertViewHas('readings', fn ($readings) => $readings->currentPage() === 1
            && $readings->perPage() === 25 && $readings->count() === 25 && $readings->total() === 54);
});

it('retains filters page size and current page while selecting and cancelling a correction', function () {
    for ($i = 0; $i < 54; $i++) {
        ($this->createReading)();
    }

    $component = Livewire::test('admin.readings.correct-reading')
        ->set('search', 'recent')
        ->set('readingDateFrom', '2026-10-01')
        ->set('readingDateTo', '2026-10-31')
        ->set('purposeFilter', 'MONITORING')
        ->set('perPage', 50)
        ->call('gotoPage', 2);
    $reading = $component->viewData('readings')->getCollection()->first();

    foreach (['selectReading', 'cancelCorrection'] as $action) {
        $component->call($action, ...($action === 'selectReading' ? [$reading->id] : []))
            ->assertSet('readingId', $action === 'selectReading' ? $reading->id : null)
            ->assertSet('search', 'recent')
            ->assertSet('readingDateFrom', '2026-10-01')
            ->assertSet('readingDateTo', '2026-10-31')
            ->assertSet('purposeFilter', 'MONITORING')
            ->assertSet('perPage', 50)
            ->assertViewHas('readings', fn ($readings) => $readings->currentPage() === 2 && $readings->total() === 54);
    }
});

it('validates invalid reading dates safely on the relevant field', function (string $field, string $value) {
    ($this->createReading)();

    Livewire::test('admin.readings.correct-reading')
        ->set($field, $value)
        ->assertHasErrors([$field])
        ->call('clearFilters')
        ->assertHasNoErrors()
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1);
})->with([
    'invalid from' => ['readingDateFrom', 'not-a-date'],
    'invalid to' => ['readingDateTo', 'not-a-date'],
    'impossible from' => ['readingDateFrom', '2026-02-30'],
    'impossible to' => ['readingDateTo', '2026-02-30'],
]);

it('validates a reversed reading date range safely', function () {
    ($this->createReading)();

    Livewire::test('admin.readings.correct-reading')
        ->set('readingDateFrom', '2026-10-20')
        ->set('readingDateTo', '2026-10-10')
        ->assertHasErrors(['readingDateTo'])
        ->set('readingDateTo', '2026-10-31')
        ->assertHasNoErrors(['readingDateFrom', 'readingDateTo'])
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 1);
});

it('bounds unsupported purposes and page sizes through validation or safe defaults', function (string $field, string|int $value) {
    for ($i = 0; $i < 54; $i++) {
        ($this->createReading)();
    }

    $component = Livewire::test('admin.readings.correct-reading')
        ->set($field, $value)
        ->assertViewHas('readings', fn ($readings) => $readings instanceof LengthAwarePaginator
            && in_array($readings->perPage(), [25, 50, 100], true)
            && $readings->count() <= $readings->perPage());

    $allowed = $field === 'perPage' ? [25, 50, 100] : ['', 'BILLING', 'MONITORING'];
    expect(in_array($component->get($field), $allowed, true)
        || $component->instance()->getErrorBag()->has($field))->toBeTrue();

    $component->call('clearFilters')
        ->assertHasNoErrors()
        ->assertSet('purposeFilter', '')
        ->assertSet('perPage', 25)
        ->assertViewHas('readings', fn ($readings) => $readings->total() === 54 && $readings->count() === 25);
})->with([
    'unknown purpose' => ['purposeFilter', 'UNKNOWN'],
    'partial purpose' => ['purposeFilter', 'BILL'],
    'lowercase purpose' => ['purposeFilter', 'monitoring'],
    'zero page size' => ['perPage', 0],
    'negative page size' => ['perPage', -25],
    'unsupported page size' => ['perPage', 30],
    'unbounded page size' => ['perPage', 1000000],
]);
