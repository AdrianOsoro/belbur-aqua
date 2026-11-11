<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/** A real 1×1 PNG, so the test needs no GD extension (CI installs only the app's extensions). */
function photoUpload(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('dial.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
}

beforeEach(function () {
    Storage::fake('reading-photos');
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Photo', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $customer = Customer::create(['customer_number' => 'PH-1', 'name' => 'Photo Customer', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'PH-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'PH-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $admin->id,
    ]);
});

it('keeps a meter photo with the reading and shows it only to signed-in staff', function () {
    $this->actingAs($this->agent);
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->set('currentReading', '12')->set('photo', photoUpload())
        ->call('recordReading')->assertHasNoErrors()->assertSee('View');

    $reading = MeterReading::query()->sole();
    expect($reading->photo_path)->not->toBeNull();
    Storage::disk('reading-photos')->assertExists($reading->photo_path);

    $this->get(route('readings.photo', $reading))->assertOk();
    auth()->logout();
    $this->get(route('readings.photo', $reading))->assertRedirect(route('login'));
});

it('rejects files that are not pictures and keeps nothing when the reading is refused', function () {
    $this->actingAs($this->agent);
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        // A spreadsheet passes the shared upload endpoint (the import uses it) but is not a photo.
        ->set('currentReading', '12')->set('photo', UploadedFile::fake()->createWithContent('readings.csv', "a,b\n1,2\n"))
        ->call('recordReading')->assertHasErrors('photo');
    expect(MeterReading::count())->toBe(0);

    // A reading below the meter's opening reading is refused after the photo was stored.
    MeterInstallation::query()->update(['initial_reading' => '50.0000']);
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->set('currentReading', '12')->set('photo', photoUpload())
        ->call('recordReading')->assertHasErrors('currentReading');

    expect(MeterReading::count())->toBe(0)->and(Storage::disk('reading-photos')->allFiles())->toBe([]);
});

it('returns not found for a reading without a photo', function () {
    $this->actingAs($this->agent);
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->set('currentReading', '12')->call('recordReading')->assertHasNoErrors();

    $this->get(route('readings.photo', MeterReading::query()->sole()))->assertNotFound();
});
