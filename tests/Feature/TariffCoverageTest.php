<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\TariffCoverage;
use Carbon\Carbon;
use Livewire\Livewire;

// Connections in a category with no tariff cannot be billed; the gap is shown up front instead of
// surfacing one refused reading at a time.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Domestic', 'category' => 'DOMESTIC', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $customer = Customer::create(['customer_number' => 'TC-1', 'name' => 'Shop Owner', 'status' => 'ACTIVE']);
    foreach (['DOMESTIC', 'COMMERCIAL', 'COMMERCIAL', 'KIOSK'] as $i => $category) {
        Connection::create(['connection_number' => "TC-{$i}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'tariff_category' => $category]);
    }
    Connection::create(['connection_number' => 'TC-OLD', 'customer_id' => $customer->id, 'status' => 'DISCONNECTED', 'tariff_category' => 'INSTITUTION']);
});

it('lists the categories in use with no tariff for the month, counting active connections only', function () {
    expect(app(TariffCoverage::class)->gaps(Carbon::parse('2026-11-01'))->all())->toBe([
        ['category' => 'COMMERCIAL', 'label' => 'Commercial', 'connections' => 2],
        ['category' => 'KIOSK', 'label' => 'Water kiosk', 'connections' => 1],
    ]);

    // A commercial tariff from December covers December only.
    $commercial = TariffSchedule::create(['name' => 'Commercial', 'category' => 'COMMERCIAL', 'effective_from' => '2026-12-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $commercial->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 80]);
    expect(app(TariffCoverage::class)->gaps(Carbon::parse('2026-11-01'))->pluck('category')->all())->toBe(['COMMERCIAL', 'KIOSK'])
        ->and(app(TariffCoverage::class)->gaps(Carbon::parse('2026-12-01'))->pluck('category')->all())->toBe(['KIOSK']);
});

it('warns on Tariffs and on the Billing run', function () {
    Livewire::test('admin.billing.tariffs')->assertSeeText('No tariff for November 2026:')
        ->assertSeeText('2 commercial connections, 1 water kiosk connection cannot be billed until a tariff for those categories is added.');

    Livewire::test('admin.billing.billing-run')->set('month', '2026-11')->assertSeeText('No tariff for November 2026:')->assertSee('Tariffs');
});

it('says nothing when every category in use has a tariff', function () {
    Connection::query()->where('tariff_category', '!=', 'DOMESTIC')->update(['status' => 'DISCONNECTED']);

    Livewire::test('admin.billing.tariffs')->assertDontSeeText('No tariff for');
});

it('removes the chosen bracket from a new tariff and keeps the rest in order', function () {
    $component = Livewire::test('admin.billing.tariffs');
    $before = $component->get('brackets');
    expect(count($before))->toBeGreaterThan(1);

    $component->call('removeBracket', 0);

    expect($component->get('brackets'))->toBe(array_slice($before, 1));
});
