<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SourceMeter;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\WaterBalance;
use App\Services\ReadingService;
use App\Services\SourceReadingService;
use Carbon\Carbon;
use Livewire\Livewire;

// Two bulk supply meters, one on each line out of the tanks (client, 26 Dec 2026).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2027-01-20 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Bulk', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->read = fn (string $month, array $values) => app(SourceReadingService::class)
        ->recordMonth($values, Carbon::parse($month), Carbon::parse($month)->addMonth()->addDay(), $this->admin, checkedUnusual: true);
    $this->household = function (string $zone, string $m3): void {
        $n = Customer::query()->count() + 1;
        $connection = Connection::create(['connection_number' => 'BK-C'.$n, 'status' => 'ACTIVE', 'zone' => $zone,
            'customer_id' => Customer::create(['customer_number' => 'BK-'.$n, 'name' => 'House '.$n, 'status' => 'ACTIVE'])->id]);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'BK-M'.$n, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-12-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-12-01'), Carbon::parse('2027-01-03'), $m3, $this->admin);
    };
    $this->december = fn (): array => app(WaterBalance::class)->month(Carbon::parse('2026-12-01'));
    $this->lines = fn (string $month = '2026-12-01'): array => app(WaterBalance::class)->lines(Carbon::parse($month));
});

it('has four source meters, the two bulk ones named by their zones', function () {
    expect(SourceMeter::query()->orderBy('sort_order')->pluck('name')->all())
        ->toBe(['Borehole', 'Domestic homestead', "Bulk supply (Gichobo / Ng'ondu)", 'Bulk supply (Belbur / Kikapu)']);

    $this->actingAs($this->admin);
    Livewire::test('meter-readings.source-readings')->set('month', '2026-12')->set('readOn', '2027-01-03')
        ->assertSee("Bulk supply (Gichobo / Ng'ondu)")->assertSee('Bulk supply (Belbur / Kikapu)')
        ->set('values.BULK_SUPPLY', '473')->set('values.BULK_SUPPLY_2', '2195')
        ->call('review')->assertHasNoErrors()->call('save')->assertHasNoErrors();
    expect(SourceMeter::query()->withCount('readings')->orderBy('sort_order')->pluck('readings_count')->all())->toBe([0, 0, 1, 1]);
});

it('adds the two bulk meters up and works out what each line lost', function () {
    ($this->read)('2026-11-01', ['EXTRACTION' => '24154', 'DOMESTIC' => '6', 'BULK_SUPPLY' => '473', 'BULK_SUPPLY_2' => '2195']);
    ($this->read)('2026-12-01', ['EXTRACTION' => '26154', 'DOMESTIC' => '16', 'BULK_SUPPLY' => '973', 'BULK_SUPPLY_2' => '3195']);
    ($this->household)('Gichobo', '200');
    ($this->household)('Ngondu', '250'); // written without the apostrophe
    ($this->household)('Belbur', '300');
    ($this->household)('Kikapu', '600');

    expect(($this->december)())->bulk->toBe('1500.0000')->transmissionLoss->toBe('490.0000')->distributionLoss->toBe('150.0000')->warnings->toBe([])
        ->and(($this->lines)())->toBe([
            ['name' => "Gichobo / Ng'ondu", 'supplied' => '500.0000', 'billed' => '450.0000', 'loss' => '50.0000', 'percent' => 10.0],
            ['name' => 'Belbur / Kikapu', 'supplied' => '1000.0000', 'billed' => '900.0000', 'loss' => '100.0000', 'percent' => 10.0],
        ]);

    $this->actingAs($this->admin)->get(route('admin.reports.water', ['month' => '2026-12']))->assertOk()
        ->assertSeeInOrder(['Lost on each bulk supply line', "Gichobo / Ng'ondu", '500', '450', '50', '10%', 'Belbur / Kikapu']);
});

it('works out no loss from half the bulk water', function () {
    ($this->read)('2026-11-01', ['EXTRACTION' => '24154', 'DOMESTIC' => '6', 'BULK_SUPPLY' => '473', 'BULK_SUPPLY_2' => '2195']);
    ($this->read)('2026-12-01', ['EXTRACTION' => '26154', 'DOMESTIC' => '16', 'BULK_SUPPLY' => '973']); // the other forgotten
    ($this->household)('Gichobo', '200');

    expect(($this->december)())->bulk->toBeNull()->transmissionLoss->toBeNull()->distributionLoss->toBeNull()->totalLoss->toBe('1790.0000')
        ->and(($this->lines)())->toBe([]);
});

it('counts one bulk meter alone for the months before the other was fitted', function () {
    ($this->read)('2026-09-01', ['EXTRACTION' => '20106', 'BULK_SUPPLY_2' => '100']);
    ($this->read)('2026-10-01', ['EXTRACTION' => '22107', 'BULK_SUPPLY_2' => '1243']);
    ($this->read)('2026-11-01', ['EXTRACTION' => '24154', 'BULK_SUPPLY_2' => '2195', 'BULK_SUPPLY' => '473']);
    $month = fn (string $m) => app(WaterBalance::class)->month(Carbon::parse($m));

    expect($month('2026-10-01')['bulk'])->toBe('1143.0000')
        // The second meter's first reading, with no opening one, is its starting point: the total is known from next month.
        ->and($month('2026-11-01')['bulk'])->toBeNull()
        ->and(implode(' ', $month('2026-11-01')['warnings']))->toContain("bulk supply (Gichobo / Ng'ondu) meter's first reading")
        ->and(($this->lines)('2026-10-01'))->toBe([]);
});

it('says when one of the bulk meters has never been read', function () {
    ($this->read)('2026-11-01', ['EXTRACTION' => '24154', 'BULK_SUPPLY' => '473']);
    ($this->read)('2026-12-01', ['EXTRACTION' => '26154', 'BULK_SUPPLY' => '973']);

    expect(implode(' ', ($this->december)()['warnings']))->toContain('The bulk supply (Belbur / Kikapu) meter has never been read');
});
