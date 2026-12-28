<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\OfflineReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\TodayChecklist;
use App\Services\OfflineReadingService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// Readings taken on a phone with no signal and sent later (OfflineReadingService, OfflineReadingController).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.payment_received' => false]);
    Storage::fake('reading-photos');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Flat', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    $this->installation = function (string $status = 'ACTIVE') use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "OFF-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "OFF-CON-{$n}", 'customer_id' => $customer->id, 'status' => $status, 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "OFF-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    };
    // September billed at 10 m³: the usual use is 10 m³ a month.
    $this->meter = ($this->installation)();
    app(ReadingService::class)->record($this->meter, Carbon::parse('2026-08-01'), Carbon::parse('2026-08-28'), '10', $this->admin);
    app(ReadingService::class)->record($this->meter, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-28'), '20', $this->admin);

    $this->send = function (array $overrides = [], ?User $as = null) {
        return $this->actingAs($as ?? $this->agent)->post(route('readings.offline.store'), $overrides + [
            'uuid' => (string) Str::uuid(),
            'connection_id' => $this->meter->connection_id,
            'installation_id' => $this->meter->id,
            'reading' => '28.5',
            'read_at' => '2026-11-12T08:30:00+03:00',
            'confirmed_high_use' => '0',
        ], ['Accept' => 'application/json']);
    };
});

it('gives the phone the round to keep: each meter still to read, with what the high-use check needs', function () {
    ($this->installation)('DISCONNECTED');

    $round = $this->actingAs($this->agent)->getJson(route('readings.offline.round'))->assertOk()->json();

    expect($round['round'])->toBe('2026-10-01')               // the 12th: still October's round
        ->and($round['meters'])->toHaveCount(1)                // a disconnected meter is not on an agent's list
        ->and($round['meters'][0])->toMatchArray([
            'connection_id' => $this->meter->connection_id, 'installation_id' => $this->meter->id,
            'previous_reading' => '20.0000', 'usual_use' => '10.0000', 'months' => 1, 'reread' => false,
        ]);
});

it('saves a reading for the day it was taken, in that day\'s round, even when it arrives in the next', function () {
    // Read on the 24th (October's round), sent on the 26th, when November's round has begun.
    $this->travelTo(Carbon::parse('2026-11-26 10:00:00', 'Africa/Nairobi'));

    ($this->send)(['read_at' => '2026-11-24T16:45:00+03:00'])->assertOk()->assertJson(['status' => 'SAVED', 'message' => 'Saved.']);

    $reading = MeterReading::query()->latest('id')->firstOrFail();
    expect($reading->reading_date->toDateString())->toBe('2026-11-24')
        ->and($reading->billing_period->toDateString())->toBe('2026-10-01')
        ->and($reading->recorded_by)->toBe($this->agent->id)
        ->and(Bill::query()->where('meter_reading_id', $reading->id)->value('consumption'))->toBe('8.5000');
});

it('never saves a reading twice when the phone sends it again', function () {
    $uuid = (string) Str::uuid();
    ($this->send)(['uuid' => $uuid])->assertOk()->assertJson(['status' => 'SAVED']);
    ($this->send)(['uuid' => $uuid])->assertOk()->assertJson(['status' => 'SAVED']);

    expect(MeterReading::query()->whereDate('reading_date', '2026-11-12')->count())->toBe(1)
        ->and(OfflineReading::query()->count())->toBe(1);

    // The same id with another figure is a bug on the phone, not a correction: refused.
    ($this->send)(['uuid' => $uuid, 'reading' => '29'])->assertStatus(422)->assertJsonValidationErrors('uuid');
});

it('takes the same reading saved online and sent again from the phone as the one already saved', function () {
    // Saved from the screen, but the answer was lost in a dead spot: the phone kept it and sends it now.
    app(ReadingService::class)->record($this->meter, Carbon::parse('2026-10-01'), Carbon::parse('2026-11-12'), '28.5', $this->agent);

    ($this->send)()->assertOk()->assertJson(['status' => 'SAVED']);

    expect(MeterReading::query()->whereDate('reading_date', '2026-11-12')->count())->toBe(1)
        ->and(OfflineReading::query()->sole()->meter_reading_id)->toBe(MeterReading::query()->whereDate('reading_date', '2026-11-12')->value('id'));
});

it('holds for the office what it cannot save as it stands, saying why', function (array $send, string $why) {
    ($this->send)($send)->assertOk()->assertJson(['status' => 'HELD']);

    $held = OfflineReading::query()->sole();
    expect($held->status)->toBe('HELD')
        ->and($held->held_reason)->toContain($why)
        ->and(MeterReading::query()->whereDate('reading_date', '2026-11-12')->exists())->toBeFalse();
})->with([
    'far above usual use, not checked' => [['reading' => '80'], 'more than three times the usual'],
    'a phone clock in the future' => [['read_at' => '2026-11-13T08:30:00+03:00'], 'has not happened yet'],
]);

it('saves a reading far above usual use when the agent checked the dial', function () {
    ($this->send)(['reading' => '80', 'confirmed_high_use' => '1'])->assertOk()->assertJson(['status' => 'SAVED']);

    expect(Bill::query()->latest('id')->value('consumption'))->toBe('60.0000');
});

it('holds a different reading taken the same day, and a reading for a connection disconnected since', function () {
    app(ReadingService::class)->record($this->meter, Carbon::parse('2026-10-01'), Carbon::parse('2026-11-12'), '27', $this->agent);
    ($this->send)()->assertJson(['status' => 'HELD']);
    expect(OfflineReading::query()->sole()->held_reason)->toContain('Another reading (27) was already saved');

    $other = ($this->installation)();
    $other->connection->update(['status' => 'DISCONNECTED']);
    ($this->send)(['connection_id' => $other->connection_id, 'installation_id' => $other->id, 'reading' => '3'])->assertJson(['status' => 'HELD']);
    expect(OfflineReading::query()->latest('id')->first()->held_reason)->toContain('The connection is disconnected now');
});

it('keeps the photo with the reading', function () {
    ($this->send)(['photo' => UploadedFile::fake()->image('dial.jpg', 800, 600)])->assertOk()->assertJson(['status' => 'SAVED']);

    $path = MeterReading::query()->latest('id')->value('photo_path');
    expect($path)->not->toBeNull()
        ->and(OfflineReading::query()->sole()->photo_path)->toBe($path);
    Storage::disk('reading-photos')->assertExists($path);
});

it('lets the office save a held reading once checked, or set it aside with a reason', function () {
    ($this->send)(['reading' => '80']);
    $held = OfflineReading::query()->sole();
    $service = app(OfflineReadingService::class);

    expect(fn () => $service->save($held, $this->admin, confirmHighUse: false, confirmSameDay: false))
        ->toThrow(ValidationException::class, 'more than three times the usual');
    expect(fn () => $service->save($held, $this->agent, confirmHighUse: true, confirmSameDay: false))->toThrow(Exception::class);

    $saved = $service->save($held, $this->admin, confirmHighUse: true, confirmSameDay: false);
    expect($saved->status)->toBe('SAVED')
        ->and($saved->resolved_by)->toBe($this->admin->id)
        ->and($saved->meterReading->recorded_by)->toBe($this->agent->id); // still the agent who read it

    ($this->send)(['reading' => '81', 'read_at' => '2026-11-12T08:40:00+03:00']);
    $other = OfflineReading::query()->where('status', 'HELD')->sole();
    expect(fn () => $service->discard($other, $this->admin, ' '))->toThrow(ValidationException::class);
    expect($service->discard($other, $this->admin, 'Typed twice')->status)->toBe('DISCARDED');
});

it('refuses what is not a reading', function (array $send, string $field) {
    ($this->send)($send)->assertStatus(422)->assertJsonValidationErrors($field);
})->with([
    'more than four decimals' => [['reading' => '12.34567'], 'reading'],
    'a negative reading' => [['reading' => '-1'], 'reading'],
    'a time without its zone' => [['read_at' => '2026-11-12 08:30:00'], 'read_at'],
    'not a uuid' => [['uuid' => 'abc'], 'uuid'],
    'a meter of another connection' => [['installation_id' => 999999], 'installation_id'],
]);

it('is for staff who record readings only', function () {
    auth()->logout();
    $this->postJson(route('readings.offline.store'), [])->assertUnauthorized();
    $this->getJson(route('readings.offline.round'))->assertUnauthorized();
});

it('shows held readings to the office, which saves them from the screen, and to no one else', function () {
    ($this->send)(['reading' => '80', 'photo' => UploadedFile::fake()->image('dial.jpg')]);
    $held = OfflineReading::query()->sole();

    $items = collect(app(TodayChecklist::class)->items(0));
    expect($items->firstWhere('key', 'offline-readings')['text'] ?? null)->toBe('1 reading sent from a phone waits for a check before it is billed.');

    $this->actingAs($this->agent)->get(route('admin.readings.offline'))->assertForbidden();
    $this->actingAs($this->agent)->get(route('admin.readings.offline.photo', $held))->assertForbidden();
    $this->actingAs($this->admin)->get(route('admin.readings.offline.photo', $held))->assertOk();

    Livewire::actingAs($this->admin)->test('admin.readings.offline-readings')
        ->assertSee('more than three times the usual')
        ->call('save', $held->id)->assertHasErrors('offline.'.$held->id)
        ->set('confirmHighUse.'.$held->id, true)->call('save', $held->id)->assertHasNoErrors()
        ->assertSee('Nothing waiting.');

    expect($held->fresh()->status)->toBe('SAVED')
        ->and(collect(app(TodayChecklist::class)->items(0))->firstWhere('key', 'offline-readings'))->toBeNull();
});

it('does not take a phone reading for the same day\'s check reading, which makes no bill', function () {
    app(ReadingService::class)->record($this->meter, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-12'), '28.5', $this->admin, readingPurpose: 'MONITORING');
    $bills = Bill::query()->count();
    ($this->send)();

    $phone = OfflineReading::query()->sole();
    expect($phone->status)->toBe(OfflineReading::HELD);
    app(OfflineReadingService::class)->save($phone, $this->admin, confirmHighUse: false, confirmSameDay: true);
    expect($phone->fresh()->status)->toBe(OfflineReading::SAVED)->and(Bill::query()->count())->toBe($bills + 1);
});

it('keeps a reading the phone dates weeks ago for the office, which can still save it', function () {
    ($this->send)(['read_at' => '2026-10-28T08:30:00+03:00'])->assertOk()->assertJson(['status' => 'HELD']);
    $held = OfflineReading::query()->sole();
    expect($held->held_reason)->toContain('read on 28 Oct 2026, more than 14 days ago')
        ->and(app(OfflineReadingService::class)->save($held, $this->admin, false, false)->status)->toBe('SAVED');
});

it('shows the office the last reading, the water used and only the ticks that apply', function () {
    ($this->send)(['reading' => '90'])->assertOk()->assertJson(['status' => 'HELD']);

    $this->actingAs($this->admin);
    Livewire::test('admin.readings.offline-readings')
        ->assertSeeInOrder(['Last reading', '20', 'Water used since', '70'])
        ->assertSee('The dial was checked')->assertDontSee('Save it beside the other reading');
});
