<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Models\Zone;
use App\Queries\BillingRun;
use App\Services\WalkingRouteService;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    Zone::query()->firstOrCreate(['name' => 'Belbur'], ['sort_order' => 10]);
    Zone::query()->firstOrCreate(['name' => 'Kikapu'], ['sort_order' => 20]);

    // Connection numbers chosen so their alphabetical order is neither the names' nor the walk's.
    $this->stop = function (string $name, string $zone, string $number): Connection {
        $customer = Customer::create(['name' => $name, 'status' => 'ACTIVE']);
        $connection = Connection::create(['customer_id' => $customer->id, 'connection_number' => $number, 'zone' => $zone, 'connected_at' => '2026-01-01', 'status' => 'ACTIVE']);
        MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);

        return $connection;
    };
});

function walk(string $zone): array
{
    return app(WalkingRouteService::class)->inZone($zone)->pluck('customer_name')->all();
}

it('walks a zone by customer name until a route is set, never by the random connection number', function () {
    ($this->stop)('Zawadi', 'Belbur', 'CON-0AAA');
    ($this->stop)('Amina', 'Belbur', 'CON-ZZZZ');
    ($this->stop)('Mwangi', 'Belbur', 'CON-5MMM');

    expect(walk('Belbur'))->toBe(['Amina', 'Mwangi', 'Zawadi']);
});

it('moves a meter earlier or later on the walk, and keeps it inside its zone', function () {
    $amina = ($this->stop)('Amina', 'Belbur', 'CON-1');
    ($this->stop)('Baraka', 'Belbur', 'CON-2');
    ($this->stop)('Chebet', 'Belbur', 'CON-3');
    ($this->stop)('Other zone', 'Kikapu', 'CON-4');
    $route = app(WalkingRouteService::class);

    $route->move($amina, 1, $this->admin);
    expect(walk('Belbur'))->toBe(['Baraka', 'Amina', 'Chebet']);
    $route->move($amina->fresh(), 1, $this->admin);
    $route->move($amina->fresh(), 1, $this->admin); // already last: nothing moves
    expect(walk('Belbur'))->toBe(['Baraka', 'Chebet', 'Amina'])
        ->and(walk('Kikapu'))->toBe(['Other zone']);
});

it('learns each zone\'s walk from the order its meters were read, leaving unread meters after them', function () {
    $month = CarbonImmutable::parse('2026-11-01');
    $stops = collect(['Amina', 'Baraka', 'Chebet', 'Daudi'])->mapWithKeys(fn ($name, $i) => [$name => ($this->stop)($name, 'Belbur', 'CON-'.$i)]);
    // Read in the order Chebet, Amina, Daudi; Baraka was not read; Daudi only estimated (not walked).
    foreach (['Chebet' => '08:00', 'Amina' => '08:20', 'Daudi' => '08:40'] as $name => $time) {
        $installation = $stops[$name]->meterInstallations()->first();
        DB::table('meter_readings')->insert(['meter_installation_id' => $installation->id, 'billing_period' => $month->toDateString(), 'reading_date' => '2026-11-26',
            'reading_value' => '10', 'recorded_by' => $this->admin->id, 'reading_purpose' => 'BILLING', 'is_estimated' => $name === 'Daudi', 'created_at' => '2026-11-26 '.$time, 'updated_at' => '2026-11-26 '.$time]);
    }

    $placed = app(WalkingRouteService::class)->learnFromReadings($month, $this->admin);

    expect($placed)->toBe(2)
        ->and(walk('Belbur'))->toBe(['Chebet', 'Amina', 'Baraka', 'Daudi']);
});

it('gives the agent\'s walk list the zone order, then the walk', function () {
    $zawadi = ($this->stop)('Zawadi', 'Belbur', 'CON-0AAA');
    ($this->stop)('Amina', 'Belbur', 'CON-ZZZZ');
    ($this->stop)('Kikapu first', 'Kikapu', 'CON-0000');
    app(WalkingRouteService::class)->move($zawadi, -1, $this->admin);

    $names = app(BillingRun::class)->firstMissingReadings(ReadingRound::openMonth(), 10)->pluck('customer_name')->all();

    expect($names)->toBe(['Zawadi', 'Amina', 'Kikapu first']);
});

it('shows and changes a zone\'s walk from Settings, and asks before copying a reading round', function () {
    ($this->stop)('Amina', 'Belbur', 'CON-1');
    $baraka = ($this->stop)('Baraka', 'Belbur', 'CON-2');
    $zone = Zone::query()->where('name', 'Belbur')->first();

    Livewire::withQueryParams(['tab' => 'zones'])->test('admin.settings.settings')
        ->set('routeZoneId', $zone->id)
        ->assertSeeInOrder(['Amina', 'Baraka'])
        ->call('moveStop', $baraka->id, -1)
        ->assertSeeInOrder(['Baraka', 'Amina'])
        ->call('askLearnRoute')
        ->assertDispatched('toast', message: 'No meters have been read yet. Set the order after the first reading round.', type: 'error');
});

it('lets only administrators change the walk', function () {
    $amina = ($this->stop)('Amina', 'Belbur', 'CON-1');
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    expect(fn () => app(WalkingRouteService::class)->move($amina, 1, $agent))->toThrow(Exception::class, 'Only active administrators can perform this action.');
});
