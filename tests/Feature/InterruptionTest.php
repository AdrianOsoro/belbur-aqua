<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\ServiceInterruption;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\InterruptionService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    config(['queue.default' => 'sync', 'sms.send.interruption_notice' => true, 'sms.send.supply_restored' => true]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    // One phone per customer: zones of the same length shared phones, and a shared phone is now told once.
    foreach (['North' => 2, 'South' => 1] as $zone => $count) {
        for ($i = 1; $i <= $count; $i++) {
            $customer = Customer::create(['customer_number' => "INT-{$zone}-{$i}", 'name' => "{$zone} {$i}", 'status' => 'ACTIVE', 'phone' => '0711000'.(ord($zone[0]) % 100).$i, 'sms_opt_out' => $i === 2]);
            Connection::create(['connection_number' => "INT-CON-{$zone}-{$i}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => $zone]);
        }
    }
    $this->service = app(InterruptionService::class);
});

it('texts every customer in the affected zones, including those who opted out of announcements, then again on restore', function () {
    $interruption = $this->service->announce('UNPLANNED', 'a burst on the main line', ['North'], CarbonImmutable::now(), CarbonImmutable::now()->addHours(6), true, $this->admin);

    expect(SmsMessage::query()->where('kind', 'interruption_notice')->count())->toBe(2)
        ->and(SmsMessage::query()->where('kind', 'interruption_notice')->first()->body)->toContain('a burst on the main line')->toContain('North')
        ->and($interruption->fresh()->notice_sent_at)->not->toBeNull();

    $this->travel(5)->hours();
    $this->service->end($interruption, CarbonImmutable::now(), $this->admin);
    expect(SmsMessage::query()->where('kind', 'supply_restored')->count())->toBe(2)
        ->and($interruption->fresh()->hours())->toBe(5.0);
    expect(fn () => $this->service->end($interruption, CarbonImmutable::now(), $this->admin))->toThrow(ValidationException::class);
});

it('covers the whole network when no zone is chosen, and can stay quiet', function () {
    $this->service->announce('PLANNED', 'tank cleaning', [], CarbonImmutable::now()->addDay(), null, true, $this->admin, wholeNetwork: true);
    expect(SmsMessage::query()->where('kind', 'interruption_notice')->count())->toBe(3);

    $this->service->announce('PLANNED', 'valve work', ['South'], CarbonImmutable::now()->addDay(), null, false, $this->admin);
    expect(SmsMessage::query()->where('kind', 'interruption_notice')->count())->toBe(3);
});

it('logs and restores from the page and shows the outage on the dashboard and customer page', function () {
    Livewire::test('admin.service-management.interruptions')
        ->call('startNew')
        ->set('cause', 'pump failure')
        ->call('announce')
        ->assertHasErrors('zones')
        ->set('zones', ['South'])
        ->call('announce')
        ->assertHasNoErrors()
        ->assertSee('Pump failure');

    $this->get(route('dashboard'))->assertOk()->assertSee('No water')->assertSee('pump failure');
    $south = Customer::query()->where('customer_number', 'INT-South-1')->first();
    $this->get(route('admin.billing.accounts.show', $south))->assertOk()->assertSee('No water in South');

    $id = ServiceInterruption::query()->value('id');
    Livewire::test('admin.service-management.interruptions')->call('startEnd', $id)->call('reviewEnd')->assertDispatched('modal-show', name: 'confirm-restored')->call('end')->assertHasNoErrors()->assertSee('No interruptions right now');
    expect(ServiceInterruption::query()->first()->ended_at)->not->toBeNull();
});

it('never texts the whole network because a zone was unknown or missing', function () {
    expect(fn () => $this->service->announce('UNPLANNED', 'burst pipe', ['Renamed Zone'], CarbonImmutable::now(), null, true, $this->admin))
        ->toThrow(ValidationException::class, 'Unknown zone');
    expect(fn () => $this->service->announce('UNPLANNED', 'burst pipe', [], CarbonImmutable::now(), null, true, $this->admin))
        ->toThrow(ValidationException::class);
    expect(SmsMessage::query()->count())->toBe(0);
});

it('sends an interruption notice whose job was lost once sms:recover runs, and never twice', function () {
    // Saved, but the queued job never ran (the server stopped between the two).
    $interruption = ServiceInterruption::query()->create(['kind' => 'UNPLANNED', 'cause' => 'a burst on the main line', 'zones' => ['North'],
        'starts_at' => CarbonImmutable::now(), 'expected_end_at' => CarbonImmutable::now()->addHours(6), 'notify' => true, 'created_by' => $this->admin->id]);
    expect(SmsMessage::query()->where('kind', 'interruption_notice')->count())->toBe(0);

    $this->artisan('sms:recover')->assertSuccessful(); // too soon: the job may still be on its way
    expect(SmsMessage::query()->where('kind', 'interruption_notice')->count())->toBe(0);

    $this->travel(21)->minutes();
    $this->artisan('sms:recover')->expectsOutputToContain('interruption notices: 1')->assertSuccessful();
    expect(SmsMessage::query()->where('kind', 'interruption_notice')->count())->toBe(2)
        ->and($interruption->fresh()->notice_sent_at)->not->toBeNull();

    $this->artisan('sms:recover')->assertSuccessful();
    expect(SmsMessage::query()->where('kind', 'interruption_notice')->count())->toBe(2);
});

it('sends a supply-restored notice whose job was lost, only when staff chose to send one', function () {
    $interruption = $this->service->announce('UNPLANNED', 'a burst on the main line', ['North'], CarbonImmutable::now(), CarbonImmutable::now()->addHours(6), true, $this->admin);
    // Ended, but the restored notice's job never ran (saved straight, as when the server stops in between).
    $interruption->forceFill(['ended_at' => now(), 'ended_by' => $this->admin->id, 'notify_restored' => true])->save();
    $quiet = $this->service->announce('PLANNED', 'valve change', ['South'], CarbonImmutable::now(), CarbonImmutable::now()->addHours(2), true, $this->admin);
    $this->service->end($quiet, CarbonImmutable::now(), $this->admin, notify: false);
    expect($quiet->fresh()->notify_restored)->toBeFalse();

    $this->travel(21)->minutes();
    $this->artisan('sms:recover')->expectsOutputToContain('interruption notices: 1')->assertSuccessful();
    expect(SmsMessage::query()->where('kind', 'supply_restored')->count())->toBe(2) // both North customers
        ->and($interruption->fresh()->restored_sent_at)->not->toBeNull();
});

it('calls off planned work before it starts, and tells only those who were told about it', function () {
    $planned = $this->service->announce('PLANNED', 'valve work', ['North'], CarbonImmutable::now()->addDay(), CarbonImmutable::now()->addDay()->addHours(5), true, $this->admin);
    // The first customer's notice never went out.
    $first = SmsMessage::query()->where('kind', 'interruption_notice')->orderBy('id')->firstOrFail();
    $first->update(['status' => SmsMessage::FAILED]);

    Livewire::test('admin.service-management.interruptions')
        ->assertSee('Call off')->assertDontSee('Supply restored')
        ->call('reviewCallOff', $planned->id)->assertDispatched('modal-show', name: 'confirm-call-off')
        ->call('callOff')->assertHasNoErrors()->assertSee('No interruptions right now')->assertSee('Called off');

    $texts = SmsMessage::query()->where('kind', 'interruption_called_off')->get();
    expect($texts)->toHaveCount(1)
        ->and($texts[0]->customer_id)->not->toBe($first->customer_id)
        ->and($texts[0]->body)->toContain('the planned water interruption will not go ahead')
        ->and(SmsMessage::query()->where('kind', 'supply_restored')->count())->toBe(0)
        ->and($planned->fresh()->hours())->toBe(0.0);
    expect(fn () => $this->service->callOff($planned, $this->admin))->toThrow(ValidationException::class, 'already ended');
});

it('does not call off work that has already started', function () {
    $burst = $this->service->announce('UNPLANNED', 'a burst', ['North'], CarbonImmutable::now(), null, true, $this->admin);
    expect(fn () => $this->service->callOff($burst, $this->admin))->toThrow(ValidationException::class, 'already started');
});
