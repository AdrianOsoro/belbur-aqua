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

it('texts a possible-leak alert when an approved high bill goes out, and drops the re-read', function () {
    ($this->meter)('3', 70);
    ($this->meter)('4', 40);   // normal: 10 m³
    $this->actingAs($this->admin);

    app(Messenger::class)->release(SmsMessage::query()->where('status', 'HELD')->get());

    $leaks = SmsMessage::query()->where('kind', 'leak_alert')->get();
    expect($leaks)->toHaveCount(1)
        ->and($leaks->first()->body)->toContain('40')->toContain('usual 10')
        ->and(WorkOrder::query()->open()->where('source', 'like', 'reread:bill:%')->count())->toBe(0);
});

it('sends no leak alert once a corrected reading is no longer high', function () {
    $installation = ($this->meter)('5', 70);
    $this->actingAs($this->admin);
    $reading = $installation->readings()->where('reading_purpose', 'BILLING')->latest('billing_period')->first();
    app(MeterReadingCorrectionService::class)->correct($reading, '40', $this->admin, 'Agent misread the dial');

    app(Messenger::class)->release(SmsMessage::query()->where('status', 'HELD')->get());

    expect(SmsMessage::query()->where('kind', 'leak_alert')->count())->toBe(0);
});

it('leaves re-reads to the admin when switched off', function () {
    config(['billing.reread_flagged' => false]);
    ($this->meter)('6', 70);

    expect(WorkOrder::query()->where('source', 'like', 'reread:bill:%')->count())->toBe(0);
});

it('leaves leaks to staff by default: the high bill is held for them, and the customer gets no leak text', function () {
    // The owner's default (Dec 2026): staff decide first; the customer text is opt-in in Settings.
    expect((require base_path('config/sms.php'))['send']['leak_alert'])->toBeFalse();
    config(['sms.send.leak_alert' => false]);
    ($this->meter)('7', 70);   // 40 m³ against a usual 10
    $this->actingAs($this->admin);

    $held = SmsMessage::query()->where('kind', 'bill_issued')->where('status', 'HELD')->get();
    expect($held)->toHaveCount(1);
    $row = collect(app(BillTextInbox::class)->paginate()->items())->first();
    expect($row)->not->toBeNull();

    app(Messenger::class)->release($held);

    expect(SmsMessage::query()->where('kind', 'leak_alert')->count())->toBe(0);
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
