<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\ReadingService;
use App\Support\SwapPrompts;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

// "Did you mean 1245?" on the reading screens (belbur-rules' likely_swap): what the agent did next is kept.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.bill_issued' => false]);
    Storage::fake('reading-photos');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Flat', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $customer = Customer::create(['customer_number' => 'SW-1', 'name' => 'Swap Customer', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $this->connection = Connection::create(['connection_number' => 'SW-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $this->meter = MeterInstallation::create(['connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'SW-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '1185.0000', 'created_by' => $this->admin->id]);
    // About 15 m³ a month: August 1200, September 1215 (the open round, October, would be about 1230).
    app(ReadingService::class)->record($this->meter, Carbon::parse('2026-08-01'), Carbon::parse('2026-08-28'), '1200', $this->admin);
    app(ReadingService::class)->record($this->meter, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-28'), '1215', $this->admin);
});

it('says what the saved reading made of the question', function () {
    expect(SwapPrompts::outcome('1425', '1245', '1245.0000'))->toBe('corrected')
        ->and(SwapPrompts::outcome('1425', '1245', '1425'))->toBe('kept')
        ->and(SwapPrompts::outcome('1425', '1245', '1250'))->toBe('changed');
});

it('keeps what the agent did after "did you mean" on the screen with signal', function () {
    // They typed 1452, were asked "did you mean 1245?", used it, and saved.
    Livewire::actingAs($this->agent)->test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->set('swapPrompt', ['typed' => '1452', 'suggested' => '1245'])
        ->set('currentReading', '1245')->call('recordReading')->assertHasNoErrors();

    $prompt = DB::table('reading_swap_prompts')->sole();
    expect($prompt->outcome)->toBe('corrected')->and($prompt->source)->toBe('online')
        ->and($prompt->user_id)->toBe($this->agent->id)->and($prompt->typed)->toBe('1452.0000')
        ->and($prompt->meter_reading_id)->toBe(DB::table('meter_readings')->max('id'));
});

it('keeps nothing when nothing was asked, and drops a prompt that is not a reading', function () {
    // A prompt that is not a reading (from a tampered page) is dropped; the reading is saved all the same.
    Livewire::actingAs($this->agent)->test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->set('swapPrompt', ['typed' => '<script>', 'suggested' => '1245'])
        ->set('currentReading', '1230')->call('recordReading')->assertHasNoErrors();
    // A phone that asked nothing sends nothing.
    $this->actingAs($this->agent)->post(route('readings.offline.store'), [
        'uuid' => (string) Str::uuid(), 'connection_id' => $this->connection->id, 'installation_id' => $this->meter->id,
        'reading' => '1231', 'read_at' => '2026-11-12T08:31:00+03:00', 'confirmed_high_use' => '0',
    ], ['Accept' => 'application/json'])->assertOk();

    expect(DB::table('reading_swap_prompts')->count())->toBe(0)
        ->and(DB::table('meter_readings')->where('reading_value', '1230.0000')->exists())->toBeTrue();
});

it('keeps what the agent chose on a phone with no signal, once however often the phone resends it', function () {
    $send = fn (string $uuid) => $this->actingAs($this->agent)->post(route('readings.offline.store'), [
        'uuid' => $uuid, 'connection_id' => $this->connection->id, 'installation_id' => $this->meter->id,
        'reading' => '1425', 'read_at' => '2026-11-12T08:30:00+03:00', 'confirmed_high_use' => '1',
        // "The dial says 1425": they kept their own figure.
        'swap_typed' => '1425', 'swap_suggested' => '1245',
    ], ['Accept' => 'application/json'])->assertOk();
    $uuid = (string) Str::uuid();
    $send($uuid);
    $send($uuid);

    $prompt = DB::table('reading_swap_prompts')->sole();
    expect($prompt->outcome)->toBe('kept')->and($prompt->source)->toBe('offline')
        ->and($prompt->offline_reading_id)->toBe(DB::table('offline_readings')->where('uuid', $uuid)->value('id'));

    // Half a prompt is refused, as is a figure that is not a reading.
    $this->actingAs($this->agent)->post(route('readings.offline.store'), [
        'uuid' => (string) Str::uuid(), 'connection_id' => $this->connection->id, 'installation_id' => $this->meter->id,
        'reading' => '1230', 'read_at' => '2026-11-12T08:31:00+03:00', 'confirmed_high_use' => '0', 'swap_suggested' => '1245',
    ], ['Accept' => 'application/json'])->assertUnprocessable();
});

it('shows on System health how often agents were asked and what they did', function () {
    $record = fn (string $saved) => SwapPrompts::record($this->agent->id, $this->connection->id, $this->meter->id, 'online', '1425', '1245', $saved);
    $record('1245');
    $record('1245');
    $record('1425');
    expect(SwapPrompts::summary())->toBe(['shown' => 3, 'corrected' => 2, 'kept' => 1, 'changed' => 0]);

    $this->actingAs($this->admin)->get(route('admin.system.index'))->assertOk()
        ->assertSee('was asked 3 times on the reading screens in the last 90 days', false)
        ->assertSee('the agent used the suggestion 2');
});
