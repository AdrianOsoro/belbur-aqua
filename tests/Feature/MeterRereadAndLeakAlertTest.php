<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Queries\BillTextInbox;
use App\Queries\TodayChecklist;
use App\Services\MeterReadingCorrectionService;
use App\Services\ReadingService;
use App\Sms\Messenger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['queue.default' => 'sync', 'sms.bill_review' => true, 'sms.bill_review_flagged_only' => true, 'sms.send.bill_issued' => true,
        'sms.send.leak_alert' => true, 'billing.reread_flagged' => true]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($this->agent);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);

    // Three months of about 10 m³, then this month's reading.
    $this->meter = function (string $n, float $last): MeterInstallation {
        $customer = Customer::create(['customer_number' => 'RR-'.$n, 'name' => 'Reread '.$n, 'status' => 'ACTIVE', 'phone' => '0713'.str_pad($n, 6, '0', STR_PAD_LEFT)]);
        $connection = Connection::create(['connection_number' => 'RR-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01', 'zone' => 'North']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'RR-M-'.$n, 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        foreach ([10, 20, 30, $last] as $i => $value) {
            $month = Carbon::parse('2026-07-01')->addMonths($i);
            $this->travelTo($month->copy()->addDays(5));
            app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), (string) $value, $this->agent, photoPath: 'readings/dial.jpg');
        }
        // The earlier months' texts went out; only this month's matters.
        SmsMessage::query()->where('customer_id', $customer->id)->where('status', 'HELD')->where('body', 'not like', '%October%')->update(['status' => 'SKIPPED']);

        return $installation;
    };
});

it('sends a reading that looks wrong back to the meter agent, and records what the dial showed', function () {
    $installation = ($this->meter)('1', 70);  // 40 m³ against a usual 10: held

    $job = WorkOrder::query()->where('source', 'like', 'reread:bill:%')->first();
    expect($job)->not->toBeNull()->and($job->type)->toBe('METER_CHECK')->and($job->description)->toContain('Unusually high');

    $page = Livewire::test('meter-readings.record-reading')->assertSee('Read again')->assertSee('Reread 1')
        ->call('selectConnection', $installation->connection_id)
        ->assertSet('readingPurpose', 'MONITORING')
        ->assertSee('Read this meter again')
        ->set('currentReading', '70.5')
        ->call('recordReading');
    if ($page->get('pendingConfirmation') !== []) {
        $page->call('confirmReading');
    }
    $page->assertHasNoErrors()->assertSet('selectedConnectionId', null)->assertSee('The office will compare it');

    expect($job->fresh())->status->toBe('DONE')->outcome->toContain('matches the billed reading');
    expect(Bill::query()->count())->toBe(4); // a check reading makes no bill

    $this->actingAs($this->admin);
    $row = collect(app(BillTextInbox::class)->paginate()->items())->first();
    expect($row->reread)->toContain('Read again on');
});

it('does not send the agent back only because there is no photo', function () {
    $installation = ($this->meter)('9', 40);
    $month = Carbon::parse('2026-11-01');
    $this->travelTo($month->copy()->addDays(5));
    $bill = app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), '50', $this->agent);

    expect(WorkOrder::query()->where('source', 'like', 'reread:bill:%')->exists())->toBeFalse()
        ->and(app(BillTextInbox::class)->reviewReason($bill))->toBe('no_photo'); // still said on Bill texts
});

it('says when the second look shows the bill reading was too high', function () {
    $installation = ($this->meter)('2', 70);
    $this->travel(1)->days();
    app(ReadingService::class)->record($installation, now(), now(), '33', $this->agent, readingPurpose: 'MONITORING');

    expect(WorkOrder::query()->where('source', 'like', 'reread:bill:%')->first()->outcome)->toContain('looks too high');
});

it('tells administrators of a possible leak and holds its text until one of them approves it', function () {
    ($this->meter)('3', 70);   // 40 m³ against a usual 10
    ($this->meter)('4', 40);   // normal: 10 m³
    $leaks = fn () => SmsMessage::query()->where('kind', 'leak_alert')->get();

    // Prepared as soon as the bill is made, and told to the administrator before the customer.
    expect($leaks())->toHaveCount(1)
        ->and($leaks()->first()->status)->toBe('HELD')
        ->and($leaks()->first()->body)->toContain('40')->toContain('usual 10')
        ->and(collect(app(TodayChecklist::class)->forOverview())->firstWhere('key', 'leaks')['count'] ?? null)->toBe(1);

    // Approving the bill text sends the bill only.
    $this->actingAs($this->admin);
    app(Messenger::class)->release(SmsMessage::query()->where('kind', 'bill_issued')->where('status', 'HELD')->get());
    expect($leaks())->toHaveCount(1)->and($leaks()->first()->status)->toBe('HELD')
        ->and(WorkOrder::query()->open()->where('source', 'like', 'reread:bill:%')->count())->toBe(0);

    $id = $leaks()->first()->id;
    $page = Livewire::test('admin.messages.possible-leaks')->assertSee('Reread 3')->assertDontSee('Reread 4')
        ->call('confirmSend', $id);
    expect($leaks()->first()->status)->toBe('HELD');   // opening the question sends nothing
    $page->call('send')->assertSee('No possible leaks');
    expect($leaks()->first()->status)->not->toBe('HELD')->not->toBe('SKIPPED')
        ->and(collect(app(TodayChecklist::class)->forOverview())->firstWhere('key', 'leaks'))->toBeNull();
});

it('lets only an administrator open possible leaks, edit a text or leave it unsent', function () {
    ($this->meter)('3', 70);
    $this->actingAs($this->agent)->get(route('admin.messages.leaks'))->assertForbidden();

    $this->actingAs($this->admin)->get(route('admin.messages.leaks'))->assertOk()->assertSee('Approve and send');
    $text = SmsMessage::query()->where('kind', 'leak_alert')->sole();
    Livewire::test('admin.messages.possible-leaks')
        ->call('edit', $text->id)->set('editBody', '')->call('saveEdit')->assertHasErrors('editBody')
        ->set('editBody', 'Please check your tank.')->call('saveEdit')->assertHasNoErrors();
    expect($text->fresh())->body->toBe('Please check your tank.')->status->toBe('HELD');

    Livewire::test('admin.messages.possible-leaks')->call('confirmSkip', $text->id)->call('skip');
    expect($text->fresh())->status->toBe('SKIPPED')->error->toContain($this->admin->name);
});

it('does not send wording the administrator was not shown', function () {
    ($this->meter)('3', 70);
    $this->actingAs($this->admin);
    $text = SmsMessage::query()->where('kind', 'leak_alert')->sole();
    $page = Livewire::test('admin.messages.possible-leaks')->call('confirmSend', $text->id);
    $text->update(['body' => 'Changed meanwhile']);

    $page->call('send');

    expect($text->fresh()->status)->toBe('HELD');
});

it('still tells the administrator when the customer has no phone, but cannot send', function () {
    $installation = ($this->meter)('3', 40);
    $installation->connection->customer->update(['phone' => null]);
    $month = Carbon::parse('2026-11-01');
    $this->travelTo($month->copy()->addDays(5));
    app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), '90', $this->agent, photoPath: 'readings/dial.jpg');
    $this->actingAs($this->admin);

    $text = SmsMessage::query()->where('kind', 'leak_alert')->sole();
    expect($text->status)->toBe('HELD');
    Livewire::test('admin.messages.possible-leaks')->assertSee('No working phone number')->call('confirmSend', $text->id)->call('send');
    expect($text->fresh()->status)->toBe('SKIPPED');
});

it('drops an old possible leak when a later bill is made', function () {
    $installation = ($this->meter)('3', 70);
    $month = Carbon::parse('2026-11-01');
    $this->travelTo($month->copy()->addDays(5));
    app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), '82', $this->agent, photoPath: 'readings/dial.jpg');

    expect(SmsMessage::query()->where('kind', 'leak_alert')->sole())->status->toBe('SKIPPED')->error->toContain('a later bill');
});

it('sends no leak alert once a corrected reading is no longer high', function () {
    $installation = ($this->meter)('5', 70);
    $this->actingAs($this->admin);
    $reading = $installation->readings()->where('reading_purpose', 'BILLING')->latest('billing_period')->first();
    app(MeterReadingCorrectionService::class)->correct($reading, '40', $this->admin, 'Agent misread the dial');

    app(Messenger::class)->release(SmsMessage::query()->where('status', 'HELD')->get());

    expect(SmsMessage::query()->where('kind', 'leak_alert')->sole())->status->toBe('SKIPPED')->error->toContain('no longer unusually high');
});

it('leaves re-reads to the admin when switched off', function () {
    config(['billing.reread_flagged' => false]);
    ($this->meter)('6', 70);

    expect(WorkOrder::query()->where('source', 'like', 'reread:bill:%')->count())->toBe(0);
});

it('prepares no leak text when that is switched off in Settings', function () {
    config(['sms.send.leak_alert' => false]);
    ($this->meter)('7', 70);

    expect(SmsMessage::query()->where('kind', 'leak_alert')->count())->toBe(0)
        ->and(SmsMessage::query()->where('kind', 'bill_issued')->where('status', 'HELD')->count())->toBe(1);
});

it('goes back to the monthly bill for the meter after one read again, saved or not', function (bool $saved) {
    $again = ($this->meter)('1', 70);
    $next = ($this->meter)('2', 40);
    $this->travelTo(Carbon::parse('2026-11-05 10:00'));
    $this->actingAs($this->admin);

    $page = Livewire::test('meter-readings.record-reading')->call('selectConnection', $again->connection_id)->assertSet('readingPurpose', 'MONITORING');
    if ($saved) {
        $page->set('currentReading', '70.5')->call('recordReading')->assertHasNoErrors();
        if ($page->get('pendingConfirmation') !== []) {
            $page->call('confirmReading')->assertHasNoErrors();
        }
    }
    $page->call('selectConnection', $next->connection_id)->assertSet('readingPurpose', 'BILLING')->assertSee('Save reading and create bill');

    $page->call('selectConnection', $again->connection_id);
    if (! $saved) {
        $page->assertSet('readingPurpose', 'MONITORING')->call('clearSelection')->assertSet('readingPurpose', 'BILLING');
    }
})->with(['saved' => true, 'left without saving' => false]);

it('keeps a check the administrator chose for the next meter', function () {
    $one = ($this->meter)('1', 40);
    $two = ($this->meter)('2', 40);
    $this->actingAs($this->admin);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $one->connection_id)->set('readingPurpose', 'MONITORING')
        ->call('selectConnection', $two->connection_id)->assertSet('readingPurpose', 'MONITORING');
});
