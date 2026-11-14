<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Zone;
use App\Services\WorkOrderService;
use App\Services\ZoneService;
use App\Support\Settings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->connection = function (string $suffix, ?string $zone): Connection {
        $customer = Customer::create(['customer_number' => "Z-{$suffix}", 'name' => "Zone {$suffix}", 'status' => 'ACTIVE']);

        return Connection::create(['connection_number' => "Z-CON-{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => $zone]);
    };
});

it('keeps one zone however its name is typed', function () {
    $a = ($this->connection)('1', 'North  Ridge');
    $b = ($this->connection)('2', ' north ridge');

    expect($a->zone)->toBe('North Ridge')->and($b->fresh()->zone)->toBe('North Ridge')
        ->and(Zone::query()->count())->toBe(1);
});

it('refuses a connection zone that is not on the list when written directly', function () {
    $connection = ($this->connection)('1', null);

    expect(fn () => Connection::query()->toBase()->where('id', $connection->id)->update(['zone' => 'Nowhere']))->toThrow(QueryException::class);
});

it('renames a zone on every connection and merges spelling variants', function () {
    $a = ($this->connection)('1', 'Kiamumbi');
    $b = ($this->connection)('2', 'Kiamumbi Nth');
    $zones = app(ZoneService::class);

    $zones->rename(Zone::query()->where('name', 'Kiamumbi')->first(), 'Kiamumbi South', $this->admin);
    expect($a->fresh()->zone)->toBe('Kiamumbi South');

    $moved = $zones->merge(Zone::query()->where('name', 'Kiamumbi Nth')->first(), Zone::query()->where('name', 'Kiamumbi South')->first(), $this->admin);
    expect($moved)->toBe(1)->and($b->fresh()->zone)->toBe('Kiamumbi South')->and(Zone::query()->pluck('name')->all())->toBe(['Kiamumbi South']);

    expect(fn () => $zones->create('kiamumbi south', $this->admin))->toThrow(ValidationException::class);
    expect(fn () => $zones->delete(Zone::query()->first(), $this->admin))->toThrow(ValidationException::class);
});

it('merges a zone with jobs in it, and refuses to delete one that has jobs', function () {
    $b = ($this->connection)('2', 'Belbu');
    $job = app(WorkOrderService::class)->create(['type' => 'LEAK', 'connection_id' => $b->id], $this->admin);
    ($this->connection)('3', 'Belbur');
    $zones = app(ZoneService::class);
    expect($job->zone)->toBe('Belbu');

    $zones->merge(Zone::query()->where('name', 'Belbu')->first(), Zone::query()->where('name', 'Belbur')->first(), $this->admin);
    expect($job->fresh()->zone)->toBe('Belbur')->and($b->fresh()->zone)->toBe('Belbur');

    // A zone with no connections left but jobs recorded in it: a plain refusal, not a 500.
    $zones->create('Ruiru', $this->admin);
    WorkOrder::query()->whereKey($job->id)->update(['zone' => 'Ruiru']);
    Livewire::test('admin.settings.settings')->set('tab', 'zones')
        ->call('deleteZone', Zone::query()->where('name', 'Ruiru')->value('id'))->assertDispatched('toast', type: 'error');
    expect(Zone::query()->where('name', 'Ruiru')->exists())->toBeTrue();
});

it('says a zone was merged away meanwhile instead of a 404', function () {
    ($this->connection)('1', 'Gone');
    ($this->connection)('2', 'Kept');
    $page = Livewire::test('admin.settings.settings')->set('tab', 'zones')->call('startRename', Zone::query()->where('name', 'Gone')->value('id'))->set('renameTo', 'Gone 2');
    app(ZoneService::class)->merge(Zone::query()->where('name', 'Gone')->first(), Zone::query()->where('name', 'Kept')->first(), $this->admin);

    $page->call('rename')->assertOk()->assertDispatched('toast', type: 'error');
});

it('orders the walk list by zone order', function () {
    ($this->connection)('1', 'Alpha');
    ($this->connection)('2', 'Bravo');
    app(ZoneService::class)->reorder([Zone::query()->where('name', 'Bravo')->value('id'), Zone::query()->where('name', 'Alpha')->value('id')], $this->admin);

    expect(Zone::names())->toBe(['Bravo', 'Alpha']);
});

it('edits a connection\'s zone and address from the customer page', function () {
    $connection = ($this->connection)('1', 'Alpha');
    Zone::ensure('Bravo');

    Livewire::test('admin.customers.customer-connections', ['customerId' => $connection->customer_id])
        ->call('editDetails', $connection->id)
        ->set('editZone', 'Bravo')->set('editAddress', 'Plot 7')
        ->call('saveDetails')
        ->assertHasNoErrors();

    expect($connection->fresh())->zone->toBe('Bravo')->address->toBe('Plot 7');
});

it('saves settings that override config, validates them, and only lets admins change them', function () {
    config(['billing.collections.disconnect_after_days' => 30, 'billing.business.phone' => '']);

    $changed = Settings::save(['billing.collections.disconnect_after_days' => '45', 'billing.business.phone' => '0712 345678'], $this->admin);
    expect($changed)->toBe(['billing.collections.disconnect_after_days', 'billing.business.phone'])
        ->and(config('billing.collections.disconnect_after_days'))->toBe(45);

    config(['billing.collections.disconnect_after_days' => 30]);
    Settings::apply();
    expect(config('billing.collections.disconnect_after_days'))->toBe(45);

    expect(fn () => Settings::save(['billing.collections.disconnect_after_days' => '2'], $this->admin))->toThrow(ValidationException::class);
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    expect(fn () => Settings::save(['billing.business.phone' => '0700'], $agent))->toThrow(AuthorizationException::class);

    Settings::reset('billing.collections.disconnect_after_days', $this->admin);
    expect(Settings::saved())->not->toHaveKey('billing.collections.disconnect_after_days');
});

it('changes settings and zones from the settings page', function () {
    Livewire::test('admin.settings.settings')
        ->set('values.billing__business__name', '')
        ->call('save', 'business')
        ->assertHasErrors('values.billing__business__name')
        ->set('values.billing__business__name', 'Belbur Aqua Ltd')
        ->call('save', 'business')
        ->assertHasNoErrors()
        ->set('tab', 'zones')
        ->set('zoneName', 'Gachie')
        ->call('addZone')
        ->assertSee('Gachie');

    expect(config('billing.business.name'))->toBe('Belbur Aqua Ltd')->and(Zone::names())->toBe(['Gachie']);
    $this->get(route('admin.settings.index'))->assertOk();
});

it('keeps meter agents off the settings page', function () {
    $this->actingAs(User::factory()->create(['role' => 'METER_AGENT', 'active' => true]));
    $this->get(route('admin.settings.index'))->assertForbidden();
});

it('saves only what this admin changed, and not over another admin\'s change made since', function () {
    $page = Livewire::test('admin.settings.settings');
    // Another admin pauses texts and changes the slogan meanwhile.
    Settings::save(['sms.paused' => true, 'billing.business.name' => 'Changed elsewhere'], $this->admin);

    // Saving an unrelated field keeps their pause.
    $page->set('values.billing__business__address', 'Plot 9')->call('save', 'business')->assertHasNoErrors();
    expect((bool) config('sms.paused'))->toBeTrue()->and(config('billing.business.name'))->toBe('Changed elsewhere');

    // Changing the field they changed is refused.
    Livewire::test('admin.settings.settings')->tap(fn () => Settings::save(['billing.business.name' => 'Again elsewhere'], $this->admin))
        ->set('values.billing__business__name', 'Mine')->call('save', 'business')->assertHasErrors('values.billing__business__name');
});
